<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Kuala_Lumpur');
function ck(bool $yes,string $message):void {if(!$yes)throw new RuntimeException($message);}
function date_key($x):string {return substr((string)$x,0,10);}
function time_text($x):string {if($x===null||$x==='')return '';return strlen((string)$x)>=16?substr((string)$x,11,5):substr((string)$x,0,5);}
function settings_raw():array{return ['WORKING_DAYS'=>'MON,TUE,WED,THU,FRI'];}
function schedule(array $u,array $s):array{return ['s1In'=>'07:30','s1Out'=>'16:30','s2In'=>'','s2Out'=>''];}
function public_holidays_safe(?string $from=null,?string $to=null):array {
    $d='2026-12-07';return (($from===null||$from<=$d)&&($to===null||$to>=$d))?[['tarikh'=>$d,'nama'=>'Cuti Umum Ujian']]:[];
}
function all_absence_rows():array{return $GLOBALS['requests'];}
function attendance_public(?array $r,array $sch):?array {
    if(!$r)return null;
    return ['inTime'=>time_text($r['masuk']??''),'outTime'=>time_text($r['balik']??''),'inTime2'=>time_text($r['masuk2']??''),'outTime2'=>time_text($r['balik2']??''),'status'=>$r['status']??''];
}
function rows(string $sql,array $args=[]):array {
    if(str_contains($sql,'FROM cuti_sekolah'))return [['startDate'=>'2026-12-08','endDate'=>'2026-12-09','name'=>'Cuti Penggal']];
    if(str_contains($sql,'FROM pengguna'))return $GLOBALS['staff'];
    if(str_contains($sql,'FROM kehadiran')){
        $list=$GLOBALS['attendance'];
        if(str_contains($sql,"sumber='AUTO_TIDAK_HADIR'"))$list=array_filter($list,static fn($r)=>$r['sumber']==='AUTO_TIDAK_HADIR');
        return array_values($list);
    }
    throw new RuntimeException('Unexpected SQL '.$sql);
}
require dirname(__DIR__).'/school_holidays.php';
require dirname(__DIR__).'/absence_auto_report.php';
require dirname(__DIR__).'/time_exception_reasons.php';
require dirname(__DIR__).'/monthly_reports.php';
$ppp=['emel'=>'teacher@example.test','nama'=>'Guru','kategori'=>'PPP','aktif'=>1];
$akp=['emel'=>'akp@example.test','nama'=>'AKP','kategori'=>'AKP','aktif'=>1];
$practical=['kategori'=>'Praktikum'];
$school=school_holidays_safe('2026-12-07','2026-12-10');
$public=holiday_public_dates('2026-12-07','2026-12-10');
foreach([$ppp,$akp,$practical,['kategori'=>'MySTEP'],['kategori'=>'Pengurusan']] as $u)
    ck(holiday_for_user($u,'2026-12-07',$public,$school)['status']==='CUTI UMUM','Public holiday all categories');
