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
/** Only PPP and Praktikum get term breaks; on-duty staff remain expected to punch. */
function school_holiday_for_user(array $user,string $date,?array $holidays=null): ?array {
    $category=strtoupper(trim((string)($user['kategori']??$user['category']??'')));
    if(!in_array($category,['PPP','PRAKTIKUM'],true))return null;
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
