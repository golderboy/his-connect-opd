<?php
declare(strict_types=1);

const LOGIN_PATH = '/login/api-key';
const SAVE_PATH = '/service-time/save-service-time';
// His_connect expireToken() uses a form POST. The PDF's GET /login/token-expire returned 404.
const EXPIRE_PATH = '/login/expire-token';

// Historical logs contain counts only. Do not reconstruct identities or
// infer individual writes by re-running SQL against a changed database.
function deliveryHistory(string $directory): array
{
    $files = glob($directory.'/send-????-??-??.log') ?: [];
    rsort($files);
    $history = [];
    foreach (array_slice($files,0,30) as $file) {
        $latest = null;
        foreach (file($file,FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $record = json_decode($line,true);
            if (($record['mode'] ?? '') === 'send') $latest = $record;
        }
        if (!$latest || basename($file) !== 'send-'.($latest['day'] ?? '').'.log') continue;
        $rows = 0;
        $reported = 0;
        $hasResponse = false;
        foreach ($latest['api']['save'] ?? [] as $save) {
            if (($save['http'] ?? 0) !== 200 || ($save['status'] ?? '') !== '200') continue;
            $hasResponse = true;
            $rows += (int)($save['rows'] ?? 0);
            $reported += (int)($save['row_status']['missing'] ?? 0);
        }
        $history[] = [
            'day'=>$latest['day'], 'visits'=>$latest['visits'] ?? null,
            'rows'=>$hasResponse ? $rows : null,'missing'=>$hasResponse ? $reported : null,
            'unsent'=>$latest['counts']['unsent'] ?? null,
            'confirmed'=>$latest['counts']['success'] ?? null
        ];
    }
    return $history;
}

// Only called by the confirmed, single-use send action. Never retry a POST.
function mophHttp(array $cfg, string $path, ?string $body, string $token): array
{
    $headers = ['Accept: application/json'];
    if ($token !== '') $headers[] = 'Authorization: Bearer '.$token;
    if ($body !== null) $headers[] = $path === EXPIRE_PATH
        ? 'Content-Type: application/x-www-form-urlencoded'
        : 'Content-Type: application/json';
    if ($path === SAVE_PATH) $headers[] = 'Content-Encoding: gzip';
    $curl = curl_init(rtrim($cfg['NREFER_API_URL'],'/').$path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_ENCODING=>'', CURLOPT_CONNECTTIMEOUT_MS=>6000,
        CURLOPT_TIMEOUT_MS=>(int)$cfg['MOPH_HTTP_TIMEOUT_MS']
    ]);
    if ($body !== null) curl_setopt($curl,CURLOPT_POSTFIELDS,$body);
    $raw = curl_exec($curl);
    $http = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    if ($raw === false) {
        throw new RuntimeException('Transport error',curl_errno($curl));
    }
    $data = json_decode($raw,true,512,JSON_BIGINT_AS_STRING);
    return [$http,is_array($data) ? $data : []];
}

function statusKind(mixed $value): string
{
    if (is_array($value)) $value = $value['code'] ?? null;
    if ($value === true) return 'success';
    if ($value === false) return 'failed';
    $s = is_scalar($value) ? strtolower(trim((string)$value)) : '';
    if (in_array($s,['200','200 ok','201','201 created','204','204 no content',
        'success','successful','ok','true','created','inserted','updated','saved'],true)) return 'success';
    if (in_array($s,['fail','failed','error','false','rejected'],true)
        || preg_match('/^[45][0-9]{2}$/D',$s)) return 'failed';
    return 'unknown';
}

