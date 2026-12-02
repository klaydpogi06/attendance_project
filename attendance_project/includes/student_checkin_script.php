
<?php
/** Shared check-in interaction used by the student dashboard and notifications page. */

$checkinGpsRequired = isset($gpsRequired)
    ? (bool)$gpsRequired
    : true;

$checkinGpsMaxAccuracyM = isset($gpsMaxAccuracyM)
    ? max(1, (int)$gpsMaxAccuracyM)
    : 100;

/*
 * GPS_DIAGNOSTICS_ENABLED is optional.
 * If it is missing from config/app.php, diagnostics default to false.
 * This prevents an undefined constant fatal error.
 */
$checkinGpsDiagnosticsEnabled = defined('GPS_DIAGNOSTICS_ENABLED')
    ? (bool) constant('GPS_DIAGNOSTICS_ENABLED')
    : false;
?>

<script>
(() => {
    'use strict';

    const csrfToken = <?= json_encode(csrf_token()) ?>;

    const endpoint = <?= json_encode(app_url('/api/student_mark_schedule_attendance.php')) ?>;

    const availabilityEndpoint = <?= json_encode(app_url('/api/student_notification_checkins.php')) ?>;

    const gpsRequired = <?= json_encode($checkinGpsRequired) ?>;

    const gpsMaxAccuracyM = <?= json_encode($checkinGpsMaxAccuracyM) ?>;

    const gpsDiagnosticsEnabled = <?= json_encode($checkinGpsDiagnosticsEnabled) ?>;

    function locationSummary(location) {
        if (!location || typeof location !== 'object') return '';

        const hasCoordinates =
            location.latitude !== null &&
            location.latitude !== undefined &&
            location.longitude !== null &&
            location.longitude !== undefined;

        const latitude = Number(location.latitude);
        const longitude = Number(location.longitude);

        const validCoordinates =
            hasCoordinates &&
            Number.isFinite(latitude) &&
            latitude >= -90 &&
            latitude <= 90 &&
            Number.isFinite(longitude) &&
            longitude >= -180 &&
            longitude <= 180;

        const statusLabels = {
            gps_verified: 'GPS verified',
            gps_available: 'GPS fix acquired',
            poor_accuracy: 'Poor GPS accuracy',
            outside_boundary: 'GPS fix outside the campus boundary',
            location_unavailable: 'GPS unavailable',
            not_required: 'GPS not required',
            manual_override: 'Instructor manual override'
        };

        const parts = [];

        if (validCoordinates) {
            parts.push(`Latitude: ${latitude.toFixed(7)}`);
            parts.push(`Longitude: ${longitude.toFixed(7)}`);
        } else if (location.status === 'location_unavailable') {
            parts.push('No valid GPS coordinates were received');
        }

        const accuracy = Number(location.accuracy_m);

        if (Number.isFinite(accuracy) && accuracy > 0) {
            parts.push(`GPS accuracy: ±${Math.round(accuracy)} m`);
        }

        if (statusLabels[location.status]) {
            parts.push(`Status: ${statusLabels[location.status]}`);
        }

        if (
            location.acquisition_status &&
            location.acquisition_status !== 'acquired'
        ) {
            parts.push(
                `Acquisition: ${location.acquisition_status.replace(/_/g, ' ')}`
            );
        }

        return parts.join(' · ');
    }

    function appendLocationSummary(container, location) {
        const summaryText = locationSummary(location);

        if (!container || !summaryText) return;

        const summary = document.createElement('div');

        summary.className =
            'small mt-1 checkin-location-summary ' +
            (
                location.status === 'poor_accuracy' ||
                location.status === 'location_unavailable'
                    ? 'text-warning'
                    : 'text-secondary'
            );

        summary.textContent = summaryText;

        container.appendChild(summary);
    }

    function setLocationAcquisitionStatus(
        container,
        message,
        warning = false
    ) {
        if (!container) return;

        let status = container.querySelector(
            '.checkin-gps-acquisition-status'
        );

        if (!status) {
            status = document.createElement('div');

            status.className =
                'small mt-2 checkin-gps-acquisition-status';

            status.setAttribute('role', 'status');

            container.appendChild(status);
        }

        status.classList.toggle('text-warning', warning);
        status.classList.toggle('text-secondary', !warning);

        status.textContent = message;
    }

    function setPresentState(
        container,
        status,
        timeIn,
        message = '',
        location = null
    ) {
        if (!container) return;

        container.replaceChildren();

        const button = document.createElement('button');

        button.type = 'button';

        button.className =
            'btn ' +
            (
                status === 'present'
                    ? 'btn-success'
                    : status === 'late'
                        ? 'btn-warning'
                        : status === 'absent'
                            ? 'btn-danger'
                            : 'btn-secondary'
            );

        button.disabled = true;

        button.setAttribute('aria-disabled', 'true');

        const labels = {
            present: 'You are Present',
            late: 'You are Present · Late',
            absent: 'You are marked Absent',
            excused: 'Marked Excused'
        };

        const icon = document.createElement('i');

        icon.className =
            status === 'absent'
                ? 'bi bi-person-x-fill me-1'
                : 'bi bi-check-circle-fill me-1';

        button.appendChild(icon);

        button.appendChild(
            document.createTextNode(
                labels[status] || 'Attendance Recorded'
            )
        );

        const detail = document.createElement('div');

        detail.className = 'small text-secondary mt-2';

        detail.textContent =
            message ||
            (
                status === 'absent'
                    ? 'Your attendance is saved as Absent. This check-in is disabled for this class session.'
                    : 'Your attendance has been recorded successfully. This check-in is complete and cannot be submitted again.'
            );

        container.append(button, detail);

        appendLocationSummary(container, location);

        if (timeIn && status !== 'absent') {
            const time = document.createElement('div');

            time.className = 'small text-secondary mt-1';

            time.textContent = 'Time in: ' + timeIn;

            container.appendChild(time);
        }
    }

    function setAlreadyMarked(
        container,
        status,
        timeIn,
        markedByTeacher = false,
        location = null
    ) {
        let detail =
            'Your attendance is already recorded. This check-in is complete and cannot be submitted again.';

        if (status === 'absent' && markedByTeacher) {
            detail =
                'Your instructor reviewed your check-in and marked you Absent. This decision is saved and the check-in button is disabled for this class session.';
        } else if (status === 'absent') {
            detail =
                'The attendance window closed before you checked in. Your Absent status is saved and this action cannot be submitted again.';
        }

        setPresentState(
            container,
            status,
            timeIn,
            detail,
            location
        );
    }

    function setReviewPending(container, message, location = null) {
        if (!container) return;

        container.replaceChildren();

        const badge = document.createElement('span');

        badge.className = 'badge text-bg-warning';

        badge.textContent = 'Under Inspection';

        const detail = document.createElement('div');

        detail.className = 'small mt-2';

        detail.textContent = message;

        const note = document.createElement('div');

        note.className = 'small text-secondary mt-1';

        note.textContent =
            'Your instructor will review this location before your attendance is finalized.';

        container.append(badge, detail, note);

        appendLocationSummary(container, location);
    }

    async function submitAttendance(button) {
        const original = button.innerHTML;

        const sessionId = Number(button.dataset.sessionId);

        const containerId =
            button.dataset.containerId ||
            'class-attendance-' + sessionId;

        const container = document.getElementById(containerId);

        if (!sessionId) {
            console.error('[CampusPulse] Invalid attendance session ID.');
            return;
        }

        if (!container) {
            console.error(
                '[CampusPulse] Attendance container not found:',
                containerId
            );
            return;
        }

        button.disabled = true;

        button.textContent = gpsRequired
            ? 'Checking your location…'
            : 'Submitting attendance…';

        const submit = async (coordinates = {}) => {
            try {
                const response = await fetch(endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        csrf_token: csrfToken,
                        session_id: sessionId,
                        ...coordinates
                    })
                });

                const raw = await response.text();

                let result;

                try {
                    result = JSON.parse(raw);
                } catch (error) {
                    console.error(
                        '[CampusPulse] Unreadable API response:',
                        raw
                    );

                    throw new Error(
                        'The attendance server returned an unreadable response (HTTP ' +
                        response.status +
                        '). Ask the administrator to check the PHP error log.'
                    );
                }

                if (result.review_required) {
                    setReviewPending(
                        container,
                        result.message || 'Your request was sent to your instructor.',
                        result.location
                    );

                    return;
                }

                if (
                    result.already_recorded &&
                    result.attendance
                ) {
                    setAlreadyMarked(
                        container,
                        result.attendance.status,
                        result.attendance.time_in,
                        result.attendance.attendance_marked_by_teacher,
                        result.location
                    );

                    return;
                }

                if (!response.ok || !result.success) {
                    throw new Error(
                        result.message ||
                        'Attendance could not be recorded.'
                    );
                }

                setPresentState(
                    container,
                    result.attendance.status,
                    result.attendance.time_in,
                    result.message,
                    result.location
                );

            } catch (error) {
                console.error(
                    '[CampusPulse] Attendance submission failed:',
                    error
                );

                alert(
                    error.message ||
                    'Attendance could not be recorded.'
                );

                button.disabled = false;

                button.innerHTML = original;
            }
        };

        if (!gpsRequired) {
            await submit({
                location_status: 'not_required'
            });

            return;
        }

        const retryLocation = (message) => {
            setLocationAcquisitionStatus(
                container,
                message,
                true
            );

            button.disabled = false;

            button.innerHTML = original;
        };

        if (!window.isSecureContext) {
            retryLocation(
                'Location access requires HTTPS. Open this site over HTTPS (or use localhost during development), then try again.'
            );

            return;
        }

        if (!navigator.geolocation) {
            retryLocation(
                'This browser does not support location access. Use a supported browser and try again.'
            );

            return;
        }

        setLocationAcquisitionStatus(
            container,
            'Location access is required to mark attendance. Allow your browser to access your location and make sure device location services are enabled.'
        );

        navigator.geolocation.getCurrentPosition(
            (position) => {
                const latitude = Number(position.coords.latitude);

                const longitude = Number(position.coords.longitude);

                const accuracy = Number(position.coords.accuracy);

                if (gpsDiagnosticsEnabled) {
                    console.info(
                        '[GPS_DIAGNOSTIC][browser_position]',
                        {
                            session_id: sessionId,
                            latitude,
                            longitude,
                            accuracy_m: accuracy,
                            position_timestamp: position.timestamp
                        }
                    );
                }

                if (
                    !Number.isFinite(latitude) ||
                    latitude < -90 ||
                    latitude > 90 ||
                    !Number.isFinite(longitude) ||
                    longitude < -180 ||
                    longitude > 180 ||
                    !Number.isFinite(accuracy) ||
                    accuracy <= 0
                ) {
                    retryLocation(
                        'The device returned an invalid location. Enable location services and try again.'
                    );

                    return;
                }

                setLocationAcquisitionStatus(
                    container,
                    `GPS fix captured: ${latitude.toFixed(7)}, ${longitude.toFixed(7)} (±${Math.round(accuracy)} m). Submitting…`,
                    accuracy > gpsMaxAccuracyM
                );

                submit({
                    latitude,
                    longitude,
                    accuracy,
                    position_timestamp: position.timestamp,
                    location_status: 'acquired'
                });
            },

            (error) => {
                const messageByCode = {
                    1: 'Location permission was denied. Allow location access in your browser or device settings, then try again.',
                    2: 'Your device could not determine its location. Enable device location services and try again.',
                    3: 'Location retrieval timed out. Move to an area with a clearer GPS signal and try again.'
                };

                if (gpsDiagnosticsEnabled) {
                    console.info(
                        '[GPS_DIAGNOSTIC][browser_location_error]',
                        {
                            session_id: sessionId,
                            error_code: error.code
                        }
                    );
                }

                retryLocation(
                    messageByCode[error.code] ||
                    'Location access is unavailable. Enable location services and try again.'
                );
            },

            {
                enableHighAccuracy: true,
                maximumAge: 0,
                timeout: 20000
            }
        );
    }

    /*
     * Use delegated click handling so the buttons continue working
     * even when their containers are refreshed dynamically.
     */
    document.addEventListener('click', (event) => {
        const target =
            event.target instanceof Element
                ? event.target
                : null;

        if (!target) return;

        const waitingButton = target.closest(
            '.notification-checkin-waiting'
        );

        if (waitingButton) {
            const panel = waitingButton.closest(
                '.notification-checkin-panel'
            );

            const feedback = panel?.querySelector(
                '.notification-checkin-feedback'
            );

            if (feedback) {
                feedback.textContent =
                    'Your check-in button is ready. As soon as your instructor starts attendance, this request can be submitted.';
            }

            return;
        }

        const button = target.closest('.mark-class-present');

        if (button && !button.disabled) {
            submitAttendance(button);
        }
    });

    function setWaitingState(
        container,
        notificationId,
        text = 'This button will activate when your instructor starts attendance.'
    ) {
        if (!container) return;

        container.replaceChildren();

        const button = document.createElement('button');

        button.type = 'button';

        button.className =
            'btn btn-outline-success notification-checkin-waiting';

        button.dataset.notificationId = String(notificationId);

        button.dataset.containerId = container.id;

        const icon = document.createElement('i');

        icon.className = 'bi bi-check-circle me-1';

        button.appendChild(icon);

        button.appendChild(
            document.createTextNode('Mark Me Present')
        );

        const detail = document.createElement('div');

        detail.className =
            'small text-secondary mt-2 notification-checkin-feedback';

        detail.setAttribute('role', 'status');

        detail.textContent = text;

        container.append(button, detail);
    }

    function setActiveCheckinState(
        container,
        notificationId,
        sessionId
    ) {
        if (!container) return;

        container.replaceChildren();

        const button = document.createElement('button');

        button.type = 'button';

        button.className = 'btn btn-success mark-class-present';

        button.dataset.notificationId = String(notificationId);

        button.dataset.sessionId = String(sessionId);

        button.dataset.containerId = container.id;

        const icon = document.createElement('i');

        icon.className = 'bi bi-check-circle-fill me-1';

        button.appendChild(icon);

        button.appendChild(
            document.createTextNode('Mark Me Present')
        );

        const detail = document.createElement('div');

        detail.className = 'small text-secondary mt-2';

        detail.textContent =
            'Attendance is open. Press once to check in. The result will remain saved after you refresh.';

        container.append(button, detail);
    }

    async function refreshNotificationCheckins() {
        const containers = Array.from(
            document.querySelectorAll(
                '[data-checkin-container="1"][data-notification-id]'
            )
        );

        if (!containers.length) return;

        try {
            const response = await fetch(availabilityEndpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    csrf_token: csrfToken
                })
            });

            const data = await response.json();

            if (!response.ok || !data.success) return;

            const byNotification = new Map(
                (data.notifications || []).map(
                    item => [
                        String(item.notification_id),
                        item
                    ]
                )
            );

            const now = data.server_now
                ? Date.parse(data.server_now)
                : Date.now();

            for (const container of containers) {
                const notificationId =
                    String(container.dataset.notificationId);

                const state = byNotification.get(notificationId);

                if (!state) continue;

                if (state.existing_status) {
                    setAlreadyMarked(
                        container,
                        state.existing_status,
                        state.time_in,
                        state.attendance_marked_by_teacher,
                        state.location
                    );

                    continue;
                }

                if (state.request_status === 'pending') {
                    setReviewPending(
                        container,
                        'Your attendance is under inspection while your instructor reviews the submitted location.',
                        state.location
                    );

                    continue;
                }

                const expiry = state.session_expires_at
                    ? Date.parse(state.session_expires_at)
                    : NaN;

                const isOpen =
                    Number(state.session_id) > 0 &&
                    state.session_status === 'open' &&
                    Number.isFinite(expiry) &&
                    expiry > now;

                if (isOpen) {
                    setActiveCheckinState(
                        container,
                        notificationId,
                        state.session_id
                    );
                } else {
                    setWaitingState(
                        container,
                        notificationId,
                        state.session_id
                            ? 'The previous attendance window has closed. This action will activate when your instructor starts another session.'
                            : 'This button will activate when your instructor starts attendance.'
                    );
                }
            }

        } catch (error) {
            console.error(
                '[CampusPulse] Could not refresh notification check-ins:',
                error
            );
        }
    }

    /*
     * Notification check-in refresh.
     */
    refreshNotificationCheckins();

    window.setInterval(
        refreshNotificationCheckins,
        5000
    );

})();
</script>
