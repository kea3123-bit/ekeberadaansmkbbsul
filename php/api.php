<?php
declare(strict_types=1);
// Include dependencies inside the try block below, so any broken
// uploaded PHP library or config does not produce a raw HTML 500 page.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

// The GitHub Pages frontend makes cross-origin JSON requests to this PHP API.
// Whitelist only the deployed Pages origin and the existing cPanel origin.
$ekOrigin = rtrim((string)($_SERVER['HTTP_ORIGIN'] ?? ''), '/');
if ($ekOrigin !== '') {
    $requestHost = strtolower((string)parse_url($ekOrigin, PHP_URL_HOST));
    $serverHost = strtolower((string)parse_url('https://'.($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    $isHostingOrigin = $requestHost !== '' && $requestHost === $serverHost
        && in_array(parse_url($ekOrigin, PHP_URL_SCHEME), array('https', 'http'), true);
    $isPagesOrigin = in_array($ekOrigin, array(
        'https://kea3123-bit.github.io'
    ), true);
    if (!$isHostingOrigin && !$isPagesOrigin) {
        http_response_code(403);
        echo json_encode(array('ok'=>false,'error'=>'Origin not authorized'));
        exit;
    }
    header('Access-Control-Allow-Origin: '.$ekOrigin);
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Max-Age: 600');
    header('Vary: Origin', false);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code($ekOrigin !== '' ? 204 : 400);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok'=>false,'error'=>'POST sahaja']); exit; }
// JSON payloads may travel with text/plain to avoid shared-host CORS
// preflight. Never trust the Content-Type: always JSON-decode and validate.
$ekContentType=strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''))[0]));
if (!in_array($ekContentType,['application/json','text/plain'],true)) {
    http_response_code(415); echo json_encode(['ok'=>false,'error'=>'JSON transport required']); exit;
}
try {
    // Load only core MySQL code on login. Workspace may be unavailable,
    // so Drive/PDF integration must never interrupt authentication.
    require_once __DIR__.'/_lib.php';
    $input=json_decode((string)file_get_contents('php://input'),true,128,JSON_THROW_ON_ERROR);
    if (!is_array($input)||!is_string($input['fn']??null)||!is_array($input['args']??null)) throw new InvalidArgumentException('Request tidak sah.');
    $result=rpc($input['fn'],$input['args']);
    echo json_encode(['ok'=>true,'result'=>$result],JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    // Give actionable DB error categories without returning credentials, SQL or PII.
    $safe=$e instanceof PDOException ? database_public_error($e) : $e->getMessage();
    $reference = strtoupper(bin2hex(random_bytes(4)));
    $isBootstrap = $e instanceof ParseError || $e instanceof Error;
    if ($isBootstrap) {
        $safe = 'Ralat PHP pada hosting. Semak cPanel > Metrics > Errors atau error_log. Rujukan: ' . $reference;
    }
    http_response_code($isBootstrap ? 500 : ($e instanceof InvalidArgumentException?400:422));
    error_log('[eKeberadaan API '.$reference.'] '.get_class($e).' at '.$e->getFile().':'.$e->getLine().' - '.$e->getMessage());
    echo json_encode(['ok'=>false,'error'=>$safe],JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE);
}
function rpc(string $fn,array $a) {
    // Workspace functions are isolated to Workspace requests only.
    // They are never imported for DELIMa account lookup/login.
    if (in_array($fn,[
        'getProfilePhoto','adminSyncProfilePhotos',
        'generatePublicAbsencePresencePdf','generateAbsencePresencePdf',
        'generateTimeReviewPdf','generateAttendancePresenceReportPdf',
        'generateAttendancePresenceReportSheet','generateReportSheet'
    ],true)) require_once __DIR__.'/workspace_services.php';
    switch($fn) {
      case 'getApiStatus':
        // Does not require a MySQL connection or Workspace bridge.
        return ['healthy'=>true,'backend'=>'PHP','mysqlRequired'=>false];
      case 'syncClientTelemetry':
        // Optional browser telemetry must never block user interaction.
        require_user($a[0]??'',false,false);
        return ['ok'=>true];
      case 'setFirstPin':
        throw new RuntimeException('Akaun dipindahkan dari Google Sheets. Gunakan PIN lama atau minta reset PIN sementara daripada Pentadbir Sistem.');
      case 'requestPinRecovery':
        require_once __DIR__.'/pin_recovery.php';
        return pin_recovery_request($a[0]??'');
      case 'completePinRecovery':
        require_once __DIR__.'/pin_recovery.php';
        return pin_recovery_confirm($a[0]??'',$a[1]??'',$a[2]??'');
      case 'getLoginPageData':
        $s=settings_raw();
        // Login must remain available during staggered cPanel deployment.
        // A missing optional OTP module must never cause an HTTP 500.
        $recovery=['enabled'=>false,'endsAt'=>'2026-11-07T23:59:59+08:00','codeLength'=>6,'codeMinutes'=>30];
        if(is_file(__DIR__.'/pin_recovery.php')) {
            require_once __DIR__.'/pin_recovery.php';
            $recovery=pin_recovery_public_status();
            if($recovery['enabled']) {
                $exists=one("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='ek_pin_recovery'");
                if((int)($exists['n']??0)===0)$recovery['enabled']=false;
            }
        }
        return ['schoolName'=>$s['SCHOOL_NAME']??'e-Keberadaan','mode'=>'delima-email-pin',
            'pinLength'=>6,'sessionDays'=>30,'pinRecovery'=>$recovery];
      case 'checkDelimaAccount':
        $u=user_by_email(email_key($a[0]??''));
        if (!$u) throw new RuntimeException('Akaun tidak didaftarkan atau tidak aktif.');
        $pu=public_user($u);
        return ['ok'=>true,'user'=>['name'=>$pu['name'],'email'=>$pu['email'],'category'=>$pu['category'],'jobTitle'=>$pu['jobTitle']],
          'pinReady'=>$pu['pinSet'],'directPinSetup'=>false,'changeTicket'=>'','setupPurpose'=>'',
          'message'=>$pu['pinSet']?'':'Rekod PIN tidak dijumpai. Hubungi Pentadbir Sistem.'];
      case 'loginWithPin':
        $email=email_key($a[0]??'');$pin=(string)($a[1]??'');
        if (!preg_match('/^\d{6}$/',$pin)) throw new RuntimeException('Masukkan PIN 6 digit.');
        $u=user_by_email($email);
        if (!$u) throw new RuntimeException('Emel atau PIN tidak tepat.');
        $auth=one('SELECT * FROM web_auth WHERE email=?',[$email]);
        if (!$auth) {
            // Transparent first-login migration of already imported PIN_V1 credentials.
            // This requires the original Apps Script pepper in private server config.
            legacy_pin_migrate($pin,$u);
            $auth=one('SELECT * FROM web_auth WHERE email=?',[$email]);
            if (!$auth) throw new RuntimeException('Gagal menyegerakkan PIN ke MySQL. Cuba lagi.');
            audit_event($email,'MIGRASI_PIN_GOOGLE_SHEETS',$email,'Hash PIN ditukar kepada format PHP selepas disahkan.');
        } else {
            // Once a PHP PIN exists, never fall back to the old Sheets hash:
            // admin reset / self-change must permanently invalidate the old PIN.
            if ($auth['locked_until'] && strtotime($auth['locked_until']) > time())
                throw new RuntimeException('Terlalu banyak percubaan. Cuba lagi selepas 15 minit.');
            if (!password_verify($pin,$auth['pin_hash'])) {
                execute_sql('UPDATE web_auth SET attempts=attempts+1,locked_until=IF(attempts>=4,DATE_ADD(NOW(),INTERVAL 15 MINUTE),NULL) WHERE email=?',[$email]);
                throw new RuntimeException('Emel atau PIN tidak tepat.');
            }
            execute_sql('UPDATE web_auth SET attempts=0,locked_until=NULL WHERE email=?',[$email]);
        }
        audit_event($email,'LOGIN_APLIKASI',$email,'PHP MySQL');
        return create_session($u);
      case 'resumeSession':
        $u=require_user($a[0]??'',false,false);return ['ok'=>true,'token'=>$a[0],'deviceToken'=>$a[0],'remember'=>true,'boot'=>bootstrap($u)];
      case 'resumeTrustedDevice':
        $u=require_user($a[0]??'',false,false);return ['ok'=>true,'token'=>$a[0],'deviceToken'=>$a[0],'remember'=>true,'boot'=>bootstrap($u)];
      case 'logoutApp':
        execute_sql('DELETE FROM web_sessions WHERE token_hash=?',[hash('sha256',(string)($a[0]??''))]);return ['ok'=>true];
      case 'getBootstrapData':
        return bootstrap(require_user($a[0]??''));
      case 'getProfilePhoto':
        return workspace_user_photo(require_user($a[0]??''),(string)($a[1]??''));
      case 'punch':
        return punch_mysql(require_user($a[0]??''),(string)($a[1]??''),$a[2]??null);
      case 'adminSyncProfilePhotos':
        return workspace_sync_photos(require_user($a[0]??'',true));
      case 'generateAttendancePresenceReportHtml':
        // Render a printable report directly in the browser. No Google Docs,
        // GAS, Google Drive, or HMAC transport in this PHP/MySQL request.
        $admin=require_user($a[0]??'',true);
        $period=is_array($a[1]??null)?$a[1]:[];
        $from=valid_day((string)($period['fromDate']??today()));
        $to=valid_day((string)($period['toDate']??$from));
        if($from>$to||(strtotime($to)-strtotime($from))>31*86400)
            throw new InvalidArgumentException('Pilih tempoh laporan maksimum 31 hari.');
        require_once __DIR__.'/monthly_reports.php';
        return ['ok'=>true,'kind'=>'MONTHLY_HTML',
          'schoolName'=>'SMK Bandar Baru Sungai Lalang',
          'fromDate'=>$from,'toDate'=>$to,
          'sections'=>mysql_monthly_report_sections($admin,$from,$to)];
      case 'generatePublicAbsencePresencePdf':
      case 'generateAbsencePresencePdf':
      case 'generateTimeReviewPdf':
      case 'generateAttendancePresenceReportPdf':
      case 'generateAttendancePresenceReportSheet':
      case 'generateReportSheet':
        return workspace_report(require_user($a[0]??''),$fn,$a[1]??[]);
      case 'getMyPunchCardMonth':
        return punch_card(require_user($a[0]??''),(string)($a[1]??''));
      case 'adminGetPunchCardMonth':
        require_user($a[0]??'',true);
        $u=user_by_email(email_key($a[1]??''),false);
        if (!$u) throw new RuntimeException('Pengguna tidak dijumpai.');
        return punch_card($u,(string)($a[2]??''));
      case 'getAdminData':
        return admin_data(require_user($a[0]??'',true),(string)($a[1]??today()));
      case 'getAbsenceData':
        return absence_data(require_user($a[0]??''));
      case 'getPublicAbsencePresenceData':
        require_user($a[0]??'');return public_absences((string)($a[1]??today()),(string)($a[2]??today()));
      case 'getAbsenceManagementData':
        $u=require_user($a[0]??''); if (!$u['pentadbir'] && $u['kategori']!=='Pengurusan') throw new RuntimeException('Tiada kebenaran.');
        return management_absences($u,(string)($a[1]??today()),(string)($a[2]??today()));
      case 'getAdminPendingActions':
        $admin=require_user($a[0]??'',true);
        require_once __DIR__.'/admin_action_notifications.php';
        return ek_admin_pending_actions($admin);
      case 'submitAbsenceRequest':
        $user=require_user($a[0]??'');
        $payload=is_array($a[1]??null)?$a[1]:[];
        $result=submit_absence($user,$payload);
        require_once __DIR__.'/email_queue.php';
        notify_absence_submitted_mysql($user,(string)$result['id'],(string)($payload['type']??''));
        return $result;
      case 'cancelMyAbsenceRequest':
        $u=require_user($a[0]??'');
        $n=execute_sql("UPDATE tidak_hadir SET status='DIBATALKAN',dikemaskinipada=? WHERE id=? AND emel=? AND status='MENUNGGU'",
          [excel_number(now_myt()),(string)($a[1]??''),$u['emel']]);
        if (!$n) throw new RuntimeException('Permohonan tidak dijumpai atau sudah diproses.');
        audit_event($u['emel'],'BATAL_TIDAK_HADIR',(string)($a[1]??''));
        require_once __DIR__.'/email_queue.php';
        notify_absence_cancelled_mysql((string)($a[1]??''),$u);
        return ['ok'=>true];
      case 'reviewAbsenceRequest':
        $u=require_user($a[0]??'');if (!$u['pentadbir'] && $u['kategori']!=='Pengurusan') throw new RuntimeException('Tiada kebenaran.');
        $id=(string)($a[1]??'');$d=(string)($a[2]??'');
        if (!in_array($d,['DILULUSKAN','DITOLAK'],true)) throw new InvalidArgumentException('Keputusan tidak sah.');
        $n=execute_sql("UPDATE tidak_hadir SET status=?,disemakoleh=?,disemakpada=?,ulasanpengetua=?,dikemaskinipada=? WHERE id=? AND status='MENUNGGU'",
            [$d,$u['emel'],excel_number(now_myt()),substr((string)($a[3]??''),0,125),excel_number(now_myt()),$id]);
        if (!$n) throw new RuntimeException('Permohonan tidak dijumpai atau sudah diproses.');
        audit_event($u['emel'],'SEMAK_TIDAK_HADIR',$id,$d);
        require_once __DIR__.'/email_queue.php';
        notify_absence_reviewed_mysql($id,$d);
        return ['ok'=>true,'status'=>$d];
      case 'getMyTimeReasonSummary':
        $u=require_user($a[0]??'');
        require_once __DIR__.'/time_exception_reasons.php';
        return ek_reason_my_summary($u);
      case 'getMyTimeExceptionReasons':
        $u=require_user($a[0]??'');
        require_once __DIR__.'/time_exception_reasons.php';
        return ['rows'=>ek_reason_my_pending($u,is_array($a[1]??null)?$a[1]:[])];
      case 'saveMyTimeExceptionReason':
        $u=require_user($a[0]??'');
        require_once __DIR__.'/time_exception_reasons.php';
        return ek_reason_save($u,(string)($a[1]??''),(string)($a[2]??''));
      case 'getTimeReviewData':
        require_user($a[0]??'',true);return time_reviews((string)($a[1]??today()),(string)($a[2]??today()));
      case 'reviewTimeException':
        $u=require_user($a[0]??'',true);
        $d=(string)($a[2]??'');
        if (!in_array($d,['DIAMBIL MAKLUM','DITOLAK'],true)) throw new InvalidArgumentException('Keputusan tidak sah.');
        $n=execute_sql('UPDATE semakan_waktu SET statussemakan=?,disemakoleh=?,namapelulus=?,disemakpada=?,ulasan=? WHERE id=?',
          [$d,$u['emel'],$u['nama'],excel_number(now_myt()),substr((string)($a[3]??''),0,125),(string)($a[1]??'')]);
        if (!$n) throw new RuntimeException('Rekod semakan tidak dijumpai.');
        return ['ok'=>true,'status'=>$d,'reviewerName'=>$u['nama'],'reviewedAt'=>now_myt()];
      case 'adminSaveAttendance':
        return admin_save_attendance(require_user($a[0]??'',true),is_array($a[1]??null)?$a[1]:[]);
      case 'adminSaveUser':
        return admin_save_user(require_user($a[0]??'',true),is_array($a[1]??null)?$a[1]:[]);
      case 'adminAddPublicHoliday':
        $admin=require_user($a[0]??'',true);require_once __DIR__.'/admin_maintenance.php';
        return admin_add_public_holiday($admin,is_array($a[1]??null)?$a[1]:[]);
      case 'adminDeletePublicHoliday':
        $admin=require_user($a[0]??'',true);require_once __DIR__.'/admin_maintenance.php';
        return admin_delete_public_holiday($admin,(string)($a[1]??''));
      case 'adminAddSchoolHoliday':
        $admin=require_user($a[0]??'',true);require_once __DIR__.'/admin_maintenance.php';
        return admin_add_school_holiday($admin,is_array($a[1]??null)?$a[1]:[]);
      case 'adminDeleteSchoolHoliday':
        $admin=require_user($a[0]??'',true);require_once __DIR__.'/admin_maintenance.php';
        return admin_delete_school_holiday($admin,(int)($a[1]??0));
      case 'adminRepairAttendanceDuplicates':
        $admin=require_user($a[0]??'',true);require_once __DIR__.'/admin_maintenance.php';
        return admin_repair_attendance_duplicates($admin);
      case 'adminSaveSettings':
        return admin_save_settings(require_user($a[0]??'',true),is_array($a[1]??null)?$a[1]:[]);
      case 'adminUnlockUser':
        require_user($a[0]??'',true);
        execute_sql('UPDATE web_auth SET attempts=0,locked_until=NULL WHERE email=?',[email_key($a[1]??'')]);return ['ok'=>true];
      case 'adminListTrustedDevices':
        require_user($a[0]??'',true);
        $email=email_key($a[1]??'');$u=user_by_email($email,false);
        if (!$u) throw new RuntimeException('Pengguna tidak dijumpai.');
        $devices=rows('SELECT token_hash,created_at,expires_at FROM web_sessions WHERE email=? AND expires_at>UTC_TIMESTAMP()',[$email]);
        return ['ok'=>true,'user'=>public_user($u),'devices'=>array_map(
            fn($r)=>['deviceId'=>$r['token_hash'],'createdAt'=>$r['created_at'],'lastSeen'=>$r['created_at'],
             'expiresAt'=>$r['expires_at'],'active'=>true,'deviceName'=>'PHP MySQL Session'], $devices)];
      case 'adminRevokeTrustedDevice':
        require_user($a[0]??'',true);
        execute_sql('DELETE FROM web_sessions WHERE token_hash=?',[(string)($a[1]??'')]);return ['ok'=>true];
      case 'adminRevokeAllTrustedDevices':
        require_user($a[0]??'',true);
        $n=execute_sql('DELETE FROM web_sessions WHERE email=?',[email_key($a[1]??'')]);return ['ok'=>true,'count'=>$n];
      case 'changePin':
        $token=(string)($a[0]??'');
        $u=require_user($token,false,false);
        $oldPin=(string)($a[1]??'');$newPin=(string)($a[2]??'');$confirm=(string)($a[3]??'');
        if (!preg_match('/^\d{6}$/',$oldPin) || !preg_match('/^\d{6}$/',$newPin) ||
            !hash_equals($newPin,$confirm) || hash_equals($oldPin,$newPin))
            throw new InvalidArgumentException('PIN baharu mesti 6 digit, sepadan dan berbeza daripada PIN lama.');
        $auth=one('SELECT pin_hash,locked_until FROM web_auth WHERE email=?',[$u['emel']]);
        if (!$auth || ($auth['locked_until'] && strtotime($auth['locked_until'])>time()))
            throw new RuntimeException('Akaun sedang dikunci atau belum diaktifkan.');
        if (!password_verify($oldPin,$auth['pin_hash'])) {
            execute_sql('UPDATE web_auth SET attempts=attempts+1,locked_until=IF(attempts>=4,DATE_ADD(NOW(), INTERVAL 15 MINUTE),NULL) WHERE email=?',[$u['emel']]);
            throw new RuntimeException('PIN lama tidak tepat.');
        }
        execute_sql('UPDATE web_auth SET pin_hash=?,must_change_pin=0,attempts=0,locked_until=NULL WHERE email=?',
            [password_hash($newPin,PASSWORD_DEFAULT),$u['emel']]);
        execute_sql('DELETE FROM web_sessions WHERE email=? AND token_hash<>?',
            [$u['emel'],hash('sha256',$token)]);
        audit_event($u['emel'],'TUKAR_PIN',$u['emel']);
        require_once __DIR__.'/email_queue.php';
        enqueue_workspace_email('pin-changed:'.$u['emel'].':'.bin2hex(random_bytes(8)),(string)$u['emel'],
            'eKeberadaan: PIN dikemas kini',
            'PIN eKeberadaan anda telah dikemas kini. Jika bukan anda, segera hubungi Pentadbir Sistem.');
        return ['ok'=>true,'message'=>'PIN berjaya ditukar. Sesi peranti lain telah dibatalkan.','boot'=>bootstrap($u)];
      case 'adminResetPassword':
        $admin=require_user($a[0]??'',true);
        return issue_temp_pin($admin,email_key($a[1]??''));
      case 'adminBulkResetPasswords':
        $admin=require_user($a[0]??'',true);
        $emails=is_array($a[1]??null)?$a[1]:[];
        if (!count($emails)||count($emails)>150)throw new InvalidArgumentException('Pilih 1 hingga 150 pengguna.');
        // Invitations only: no PIN or session change until email OTP verified.
        require_once __DIR__.'/email_queue.php';
        $results=[];
        foreach(array_unique(array_map('strtolower',$emails)) as $mail) {
            $email=email_key($mail);
            if ($email===$admin['emel']) continue;
            $user=user_by_email($email);
            if (!$user) continue;
            $queued=enqueue_workspace_email(
              'pin-recovery-invitation:'.$email.':'.date('Y-m-d'),
              $email,'eKeberadaan: Panduan reset PIN',
              'Buka https://kea3123-bit.github.io/ekeberadaansmkbbsul/ dan tekan Lupa PIN. Kod pengesahan akan dihantar ke emel DELIMa. Semak tarikh akhir ciri tersebut di halaman login.');
            $results[]=['name'=>$user['nama'],'email'=>$email,'emailQueued'=>$queued,'emailSent'=>false];
        }
        audit_event($admin['emel'],'JEMPUTAN_RESET_PIN_PUKAL','PENGGUNA',(string)count($results));
        return ['ok'=>true,'results'=>$results];
      default:
        throw new RuntimeException('Fungsi API tidak disokong: '.$fn);
    }
}
function absence_types(): array {
    return ['CUTI REHAT KHAS','CUTI REHAT','CUTI SAKIT (AWAM)','CUTI SAKIT (SWASTA)',
     'CUTI TANPA REKOD KELOMPOK','KURSUS','BENGKEL','TAKLIMAT','MESYUARAT',
     'SEMINAR',
     'BENGKEL/KURSUS/SEMINAR (SEK)','BENGKEL/KURSUS/SEMINAR (PPD)',
     'BENGKEL/KURSUS/SEMINAR (JPN)','BENGKEL/KURSUS/SEMINAR (KPM)',
     'MESYUARAT/TAKLIMAT (SEK)','MESYUARAT/TAKLIMAT (PPD)',
     'MESYUARAT/TAKLIMAT (JPN)','MESYUARAT/TAKLIMAT (KPM)',
     'AKTIVITI KOKURIKULUM','AKTIVITI SUKAN/PERMAINAN','LAIN-LAIN'];
}
function presence_types(): array {
    return ['PROGRAM DALAMAN SEKOLAH - KEBERADAAN','URUSAN PERIBADI (MASUK LEWAT) - KEBERADAAN',
      'MESYUARAT DALAM SEKOLAH - KEBERADAAN','BENGKEL/KURSUS/SEMINAR (SEK)',
      'BENGKEL/KURSUS/SEMINAR (PPD)',
      'BENGKEL/KURSUS/SEMINAR (JPN)','BENGKEL/KURSUS/SEMINAR (KPM)',
      'MESYUARAT/TAKLIMAT (SEK)','MESYUARAT/TAKLIMAT (PPD)','MESYUARAT/TAKLIMAT (JPN)','MESYUARAT/TAKLIMAT (KPM)','LAIN-LAIN - KEBERADAAN'];
}
function distance_m(float $a,float $b,float $c,float $d): float {
    $r=6371000;$p1=deg2rad($a);$p2=deg2rad($c);$dp=deg2rad($c-$a);$dl=deg2rad($d-$b);
    $x=sin($dp/2)**2+cos($p1)*cos($p2)*sin($dl/2)**2;
    return $r*2*atan2(sqrt($x),sqrt(1-$x));
}
/**
 * Progressive school geofence: honour the configured radius first, then
 * add 10 m steps up to an absolute 140 m fallback ceiling.
 *
 * This never changes GPS coordinates or GPS accuracy requirements. If an
 * administrator already configured a radius >140 m, preserve it rather than
 * silently tightening an existing school setting.
 */
function progressive_punch_radius(float $distanceM,float $configuredRadiusM):array {
    if(!is_finite($distanceM)||$distanceM<0||!is_finite($configuredRadiusM))
        throw new InvalidArgumentException('Jarak GPS tidak sah.');
    $base=max(1.0,$configuredRadiusM);
    $limit=max($base,140.0);
    $used=$base;
    while($distanceM>$used && $used<$limit) {
        $used=min($limit,$used+10.0);
    }
    return [
        'allowed'=>$distanceM<=$used,
        'baseRadiusM'=>$base,
        'usedRadiusM'=>$used,
        'maxRadiusM'=>$limit,
        'extended'=>$used>$base
    ];
}
function punch_mysql(array $u,string $type,$location): array {
    $type=strtoupper($type); if (!in_array($type,['IN','OUT'],true)) throw new InvalidArgumentException('Jenis rekod tidak sah.');
    $s=settings_raw();$sch=schedule($u,$s);$test=strtoupper((string)($s['SYSTEM_MODE']??'REAL'))==='TEST';
    $lat=null;$lng=null;$accuracy=null;$distance=0;
    $radiusDecision=progressive_punch_radius(0.0,(float)($s['RADIUS_M']??200));
    if (!$test) {
        if (!isset($location['lat'],$location['lng'],$location['accuracy'])||empty($s['SCHOOL_LAT'])||empty($s['SCHOOL_LNG']))
            throw new RuntimeException('Lokasi sekolah / GPS belum ditetapkan.');
        $lat=(float)$location['lat'];$lng=(float)$location['lng'];$accuracy=(float)$location['accuracy'];
        if ($accuracy<0||$accuracy>(float)($s['MAX_GPS_ACCURACY_M']??120)) throw new RuntimeException('Ketepatan GPS tidak mencukupi.');
        if (abs($lat)>90||abs($lng)>180) throw new RuntimeException('Koordinat GPS tidak sah.');
        $measuredDistance=distance_m($lat,$lng,(float)$s['SCHOOL_LAT'],(float)$s['SCHOOL_LNG']);
        $distance=(int)round($measuredDistance);
        // Check the unrounded distance so a reading >140.00 m cannot
        // become 140 m and accidentally pass due to rounding.
        $radiusDecision=progressive_punch_radius($measuredDistance,(float)($s['RADIUS_M']??200));
        if(!$radiusDecision['allowed'])throw new RuntimeException(
            'Anda berada di luar radius sekolah (had maksimum '
             .round($radiusDecision['maxRadiusM']).' m).');
    }
    $email=(string)$u['emel'];$date=today();$ip=(string)($_SERVER['REMOTE_ADDR']??'');
    $lock='ek_punch_'.substr(hash('sha256',$email.'|'.$date),0,48);
    $got=one('SELECT GET_LOCK(?,5) AS locked',[$lock]);
    if ((int)($got['locked']??0)!==1) throw new RuntimeException('Rekod sedang diproses. Cuba lagi.');
    try {
        db()->beginTransaction();
        $r=attendance_row($email,$date);
        $step=$r?attendance_public($r,$sch)['nextRecord']:['type'=>'IN','session'=>1,'complete'=>false];
        if ($step['complete']||$step['type']!==$type) throw new RuntimeException('Turutan masuk/keluar tidak sah. Muat semula rekod.');
        $n=(int)$step['session'];
        // Authoritative on-server gate: a reload, PWA update or second device
        // cannot bypass today's unresolved reasons when punching OUT.
        if($type==='OUT'&&!$test&&$r){
            require_once __DIR__.'/time_exception_reasons.php';
            $openReasons=ek_reason_requires_before_out($u,$date,$r);
            if($openReasons)throw new RuntimeException(
                'SEBAB_WAKTU_DIPERLUKAN: Isi sebab Lewat/Balik Awal hari ini sebelum Rakam Balik.');
        }
        $now=now_myt();$excel=excel_number($now);
        if (!$r) {
            execute_sql("INSERT INTO kehadiran (_source_row,tarikh,emel,nama,kategori,masuk,masuklat,masuklng,masukjarakm,masukakurasim,masukip,status,sumber,dikemaskinipada) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
              [0,$date,$email,$u['nama'],$u['kategori'],$now,$lat,$lng,$distance,$accuracy,$ip,'HADIR','PHP_MYSQL',$excel]);
        } else {
            $col=$n===1?($type==='IN'?'masuk':'balik'):($type==='IN'?'masuk2':'balik2');
            $suffix=$n===1?($type==='IN'?'masuk':'balik'):($type==='IN'?'masuk2':'balik2');
            $value=$n===1?$now:$excel;
            execute_sql("UPDATE kehadiran SET $col=?,{$suffix}lat=?,{$suffix}lng=?,{$suffix}jarakm=?,{$suffix}akurasim=?,{$suffix}ip=?,dikemaskinipada=? WHERE _row_id=?",
              [$value,$lat,$lng,$distance,$accuracy,$ip,$excel,$r['_row_id']]);
        }
        $updated=attendance_row($email,$date);
        $effectiveSch=schedule_for_attendance($u,$s,$date,$updated);
        require_once __DIR__.'/school_holidays.php';
        $schoolHoliday=holiday_for_user($u,$date);
        $flags=[];$in=time_text($updated['masuk']??'');
        $out=time_text($updated['balik']??'');
        $in2=time_text($updated['masuk2']??'');
        $out2=time_text($updated['balik2']??'');
        if (!$schoolHoliday && $in && $in>($effectiveSch['s1In']??'07:30')) $flags[]='LEWAT';
        // A Sesi 1 OUT followed by Sesi 2 is a break, not the final exit.
        $lastOut=$out2!==''?$out2:($in2!==''?'':$out);
        $refOut=($out2!=='' && !$effectiveSch['wbfApplied'] && !empty($effectiveSch['s2Out']))
            ?$effectiveSch['s2Out']:$effectiveSch['s1Out'];
        if (!$schoolHoliday && $lastOut && $lastOut<$refOut) $flags[]='BALIK AWAL';
        $status=implode(' / ',$flags)?:'HADIR';
        execute_sql('UPDATE kehadiran SET status=?,statuswaktu=? WHERE _row_id=?',
          [$status,implode('|',$flags),$updated['_row_id']]);
        db()->commit();
        $radiusAudit=$test?'MOD_TEST':(
            'GPS '.$distance.'m; accuracy='.round((float)$accuracy).'m; '
            .'radius asal='.round($radiusDecision['baseRadiusM']).'m; '
            .'radius digunakan='.round($radiusDecision['usedRadiusM']).'m; '
            .'mode='.($radiusDecision['extended']?'PROGRESSIVE':'NORMAL'));
        audit_event($email,'RAKAM_WAKTU',$date,$type.' sesi '.$n.' | '.$radiusAudit);
        $saved=attendance_row($email,$date);
        $savedSchedule=schedule_for_attendance($u,$s,$date,$saved);
        $response=['ok'=>true,'attendance'=>attendance_public($saved,$savedSchedule),
           'schedule'=>$savedSchedule,
           'ip'=>$ip,'distanceM'=>$distance,
           'radiusM'=>$radiusDecision['baseRadiusM'],
           'usedRadiusM'=>$radiusDecision['usedRadiusM'],
           'maxRadiusM'=>$radiusDecision['maxRadiusM'],
           'progressiveRadiusUsed'=>$radiusDecision['extended'],
           'accuracyM'=>$accuracy,
           'ipWarning'=>'',
           'message'=>$radiusDecision['extended']
               ?'Rekod waktu berjaya disimpan melalui toleransi radius sehingga '.round($radiusDecision['usedRadiusM']).' m.'
               :'Rekod waktu berjaya disimpan.'];
        // Never let the optional reason-popup feature break a successful punch.
        // Report only the incident created by THIS button press (date/session).
        if(!$test){
            try {
                require_once __DIR__.'/time_exception_reasons.php';
                $exception=ek_reason_current_punch_event($saved,$u,$s,$type,$n);
                if($exception)$response['timeException']=$exception;
            } catch(Throwable $reasonError) {
                error_log('Time reason event detection failed: '.get_class($reasonError));
            }
        }
        return $response;
    } catch(Throwable $e) { if(db()->inTransaction())db()->rollBack(); throw $e; }
    finally { one('SELECT RELEASE_LOCK(?) AS released',[$lock]); }
}
/**
 * MySQL counterpart of refactor/performance-v2:
 * apps-script/20_UserApi.gs buildPunchCardMonthForUser_.
 * The original workbook's Sesi 1 DATETIME and Sesi 2 Excel serial columns
 * are normalized by time_text(). All calendar/read overlays remain read-only.
 */

/**
 * TT Ketua represents an existing recorded administrative decision, NOT an
 * electronic/handwritten signature. Every outstanding time incident must have
 * its own explicit acknowledgement; one acknowledged event cannot approve
 * another late/early event on the same day.
 */
function punch_card_chief_verification(array $row,array $absence,array $presence):?array {
    $date=(string)($row['date']??'');
    $status=strtoupper(trim((string)($row['status']??'')));
    $reviews=array_values(array_filter($row['reviewItems']??[],
      static fn($item)=>in_array(strtoupper(trim((string)($item['type']??''))),['LEWAT','BALIK AWAL'],true)));
    if($reviews) {
        foreach($reviews as $item) {
            if(strtoupper(trim((string)($item['reviewStatus']??'')))!=='DIAMBIL MAKLUM'
               ||trim((string)($item['reviewerEmail']??''))==='')return null;
        }
        $flagNames=array_map('strtoupper',(array)($row['statusFlags']??[]));
        foreach(['LEWAT','BALIK AWAL'] as $type) {
            if(!in_array($type,$flagNames,true)&&strpos($status,$type)===false)continue;
            $found=false;
            foreach($reviews as $item)
                if(strtoupper((string)($item['type']??''))===$type){$found=true;break;}
            if(!$found)return null;
        }
        return ['label'=>'MAKLUM','kind'=>'TIME_REVIEW','entries'=>array_map(
          static fn($item)=>[
            'type'=>trim((string)($item['type']??'')).' Sesi '.(int)($item['session']??1),
            'reviewerName'=>(string)($item['reviewerName']??''),
            'reviewerJobTitle'=>(string)($item['reviewerJobTitle']??''),
            'reviewedAt'=>(string)($item['reviewedAt']??'')
          ],$reviews)];
    }
    // Do not display TT Ketua merely because a request was approved when the
    // day's flagged LEWAT/BALIK AWAL incident itself remains unacknowledged.
    if(strpos($status,'LEWAT')!==false||strpos($status,'BALIK AWAL')!==false
       ||array_intersect(['LEWAT','BALIK AWAL'],(array)($row['statusFlags']??[])))
        return null;
    $mode=in_array((string)($row['requestMode']??''),['TIDAK_HADIR','KEBERADAAN'],true)
        ?(string)$row['requestMode']
        :($status==='TIDAK HADIR'?'TIDAK_HADIR':'KEBERADAAN');
    foreach(($mode==='TIDAK_HADIR'?$absence:$presence) as $request) {
        if(($request['status']??'')!=='DILULUSKAN'
           ||($request['from']??'')>$date||($request['to']??'')<$date
           ||trim((string)($request['reviewedBy']??''))==='')continue;
        return ['label'=>'LULUS','kind'=>$mode,'entries'=>[[
          'type'=>$mode.' · '.(string)($request['type']??''),
          'reviewerName'=>(string)($request['reviewerName']??''),
          'reviewerJobTitle'=>(string)($request['reviewerJobTitle']??''),
          'reviewedAt'=>(string)($request['reviewedAt']??'')
        ]]];
    }
    return null;
}
function punch_card(array $u,string $month): array {
    if ($month==='') $month=substr(today(),0,7);
    if (!preg_match('/^(20\d\d|21\d\d)-(0[1-9]|1[0-2])$/',$month))
        throw new InvalidArgumentException('Bulan tidak sah.');
    $start=$month.'-01';
    $days=(int)(new DateTimeImmutable($start))->format('t');
    $end=$month.'-'.str_pad((string)$days,2,'0',STR_PAD_LEFT);
    $s=settings_raw();
    $systemStart=date_key($s['SYSTEM_START_DATE']??'2026-01-01');
    if (!$systemStart) $systemStart='2026-01-01';
    $sch=schedule($u,$s);
    $att=rows('SELECT * FROM kehadiran WHERE LOWER(emel)=? AND tarikh BETWEEN ? AND ? ORDER BY tarikh,_row_id',
        [strtolower((string)$u['emel']),$start,$end]);
    $byDay=[];
    foreach($att as $x) {
        $date=date_key($x['tarikh']??'');
        if ($date<$systemStart || $date<$start || $date>$end) continue;
        $day=(int)substr($date,8,2);
        $p=attendance_public($x,$sch);
        $in=$p['inTime'];$out=$p['outTime'];$in2=$p['inTime2'];$out2=$p['outTime2'];
        $flagText=strtoupper(trim((string)($x['statuswaktu']??'')));
        $storedStatus=strtoupper(trim((string)($x['status']??'')));
        $flags=[];
        foreach(['LEWAT','BALIK AWAL'] as $flag) {
            if ((strpos($flagText,$flag)!==false)||(strpos($storedStatus,$flag)!==false)) $flags[]=$flag;
        }
        // A real IN/OUT on any session is authoritative even if an older
        // AUTO_TIDAK_HADIR row was left behind by the attendance scheduler.
        $hasPunch=$in!==''||$out!==''||$in2!==''||$out2!=='';
        $status=$hasPunch?(count($flags)?implode(' / ',$flags):'HADIR'):$storedStatus;
        $source=strtoupper(trim((string)($x['sumber']??'')));
        $editRaw=trim((string)($x['extra_aj']??''));
        $edited=$editRaw?array_values(array_intersect(
            array_map('trim',explode(',',strtoupper($editRaw))),['IN','OUT','IN2','OUT2'])):[];
        if (!$editRaw&&$source==='ADMIN') {
            if ($in) $edited[]='IN';
            if ($out) $edited[]='OUT';
            if ($in2) $edited[]='IN2';
            if ($out2) $edited[]='OUT2';
        }
        $byDay[$day]=['day'=>$day,'date'=>$date,'status'=>$status,
            'inTime'=>$in,'outTime'=>$out,'inTime2'=>$in2,'outTime2'=>$out2,
            'statusFlags'=>$flags,'source'=>(string)($x['sumber']??''),
            'editedBy'=>(string)($x['disuntingoleh']??''),
            'reason'=>(string)($x['sebabedit']??''),
            'adminEditedFields'=>$edited,'adminEditMetadataKnown'=>$editRaw!=='',
            'reviewState'=>'','reviewItems'=>[]];
    }
    // Refactor/performance-v2 overlays public holidays and configured weekends,
    // but never hides actual staff punches.
    $weekdays=array_filter(array_map('trim',explode(',',strtoupper((string)($s['WORKING_DAYS']??'SUN,MON,TUE,WED,THU')))));
    $weekDays=array_fill_keys($weekdays,true);
    $holidayRows=public_holidays_safe($start,$end);
    $holidays=[];
    foreach($holidayRows as $h) $holidays[date_key($h['tarikh'])]=$h;
    require_once __DIR__.'/school_holidays.php';
    $schoolHolidays=school_holidays_safe($start,$end);
    $isRecorded=static fn($row)=>!empty($row['inTime'])||!empty($row['outTime'])||!empty($row['inTime2'])||!empty($row['outTime2']);
    $empty=static fn($day,$date)=>[
        'day'=>$day,'date'=>$date,'status'=>'','inTime'=>'','outTime'=>'',
        'inTime2'=>'','outTime2'=>'','statusFlags'=>[],'source'=>'','editedBy'=>'',
        'reason'=>'','adminEditedFields'=>[],'adminEditMetadataKnown'=>false,'reviewState'=>'','reviewItems'=>[]
    ];
    for($day=1;$day<=$days;$day++) {
        $date=$month.'-'.str_pad((string)$day,2,'0',STR_PAD_LEFT);
        if ($date<$systemStart) continue;
        $row=$byDay[$day]??$empty($day,$date);
        if ($isRecorded($row)) {
            if(isset($holidays[$date])||school_holiday_for_user($u,$date,$schoolHolidays)){
                $row['status']='HADIR';$row['statusFlags']=[];$byDay[$day]=$row;
            }
            continue;
        }
        $holiday=$holidays[$date]??null;
        if ($holiday) {
            $row['status']='PUBLIC_HOLIDAY';$row['source']='CUTI_UMUM';
            $row['reason']=(string)($holiday['nama']??'CUTI UMUM');
            $row['holiday']=['date'=>$date,'name'=>$row['reason'],'type'=>$holiday['jenis']??''];
            $row['editedBy']='SISTEM';$byDay[$day]=$row;continue;
        }
        $schoolHoliday=school_holiday_for_user($u,$date,$schoolHolidays);
        if($schoolHoliday){
            $row['status']='SCHOOL_HOLIDAY';$row['source']='CUTI_SEKOLAH';
            $row['reason']=(string)($schoolHoliday['name']??'CUTI SEKOLAH');
            $row['holiday']=['date'=>$date,'name'=>$row['reason'],'type'=>'SEKOLAH'];
            $row['editedBy']='SISTEM';$byDay[$day]=$row;continue;
        }
        $weekday=strtoupper(date('D',strtotime($date)));
        if (!isset($weekDays[$weekday])) {
            $row['status']='WEEKEND';$row['source']='WEEKEND';
            $row['reason']=$weekday==='FRI'?'JUMAAT':($weekday==='SAT'?'SABTU':'CUTI');
            $row['editedBy']='SISTEM';$byDay[$day]=$row;
        }
    }

    $abs=rows('SELECT * FROM tidak_hadir WHERE LOWER(emel)=? AND tarikhmula<=? AND tarikhakhir>=? ORDER BY _row_id DESC',
        [strtolower((string)$u['emel']),(int)excel_number($end),(int)excel_number($start)]);
    $absence=[];$presence=[];
    foreach($abs as $row) {
        $status=strtoupper(trim((string)($row['status']??'')));
        if (!in_array($status,['MENUNGGU','DILULUSKAN'],true))continue;
        $mode=strtoupper(trim((string)($row['mod']??'')))==='KEBERADAAN'?'KEBERADAAN':'TIDAK_HADIR';
        $from=date_key($row['tarikhmula']);$to=date_key($row['tarikhakhir']);
        if($from>$end||$to<$start)continue;
        $item=['from'=>$from,'to'=>$to,'type'=>(string)$row['jenis'],'status'=>$status,
           'reviewedBy'=>$row['disemakoleh']??'','reviewedAt'=>date_key($row['disemakpada']??''),'note'=>$row['catatan']??'',
           'startTime'=>time_text($row['masamula']??''),'endTime'=>time_text($row['masaakhir']??'')];
        if($mode==='KEBERADAAN')$presence[]=$item;else $absence[]=$item;
    }
    // Card precedence (own, admin and printed copies):
    // 1. Actual IN/OUT times, 2. active TIDAK_HADIR / KEBERADAAN request,
    // 3. public/school holiday, 4. weekends / unexplained absence.
    // Requests apply to holidays and future dates too; auto absence does not.
    $today=today();$now=time_text(now_myt());$absentAfter=time_text($s['ABSENT_AFTER']??'10:00');
    for($day=1;$day<=$days;$day++){
        $date=$month.'-'.str_pad((string)$day,2,'0',STR_PAD_LEFT);
        if($date<$systemStart)continue;
        $row=$byDay[$day]??$empty($day,$date);
        $presenceReq=null;$absenceReq=null;
        foreach($presence as $x)if($x['from']<=$date&&$x['to']>=$date){$presenceReq=$x;break;}
        foreach($absence as $x)if($x['from']<=$date&&$x['to']>=$date){$absenceReq=$x;break;}
        $hasPunch=$isRecorded($row);
        // Full-day TIDAK_HADIR takes priority if both request modes overlap.
        $request=$absenceReq?:$presenceReq;
        $requestMode=$absenceReq?'TIDAK_HADIR':($presenceReq?'KEBERADAAN':'');
        if($request){
            $isPending=($request['status']==='MENUNGGU');
            $label=$requestMode==='KEBERADAAN'?'KEBERADAAN':'TIDAK HADIR';
            $reason=$label.': '.$request['type'];
            if($requestMode==='KEBERADAAN'&&$request['startTime']!==''&&$request['endTime']!=='')
                $reason.=' ('.$request['startTime'].'–'.$request['endTime'].')';
            if($isPending)$reason.=' — MENUNGGU KELULUSAN';
            $row['requestMode']=$requestMode;
            if($presenceReq)$row['presenceType']=$presenceReq['type'];
            if($hasPunch){
                // Keep every actual timestamp visible, including Sesi 2 and
                // records on a public or school holiday. Annotate the request
                // in Kenyataan without replacing the recorded time or status.
                $existingReason=trim((string)($row['reason']??''));
                $row['reason']=$existingReason!==''?$existingReason.' · '.$reason:$reason;
            }else{
                $row['status']=$requestMode==='TIDAK_HADIR'?'TIDAK HADIR':'KEBERADAAN';
                $row['source']=$requestMode;
                $row['editedBy']=$request['reviewedBy']??'';
                $row['reason']=substr($reason,strlen($label)+2);
                unset($row['holiday']);
            }
            $byDay[$day]=$row;
            continue;
        }
        if($hasPunch)continue;
        // Do not replace a holiday with an unexplained auto-absence.
        if(in_array(strtoupper((string)($row['status']??'')),
            ['PUBLIC_HOLIDAY','SCHOOL_HOLIDAY','WEEKEND'],true))continue;
        $weekday=strtoupper(date('D',strtotime($date)));
        if(!isset($weekDays[$weekday])||$date>$today)continue;
        if(strtoupper((string)($row['status']??''))==='TIDAK HADIR')continue;
        $due=$date<$today || ($date===$today&&($absentAfter===''||$now>=$absentAfter));
        if(!$due)continue;
        $row['status']='TIDAK HADIR';
        $row['source']='AUTO_TIDAK_HADIR';
        $row['editedBy']='SISTEM';
        $row['reason']='TIADA PENJELASAN';
        $byDay[$day]=$row;
    }

    // Existing reviews are durable in semakan_waktu. Show accurate flags
    // and reviewers without rewriting source attendance records.
    $reviews=rows('SELECT * FROM semakan_waktu WHERE LOWER(emel)=? AND tarikh BETWEEN ? AND ? ORDER BY _row_id',
        [strtolower((string)$u['emel']),$start,$end]);
    $reviewByDate=[];
    foreach($reviews as $r) $reviewByDate[date_key($r['tarikh'])][]=$r;
    $reviewerCache=[];
    $reviewerInfo=static function($email) use (&$reviewerCache):array {
        $email=strtolower(trim((string)$email));
        if($email==='')return ['name'=>'','jobTitle'=>''];
        if(!array_key_exists($email,$reviewerCache)){
            $person=user_by_email($email,false);
            $reviewerCache[$email]=[
                'name'=>(string)($person['nama']??''),
                'jobTitle'=>(string)($person['jawatan']??'')
            ];
        }
        return $reviewerCache[$email];
    };
    foreach($absence as &$request){
        $person=$reviewerInfo($request['reviewedBy']??'');
        $request['reviewerName']=$person['name'];
        $request['reviewerJobTitle']=$person['jobTitle'];
    }
    unset($request);
    foreach($presence as &$request){
        $person=$reviewerInfo($request['reviewedBy']??'');
        $request['reviewerName']=$person['name'];
        $request['reviewerJobTitle']=$person['jobTitle'];
    }
    unset($request);
    foreach($byDay as &$r){
        $reviewItems=[];
        foreach($reviewByDate[$r['date']]??[] as $rev) {
            if(str_starts_with((string)($rev['id']??''),'SW-MYSQL-')
                && holiday_auto_review_pending($rev)
                && (isset($holidays[$r['date']])||school_holiday_for_user($u,$r['date'],$schoolHolidays)))continue;
            $reviewer=strtolower(trim((string)($rev['disemakoleh']??'')));
            $reviewerData=$reviewerInfo($reviewer);
            $reviewItems[]=[
                'type'=>strtoupper(trim((string)($rev['jenis']??''))),
                'session'=>(int)($rev['sesi']?:1),
                'reviewStatus'=>(string)($rev['statussemakan']??''),
                'reviewerEmail'=>$reviewer,
                'reviewerName'=>trim((string)($rev['namapelulus']??''))?:$reviewerData['name'],
                'reviewerJobTitle'=>$reviewerData['jobTitle'],
                'reviewedAt'=>date_key($rev['disemakpada']??''),
                'comment'=>(string)($rev['ulasan']??'')
            ];
        }
        $r['reviewItems']=$reviewItems;
        $r['chiefVerification']=punch_card_chief_verification($r,$absence,$presence);
        $statuses=array_filter(array_map(static fn($v)=>strtoupper(trim((string)$v['reviewStatus'])),$reviewItems));
        $r['reviewState']=$statuses?
            (in_array('DIAMBIL MAKLUM',$statuses,true)?'DIAMBIL MAKLUM':(in_array('DITOLAK',$statuses,true)?'DITOLAK':'BELUM DIAMBIL MAKLUM')):
            (count($r['statusFlags'])?'BELUM DIAMBIL MAKLUM':'');
    }
    unset($r);
    ksort($byDay,SORT_NUMERIC);
    return ['month'=>$month,'daysInMonth'=>$days,
      'cardNumber'=>str_pad((string)max(1,(int)($u['_source_row']??0)>1?(int)$u['_source_row']-1:(int)($u['_row_id']??1)),3,'0',STR_PAD_LEFT),
      'schoolName'=>$s['SCHOOL_NAME']??'SMK Bandar Baru Sungai Lalang',
      'department'=>$s['SCHOOL_NAME']??'SMK Bandar Baru Sungai Lalang',
      'user'=>public_user($u),'records'=>array_values($byDay)];
}
function admin_data(array $admin,string $day): array {
    $day=valid_day($day);$us=rows('SELECT * FROM pengguna WHERE nama IS NOT NULL AND emel IS NOT NULL ORDER BY nama');
    $atts=rows('SELECT * FROM kehadiran WHERE tarikh=? ORDER BY _row_id',[$day]);
    $by=[];foreach($atts as $r)$by[strtolower((string)$r['emel'])]=$r;
    $requests=all_absence_rows();$report=[];$s=settings_raw();
    require_once __DIR__.'/school_holidays.php';
    $schoolHolidays=school_holidays_safe($day,$day);
    $publicDates=holiday_public_dates($day,$day);
    $requestsByEmail=[];
    foreach($requests as $x)$requestsByEmail[strtolower(trim((string)($x['email']??'')))][]=$x;
    foreach($us as $u) {
        if (!(bool)$u['aktif']) continue;
        $p=attendance_public($by[strtolower((string)$u['emel'])]??null,schedule($u,$s));
        $request=holiday_active_request($requestsByEmail[strtolower(trim((string)$u['emel']))]??[],$day);
        $holiday=holiday_for_user($u,$day,$publicDates,$schoolHolidays);
        $actuallyRecorded=!!(($p['inTime']??'')||($p['outTime']??'')||($p['inTime2']??'')||($p['outTime2']??''));
        $requestMode=$request?($request['mode']==='KEBERADAAN'?'KEBERADAAN':'TIDAK HADIR'):'';
        $status=$actuallyRecorded?($holiday?'HADIR':($p['status']?:'HADIR')):
            ($requestMode?:($holiday['status']??($p['status']??($day<today()?'TIDAK HADIR':'BELUM HADIR'))));
        $source=$actuallyRecorded?($p['source']??''):($request?str_replace(' ','_',$requestMode):($holiday['source']??($p['source']??'')));
        $reason=$request?((string)($request['type']??'').($request['status']==='MENUNGGU'?' — MENUNGGU KELULUSAN':'')):
            (!$actuallyRecorded?($holiday['name']??''):'');
        $report[]=['date'=>$day,'name'=>$u['nama'],'email'=>$u['emel'],'jobTitle'=>$u['jawatan']??'',
         'category'=>$u['kategori'],'status'=>$status,'inTime'=>$p['inTime']??'','outTime'=>$p['outTime']??'',
         'inTime2'=>$p['inTime2']??'','outTime2'=>$p['outTime2']??'','source'=>$source,
         'reason'=>$reason,'editedBy'=>'','inIp'=>$p['inIp']??'','outIp'=>$p['outIp']??'',
         'inIp2'=>$p['inIp2']??'','outIp2'=>$p['outIp2']??'','ipCheck'=>$p['ipCheck']??''];
    }
    $sum=['total'=>count($report),'hadir'=>0,'lewat'=>0,'balikAwal'=>0,'tidakHadir'=>0,'belumHadir'=>0,'cutiSekolah'=>0,'cutiUmum'=>0,'keberadaan'=>0];
    foreach($report as $r) {
        // Keep $s as the settings array for public_settings() below.
        // Reusing it for a status string caused PHP TypeError on every admin report.
        $attendanceStatus=$r['status'];
        if ($attendanceStatus==='CUTI SEKOLAH')$sum['cutiSekolah']++;
        elseif ($attendanceStatus==='CUTI UMUM')$sum['cutiUmum']++;
        elseif ($attendanceStatus==='KEBERADAAN')$sum['keberadaan']++;
        elseif ($attendanceStatus==='TIDAK HADIR')$sum['tidakHadir']++;
        elseif ($attendanceStatus==='BELUM HADIR')$sum['belumHadir']++;
        else {
            $isLate=strpos($attendanceStatus,'LEWAT')!==false;
            $isEarly=strpos($attendanceStatus,'BALIK AWAL')!==false;
            if ($isLate)$sum['lewat']++;
            if ($isEarly)$sum['balikAwal']++;
            if (!$isLate && !$isEarly)$sum['hadir']++;
        }
    }
    return ['date'=>$day,'admin'=>public_user($admin),'users'=>public_users_bulk($us),
      // Drive root folder is shown only inside the authenticated admin panel,
      // never in the public user bootstrap settings.
      'settings'=>array_merge(public_settings($s),[
          'profileRootFolderId'=>(string)($s['PROFILE_ROOT_FOLDER_ID']??'')
      ]),'report'=>$report,'summary'=>$sum,
      'publicHolidays'=>array_map(static fn($h)=>['date'=>$h['tarikh'],'name'=>$h['nama'],'type'=>$h['jenis'],'source'=>$h['sumber']],public_holidays_safe()),
      'schoolHolidays'=>school_holidays_safe()];
}
function all_absence_rows(): array {
    $list=rows('SELECT * FROM tidak_hadir ORDER BY _row_id DESC');
    return array_map(function($r){
        return ['id'=>$r['id'],'email'=>strtolower((string)$r['emel']),'name'=>$r['nama'],
        'category'=>$r['kategori'],'jobTitle'=>$r['jawatan']??'','type'=>$r['jenis'],
        'mode'=>$r['mod']?:'TIDAK_HADIR','startDate'=>date_key($r['tarikhmula']),
        'endDate'=>date_key($r['tarikhakhir']),'startTime'=>time_text($r['masamula']),
        'endTime'=>time_text($r['masaakhir']),'note'=>$r['catatan']??'',
        'status'=>$r['status'],'reviewedBy'=>$r['disemakoleh']??'','comment'=>$r['ulasanpengetua']??'',
        'submittedAt'=>$r['dihantarpada']?gmdate('Y-m-d H:i',((int)round(((float)$r['dihantarpada']-25569)*86400))):'',
        'reviewedAt'=>$r['disemakpada']?gmdate('Y-m-d H:i',((int)round(((float)$r['disemakpada']-25569)*86400))):''];
    },$list);
}
function absence_data(array $u): array {
    $own=array_values(array_filter(all_absence_rows(),fn($r)=>$r['email']===strtolower((string)$u['emel'])));
    $own=array_map(fn($r)=>array_intersect_key($r,array_flip(['id','type','mode','startDate','endDate','startTime','endTime','note','status','reviewedBy','reviewedAt','comment','submittedAt'])),$own);
    return ['types'=>absence_types(),'presenceTypes'=>presence_types(),'own'=>$own,
      'today'=>today(),'systemStartDate'=>settings_raw()['SYSTEM_START_DATE']??'2026-01-01'];
}
function public_absences(string $from,string $to): array {
    $from=valid_day($from);$to=valid_day($to);
    if ($from>$to || (strtotime($to)-strtotime($from))>366*86400) throw new InvalidArgumentException('Tempoh tidak sah.');
    $data=array_values(array_filter(all_absence_rows(),fn($r)=>$r['endDate']>=$from&&$r['startDate']<=$to&&in_array($r['status'],['MENUNGGU','DILULUSKAN'],true)));
    // Filter the visible/PDF period without losing the original request dates
    // needed by the public list. Keep startDate/endDate clipped for consumers
    // that calculate statistics only within the selected period.
    foreach($data as &$r){
        $r['originalStartDate']=$r['startDate'];
        $r['originalEndDate']=$r['endDate'];
        $r['startDate']=max($r['startDate'],$from);
        $r['endDate']=min($r['endDate'],$to);
    }unset($r);
    // One authoritative dataset for the public table AND its Google Workspace PDF.
    // Original requests stay unchanged; only physically persisted MySQL
    // AUTO_TIDAK_HADIR events are appended as TIDAK MOHON / TIADA PENJELASAN.
    require_once __DIR__.'/absence_auto_report.php';
    $data=array_merge($data,mysql_auto_unexplained_absence_rows($from,$to,$data));
    return ['fromDate'=>$from,'toDate'=>$to,'today'=>today(),'systemStartDate'=>settings_raw()['SYSTEM_START_DATE']??'2026-01-01','rows'=>$data];
}
function management_absences(array $u,string $from,string $to): array {
    $from=valid_day($from);$to=valid_day($to);if ($from>$to)throw new InvalidArgumentException('Tempoh tidak sah.');
    $data=array_values(array_filter(all_absence_rows(),fn($r)=>$r['endDate']>=$from&&$r['startDate']<=$to));
    // Fetch reviewers' current job titles once, rather than performing one
    // database lookup per approval or replacing an unknown title with a
    // generic "Pengurusan" category.
    $needsReviewer=false;
    foreach($data as $request) {
        if(trim((string)($request['reviewedBy']??''))!==''){$needsReviewer=true;break;}
    }
    if($needsReviewer){
        $titles=[];
        foreach(rows('SELECT emel,jawatan FROM pengguna WHERE emel IS NOT NULL') as $reviewer) {
            $email=strtolower(trim((string)($reviewer['emel']??'')));
            if($email!=='')$titles[$email]=trim((string)($reviewer['jawatan']??''));
        }
        foreach($data as &$request){
            $reviewerEmail=strtolower(trim((string)($request['reviewedBy']??'')));
            $request['reviewerJobTitle']=$reviewerEmail!==''?($titles[$reviewerEmail]??''):'';
        }unset($request);
    }
    return ['manager'=>public_user($u),'types'=>absence_types(),'presenceTypes'=>presence_types(),
      'fromDate'=>$from,'toDate'=>$to,'requests'=>$data];
}
function submit_absence(array $u,array $p): array {
    $start=valid_day((string)($p['startDate']??''));$end=valid_day((string)($p['endDate']??$start));
    if ($end<$start || strtotime($end)-strtotime($start)>366*86400) throw new InvalidArgumentException('Julat tarikh tidak sah.');
    $mode=(($p['mode']??'')==='KEBERADAAN')?'KEBERADAAN':'TIDAK_HADIR';
    $type=trim((string)($p['type']??''));
    if (!in_array($type,$mode==='KEBERADAAN'?presence_types():absence_types(),true)) throw new InvalidArgumentException('Jenis tidak sah.');
    $st=$mode==='KEBERADAAN'?valid_time($p['startTime']??''):'';
    $en=$mode==='KEBERADAAN'?valid_time($p['endTime']??''):'';
    if ($mode==='KEBERADAAN'&&(!$st||!$en||$st>=$en)) throw new InvalidArgumentException('Masa Keberadaan tidak sah.');
    $id='TH-'.strtoupper(bin2hex(random_bytes(8)));$now=excel_number(now_myt());
    execute_sql('INSERT INTO tidak_hadir (_source_row,id,dihantarpada,emel,nama,kategori,jenis,tarikhmula,tarikhakhir,catatan,status,dikemaskinipada,`mod`,masamula,masaakhir,jawatan) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
      [0,$id,$now,$u['emel'],$u['nama'],$u['kategori'],$type,(int)excel_number($start),(int)excel_number($end),
      substr((string)($p['note']??''),0,500),'MENUNGGU',$now,$mode,$st,$en,$u['jawatan']??'']);
    audit_event($u['emel'],'MOHON_TIDAK_HADIR',$id,$type);
    return ['ok'=>true,'id'=>$id,'message'=>'Permohonan berjaya dihantar.'];
}
function time_reviews(string $from,string $to): array {
    $from=valid_day($from);$to=valid_day($to);if($from>$to)throw new InvalidArgumentException('Tempoh tidak sah.');
    $r=rows('SELECT * FROM semakan_waktu WHERE tarikh BETWEEN ? AND ? ORDER BY tarikh DESC',[$from,$to]);
    require_once __DIR__.'/school_holidays.php';
    $r=holiday_filter_pending_reviews($r);

    // Display the actual reviewer's job title (e.g. Pengetua), not the
    // generic "Pentadbir Sistem" label. Look up titles in one batched query.
    // Never assume that the applicant's job title is the reviewer's title.
    $needsTitles=false;
    foreach($r as $x) {
        if(trim((string)($x['disemakoleh']??''))!==''){$needsTitles=true;break;}
    }
    $reviewerTitles=[];
    if($needsTitles)foreach(rows('SELECT emel,jawatan FROM pengguna WHERE emel IS NOT NULL') as $reviewer) {
        $email=strtolower(trim((string)($reviewer['emel']??'')));
        if($email!=='')$reviewerTitles[$email]=trim((string)($reviewer['jawatan']??''));
    }

    $data=array_map(static function($x) use($reviewerTitles) {
        $reviewerEmail=strtolower(trim((string)($x['disemakoleh']??'')));
        return ['id'=>$x['id'],'date'=>$x['tarikh'],'email'=>$x['emel'],'name'=>$x['nama'],
          'jobTitle'=>$x['jawatan']??'','category'=>$x['kategori'],'type'=>$x['jenis'],'session'=>$x['sesi'],
          'recordTime'=>time_text($x['wakturekod']),'referenceTime'=>time_text($x['wakturujukan']),
          'reviewStatus'=>trim((string)($x['statussemakan']??''))?:'BELUM DIAMBIL MAKLUM',
          'reviewerJobTitle'=>$reviewerEmail!==''?($reviewerTitles[$reviewerEmail]??''):'',
          'reviewerName'=>trim((string)($x['namapelulus']??'')),
          'reviewedAt'=>$x['disemakpada']?date_key($x['disemakpada']):'',
          'comment'=>$x['ulasan']??'','userReason'=>$x['sebabpengguna']??'',
          'userReasonAt'=>$x['sebabdihantarpada']??null,
          'createdAt'=>$x['diciptapada']?date_key($x['diciptapada']):''];
    },$r);
    return ['fromDate'=>$from,'toDate'=>$to,'rows'=>$data];
}
function admin_save_attendance(array $admin,array $p): array {
    $email=email_key($p['email']??'');$date=valid_day((string)($p['date']??''));
    $reason=trim((string)($p['reason']??''));if ($reason==='')throw new InvalidArgumentException('Sebab pembetulan wajib.');
    $u=user_by_email($email,false);if (!$u)throw new RuntimeException('Pengguna tidak dijumpai.');
    $in=valid_time($p['inTime']??'');$out=valid_time($p['outTime']??'');
    $in2=valid_time($p['inTime2']??'');$out2=valid_time($p['outTime2']??'');
    if (($out&&!$in)||($in2&&!$out)||($out2&&!$in2))throw new InvalidArgumentException('Turutan masa tidak sah.');
    $r=attendance_row($email,$date);
    if (!$r) {
        execute_sql('INSERT INTO kehadiran (_source_row,tarikh,emel,nama,kategori,sumber) VALUES (?,?,?,?,?,?)',
         [0,$date,$email,$u['nama'],$u['kategori'],'ADMIN_MANUAL']);
        $r=attendance_row($email,$date);
    }
    $d=$date.' ';$ts=excel_number(now_myt());
    execute_sql('UPDATE kehadiran SET masuk=?,balik=?,masuk2=?,balik2=?,status=?,sumber=?,disuntingoleh=?,sebabedit=?,dikemaskinipada=? WHERE _row_id=?',
      [$in?$d.$in.':00':null,$out?$d.$out.':00':null,$in2?excel_number($d.$in2.':00'):null,$out2?excel_number($d.$out2.':00'):null,
      $in?'HADIR':'BELUM HADIR','ADMIN_MANUAL',$admin['emel'],substr($reason,0,500),$ts,$r['_row_id']]);
    audit_event($admin['emel'],'SUNTING_KEHADIRAN',$email,$date.' '.$reason);
    return ['ok'=>true];
}
function admin_save_user(array $admin,array $p): array {
    $email=email_key($p['email']??'');$name=trim((string)($p['name']??''));if (!$name)throw new InvalidArgumentException('Nama diperlukan.');
    $category=(string)($p['category']??'AKP');if ($category==='Pentadbir')$category='Pengurusan';
    if (!in_array($category,['Pengurusan','PPP','AKP','Praktikum','MySTEP'],true)) throw new InvalidArgumentException('Kategori tidak sah.');
    $data=[$name,$category,!empty($p['active'])?1:0,!empty($p['isAdmin'])?1:0,substr((string)($p['jobTitle']??''),0,64),
      valid_time($p['s1In']??''),valid_time($p['s1Out']??''),valid_time($p['s2In']??''),valid_time($p['s2Out']??''),substr((string)($p['note']??''),0,64)];
    $u=user_by_email($email,false);
    if ($u) execute_sql('UPDATE pengguna SET nama=?,kategori=?,aktif=?,pentadbir=?,jawatan=?,sesi1masuk=?,sesi1keluar=?,sesi2masuk=?,sesi2keluar=?,catatan=? WHERE _row_id=?',
       [...$data,$u['_row_id']]);
    else {
        execute_sql('INSERT INTO pengguna (_source_row,nama,kategori,aktif,pentadbir,jawatan,sesi1masuk,sesi1keluar,sesi2masuk,sesi2keluar,catatan,emel) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
          [0,...$data,$email]);
    }
    audit_event($admin['emel'],'SIMPAN_PENGGUNA',$email);
    return ['ok'=>true,'message'=>'Pengguna dikemaskini. PIN baharu mesti ditetapkan melalui CLI hosting.'];
}
function admin_save_settings(array $admin,array $p): array {
    $map=['schoolName'=>'SCHOOL_NAME','schoolLat'=>'SCHOOL_LAT','schoolLng'=>'SCHOOL_LNG',
     'radiusM'=>'RADIUS_M','maxGpsAccuracyM'=>'MAX_GPS_ACCURACY_M','defaultLateAfter'=>'DEFAULT_LATE_AFTER',
     'defaultMaxPunchIn'=>'DEFAULT_MAX_PUNCH_IN','defaultPunchOutFrom'=>'DEFAULT_PUNCH_OUT_FROM',
     'defaultS1In'=>'DEFAULT_S1_IN','defaultS1Out'=>'DEFAULT_S1_OUT','defaultS2In'=>'DEFAULT_S2_IN',
     'defaultS2Out'=>'DEFAULT_S2_OUT','allowOptionalSecondSession'=>'ALLOW_OPTIONAL_SECOND_SESSION',
     'thursdayWbfEnabled'=>'THURSDAY_WBF_ENABLED','thursdayWbfInFrom'=>'THURSDAY_WBF_IN_FROM',
     'thursdayWbfInTo'=>'THURSDAY_WBF_IN_TO','thursdayWbfOutFrom'=>'THURSDAY_WBF_OUT_FROM',
     'thursdayWbfOutTo'=>'THURSDAY_WBF_OUT_TO','thursdayWbfDurationMinutes'=>'THURSDAY_WBF_DURATION_MINUTES',
     'absentAfter'=>'ABSENT_AFTER','systemMode'=>'SYSTEM_MODE','systemStartDate'=>'SYSTEM_START_DATE',
     'workingDays'=>'WORKING_DAYS','ipTrackingEnabled'=>'IP_TRACKING_ENABLED','punchReminderEnabled'=>'PUNCH_REMINDER_ENABLED',
     'punchReminderTime'=>'PUNCH_REMINDER_TIME',
     'profileRootFolderId'=>'PROFILE_ROOT_FOLDER_ID'];
    foreach($map as $field=>$key) {
        if (!array_key_exists($field,$p))continue;
        $v=is_bool($p[$field])?($p[$field]?'TRUE':'FALSE'):trim((string)$p[$field]);
        if($field==='profileRootFolderId' && $v!=='' &&
          !preg_match('/^[A-Za-z0-9_-]{12,120}$/',$v)) {
            throw new InvalidArgumentException('ID folder Google Drive tidak sah. Masukkan ID folder sahaja, bukan pautan penuh.');
        }
        if (one('SELECT _row_id FROM tetapan WHERE kunci=? LIMIT 1',[$key])) {
           execute_sql('UPDATE tetapan SET nilai=? WHERE kunci=?',[$v,$key]);
        } else {
           execute_sql('INSERT INTO tetapan (_source_row,kunci,nilai,keterangan) VALUES (?,?,?,?)',
             [0,$key,$v,'PHP MySQL']);
        }
    }
    audit_event($admin['emel'],'SIMPAN_TETAPAN','TETAPAN');
    $updated=settings_raw();
    return ['ok'=>true,'settings'=>array_merge(public_settings($updated),[
        'profileRootFolderId'=>(string)($updated['PROFILE_ROOT_FOLDER_ID']??'')
    ])];
}


/**
 * Admin-only temporary PIN provisioning. Plaintext temporary PIN is only sent
 * in the immediate HTTPS response to the authenticated administrator.
 * No temp PIN is written to database or audit logs, and no email is sent.
 */
function issue_temp_pin(array $admin,string $email): array {
    $u=user_by_email($email,false);
    if (!$u || !(bool)$u['aktif']) throw new RuntimeException('Pengguna tidak aktif atau tidak ditemui.');
    $tempPin=(string)random_int(100000,999999);
    $hash=password_hash($tempPin,PASSWORD_DEFAULT);
    execute_sql('INSERT INTO web_auth (email,pin_hash,must_change_pin,attempts,locked_until) VALUES (?,?,1,0,NULL) ON DUPLICATE KEY UPDATE pin_hash=VALUES(pin_hash),must_change_pin=1,attempts=0,locked_until=NULL',
       [$email,$hash]);
    execute_sql('DELETE FROM web_sessions WHERE email=?',[$email]);
    audit_event($admin['emel'],'RESET_PIN_PHP',$email,'PIN sementara dijana; sesi lama dibatalkan');
    require_once __DIR__.'/email_queue.php';
    enqueue_workspace_email('pin-reset:'.$email.':'.bin2hex(random_bytes(8)),$email,
        'eKeberadaan: PIN direset',
        'PIN eKeberadaan anda telah direset oleh Pentadbir Sistem. Hubungi pentadbir secara peribadi untuk PIN sementara. Demi keselamatan, PIN tidak dihantar melalui emel.');
    return ['ok'=>true,'name'=>$u['nama'],'email'=>$email,'temporaryPin'=>$tempPin,'emailSent'=>false,
      'message'=>'Serahkan PIN sementara secara peribadi. Pengguna wajib menukar PIN selepas log masuk.'];
}

/** Return only a whitelisted DB failure category, never an SQL statement. */
function database_public_error(PDOException $e): string {
    $driver=(int)($e->errorInfo[1]??0);
    switch ($driver) {
      case 1045:
      case 1044:
        return 'MySQL menolak sambungan: semak nama pengguna, kata laluan dan privileges dalam php/config.local.php.';
      case 2002:
      case 2003:
      case 2005:
        return 'Tidak dapat sambung ke MySQL. Jika PHP dan MySQL dalam cPanel yang sama, cuba host=localhost.';
      case 1049:
        return 'Nama database tidak dijumpai. Semak database dalam php/config.local.php.';
      case 1146:
        return 'Jadual MySQL tidak dijumpai. Import php/schema.sql ke database yang betul dalam phpMyAdmin.';
      case 1054:
        return 'Struktur jadual MySQL belum dikemas kini (missing column). Jalankan php/schema.sql versi terbaru melalui phpMyAdmin.';
      case 1142:
      case 1143:
        return 'Pengguna MySQL tiada kebenaran SELECT/INSERT/UPDATE untuk database ini. Semak MySQL Databases di cPanel.';
      default:
        return 'Ralat operasi MySQL. Semak php/schema.sql, database dan PHP error log. (Kod MySQL: '.($driver ?: 'unknown').')';
    }
}