// Keep only short status codes and structural facts. No response bodies,
// messages, patient identifiers, request headers or credentials in the log.
function statusLabel(array $row, array $secrets): string
{
    if (!array_key_exists('status',$row)) return 'missing';
    $s = $row['status'];
    $prefix = '';
    if (is_array($s)) {
        if (!array_key_exists('code',$s)) return 'object';
        $s = $s['code'];
        $prefix = 'code=';
    }
    if (is_bool($s)) return $prefix.($s ? 'true' : 'false');
    if ($s === null) return $prefix.'null';
    if (!is_scalar($s)) return 'nested';
    $s = trim((string)$s);
    if ($s === '') return $prefix.'empty';
    foreach ($secrets as $secret) {
        if ($secret !== '' && str_contains($s,$secret)) return 'redacted';
    }
    return $prefix.(preg_match('/^(?:[0-9]{1,3}(?: [A-Za-z ]{1,18})?|[A-Za-z_-]{1,20})$/D',$s) ? $s : 'other');
}

function responseSummary(int $http, array $reply, string $hospital, array $secrets): array
{
    $rows = [];
    collectRows($reply,$hospital,$rows);
    $codes = [];
    $keys = [];
    foreach ($rows as $row) {
        $label = statusLabel($row,$secrets);
        $codes[$label] = ($codes[$label] ?? 0) + 1;
        foreach (['status','Status','STATUS','statusCode','code','success','message','messag','msg','vn','visit_id','rowno'] as $field) {
            if (array_key_exists($field,$row)) $keys[$field] = true;
        }
    }
    return ['http'=>$http, 'status'=>statusLabel($reply,$secrets),
        'rows'=>count($rows),'row_status'=>$codes,'fields'=>array_keys($keys)];
}

function rowMessage(array $row, array $secrets): string
{
    $msg = $row['message'] ?? $row['messag'] ?? $row['msg'] ?? $row['status']['message'] ?? '';
    if (!is_string($msg)) return '';
    $msg = str_replace(array_filter($secrets),'***',$msg);
    if (preg_match('/bearer|api[_ -]?key|secret|token|password/i',$msg)) return '';
    return mb_substr(trim($msg),0,250);
}

// The endpoint shows result[].result.rows. Only consume identified rows,
// never infer the outcome from array order, auto rowno, or just HTTP 200.
function collectRows(array $node, string $hospital, array &$out, int $depth=0, bool &$consistent=true): void
{
    if ($depth > 8 || (isset($node['hospcode']) && (string)$node['hospcode'] !== $hospital)) {
        $consistent = false;
        return;
    }
    if ((array_key_exists('status',$node) && statusKind($node['status']) !== 'success')
        || !empty($node['error']) || !empty($node['errors'])
        || (isset($node['success']) && statusKind($node['success']) !== 'success')) {
        $consistent = false;
    }
    if (isset($node['rows']) && is_array($node['rows'])) {
        foreach ($node['rows'] as $row) {
            if (is_array($row)) $out[] = $row;
        }
        return;
    }
    foreach ($node as $key=>$value) {
        if (is_array($value) && (is_int($key) || in_array($key,['result','results','data'],true))) {
            collectRows($value,$hospital,$out,$depth+1,$consistent);
        }
    }
}

// A returned identifier tuple acknowledges receipt, not a per-row write status.
// rowno is assigned by MOPH. It must never be used as an input array index.
function acknowledgedRow(array $row, array $visit): bool
{
    if (array_key_exists('status',$row) || ($row['visit_id'] ?? null) !== $visit['visit_id']
        || !is_scalar($row['vn'] ?? null) || (string)$row['vn'] !== (string)$visit['vn']
        || !isset($row['rowno']) || !(is_int($row['rowno']) || is_string($row['rowno']))
        || !ctype_digit((string)$row['rowno'])) return false;
    foreach (['message','messag','msg','error','errors','reason','code','statuscode','success'] as $key) {
        if (isset($row[$key]) && $row[$key] !== '') return false;
    }
    return true;
}

