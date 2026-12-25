<?php
declare(strict_types=1);
const CONFIG_FILE=SOURCE_DIR.'/config.his.inc';
const PRIVATE_KEYS=['HIS_DB_PASSWORD','NREFER_APIKEY','NREFER_SECRETKEY'];
const FIELDS=[
 'ลงทะเบียนและคิว'=>[
 'kiosk_regex'=>'ข้อความใน ovst.staff ที่ใช้ระบุตู้ Kiosk (REGEXP)',
 'drug_queue'=>'คิวห้องยา','cash_queue'=>'คิวการเงิน','home_queue'=>'คิวกลับบ้าน','home_name'=>'ชื่อจุดกลับบ้านใน kskdepartment'],
 'รหัสแผนกที่ส่งออก'=>[
 'drug_dep'=>'ห้องยา DRUG','lab_dep'=>'ห้อง LAB','xray_dep'=>'ห้อง X-ray','include_ekg'=>'รวม EKG ใน XRAY'],
 'คัดกรองและจัดประเภท'=>[
 'exclude_deps'=>'แผนกไม่ส่งออก (ตัดศูนย์นำหน้า)','exclude_ovstist'=>'ประเภทการมาไม่ส่งออก (ovstist)',
 'er_deps'=>'แผนกฉุกเฉิน E','other_deps'=>'แผนกนอกเวลา O',
 'tele_dep'=>'แผนก Telemedicine','tele_type'=>'ประเภทการมา Telemedicine','appointment_types'=>'ประเภทการมาตามนัด','other_type'=>'ประเภทการมาอื่น ๆ (99)',
 'min_minutes'=>'เวลาขั้นต่ำ (นาที)','max_minutes'=>'เวลาสูงสุด (นาที)'],
 'รหัสสถานะ ovstost'=>['cancel_code'=>'ยกเลิก Visit','er_code'=>'ฉุกเฉิน','finish_code'=>'จบบริการ / กลับบ้าน','result4'=>'ผลการรักษา 4','result5'=>'ผลการรักษา 5','result6'=>'ผลการรักษา 6','result7'=>'ผลการรักษา 7','result8'=>'ผลการรักษา 8'],
 'โรงพยาบาลและฐานข้อมูล HOSxP'=>[
 'HOSPCODE'=>'รหัสโรงพยาบาล','HIS_DB_HOST'=>'เซิร์ฟเวอร์','HIS_DB_PORT'=>'พอร์ต','HIS_DB_NAME'=>'ฐานข้อมูล','HIS_DB_USER'=>'ผู้ใช้','HIS_DB_PASSWORD'=>'รหัสผ่าน','HIS_DB_CHARSET'=>'ชุดอักขระ','HIS_DB_ENCRYPT'=>'เชื่อมต่อด้วย TLS'],
 'การส่งรายวันไป MOPH'=>[
 'NREFER_API_URL'=>'ปลายทาง MOPH','NREFER_APIKEY'=>'API Key','NREFER_SECRETKEY'=>'Secret Key','MOPH_HTTP_TIMEOUT_MS'=>'เวลารอ API (มิลลิวินาที)','batch_size'=>'Visit ต่อชุด (1–100)','batch_bytes'=>'ขนาด JSON ต่อชุด (ไบต์)']
];
const LIMITS=['HIS_DB_PORT'=>[1,65535],'min_minutes'=>[0,1440],'max_minutes'=>[1,1440],'batch_size'=>[1,100],'batch_bytes'=>[1024,4194304],'MOPH_HTTP_TIMEOUT_MS'=>[1000,120000]];
function validateConfig(array $c):array {
    $out=[];
    foreach(FIELDS as $group) foreach($group as $k=>$label){
        if(!isset($c[$k]) || !is_string($c[$k]))throw new DomainException("ตรวจสอบ $label");
        $v=in_array($k,PRIVATE_KEYS,true)?$c[$k]:trim($c[$k]);
        if(isset(FIELDS['รหัสสถานะ ovstost'][$k]) && !preg_match('/^[a-zA-Z0-9_-]{1,10}$/D',$v))throw new DomainException("ตรวจสอบรหัส $label");
        if(isset(LIMITS[$k])){
            [$lo,$hi]=LIMITS[$k];
            if(!ctype_digit($v)||(int)$v<$lo||(int)$v>$hi)throw new DomainException("$label ต้องอยู่ระหว่าง $lo ถึง $hi");
        }
        if(in_array($k,['exclude_deps','exclude_ovstist','er_deps','other_deps','appointment_types'],true)){
            $codes=[];
            foreach(explode(',',$v) as $code){
                $code=trim($code);
                if($code==='')continue;
                if(!preg_match('/^[a-zA-Z0-9_-]{1,10}$/D',$code))throw new DomainException("ตรวจสอบรหัสใน $label");
                $codes[]=$k==='exclude_deps'?ltrim($code,'0'):$code;
            }
            $v=implode(',',array_unique($codes));
        }
        if(in_array($k,['drug_queue','cash_queue','home_queue','drug_dep','lab_dep','xray_dep','tele_dep','tele_type','other_type'],true)
           && !preg_match('/^[a-zA-Z0-9_-]{0,10}$/D',$v))throw new DomainException("$label ระบุรหัสเดียว");
        if(in_array($k,['HOSPCODE','HIS_DB_HOST','HIS_DB_NAME','HIS_DB_USER','NREFER_APIKEY','NREFER_SECRETKEY'],true)&&$v==='')throw new DomainException("กรุณาระบุ $label");
        $out[$k]=$v;
    }
    if($out['min_minutes']>$out['max_minutes'])throw new DomainException('เวลาขั้นต่ำเกินเวลาสูงสุด');
    if($out['drug_queue']!=='' && $out['drug_queue']===$out['cash_queue'])throw new DomainException('คิวห้องยาและการเงินต้องต่างกัน');
    if(!preg_match('/^[a-zA-Z0-9.:_-]+$/D',$out['HIS_DB_HOST']) || !preg_match('/^[a-zA-Z0-9_-]+$/D',$out['HIS_DB_NAME'])
       || !preg_match('/^[0-9]{1,9}$/D',$out['HOSPCODE']))throw new DomainException('ตรวจสอบชื่อฐานข้อมูล เซิร์ฟเวอร์ และรหัสโรงพยาบาล');
    if($out['HIS_DB_CHARSET']!=='utf8mb4'||!in_array(strtolower($out['HIS_DB_ENCRYPT']),['true','false','0','1'],true)
       || !in_array($out['include_ekg'],['0','1'],true)||rtrim($out['NREFER_API_URL'],'/')!=='https://nrefer.moph.go.th/api/his')throw new DomainException('รูปแบบการเชื่อมต่อหรือปลายทางไม่ถูกต้อง');
    if(strlen($out['kiosk_regex'])>200 || @preg_match('~'.str_replace('~','\\~',$out['kiosk_regex']).'~u','')===false)throw new DomainException('ตรวจรูปแบบ REGEXP ของ Kiosk');
    return $out;
}
function settings(bool $live=false):array {
    $c=validateConfig(json_decode(file_get_contents(CONFIG_FILE),true,512,JSON_THROW_ON_ERROR));
    if(!$live)unset($c['NREFER_APIKEY'],$c['NREFER_SECRETKEY']);
    return $c;
}
function saveConfig(array $input,string $version):void {
    $lock=fopen(SOURCE_DIR.'/preview.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new DomainException('กำลังประมวลผล โปรดลองใหม่');
    try {
        if(!hash_equals(hash_file('sha256',CONFIG_FILE),$version))throw new DomainException('ค่ามีการเปลี่ยนแปลง กรุณาเปิดหน้าใหม่');
        $current=json_decode(file_get_contents(CONFIG_FILE),true,512,JSON_THROW_ON_ERROR);
        foreach(PRIVATE_KEYS as $k)if(($input[$k]??'')==='')$input[$k]=$current[$k];
        $json=json_encode(validateConfig($input),JSON_FLAGS|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
        $tmp=tempnam(SOURCE_DIR,'cfg');
        if(!$tmp||file_put_contents($tmp,$json)!==strlen($json)||!rename($tmp,CONFIG_FILE))throw new RuntimeException();
    } finally {
        if(!empty($tmp)&&is_file($tmp))unlink($tmp);
        fclose($lock);
    }
}