ck(holiday_for_user($ppp,'2026-12-08',$public,$school)['status']==='CUTI SEKOLAH','PPP school break');
ck(holiday_for_user($practical,'2026-12-08',$public,$school)['status']==='CUTI SEKOLAH','Praktikum school break');
ck(holiday_for_user($akp,'2026-12-08',$public,$school)===null,'AKP still on duty');
ck(holiday_for_user($ppp,'2026-12-10',$public,$school)===null,'Normal working day');
$GLOBALS['staff']=[$ppp,$akp];
$auto=static fn($u,$d)=>['emel'=>$u['emel'],'tarikh'=>$d,'status'=>'TIDAK HADIR','sumber'=>'AUTO_TIDAK_HADIR'];
$punch=static fn($u,$d)=>['emel'=>$u['emel'],'tarikh'=>$d,'status'=>'LEWAT / BALIK AWAL','sumber'=>'PHP_MYSQL','masuk'=>$d.' 08:00:00','balik'=>$d.' 15:00:00'];
$GLOBALS['attendance']=[$auto($ppp,'2026-12-07'),$auto($akp,'2026-12-07'),$auto($ppp,'2026-12-08'),$auto($akp,'2026-12-08'),$auto($ppp,'2026-12-10')];
$GLOBALS['requests']=[['email'=>$ppp['emel'],'startDate'=>'2026-12-09','endDate'=>'2026-12-09','status'=>'MENUNGGU','mode'=>'KEBERADAAN','type'=>'MESYUARAT']];
$list=mysql_auto_unexplained_absence_rows('2026-12-07','2026-12-10',[]);
ck(count($list)===2,'Only actual nonholiday no-shows must remain');
ck(in_array('2026-12-10',array_column($list,'startDate'),true),'Ordinary no-show remains');
ck(!ek_reason_incidents($punch($ppp,'2026-12-07'),$ppp,settings_raw(),[],$public,$school),'Public holiday no penalties');
ck(!ek_reason_incidents($punch($ppp,'2026-12-08'),$ppp,settings_raw(),[],$public,$school),'School holiday no penalties');
ck(count(ek_reason_incidents($punch($akp,'2026-12-08'),$akp,settings_raw(),[],$public,$school))===2,'AKP normal workday keeps penalties');
$GLOBALS['attendance']=[$punch($ppp,'2026-12-07'),$punch($akp,'2026-12-08')];
$report=mysql_monthly_report_sections([], '2026-12-07','2026-12-10');
ck(count($report[1]['rows'])===1,'Only nonholiday exception remains');
$teacher=$report[2]['rows'][0];$staff=$report[2]['rows'][1];
ck($teacher[2]==='08:00/15:00','Actual holiday punch times preserved');
ck($teacher[3]==='CUTI SEKOLAH','School holiday cell');
ck(str_starts_with($teacher[4],'KEBERADAAN|MESYUARAT'),'Pending request overrides school holiday');
ck($staff[2]==='CUTI UMUM','Public holiday applies to AKP');
ck($report[0]['rows'][0][3]===1,'Teacher working days exclude both holidays');
ck($report[0]['rows'][1][3]===3,'AKP working days exclude public holiday only');
ck($report[3]['rows'][0][7]===1,'Only ordinary missing day counts as Belum Hadir');
$reviews=[
 ['id'=>'SW-MYSQL-public','tarikh'=>'2026-12-07','kategori'=>'AKP','statussemakan'=>'BELUM DIAMBIL MAKLUM'],
 ['id'=>'SW-MYSQL-school','tarikh'=>'2026-12-08','kategori'=>'PPP','statussemakan'=>'BELUM DIAMBIL MAKLUM'],
 ['id'=>'SW-MYSQL-work','tarikh'=>'2026-12-08','kategori'=>'AKP','statussemakan'=>'BELUM DIAMBIL MAKLUM'],
 ['id'=>'SW-MYSQL-explained','tarikh'=>'2026-12-07','kategori'=>'PPP','statussemakan'=>'BELUM DIAMBIL MAKLUM','sebabpengguna'=>'Sebab asal'],
 ['id'=>'SW-MYSQL-reviewed','tarikh'=>'2026-12-07','kategori'=>'PPP','statussemakan'=>'DIAMBIL MAKLUM'],
 ['id'=>'SW-imported','tarikh'=>'2026-12-07','kategori'=>'PPP','statussemakan'=>'BELUM DIAMBIL MAKLUM']
];
ck(array_column(holiday_filter_pending_reviews($reviews),'id')===['SW-MYSQL-work','SW-MYSQL-explained','SW-MYSQL-reviewed','SW-imported'],'Filter only unexplained automatic holiday reviews; preserve audited history');
$pk=['emel'=>'pk@example.test','nama'=>'PK','kategori'=>'Pengurusan','jawatan'=>'Penolong Kanan HEM','aktif'=>1];
$principal=['emel'=>'principal@example.test','nama'=>'Pengetua','kategori'=>'Pengurusan','jawatan'=>'Pengetua','aktif'=>1];
ck(holiday_for_user($pk,'2026-12-08',$public,$school)['status']==='CUTI SEKOLAH','Non-principal management school break');
ck(holiday_for_user($principal,'2026-12-08',$public,$school)===null,'Principal still on duty');
ck(holiday_for_user($principal,'2026-12-07',$public,$school)['status']==='CUTI UMUM','Principal public holiday');
$GLOBALS['staff']=[$pk,$principal];
$GLOBALS['attendance']=[$auto($pk,'2026-12-08'),$auto($principal,'2026-12-08')];
$GLOBALS['requests']=[];
ck(array_column(mysql_auto_unexplained_absence_rows('2026-12-08','2026-12-08',[]),'email')===[$principal['emel']],'Only principal automatic absence retained');
ck(!ek_reason_incidents($punch($pk,'2026-12-08'),$pk,settings_raw(),[],$public,$school),'Management holiday no penalties');
ck(count(ek_reason_incidents($punch($principal,'2026-12-08'),$principal,settings_raw(),[],$public,$school))===2,'Principal still subject to penalties');
$report=mysql_monthly_report_sections([], '2026-12-08','2026-12-08');
ck($report[0]['rows'][0][3]===0&&$report[0]['rows'][1][3]===1,'Management working days respect job title');
ck($report[2]['rows'][0][2]==='CUTI SEKOLAH'&&$report[2]['rows'][1][2]!=='CUTI SEKOLAH','Management monthly cells');
$managementReviews=[
 ['id'=>'SW-MYSQL-pk','tarikh'=>'2026-12-08','kategori'=>'Pengurusan','jawatan'=>'Penolong Kanan HEM','statussemakan'=>'BELUM DIAMBIL MAKLUM'],
 ['id'=>'SW-MYSQL-principal','tarikh'=>'2026-12-08','kategori'=>'Pengurusan','jawatan'=>'Pengetua','statussemakan'=>'BELUM DIAMBIL MAKLUM']
];
ck(array_column(holiday_filter_pending_reviews($managementReviews),'id')===['SW-MYSQL-principal'],'Management review preserves principal incident');
echo "GLOBAL_HOLIDAY_LOGIC_OK\n";
