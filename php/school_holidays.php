<?php
declare(strict_types=1);
/** Read-only teacher school holiday calendar; separate from universal public holidays. */
function school_holidays_safe(?string $from=null,?string $to=null): array {
    $sql='SELECT id,tarikh_mula AS startDate,tarikh_akhir AS endDate,nama AS name
          FROM cuti_sekolah WHERE aktif=1';
    $args=[];
    if($from!==null&&$to!==null){
        $sql.=' AND tarikh_mula<=? AND tarikh_akhir>=?';
        $args=[$to,$from];
    }
    $sql.=' ORDER BY tarikh_mula,id LIMIT 500';
    try{return rows($sql,$args);}
    catch(PDOException $e){
        // Maintain backwards compatibility before the additive migration.
        if((int)($e->errorInfo[1]??0)===1146)return [];
        throw $e;
    }
}
/** PPP, Praktikum and Pengurusan except Pengetua get school term breaks. */
function school_holiday_for_user(array $user,string $date,?array $holidays=null): ?array {
    $category=strtoupper(trim((string)($user['kategori']??$user['category']??'')));
    $role=trim((string)($user['jawatan']??$user['jobTitle']??''));
    if(!in_array($category,['PPP','PRAKTIKUM','PENGURUSAN'],true))return null;
    if($category==='PENGURUSAN'&&preg_match('/^PENGETUA\b/iu',$role))return null;
    if($holidays===null){
        // Cache within one PHP request to avoid N+1 lookups in report/reason scans.
        static $all=null;
        if($all===null)$all=school_holidays_safe();
        $holidays=$all;
    }
    foreach($holidays as $holiday){
        if((string)($holiday['startDate']??'')<=$date && (string)($holiday['endDate']??'')>=$date)
            return $holiday;
    }
    return null;
}

/** Public holidays cover all categories; term holidays cover only eligible users.
 * Pass a date-indexed public calendar and school range to avoid queries in loops.
 */
function holiday_public_dates(string $from,string $to): array {
    $dates=[];
    // Production loads _lib.php; standalone regression fixtures may omit it.
    if(function_exists('public_holidays_safe')){
        foreach(public_holidays_safe($from,$to) as $holiday){
            $day=date_key($holiday['tarikh']??'');
            if($day!=='')$dates[$day]=$holiday;
        }
    }
    return $dates;
}
function holiday_for_user(array $user,string $date,?array $publicDates=null,?array $schoolHolidays=null): ?array {
    if($publicDates===null)$publicDates=holiday_public_dates($date,$date);
    if(isset($publicDates[$date])){
        return ['status'=>'CUTI UMUM','source'=>'CUTI_UMUM','name'=>(string)($publicDates[$date]['nama']??'CUTI UMUM')];
    }
    $school=school_holiday_for_user($user,$date,$schoolHolidays);
    if($school)return ['status'=>'CUTI SEKOLAH','source'=>'CUTI_SEKOLAH','name'=>(string)($school['name']??'CUTI SEKOLAH')];
    return null;
}
/** Select the active request that would occupy a no-punch card cell. */
function holiday_active_request(array $requests,string $date): ?array {
    $presence=null;
    foreach($requests as $request){
        if(!in_array(strtoupper((string)($request['status']??'')),['MENUNGGU','DILULUSKAN'],true))continue;
        if(($request['startDate']??'')>$date||($request['endDate']??'')<$date)continue;
        $mode=strtoupper((string)($request['mode']??''));
        if($mode==='TIDAK_HADIR')return $request;
        if($mode==='KEBERADAAN'&&$presence===null)$presence=$request;
    }
    return $presence;
}

/** Only unattended automatically generated reviews are suppressible.
 * Retain submitted explanations, manual/imported reviews and final decisions.
 */
function holiday_auto_review_pending(array $r): bool {
    return str_starts_with((string)($r['id']??''),'SW-MYSQL-')
        && in_array(strtoupper(trim((string)($r['statussemakan']??''))),['','BELUM DIAMBIL MAKLUM'],true)
        && trim((string)($r['sebabpengguna']??''))==='';
}
function holiday_filter_pending_reviews(array $reviews): array {
    $dates=[];
    foreach($reviews as $r){
        if(!holiday_auto_review_pending($r))continue;
        $d=date_key($r['tarikh']??'');
        if(preg_match('/^20\d\d-\d\d-\d\d$/',$d))$dates[]=$d;
    }
    if(!$dates)return $reviews;
    $publicDates=holiday_public_dates(min($dates),max($dates));
    $schoolHolidays=school_holidays_safe(min($dates),max($dates));
    return array_values(array_filter($reviews,static function($r) use($publicDates,$schoolHolidays){
        if(!holiday_auto_review_pending($r))return true;
        $date=date_key($r['tarikh']??'');
        return !holiday_for_user($r,$date,$publicDates,$schoolHolidays);
    }));
}
