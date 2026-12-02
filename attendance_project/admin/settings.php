<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user=require_role('admin');
require_once __DIR__ . '/../includes/admin_helpers.php';
require_once __DIR__ . '/../includes/attendance_helpers.php';
admin_guard_post('/admin/settings.php');
$pdo=db();$errorMessage='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        $schoolName=admin_post_value('school_name',180);
        $latitudeText=trim((string)($_POST['school_latitude']??''));
        $longitudeText=trim((string)($_POST['school_longitude']??''));
        $radius=filter_var($_POST['allowed_radius_m']??null,FILTER_VALIDATE_INT);
        $mode=trim((string)($_POST['attendance_mode']??''));
        if(!in_array($mode,['daily','per_subject','both'],true))throw new InvalidArgumentException('Choose a valid attendance mode.');
        $lateGrace=filter_var($_POST['late_grace_minutes']??null,FILTER_VALIDATE_INT);
        $gpsAccuracy=filter_var($_POST['max_gps_accuracy_m']??null,FILTER_VALIDATE_INT);
        $gpsRequired=isset($_POST['gps_required'])&&$_POST['gps_required']==='1'?1:0;
        $timezone=admin_post_value('timezone_name',64);
        $polygonText=trim((string)($_POST['campus_geofence_polygon_json']??''));
        if($schoolName==='')throw new InvalidArgumentException('School name is required.');
        $latitude=null;$longitude=null;
        if(($latitudeText==='')!==($longitudeText===''))throw new InvalidArgumentException('Enter both GPS coordinates, or leave both blank.');
        if($latitudeText!==''&&$longitudeText!==''){
            if(!is_numeric($latitudeText)||!is_numeric($longitudeText))throw new InvalidArgumentException('GPS coordinates must be numeric.');
            $latitude=(float)$latitudeText;$longitude=(float)$longitudeText;
            if($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180)throw new InvalidArgumentException('Latitude must be between -90 and 90 and longitude between -180 and 180.');
        }
        if($radius===false||$radius<1||$radius>10000)throw new InvalidArgumentException('Allowed GPS radius must be between 1 and 10000 meters.');
        if($lateGrace===false||$lateGrace<0||$lateGrace>240)throw new InvalidArgumentException('Late grace minutes must be between 0 and 240.');
        if($gpsAccuracy===false||$gpsAccuracy<1||$gpsAccuracy>1000)throw new InvalidArgumentException('Maximum GPS accuracy must be between 1 and 1000 meters.');
        if(!in_array($timezone,DateTimeZone::listIdentifiers(),true))throw new InvalidArgumentException('Enter a valid PHP timezone identifier, such as Asia/Manila.');
        try { $polygonValues=json_decode($polygonText,true,512,JSON_THROW_ON_ERROR); } catch (JsonException $jsonError) { throw new InvalidArgumentException('Campus boundary must be valid JSON.'); }
        if(!is_array($polygonValues)||count($polygonValues)<3)throw new InvalidArgumentException('Campus boundary must contain at least three latitude/longitude points.');
        $normalizedPolygon=[];
        foreach($polygonValues as $point){
            if(!is_array($point))throw new InvalidArgumentException('Each campus boundary point must contain lat and lng values.');
            $pointLat=attendance_numeric_value($point['lat']??null);$pointLng=attendance_numeric_value($point['lng']??null);
            if($pointLat===null||$pointLng===null||$pointLat < -90||$pointLat > 90||$pointLng < -180||$pointLng > 180)throw new InvalidArgumentException('Campus boundary points must have valid lat and lng values.');
            $normalizedPolygon[]=['lat'=>$pointLat,'lng'=>$pointLng];
        }
        $polygonJson=json_encode($normalizedPolygon,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $q=$pdo->prepare(
            'INSERT INTO school_settings (
                setting_id, school_name, school_latitude, school_longitude, campus_geofence_polygon_json,
                allowed_radius_m, attendance_mode, late_grace_minutes, max_gps_accuracy_m, gps_required, timezone_name
             ) VALUES (
                1, :school_name, :latitude, :longitude, :geofence_polygon,
                :radius, :mode, :late_grace, :gps_accuracy, :gps_required, :timezone
             )
             ON DUPLICATE KEY UPDATE
                school_name=VALUES(school_name), school_latitude=VALUES(school_latitude),
                school_longitude=VALUES(school_longitude), campus_geofence_polygon_json=VALUES(campus_geofence_polygon_json),
                allowed_radius_m=VALUES(allowed_radius_m), attendance_mode=VALUES(attendance_mode),
                late_grace_minutes=VALUES(late_grace_minutes), max_gps_accuracy_m=VALUES(max_gps_accuracy_m),
                gps_required=VALUES(gps_required), timezone_name=VALUES(timezone_name)'
        );
        $q->execute([
            'school_name'=>$schoolName,'latitude'=>$latitude,'longitude'=>$longitude,'radius'=>$radius,'mode'=>$mode,
            'late_grace'=>$lateGrace,'gps_accuracy'=>$gpsAccuracy,
            'geofence_polygon'=>$polygonJson,'gps_required'=>$gpsRequired,'timezone'=>$timezone,
        ]);
        admin_audit((int)$user['user_id'],'SCHOOL_SETTINGS_UPDATED','school_settings',1,'Updated school configuration and attendance rules.');
        admin_redirect('/admin/settings.php','success','School settings saved successfully.');
    }catch(Throwable $exception){error_log('School settings update error: '.$exception->getMessage());$errorMessage=$exception instanceof InvalidArgumentException?$exception->getMessage():'Could not save school settings. Check your database table and submitted values.';}
}
$settings=$pdo->query('SELECT * FROM school_settings WHERE setting_id=1')->fetch();
$settingsMissing = !$settings;
if(!$settings){$settings=['school_name'=>'Main Campus','school_latitude'=>8.9512150,'school_longitude'=>125.5412950,'campus_geofence_polygon_json'=>'[{"lat":8.951535,"lng":125.541000},{"lat":8.951535,"lng":125.541590},{"lat":8.950895,"lng":125.541590},{"lat":8.950895,"lng":125.541000}]','allowed_radius_m'=>70,'attendance_mode'=>'per_subject','late_grace_minutes'=>15,'max_gps_accuracy_m'=>30,'gps_required'=>1,'timezone_name'=>'Asia/Manila'];}
// Keep the public campus label short and remove the retired acronym from this interface.
if (isset($settings['school_name']) && stripos((string)$settings['school_name'], 'Saint Joseph Institute of Technology') !== false) {
    $settings['school_name'] = 'Main Campus';
}
$pageTitle='School Settings';require __DIR__.'/../includes/header.php';$adminActive='settings';require __DIR__.'/../includes/admin_nav.php';
?>
<div class="mb-4"><span class="eyebrow">SYSTEM CONFIGURATION</span><h1 class="h2 fw-bold mb-1">School settings</h1><p class="text-secondary mb-0">Configure the campus location, attendance boundary, and attendance rules.</p></div>
<?=admin_flash_html()?><?php if($errorMessage!==''):?><div class="alert alert-danger"><?=e($errorMessage)?></div><?php endif;?>
<?php if($settingsMissing):?><div class="alert alert-warning">The campus settings record is missing. Verify the coordinates and boundary shown below, then save this form to restore the settings. The starter boundary is approximate and must be checked before using GPS attendance.</div><?php endif;?>
<div class="row g-4"><div class="col-lg-8"><div class="card dashboard-tile"><div class="card-body"><form method="post"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
<h2 class="h5 fw-bold mb-3">School information</h2>
<div class="mb-3"><label class="form-label" for="school_name">School name</label><input class="form-control" id="school_name" name="school_name" maxlength="180" required value="<?=e((string)$settings['school_name'])?>"></div>
<div class="row g-3"><div class="col-md-6"><label class="form-label" for="school_latitude">Campus reference latitude</label><input class="form-control" type="number" step="0.0000001" min="-90" max="90" id="school_latitude" name="school_latitude" value="<?=e($settings['school_latitude']!==null?(string)$settings['school_latitude']:'')?>" placeholder="e.g. 6.9214"></div><div class="col-md-6"><label class="form-label" for="school_longitude">Campus reference longitude</label><input class="form-control" type="number" step="0.0000001" min="-180" max="180" id="school_longitude" name="school_longitude" value="<?=e($settings['school_longitude']!==null?(string)$settings['school_longitude']:'')?>" placeholder="e.g. 122.0790"></div></div>
<p class="form-text mb-2"><strong>Campus:</strong> Main Campus, Butuan City, Philippines.</p><div class="mb-4"><label class="form-label" for="campus_geofence_polygon_json">Legacy campus outline (JSON)</label><textarea class="form-control font-monospace" id="campus_geofence_polygon_json" name="campus_geofence_polygon_json" rows="5" required><?=e((string)($settings['campus_geofence_polygon_json']??''))?></textarea><div class="form-text">This saved outline is retained for compatibility. Student attendance verification and the instructor map use the campus reference coordinates and radius below.</div></div><p class="form-text mb-4">The configured campus radius is measured from the reference coordinates using the Haversine formula. Students inside it can be marked Present automatically; locations outside it are sent for instructor inspection. Maximum GPS accuracy is a separate quality check.</p>
<hr><h2 class="h5 fw-bold mb-3">Attendance rules</h2>
<div class="mb-3">
<label class="form-label" for="attendance_mode">Attendance mode</label>
<select class="form-select" id="attendance_mode" name="attendance_mode" required>
<option value="daily" <?=($settings['attendance_mode']??'per_subject')==='daily'?'selected':''?>>Daily attendance only</option>
<option value="per_subject" <?=($settings['attendance_mode']??'per_subject')==='per_subject'?'selected':''?>>Per-subject attendance</option>
<option value="both" <?=($settings['attendance_mode']??'per_subject')==='both'?'selected':''?>>Both daily and per-subject attendance</option>
</select>
<div class="form-text">Choose <strong>Both</strong> to keep daily attendance and allow instructors to use <strong>Start Class</strong> for their scheduled subjects. Daily attendance only disables the per-subject Start Class action.</div>
</div>
<div class="row g-3"><div class="col-md-6"><label class="form-label" for="late_grace_minutes">Late grace (minutes)</label><input class="form-control" type="number" id="late_grace_minutes" name="late_grace_minutes" min="0" max="240" required value="<?=(int)$settings['late_grace_minutes']?>"></div><div class="col-md-6"><label class="form-label" for="allowed_radius_m">Campus geofence radius (meters)</label><input class="form-control" type="number" id="allowed_radius_m" name="allowed_radius_m" min="1" max="10000" required value="<?=(int)$settings['allowed_radius_m']?>"></div></div>
<div class="row g-3 mt-1"><div class="col-md-6"><label class="form-label" for="max_gps_accuracy_m">Maximum GPS accuracy (meters)</label><input class="form-control" type="number" id="max_gps_accuracy_m" name="max_gps_accuracy_m" min="1" max="1000" required value="<?=(int)$settings['max_gps_accuracy_m']?>"></div><div class="col-md-6"><label class="form-label" for="timezone_name">Timezone identifier</label><input class="form-control" id="timezone_name" name="timezone_name" maxlength="64" required value="<?=e((string)$settings['timezone_name'])?>" placeholder="Asia/Manila"></div></div>
<div class="form-check mt-3 mb-4"><input class="form-check-input" type="checkbox" id="gps_required" name="gps_required" value="1" <?=$settings['gps_required']?'checked':''?>><label class="form-check-label" for="gps_required">Require GPS verification for attendance</label></div>
<button class="btn btn-primary" type="submit"><i class="bi bi-save me-1"></i>Save school settings</button>
</form></div></div></div>
<div class="col-lg-4"><div class="card dashboard-tile mb-3"><div class="card-body"><h2 class="h6 fw-bold"><i class="bi bi-geo-alt me-1"></i>GPS configuration</h2><p class="small text-secondary">The browser geolocation API requires HTTPS in production. Localhost is permitted for development.</p><p class="small text-secondary mb-0">GPS coordinates can be inaccurate or spoofed. The radius and accuracy limit are verification checks, not proof of a device's physical location.</p></div></div></div></div>
<?php require __DIR__.'/../includes/footer.php';?>
