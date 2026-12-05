<?php
declare(strict_types=1);
/** Isolated punch-card precedence regression; no MySQL or network. */
$source=file_get_contents(dirname(__DIR__).'/api.php');
$begin=strpos($source,'function punch_card_chief_verification(');
$end=strpos($source,'function admin_data(',$begin);
if($begin===false||$end===false)throw new RuntimeException('Card functions missing');
$code=substr($source,$begin,$end-$begin);
// The production code uses the real school_holidays.php; the test stubs only
// external data lookups, not the punch_card() precedence algorithm.
$code=str_replace("require_once __DIR__.'/school_holidays.php';",'',$code);
eval($code);
function ck(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function date_key($v):string{
  if($v===null||$v==='')return '';
  if(is_numeric($v))return gmdate('Y-m-d',((int)floor((float)$v)-25569)*86400);
  return substr((string)$v,0,10);
}
function excel_number($s):float{return (strtotime(substr((string)$s,0,10).' UTC')/86400)+25569;}
function time_text($s):string{
  if($s===null||$s==='')return '';
  return preg_match('/\\d{4}-\\d{2}-\\d{2} (\\d{2}:\\d{2})/',(string)$s,$m)?$m[1]:substr((string)$s,0,5);
}
function today():string{return '2026-12-05';}
function now_myt():string{return '2026-12-05 17:00:00';}
function settings_raw():array{return ['SYSTEM_START_DATE'=>'2026-09-01','WORKING_DAYS'=>'SUN,MON,TUE,WED,THU','ABSENT_AFTER'=>'07:45','SCHOOL_NAME'=>'School'];}
function schedule(array $u,array $s):array{return ['s1In'=>'07:30','s1Out'=>'16:30','s2In'=>'','s2Out'=>''];}
function attendance_public(array $r,array $s):array{return [
 'inTime'=>time_text($r['masuk']??''),'outTime'=>time_text($r['balik']??''),
 'inTime2'=>time_text($r['masuk2']??''),'outTime2'=>time_text($r['balik2']??'')
];}
function public_holidays_safe(...$args):array{return [
 ['tarikh'=>'2026-12-08','nama'=>'Cuti Umum A','jenis'=>'PERSEKUTUAN'],
 ['tarikh'=>'2026-12-09','nama'=>'Cuti Umum B','jenis'=>'NEGERI'],
 ['tarikh'=>'2026-12-15','nama'=>'Cuti Umum C','jenis'=>'NEGERI']
];}
function school_holidays_safe(...$args):array{return [['startDate'=>'2026-12-07','endDate'=>'2026-12-13','name'=>'Cuti Penggal']];}
function school_holiday_for_user(array $u,string $d,?array $list=null):?array{
 if(!in_array(strtoupper((string)($u['kategori']??'')),['PPP','PRAKTIKUM'],true))return null;
 foreach($list??school_holidays_safe() as $h)if($h['startDate']<=$d&&$h['endDate']>=$d)return $h;
 return null;
}
function public_user(array $u):array{return ['name'=>$u['nama'],'email'=>$u['emel']];}
function user_by_email(string $e,bool $active=true):?array{
 if($e==='principal@example.test')return ['nama'=>'PENGETUA','jawatan'=>'Pengetua'];
 return null;
}
$GLOBALS['attendance']=[
 ['tarikh'=>'2026-12-08','emel'=>'staff@example.test','masuk'=>'2026-12-08 07:40:00','balik'=>'2026-12-08 16:10:00','status'=>'TIDAK HADIR','statuswaktu'=>'','sumber'=>'AUTO_TIDAK_HADIR'],
 ['tarikh'=>'2026-12-11','emel'=>'staff@example.test','masuk'=>'2026-12-11 07:50:00','balik'=>'2026-12-11 16:30:00','status'=>'HADIR','statuswaktu'=>'','sumber'=>'PHP_MYSQL'],
 ['tarikh'=>'2026-12-12','emel'=>'staff@example.test','masuk2'=>'2026-12-12 08:00:00','status'=>'TIDAK HADIR','statuswaktu'=>'','sumber'=>'AUTO_TIDAK_HADIR']
];
$GLOBALS['requests']=[
 ['id'=>'P07','emel'=>'staff@example.test','status'=>'DILULUSKAN','mod'=>'KEBERADAAN','tarikhmula'=>excel_number('2026-12-07'),'tarikhakhir'=>excel_number('2026-12-07'),'jenis'=>'KURSUS','masamula'=>'08:00','masaakhir'=>'11:00','disemakoleh'=>'principal@example.test','disemakpada'=>'2026-12-05'],
 ['id'=>'A09','emel'=>'staff@example.test','status'=>'DILULUSKAN','mod'=>'TIDAK_HADIR','tarikhmula'=>excel_number('2026-12-09'),'tarikhakhir'=>excel_number('2026-12-09'),'jenis'=>'CUTI SAKIT','disemakoleh'=>'principal@example.test','disemakpada'=>'2026-12-05'],
 ['id'=>'P11','emel'=>'staff@example.test','status'=>'DILULUSKAN','mod'=>'KEBERADAAN','tarikhmula'=>excel_number('2026-12-11'),'tarikhakhir'=>excel_number('2026-12-11'),'jenis'=>'MESYUARAT','masamula'=>'10:00','masaakhir'=>'11:00','disemakoleh'=>'principal@example.test','disemakpada'=>'2026-12-05'],
 ['id'=>'A14','emel'=>'staff@example.test','status'=>'MENUNGGU','mod'=>'TIDAK_HADIR','tarikhmula'=>excel_number('2026-12-14'),'tarikhakhir'=>excel_number('2026-12-14'),'jenis'=>'CUTI REHAT','disemakoleh'=>'','disemakpada'=>null],
 ['id'=>'P15','emel'=>'staff@example.test','status'=>'DITOLAK','mod'=>'KEBERADAAN','tarikhmula'=>excel_number('2026-12-15'),'tarikhakhir'=>excel_number('2026-12-15'),'jenis'=>'BATAL','disemakoleh'=>'principal@example.test','disemakpada'=>'2026-12-05']
];
function rows(string $q,array $args=[]):array{
 if(str_contains($q,'FROM kehadiran'))return array_values(array_filter($GLOBALS['attendance'],static fn($r)=>strtolower($r['emel'])===$args[0]));
 if(str_contains($q,'FROM tidak_hadir'))return array_values(array_filter($GLOBALS['requests'],static fn($r)=>strtolower($r['emel'])===$args[0]));
 if(str_contains($q,'FROM semakan_waktu'))return [];
 throw new RuntimeException('Unexpected SQL '.substr($q,0,100));
}
$staff=['_row_id'=>9,'_source_row'=>8,'emel'=>'staff@example.test','nama'=>'GURU','kategori'=>'PPP'];
$card=punch_card($staff,'2026-12');$by=[];
foreach($card['records'] as $r)$by[$r['day']]=$r;
ck($by[7]['status']==='KEBERADAAN','Approved presence must override school holiday');
ck(($by[7]['chiefVerification']['label']??'')==='LULUS','Approved presence needs truthful TT Ketua');
ck(str_contains($by[7]['reason'],'KURSUS'),'Presence reason missing');
ck($by[8]['status']==='HADIR','Actual IN/OUT must override old auto-absence on public holiday');
ck($by[8]['inTime']==='07:40'&&$by[8]['outTime']==='16:10','Both real punch timestamps must remain');
ck($by[9]['status']==='TIDAK HADIR'&&$by[9]['source']==='TIDAK_HADIR','Approved leave must override public holiday');
ck(($by[9]['chiefVerification']['label']??'')==='LULUS','Approved absence TT Ketua missing');
ck($by[10]['status']==='SCHOOL_HOLIDAY','Ordinary school break must remain visible');
ck($by[11]['status']==='HADIR'&&$by[11]['inTime']==='07:50'&&str_contains($by[11]['reason'],'KEBERADAAN'),'Recorded presence request must keep times and state');
ck($by[12]['status']==='HADIR'&&$by[12]['inTime2']==='08:00','Sesi 2 only real punch must remain visible');
ck($by[14]['status']==='TIDAK HADIR'&&str_contains($by[14]['reason'],'MENUNGGU'),'Future pending leave must override calendar');
ck($by[15]['status']==='PUBLIC_HOLIDAY','Rejected request must not override public holiday');
$akp=$staff;$akp['kategori']='AKP';
$akpCard=punch_card($akp,'2026-12');$akpBy=[];foreach($akpCard['records'] as $r)$akpBy[$r['day']]=$r;
ck(($akpBy[10]['status']??'')!=='SCHOOL_HOLIDAY','AKP must not inherit school break');
echo "PUNCH_CARD_PRIORITY_OWN_ADMIN_PRINT_OK\\n";
