<?php
if(!defined('CONFIG_FILE'))exit;
session_name('HIS_CONFIG');
session_start(['cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>1]);
$_SESSION['csrf']??=bin2hex(random_bytes(32));
function esc(string $s):string{return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??''))){http_response_code(403);exit;}
    try{
        saveConfig($_POST['cfg']??[],(string)($_POST['version']??''));
        $_SESSION['saved']=true;
        header('Location: index.php?config',true,303);exit;
    } catch(Throwable $e){
        http_response_code(422);
        $error=$e instanceof DomainException?$e->getMessage():'บันทึกไม่ได้ ตรวจสิทธิ์เขียนไฟล์ config.his.inc';
    }
}
try{
    $version=hash_file('sha256',CONFIG_FILE);
    $cfg=json_decode(file_get_contents(CONFIG_FILE),true,512,JSON_THROW_ON_ERROR);
}catch(Throwable $e){http_response_code(500);exit('ตรวจสอบไฟล์ config.his.inc และสิทธิ์อ่านไฟล์');}
$notes=[
'ใช้ | คั่นหลายคำ เช่น smartq|kiosk หากเว้นว่างจะถือว่าลงทะเบียนทั่วไปทั้งหมด คิวห้องยาและการเงินใช้หาเวลาสำรองเมื่อไม่มีเวลาบริการ',
'ใส่ depcode ห้องละหนึ่งรหัส หากว่างจะใช้จุดเดิมหรือแผนกหลัก อย่าใช้เลขห้องภายใน LAB หรือ X-ray แทนรหัสแผนก',
'คั่นหลายรหัสด้วยจุลภาค เช่น 08,09 เฉพาะแผนกไม่ส่งออกจะตัดศูนย์นำหน้าให้ เช่น 009 ตรงกับ 9 ทั้ง Visit และ Timestamp',
'ตรวจรหัสกับตาราง ovstost ในโรงพยาบาล ค่าผลการรักษาใช้แปลงเป็น result_code ตามเอกสาร MOPH',
'รหัสโรงพยาบาลต้องตรงกับ opdconfig เว้นช่องรหัสผ่านว่างเพื่อใช้ค่าเดิม',
'เว้นช่อง Key ว่างเพื่อใช้ค่าเดิม ปลายทางกำหนดไว้สำหรับ MOPH เท่านั้น 1,000 มิลลิวินาที เท่ากับ 1 วินาที'
];
?>
<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ตั้งค่าโรงพยาบาล | HIS Connect</title><link rel="stylesheet" href="app.css?v=10"></head>
<body><header><div class="wrap bar"><strong>HIS Connect · HOSxP XE</strong><a class="badge" href="index.php">กลับหน้าส่งข้อมูล</a></div></header>
<main class="wrap config"><h1>ตั้งค่าโรงพยาบาล</h1>
<p>ใช้ร่วมกันทั้ง opd_visit และ opd_visit_timestamp วันที่รับบริการยังเลือกเองในหน้าส่งข้อมูล</p>
<?php if($error): ?><p role="alert" class="failed"><?=esc($error)?> • ยังไม่ได้บันทึก</p>
<?php elseif(!empty($_SESSION['saved'])): unset($_SESSION['saved']); ?><p class="ok" role="status">บันทึกแล้ว • กลับหน้าส่งข้อมูลและทดสอบในเครื่องก่อนส่งจริง</p><?php endif; ?>
<form method="post" action="index.php?config" autocomplete="off">
<input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
<input type="hidden" name="version" value="<?=esc($version)?>">
<?php $i=0;foreach(FIELDS as $heading=>$fields): ?>
<fieldset><legend><?=++$i?>. <?=esc($heading)?></legend><p><?=esc($notes[$i-1])?></p><div class="cfg-grid">
<?php foreach($fields as $k=>$label):
$secret=in_array($k,PRIVATE_KEYS,true);
$value=$secret?'':($error && is_string($_POST['cfg'][$k]??null)?$_POST['cfg'][$k]:$cfg[$k]);
$toggle=in_array($k,['HIS_DB_ENCRYPT','include_ekg'],true);
?>
<label class="<?=in_array($k,['exclude_deps','NREFER_API_URL','kiosk_regex'],true)?'wide':''?>"><?=esc($label)?>
<?php if($toggle): $on=filter_var($value,FILTER_VALIDATE_BOOLEAN); ?>
<select name="cfg[<?=$k?>]"><option value="<?=$k==='include_ekg'?'1':'true'?>" <?=$on?'selected':''?>>เปิด</option><option value="<?=$k==='include_ekg'?'0':'false'?>" <?=$on?'':'selected'?>>ปิด</option></select>
<?php else: ?>
<input name="cfg[<?=$k?>]" value="<?=esc($value)?>" type="<?=$secret?'password':(isset(LIMITS[$k])?'number':'text')?>"
<?=$secret?'placeholder="เว้นว่างเพื่อใช้ค่าเดิม" autocomplete="new-password"':''?>
<?=isset(LIMITS[$k])?'required min="'.LIMITS[$k][0].'" max="'.LIMITS[$k][1].'"':''?>
<?=in_array($k,['NREFER_API_URL','HIS_DB_CHARSET'],true)?'readonly':''?>>
<?php endif; ?></label>
<?php endforeach;?></div></fieldset>
<?php endforeach; ?>
<div class="cfg-actions"><a href="index.php">กลับโดยไม่บันทึก</a><button type="submit">บันทึกการตั้งค่า</button></div></form></main></body></html>
