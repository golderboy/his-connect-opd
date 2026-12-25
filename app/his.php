<?php
declare(strict_types=1);

define('SOURCE_DIR', dirname(__DIR__, 2).'/his-connect-data');
const MAX_BATCH = 100;
const MAX_BYTES = 4194304;
const STAGES = ['SCR','PE','LAB','XRAY','CONS','DRUG','CASH'];
const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

function validDay(mixed $date): bool
{
    return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
        && checkdate((int)substr($date,5,2), (int)substr($date,8,2), (int)substr($date,0,4))
        && $date <= date('Y-m-d');
}

require_once __DIR__.'/config.php';

function readDay(string $day, array $cfg): array
{
    $options = [
        PDO::ATTR_TIMEOUT => 6, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false
    ];
    $tls = filter_var($cfg['HIS_DB_ENCRYPT'],FILTER_VALIDATE_BOOLEAN);
    if ($tls) {
        // Local MariaDB uses a private certificate. Install its CA to verify the server.
        $ca = SOURCE_DIR.'/his-db-ca.pem';
        $options[PDO::MYSQL_ATTR_SSL_CA] = is_file($ca) ? $ca : ini_get('openssl.cafile');
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = is_file($ca);
    }
    $db = new PDO("mysql:host={$cfg['HIS_DB_HOST']};port={$cfg['HIS_DB_PORT']};dbname={$cfg['HIS_DB_NAME']};charset=utf8mb4",
        $cfg['HIS_DB_USER'],$cfg['HIS_DB_PASSWORD'],$options);
    if ($tls && !$db->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetchColumn(1)) {
        throw new DomainException('ไม่สามารถเชื่อมต่อ HOSxP แบบเข้ารหัสได้');
    }
    $db->exec('SET SESSION max_statement_time=10, lock_wait_timeout=3');
    $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    $rows = [];
    try {
        $columns=['DATE(?) AS visit_day'];
        $args=[$day];
        foreach(array_slice(FIELDS,0,4) as $section)foreach($section as $key=>$label){
            $columns[]="? AS $key";
            $args[]=$cfg[$key];
        }
        $common='WITH params AS (SELECT '.implode(',',$columns).'), '.file_get_contents(__DIR__.'/visit.sql');
        foreach (['SELECT v.* FROM eligible v JOIN (SELECT DISTINCT vn FROM valid_events) matched ON matched.vn=v.vn ORDER BY v.vn',
                  'SELECT * FROM valid_events ORDER BY vn,time_start,time_end,stage_code'] as $tail) {
            $stmt=$db->prepare($common.$tail);
            $stmt->execute($args);
            $rows[] = $stmt->fetchAll();
        }
    } finally {
        $db->exec('ROLLBACK');
    }
    return $rows;
}

function combineDay(array $visits,array $events,string $day,string $hospital,int $min=5,int $max=480): array
{
    $indexed = [];
    $mismatch = 'ข้อมูลสองตารางไม่ตรงกัน กรุณาดึงข้อมูลวันเดิมอีกครั้ง';
    foreach ($visits as $visit) {
        $vn = (string)$visit['vn'];
        $start = strtotime((string)$visit['time_regis']);
        $end = strtotime((string)$visit['time_finished']);
        if ($vn === '' || isset($indexed[$vn]) || $visit['visit_id'] !== $hospital.'-'.$vn
            || $visit['hospcode'] !== $hospital || $visit['visit_date'] !== $day
            || !$start || !$end || $end-$start < $min*60 || $end-$start > $max*60
            || !$visit['clinic_code'] || !$visit['clinic_type'] || !$visit['triage_level'] || !$visit['service_type']) {
            throw new DomainException('พบ Visit ซ้ำ ข้อมูลไม่ครบ หรือไม่ตรงกับวันและโรงพยาบาลที่เลือก');
        }
        $visit['opd_visit_timestamp'] = [];
        $indexed[$vn] = $visit;
    }
    foreach ($events as $event) {
        $vn = $event['vn'];
        if (!isset($indexed[$vn]) || $indexed[$vn]['visit_id'] !== $event['visit_id']
            || !in_array($event['stage_code'],STAGES,true) || !$event['clinic_code'] || !$event['clinic_type']
            || !$event['time_start'] || !$event['time_end']
            || $event['time_start'] < $indexed[$vn]['time_regis']
            || $event['time_end'] < $event['time_start']
            || $event['time_end'] > $indexed[$vn]['time_finished']) {
            throw new DomainException($mismatch);
        }
        // The nested endpoint example identifies the parent by VN, not a second visit_id.
        unset($event['visit_id']);
        $indexed[$vn]['opd_visit_timestamp'][] = $event;
    }
    foreach ($indexed as $row) {
        if (!$row['opd_visit_timestamp']) {
            throw new DomainException($mismatch);
        }
    }
    return array_values($indexed);
}

