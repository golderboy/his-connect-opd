<?php
declare(strict_types=1);
ini_set('display_errors','0');
date_default_timezone_set('Asia/Bangkok');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; object-src 'none'; img-src 'self' data:");
if (!in_array($_SERVER['REMOTE_ADDR'],['::1','127.0.0.1'],true)
    || !preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:[0-9]+)?$/iD',$_SERVER['HTTP_HOST'] ?? '')) {
    http_response_code(403);
    exit;
}
require __DIR__.'/his.php';
if (!is_file(CONFIG_FILE) || !is_file(SOURCE_DIR.'/dispatch.sqlite')) {
    http_response_code(503);
    exit('ไม่พบไฟล์ตั้งค่าหรือทะเบียนส่ง ตรวจสอบการติดตั้งหรือกู้คืนข้อมูลเดิมก่อนใช้งาน');
}
require __DIR__.'/moph.php';
require __DIR__.'/dispatch.php';
if(isset($_GET['config'])){require __DIR__.'/config-page.php';exit;}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $mode = $_POST['mode'] ?? 'preview';
    if (!in_array($mode,['preview','prepare','send'],true)
        || ($_SERVER['HTTP_X_HIS_ACTION'] ?? '') !== $mode) {
        http_response_code(403);
        exit('{"error":"Invalid request"}');
    }
    $day = $_POST['day'] ?? null;
    if (!validDay($day)) {
        http_response_code(422);
        exit('{"error":"กรุณาเลือกวันที่รับบริการที่ถูกต้องและไม่เกินวันนี้"}');
    }
    $start = microtime(true);
    $lock = fopen(SOURCE_DIR.'/preview.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {
        http_response_code(409);
        exit('{"error":"ระบบกำลังทำงาน หรือเปิดไฟล์ล็อกไม่ได้ กรุณาลองใหม่"}');
    }
    $scope = $_POST['scope'] ?? 'first';
    $vn=is_string($_POST['vn']??null)?trim($_POST['vn']):'';
    if (!in_array($scope,['first','pending','one','all','timeout'],true)) {
        http_response_code(422);
        exit('{"error":"Invalid scope"}');
    }
    $log = ['at'=>date(DATE_ATOM),'day'=>$day,'mode'=>$mode,'sent'=>0,'dispatch'=>1,'scope'=>$scope];
    $history = SOURCE_DIR.'/send-'.$day.'.log';
    $started = false;
    try {
        if ($mode !== 'preview') {
            session_name('HIS_SEND');
            session_start(['cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>1,
                'cookie_path'=>'/his_connect_api/']);
            $ticket = $_SESSION['confirm'] ?? [];
            unset($_SESSION['confirm']);
            if ($mode === 'send' && (($ticket['day'] ?? null) !== $day
                || ($ticket['scope'] ?? null) !== $scope
                || $ticket['expires'] < time() || !is_string($_POST['confirm'] ?? null)
                || !hash_equals($ticket['nonce'],$_POST['confirm']))) {
                throw new DomainException('คำยืนยันหมดอายุหรือถูกใช้แล้ว กรุณาตรวจสอบผลเดิมก่อนเริ่มใหม่');
            }
        }
        $download = $mode === 'preview' && ($_POST['download'] ?? '') === '1';
        $registry=new Dispatch(SOURCE_DIR.'/dispatch.sqlite');
        $total=$pending=0;
        $result = prepareDay($day,$mode !== 'preview' || $download,
            function(array $rows) use ($registry,$history,$scope,$mode,$day,$vn,&$total,&$pending) {
                $total=count($rows);
                $remaining=$registry->select($day,$rows,$history);
                $pending=count($remaining);
                if ($scope==='pending') return $remaining;
                if ($scope!=='first') return $registry->retryRows($day,$rows,$scope,$vn);
                if ($mode!=='preview' && ($pending!==$total || is_file($history))) {
                    throw new DomainException('วันนี้มีประวัติแล้ว ระบบป้องกันการส่งซ้ำ กรุณาใช้ปุ่มส่งเฉพาะ VN ที่ยังไม่ได้ส่ง');
                }
                return $rows;
            });
        $result['total']=$total;
        $result['pending']=$pending;
        $result['scope']=$scope;
        $result['mode'] = $mode;
        if ($mode !== 'preview' && $result['visits']) {
            $digest = hash('sha256',hash_file('sha256',CONFIG_FILE).implode('',array_column($result['batches'],'json')));
            $last = is_file($history) ? hash_file('sha256',$history) : '';
            if ($mode === 'prepare') {
                $nonce = bin2hex(random_bytes(24));
                $_SESSION['confirm'] = compact('day','scope','digest','nonce','last') + ['expires'=>time()+300];
                $result['confirm'] = $nonce;
                $result['previous'] = $last !== '';
            } else {
                if ($digest !== $ticket['digest'] || $last !== $ticket['last']) {
                    throw new DomainException('ข้อมูลหรือประวัติการส่งเปลี่ยนหลังยืนยัน กรุณาตรวจสอบอีกครั้ง');
                }
                $cfg = settings(true);
                if (file_put_contents($history,json_encode($log+['event'=>'start']).PHP_EOL,FILE_APPEND|LOCK_EX) === false) {
                    throw new DomainException('บันทึกประวัติไม่ได้ จึงยังไม่ส่งข้อมูล');
                }
                session_write_close();
                $started = true;
                $result['delivery'] = sendBatches($result['batches'],$cfg,'mophHttp',
                    fn($batch)=>$registry->reserve($batch,$scope),[$registry,'finish']);
                $log['api'] = $result['delivery']['diagnostics'];
                $counts = array_replace(array_fill_keys(['success','acknowledged','failed','unknown','unsent'],0),
                    array_count_values(array_column($result['delivery']['rows'],'state')));
                $result['delivery']['counts'] = $counts;
                $log['counts'] = $counts;
                $log['sent'] = $result['sent'] = $counts['success'] + $counts['acknowledged'];
            }
            foreach ($result['batches'] as &$batch) unset($batch['json']);
            unset($batch);
        }
        $result['seconds'] = round(microtime(true)-$start,2);
        $body = json_encode($result,JSON_FLAGS);
        $log += ['visits'=>$result['visits'],'events'=>$result['events'],'batches'=>count($result['batches']),'seconds'=>$result['seconds']];
    } catch (Throwable $e) {
        http_response_code(500);
        $log += ['failure'=>get_class($e),'code'=>$e->getCode()];
        $msg = $e instanceof DomainException ? $e->getMessage() :
            ($e instanceof PDOException ? 'ดึงข้อมูล HOSxP ไม่สำเร็จ ตรวจสอบการเชื่อมต่อและไฟล์ SQL' : 'สร้าง JSON ไม่สำเร็จ ตรวจสอบไฟล์ตั้งค่าและข้อมูลต้นทาง');
        $body = json_encode(['error'=>$started ? 'ผลการส่งไม่ครบ โปรดตรวจสอบปลายทางก่อนส่งซ้ำ' : $msg],JSON_FLAGS);
    } finally {
        if ($started || $mode === 'preview') {
            file_put_contents($started ? $history : SOURCE_DIR.'/preview-'.date('Y-m').'.log',json_encode($log).PHP_EOL,FILE_APPEND|LOCK_EX);
        }
        fclose($lock);
    }
    echo $body;
    exit;
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>HIS Connect | เวลารอคอยผู้ป่วยนอก</title>
  <link rel="icon" href="data:,">
  <link rel="stylesheet" href="app.css?v=10">
  <script src="app.js?v=9" defer></script>
