<?php
declare(strict_types=1);
/** No DB/network: imported legacy public holiday + teacher-only term break. */
$GLOBALS['calendar']=[['id'=>1,'startDate'=>'2026-12-05','endDate'=>'2026-12-25','name'=>'Cuti Sekolah']];
$GLOBALS['public']=[];
$GLOBALS['sql']=[];
function rows(string $q,array $a=[]):array {
    if(str_contains($q,'SHOW COLUMNS FROM cuti_umum'))return [['Field'=>'_source_row'],['Field'=>'tarikh']];
    if(str_contains($q,'FROM cuti_sekolah'))return array_values(array_filter($GLOBALS['calendar'],
       static fn($r)=>!$a || ($r['startDate']<=$a[0]&&$r['endDate']>=$a[1])));
    if(str_contains($q,'FROM cuti_umum'))return [];
    throw new RuntimeException('Unexpected SQL '.substr($q,0,80));
}
function one(string $q,array $a=[]):?array {
    if(str_contains($q,'FROM cuti_umum'))return isset($GLOBALS['public'][$a[0]])?['tarikh'=>$a[0]]:null;
    if(str_contains($q,'FROM cuti_sekolah')){
        foreach($GLOBALS['calendar'] as $r){
            if(str_contains($q,'tarikh_mula=? AND tarikh_akhir=?')){
                if($r['startDate']===$a[0] && $r['endDate']===$a[1])return ['id'=>$r['id']];
            }elseif($r['startDate']<=$a[0] && $r['endDate']>=$a[1])return ['id'=>$r['id']];
        }
        return null;
    }
    throw new RuntimeException('Unexpected SELECT');
}
function execute_sql(string $sql,array $a=[]):int {
    $GLOBALS['sql'][]=[$sql,$a];
    if(str_contains($sql,'INSERT INTO cuti_umum')){
        $GLOBALS['public'][$a[0]]=$a[1];
    }elseif(str_contains($sql,'UPDATE cuti_umum')){
        $GLOBALS['public'][$a[3]]=$a[0];
    }
    return 1;
}
function audit_event(string $email,string $verb,string $target,string $detail=''):void {}
function valid_day(string $day):string{return $day;}
require dirname(__DIR__).'/school_holidays.php';
require dirname(__DIR__).'/admin_maintenance.php';
$admin=['emel'=>'admin@example.test'];
admin_add_public_holiday($admin,['date'=>'2026-12-05','name'=>'Cuti Ujian']);
if(!str_contains($GLOBALS['sql'][0][0],'_source_row'))throw new RuntimeException('Legacy MySQL required column not filled');
admin_add_public_holiday($admin,['date'=>'2026-12-05','name'=>'Cuti Diganti']);
if(count($GLOBALS['public'])!==1||$GLOBALS['public']['2026-12-05']!=='Cuti Diganti')
    throw new RuntimeException('Holiday date must update rather than duplicate');
$school=school_holidays_safe('2026-12-05','2026-12-05');
foreach(['PPP','Praktikum'] as $cat)
    if(!school_holiday_for_user(['kategori'=>$cat],'2026-12-05',$school))throw new RuntimeException($cat.' must be on break');
foreach(['AKP','MySTEP'] as $cat)
    if(school_holiday_for_user(['kategori'=>$cat],'2026-12-05',$school))throw new RuntimeException($cat.' must still work');
foreach(['Penolong Kanan Pentadbiran','Penolong Kanan HEM','Penolong Kanan Kokurikulum','Guru Kanan Mata Pelajaran'] as $role)
    if(!school_holiday_for_user(['kategori'=>'Pengurusan','jawatan'=>$role],'2026-12-05',$school))throw new RuntimeException($role.' must be on break');
foreach(['Pengetua','  PENGETUA  ','Pengetua Cemerlang'] as $role)
    if(school_holiday_for_user(['kategori'=>'Pengurusan','jawatan'=>$role],'2026-12-05',$school))throw new RuntimeException($role.' must still work');
if(school_holiday_for_user(['kategori'=>'PPP'],'2026-12-26',$school))throw new RuntimeException('Holiday range leaked');
echo "HOLIDAY_IMPORT_SCHEMA_AND_TEACHER_SCOPE_OK\n";