function batches(array $rows,int $limit=MAX_BATCH,int $bytes=MAX_BYTES): Generator
{
    $prefix = '{"data":[';
    $suffix = ']}';
    $overhead = strlen($prefix.$suffix);
    $size = $overhead;
    $parts = [];
    foreach ($rows as $row) {
        $part = json_encode($row,JSON_FLAGS);
        $len = strlen($part);
        if ($len + $overhead > $bytes) {
            throw new DomainException('ข้อมูล Visit เดียวเกินขนาดที่ตั้งไว้ ไม่สามารถแบ่งชุดได้');
        }
        if (count($parts) >= $limit || $size + $len + (int)(bool)$parts > $bytes) {
            yield $prefix.implode(',',$parts).$suffix;
            $parts = [];
            $size = $overhead;
        }
        $size += $len + (int)(bool)$parts;
        $parts[] = $part;
    }
    if ($parts) {
        yield $prefix.implode(',',$parts).$suffix;
    }
}

function maskedExample(array $row): array
{
    $row['visit_id'] = $row['hospcode'].'-********';
    $row['vn'] = '********';
    $row['prescription_no'] = $row['detail'] = null;
    foreach ($row['opd_visit_timestamp'] as &$event) {
        $event['vn'] = '********';
        $event['reference_code'] = $event['reference_code'] === null ? null : '********';
        $event['detail'] = null;
    }
    return ['data'=>[$row]];
}

function prepareDay(string $day, bool $download, ?callable $filter=null): array
{
    $cfg = settings();
    [$visits,$events] = readDay($day,$cfg);
    $rows = combineDay($visits,$events,$day,$cfg['HOSPCODE'],(int)$cfg['min_minutes'],(int)$cfg['max_minutes']);
    if ($filter) {
        $rows = $filter($rows);
        $events = array_merge(...array_column($rows,'opd_visit_timestamp'));
    }
    $result = [
        'day'=>$day,'visits'=>count($rows),'events'=>count($events),
        'stages'=>array_replace(array_fill_keys(STAGES,0),array_count_values(array_column($events,'stage_code'))),
        'example'=>$rows ? maskedExample($rows[0]) : null,'batches'=>[], 'sent'=>0
    ];
    $offset = 0;
    foreach (batches($rows,(int)$cfg['batch_size'],(int)$cfg['batch_bytes']) as $json) {
        $decoded = json_decode($json,true,512,JSON_THROW_ON_ERROR)['data'];
        $gzip = gzencode($json,6);
        if ($decoded !== array_slice($rows,$offset,count($decoded)) || !$gzip || gzdecode($gzip) !== $json) {
            throw new DomainException('ตรวจสอบ JSON หรือ gzip ไม่ผ่าน');
        }
        $offset += count($decoded);
        $info = ['visits'=>count($decoded),'events'=>array_sum(array_map('count',array_column($decoded,'opd_visit_timestamp'))),
            'bytes'=>strlen($json),'gzip'=>strlen($gzip)];
        if ($download) {
            $info['json'] = $json;
        }
        $result['batches'][] = $info;
    }
    if ($offset !== count($rows)) {
        throw new DomainException('จำนวน Visit หลังแบ่งชุดไม่ตรงกัน');
    }
    return $result;
}