function batchResult(array $batch, int $http, array $reply, array $secrets): array
{
    $visits = json_decode($batch['json'],true,512,JSON_THROW_ON_ERROR)['data'];
    $hospital = $visits[0]['hospcode'];
    $matched = [];
    $rows = [];
    $rejected = in_array($http,[400,401,403,404,405,413,415,422,429],true);
    $okHttp = $http >= 200 && $http < 300;
    $consistent = true;
    if ($okHttp || $rejected) collectRows($reply,$hospital,$rows,0,$consistent);
    $ackAllowed = $http === 200 && in_array($reply['status'] ?? null,[200,'200'],true)
        && $consistent && count($rows) === count($visits);
    foreach ($rows as $row) {
        $row = array_change_key_case($row,CASE_LOWER);
        $id = $row['visit_id'] ?? '';
        $vn = $row['vn'] ?? '';
        if (!is_scalar($vn) || !is_scalar($id)) continue;
        if ((string)$vn === '' && str_starts_with((string)$id,$hospital.'-')) {
            $vn = substr((string)$id,strlen($hospital)+1);
        }
        if ((string)$vn !== '') $matched[(string)$vn][] = $row;
    }
    $out = [];
    foreach ($visits as $v) {
        $vn = $v['vn'];
        $hits = $matched[$vn] ?? [];
        $state = $rejected ? 'failed' : 'unknown';
        $message = $okHttp ? 'ไม่มีผลราย VN ที่ตรงกัน' : 'HTTP '.$http;
        if ($http === 0) $message = 'การเชื่อมต่อขัดข้องหรือหมดเวลา ตรวจสอบปลายทางก่อนส่งซ้ำ';
        if (($rejected || $okHttp) && ($reason = rowMessage($reply,$secrets))) $message .= ' • '.$reason;
        if (count($hits)>1) {
            $state = 'unknown';
            $message = 'ได้รับผลซ้ำสำหรับ VN เดียวกัน';
        } elseif ($hits) {
            $row = $hits[0];
            $state = statusKind($row['status'] ?? null);
            $message = rowMessage($row,$secrets);
            if ($ackAllowed && acknowledgedRow($row,$v)) {
                $state = 'acknowledged';
                $message = 'MOPH คืน VN และ visit_id ตรงกัน • rowno '.$row['rowno'].' • ไม่มีสถานะบันทึกราย VN';
            } elseif ($state === 'unknown') {
                $code = statusLabel($row,$secrets);
                $message = 'HTTP '.$http.' • status='.$code.' • '.($message ?: 'ยังไม่มีหลักฐานยืนยันผลราย VN');
            }
            if ((!empty($row['visit_id']) && $row['visit_id'] !== $v['visit_id'])
                || (isset($row['hospcode']) && (string)$row['hospcode'] !== $hospital)
                || ((!$okHttp || !$consistent) && $state === 'success')) {
                $state = 'unknown';
                $message = 'รหัสอ้างอิงหรือผลตอบกลับขัดแย้งกัน';
            }
        }
        $out[] = compact('vn','state','message');
    }
    return $out;
}

function expireToken(array $cfg, string $token, callable $request): array
{
    return $request($cfg,EXPIRE_PATH,http_build_query(['token'=>$token],'','&'),$token);
}

