<?php
/** Shared helpers for GPS verification and attendance processing. */
require_once __DIR__ . '/api_helpers.php';

/** Convert a JSON number/string to a finite float, or return null. */
function attendance_numeric_value(mixed $value): ?float
{
    if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric(trim($value)))) {
        return null;
    }

    $number = (float)$value;
    return is_finite($number) ? $number : null;
}

/** Write opt-in GPS pipeline diagnostics to the PHP error log. */
function attendance_gps_diagnostic_log(string $stage, array $context): void
{
    if (!defined('GPS_DIAGNOSTICS_ENABLED') || GPS_DIAGNOSTICS_ENABLED !== true) {
        return;
    }

    $payload = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    if ($payload === false) {
        error_log('[GPS_DIAGNOSTIC][' . $stage . '] Could not encode diagnostic data.');
        return;
    }
    error_log('[GPS_DIAGNOSTIC][' . $stage . '] ' . $payload);
}

/** Great-circle distance between two validated coordinates, in meters. */
function attendance_distance_between_points_m(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): float
{
    $latitudeDelta = deg2rad($latitudeB - $latitudeA);
    $longitudeDelta = deg2rad($longitudeB - $longitudeA);
    $a = (sin($latitudeDelta / 2) ** 2)
        + cos(deg2rad($latitudeA)) * cos(deg2rad($latitudeB)) * (sin($longitudeDelta / 2) ** 2);
    $a = max(0.0, min(1.0, $a));
    return 6371008.8 * 2 * atan2(sqrt($a), sqrt(1 - $a));
}


/** Determine present/late from the cut-off recorded on the attendance session. */
function attendance_status_for_time(DateTimeImmutable $now, ?string $lateCutoffAt): string
{
    if ($lateCutoffAt === null || trim($lateCutoffAt) === '') {
        return 'present';
    }

    $cutoff = new DateTimeImmutable($lateCutoffAt, $now->getTimezone());
    return $now > $cutoff ? 'late' : 'present';
}

/** Decode a campus geofence stored as [{"lat": number, "lng": number}, ...]. */
function attendance_decode_geofence_polygon(?string $json): array
{
    if ($json === null || trim($json) === '') {
        return [];
    }
    try {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        return [];
    }
    if (!is_array($decoded) || count($decoded) < 3) {
        return [];
    }
    $vertices = [];
    foreach ($decoded as $vertex) {
        if (!is_array($vertex)) {
            return [];
        }
        $lat = attendance_numeric_value($vertex['lat'] ?? $vertex['latitude'] ?? null);
        $lng = attendance_numeric_value($vertex['lng'] ?? $vertex['longitude'] ?? null);
        if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return [];
        }
        $vertices[] = ['lat' => $lat, 'lng' => $lng];
    }
    return count($vertices) >= 3 ? $vertices : [];
}

/** Approximate distance from a GPS point to the closest geofence edge, in meters. */
function attendance_distance_to_polygon_boundary_m(float $latitude, float $longitude, array $vertices): float
{
    $count = count($vertices);
    if ($count < 3) {
        return INF;
    }
    $cosLatitude = cos(deg2rad($latitude));
    $metersPerDegreeLatitude = 111132.0;
    $metersPerDegreeLongitude = 111320.0 * max(0.01, $cosLatitude);
    $minimum = INF;
    for ($i = 0; $i < $count; $i++) {
        $a = $vertices[$i];
        $b = $vertices[($i + 1) % $count];
        $ax = ((float)$a['lng'] - $longitude) * $metersPerDegreeLongitude;
        $ay = ((float)$a['lat'] - $latitude) * $metersPerDegreeLatitude;
        $bx = ((float)$b['lng'] - $longitude) * $metersPerDegreeLongitude;
        $by = ((float)$b['lat'] - $latitude) * $metersPerDegreeLatitude;
        $dx = $bx - $ax;
        $dy = $by - $ay;
        $lengthSquared = ($dx * $dx) + ($dy * $dy);
        $t = $lengthSquared > 0.0 ? max(0.0, min(1.0, -(($ax * $dx) + ($ay * $dy)) / $lengthSquared)) : 0.0;
        $closestX = $ax + ($t * $dx);
        $closestY = $ay + ($t * $dy);
        $minimum = min($minimum, sqrt(($closestX * $closestX) + ($closestY * $closestY)));
    }
    return $minimum;
}

/** Ray-casting point-in-polygon test. Points exactly on the campus line count as inside. */
function attendance_point_in_geofence(float $latitude, float $longitude, array $vertices): bool
{
    $count = count($vertices);
    if ($count < 3) {
        return false;
    }
    // Treat a point within 1.5 m of a boundary segment as on the boundary. GPS
    // jitter should not reject a student standing exactly at a campus edge.
    if (attendance_distance_to_polygon_boundary_m($latitude, $longitude, $vertices) <= 1.5) {
        return true;
    }
    $inside = false;
    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
        $yi = (float)$vertices[$i]['lat'];
        $xi = (float)$vertices[$i]['lng'];
        $yj = (float)$vertices[$j]['lat'];
        $xj = (float)$vertices[$j]['lng'];
        $intersects = (($yi > $latitude) !== ($yj > $latitude))
            && ($longitude < (($xj - $xi) * ($latitude - $yi) / (($yj - $yi) ?: 1.0e-15)) + $xi);
        if ($intersects) {
            $inside = !$inside;
        }
    }
    return $inside;
}