</head>
<body>
<header><div class="wrap bar">
  <strong><span class="mark" aria-hidden="true">✚</span> HIS Connect · HOSxP XE</strong>
  <a class="badge" href="index.php?config">ตั้งค่าโรงพยาบาล</a>
</div></header>
<main class="wrap">
  <h1>ส่งข้อมูลเวลารอคอยผู้ป่วยนอก</h1>
  <p>สำหรับ HOSxP XE เท่านั้น • ทดสอบเพื่อดู JSON ในเครื่อง หรือส่งข้อมูลจาก HOSxP ไป MOPH หลังยืนยัน</p>
  <form id="preview" method="post">
    <div class="controls">
      <label for="day">วันที่รับบริการ
        <input type="date" id="day" name="day" required value="<?=date('Y-m-d',strtotime('yesterday'))?>" max="<?=date('Y-m-d')?>">
      </label>
      <button type="submit" id="test">ทดสอบในเครื่อง</button>
      <button type="button" id="live">ส่งจริงครั้งแรก</button>
      <button type="button" id="pending">ส่งเฉพาะ VN ที่ยังไม่ได้ส่ง</button>
    </div>
    <label class="option"><input type="checkbox" id="onlyPending"> ทดสอบเฉพาะ VN ที่ยังไม่ได้ส่ง</label>
    <label class="option"><input type="checkbox" name="download" value="1"> เตรียม JSON สำหรับดาวน์โหลดเมื่อทดสอบ (มี VN จริง)</label>
    <p class="hint">ระบบกัน VN ที่เคยเริ่มส่งจากเครื่องนี้ไว้ แม้ยังยืนยันผลไม่ได้ ทั้งสองปุ่มส่งจริงจะให้ตรวจยอดก่อนยืนยัน</p>
    <details class="retry"><summary>ส่งซ้ำเฉพาะรายการที่เคยเริ่มส่ง</summary>
      <p>ตรวจข้อมูลที่ MOPH ก่อนยืนยัน เพราะ Timestamp อาจเพิ่มซ้ำ โหมด Timeout ใช้เฉพาะรายการที่ระบุผลราย VN ได้</p>
      <div class="controls">
        <label>VN สำหรับส่งซ้ำหนึ่งรายการ <input id="retryVn" autocomplete="off" maxlength="16"></label>
        <button type="button" id="one">ส่งซ้ำ 1 VN</button>
        <button type="button" id="timeout">ส่งซ้ำเฉพาะ Timeout</button>
        <button type="button" id="all">ส่งซ้ำทั้งหมดที่เคยส่ง</button>
      </div>
    </details>
  </form>
  <div id="status" role="status" aria-live="polite">เลือกวันแล้วกดทดสอบเพื่อดูจำนวน Visit และเวลาแต่ละขั้นตอน</div>
  <section hidden id="results">
    <div class="totals">
      <div>Visit <strong id="visits"></strong></div>
      <div>Timestamp <strong id="events"></strong></div>
      <div>ชุด JSON <strong id="count"></strong></div>
      <div>ตอบรับรวม <strong id="sent">0</strong></div>
    </div>
    <div id="delivery" hidden>
      <h2>ผลการส่งราย VN</h2>
      <p id="ackNote" hidden>ตอบรับตาม VN หมายถึง MOPH คืนรหัสตรงกัน แต่ไม่ได้ระบุผลการบันทึกรายแถว ยอดรวมด้านบนรวมรายการที่ยืนยันสำเร็จด้วย</p>
      <div id="notices"></div>
      <div class="filters">
        <select id="filter" aria-label="กรองตามสถานะ"></select>
        <input id="search" type="search" placeholder="ค้นหา VN" aria-label="ค้นหา VN">
      </div>
      <div class="scroll report"><table>
        <thead><tr><th>ชุด</th><th>VN</th><th>สถานะ</th><th>รายละเอียด</th></tr></thead>
        <tbody id="outcomes"></tbody>
      </table></div>
    </div>
    <h2>จำนวนรายการตามขั้นตอน</h2>
    <div id="stages"></div>
    <h2>ตรวจสอบชุดข้อมูล</h2>
    <div class="scroll"><table>
      <thead><tr><th>ชุด</th><th>Visit</th><th>Timestamp</th><th>JSON</th><th>gzip</th><th id="files" hidden>ดาวน์โหลด</th></tr></thead>
      <tbody id="rows"></tbody>
    </table></div>
    <details><summary>ตัวอย่าง JSON ของ Visit แรก (ปิดบังเลขอ้างอิง)</summary><pre id="sample"></pre></details>
  </section>
  <?php $history = deliveryHistory(SOURCE_DIR); if ($history): ?>
  <details class="history">
    <summary>ประวัติการส่งล่าสุดแยกตามวันที่รับบริการ</summary>
    <p>แสดงรอบล่าสุดของแต่ละวันเมื่อเปิดหน้าเว็บ เฉพาะยอดรวมจาก Log เดิม แถวที่ตอบกลับโดยไม่มีสถานะยังไม่ยืนยันว่าบันทึกสำเร็จ เครื่องหมาย – หมายถึงไม่มีข้อมูล</p>
    <div class="scroll"><table>
      <thead><tr><th>วันที่รับบริการ</th><th>Visit</th><th>แถวตอบกลับ 200</th><th>ไม่มีสถานะรายแถว</th><th>ยืนยันสำเร็จ</th><th>ยังไม่ได้ส่ง</th></tr></thead>
      <tbody>
      <?php foreach ($history as $item): ?>
        <tr><td><?=htmlspecialchars($item['day'],ENT_QUOTES,'UTF-8')?></td>
        <?php foreach (['visits','rows','missing','confirmed','unsent'] as $field): ?>
          <td><?=$item[$field] === null ? '–' : (int)$item[$field]?></td>
        <?php endforeach; ?></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <p>ยอดด้านบนเป็นของรอบล่าสุดเท่านั้น กดทดสอบในเครื่องเพื่อดูจำนวนที่ยังไม่ได้ส่งหลังตรวจทะเบียนกันซ้ำ</p>
  </details>
  <?php endif; ?>
</main>
</body>
</html>