function sendBatches(array $batches, array $cfg, callable $request, ?callable $reserve=null, ?callable $finish=null): array
{
    if ($request==='mophHttp' && !$reserve) throw new LogicException('Dispatch registry required');
    $out = [];
    $notice = [];
    $token = '';
    $stop = 'ขอ Token ไม่สำเร็จ';
    $attempted = 0;
    $diagnostics = [];
    if (!$batches) return ['rows'=>[], 'notices'=>[], 'attempted'=>0,'diagnostics'=>[]];
    try {
        try {
            $auth = json_encode(['apiKey'=>$cfg['NREFER_APIKEY'],'secretKey'=>$cfg['NREFER_SECRETKEY'],
                'hospcode'=>$cfg['HOSPCODE']],JSON_FLAGS);
            [$http,$reply] = $request($cfg,LOGIN_PATH,$auth,'');
            $diagnostics['login_http'] = $http;
            $candidate = $reply['token'] ?? '';
            if ($http === 200 && statusKind($reply['status'] ?? 200)==='success'
                && is_string($candidate) && preg_match('/^[!-~]+$/D',$candidate)) {
                $token = $candidate;
                $stop = '';
            } else {
                $stop .= ' (HTTP '.$http.') ตรวจสอบสิทธิ์และ API Key';
            }
        } catch (Throwable $e) {
            $diagnostics['login_error'] = (int)$e->getCode();
            $stop .= ' ตรวจสอบการเชื่อมต่อ (รหัส '.$e->getCode().')';
        }
        foreach ($batches as $i=>$batch) {
            if ($stop === '' && $reserve) {
                try {
                    $reserve($batch);
                } catch (Throwable $e) {
                    $stop = 'ระงับชุดที่ '.($i+1).' เพราะพบรายการซ้ำหรือบันทึกทะเบียนไม่ได้';
                }
            }
            if ($stop !== '') {
                $items = [];
                foreach (json_decode($batch['json'],true,512,JSON_THROW_ON_ERROR)['data'] as $visit) {
                    $items[] = ['vn'=>$visit['vn'],'state'=>'unsent','message'=>$stop];
                }
            } else {
                set_time_limit(60);
                $attempted += $batch['visits'];
                $transportError = null;
                try {
                    [$http,$reply] = $request($cfg,SAVE_PATH,gzencode($batch['json'],6),$token);
                } catch (Throwable $e) {
                    $transportError = (int)$e->getCode();
                    $http = 0;
                    $reply = [];
                    $notice[] = 'เชื่อมต่อชุดที่ '.($i+1).' ไม่สำเร็จ (รหัส '.$e->getCode().')';
                }
                $secrets = [$token,$cfg['NREFER_APIKEY'],$cfg['NREFER_SECRETKEY']];
                $summary = responseSummary($http,$reply,$cfg['HOSPCODE'],$secrets);
                if ($transportError !== null) $summary['transport_error'] = $transportError;
                $diagnostics['save'][] = $summary;
                $items = batchResult($batch,$http,$reply,$secrets);
                if ($finish) $finish($batch,$items,$transportError);
                if ($http < 200 || $http >= 300 || in_array('unknown',array_column($items,'state'),true)) {
                    $stop = 'หยุดหลังชุดที่ '.($i+1).' • HTTP '.$http.' • พบผล '.$summary['rows'].' แถวจาก '.$batch['visits'].' VN';
                }
            }
            foreach ($items as $item) $out[] = ['batch'=>$i+1]+$item;
        }
        if ($stop) $notice[] = $stop;
    } finally {
        if ($token !== '') {
            set_time_limit(60);
            try {
                [$http,$reply] = expireToken($cfg,$token,$request);
                $status = $reply['statusCode'] ?? $reply['status'] ?? null;
                $code = statusLabel($status===null ? [] : ['status'=>$status],[$token,$cfg['NREFER_APIKEY'],$cfg['NREFER_SECRETKEY']]);
                $detail = 'HTTP '.$http.' • status='.$code;
                $closed = in_array($http,[200,204],true)
                    && statusKind($status ?? ($http===204 ? 204 : null))==='success'
                    && statusKind($reply['status'] ?? $status ?? $http)==='success'
                    && empty($reply['error']) && empty($reply['errors'])
                    && statusKind($reply['success'] ?? true)!=='failed'
                    && !in_array($reply['success'] ?? true,[0,'0'],true);
                $diagnostics['expire'] = ['http'=>$http,'status'=>$code,'closed'=>$closed];
                if ($http===404) $detail = 'HTTP 404 ไม่พบเส้นทางปิด Token';
            } catch (Throwable $e) {
                $closed = false;
                $diagnostics['expire'] = ['error'=>(int)$e->getCode()];
                $detail = 'รหัสการเชื่อมต่อ '.(int)$e->getCode();
            }
            if (!$closed) $notice[] = 'ยังยืนยันการปิด Token ไม่ได้ ('.$detail.') แยกจากผลบันทึก Visit';
        }
    }
    return ['rows'=>$out,'notices'=>$notice,'attempted'=>$attempted,'diagnostics'=>$diagnostics];
}