/**
 * Finalize all subject-attendance sessions whose selected check-in deadline has
 * passed. Existing present/late/excused records are preserved; only students on
 * the roster for the session date with no attendance row receive Absent.
 *
 * Pass an instructor ID to limit work to one instructor, or null to sweep all instructors.
 */
function attendance_finalize_expired_sessions(PDO $pdo, DateTimeImmutable $now, ?int $teacherId = null): array
{
    $nowText = $now->format('Y-m-d H:i:s');
    $sql = "SELECT session_id FROM attendance_sessions
            WHERE session_type = 'subject'
              AND session_status = 'open'
              AND session_expires_at <= :deadline_now";
    $params = ['deadline_now' => $nowText];
    if ($teacherId !== null) {
        $sql .= ' AND teacher_id = :deadline_teacher_id';
        $params['deadline_teacher_id'] = $teacherId;
    }
    $sql .= ' ORDER BY session_expires_at ASC LIMIT 50';
    $candidateQuery = $pdo->prepare($sql);
    $candidateQuery->execute($params);
    $candidateIds = array_map('intval', $candidateQuery->fetchAll(PDO::FETCH_COLUMN));

    $expired = [];
    foreach ($candidateIds as $candidateId) {
        if ($pdo->inTransaction()) {
            throw new LogicException('Expired attendance sessions must be finalized outside an existing transaction.');
        }
        $pdo->beginTransaction();
        try {
            $lockSql = "SELECT ses.session_id, ses.attendance_date, ses.session_expires_at,
                               ses.created_by_user_id, ta.section_id
                        FROM attendance_sessions ses
                        INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
                        WHERE ses.session_id = :lock_session_id
                          AND ses.session_type = 'subject'
                          AND ses.session_status = 'open'
                          AND ses.session_expires_at <= :lock_deadline";
            $lockParams = [
                'lock_session_id' => $candidateId,
                'lock_deadline' => $nowText,
            ];
            if ($teacherId !== null) {
                $lockSql .= ' AND ses.teacher_id = :lock_teacher_id';
                $lockParams['lock_teacher_id'] = $teacherId;
            }
            $lockSql .= ' LIMIT 1 FOR UPDATE';
            $lockQuery = $pdo->prepare($lockSql);
            $lockQuery->execute($lockParams);
            $session = $lockQuery->fetch(PDO::FETCH_ASSOC);
            if (!$session) {
                $pdo->commit();
                continue;
            }

            $close = $pdo->prepare(
                "UPDATE attendance_sessions
                 SET session_status = 'expired', closed_at = :expired_closed_at,
                     qr_expires_at = :expired_qr_at
                 WHERE session_id = :expired_session_id AND session_status = 'open'"
            );
            $close->execute([
                'expired_closed_at' => $nowText,
                'expired_qr_at' => $nowText,
                'expired_session_id' => $candidateId,
            ]);

            $insertAbsent = $pdo->prepare(
                "INSERT INTO attendance (
                    student_id, session_id, time_in, status,
                    latitude, longitude, location_accuracy_m,
                    verification_status, marked_by_user_id
                 )
                 SELECT DISTINCT en.student_id, :insert_session_id, NULL, 'absent',
                        NULL, NULL, NULL, 'not_required', :marked_by_user_id
                 FROM student_section_enrollments en
                 INNER JOIN students roster_student
                   ON roster_student.student_id = en.student_id
                  AND roster_student.enrollment_status = 'enrolled'
                 LEFT JOIN attendance existing
                   ON existing.student_id = en.student_id
                  AND existing.session_id = :existing_session_id
                 LEFT JOIN attendance_checkin_requests inspection
                   ON inspection.student_id = en.student_id
                  AND inspection.session_id = :inspection_session_id
                  AND inspection.status = 'pending'
                 WHERE en.section_id = :roster_section_id
                   AND en.active_student_id = en.student_id
                   AND en.start_date <= :roster_start_date
                   AND (en.end_date IS NULL OR en.end_date >= :roster_end_date)
                   AND existing.attendance_id IS NULL
                   AND inspection.request_id IS NULL"
            );
            $insertAbsent->execute([
                'insert_session_id' => $candidateId,
                'marked_by_user_id' => (int)$session['created_by_user_id'],
                'existing_session_id' => $candidateId,
                'inspection_session_id' => $candidateId,
                'roster_section_id' => (int)$session['section_id'],
                'roster_start_date' => (string)$session['attendance_date'],
                'roster_end_date' => (string)$session['attendance_date'],
            ]);
            $absentCount = $insertAbsent->rowCount();

            try {
                api_write_audit_log(
                    $pdo,
                    (int)$session['created_by_user_id'],
                    'scheduled_attendance_auto_expired',
                    'attendance_session',
                    $candidateId,
                    'The selected class check-in window expired. Automatically marked ' . $absentCount . ' unrecorded roster student(s) absent.'
                );
            } catch (Throwable $auditException) {
                error_log('Expired attendance audit log error: ' . $auditException->getMessage());
            }

            $pdo->commit();
            $expired[] = ['session_id' => $candidateId, 'absent_count' => $absentCount];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
    return $expired;
}
