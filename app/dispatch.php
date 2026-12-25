<?php
declare(strict_types=1);

// Outside the document root. Never create an empty replacement at runtime.
final class Dispatch
{
    private PDO $db;
    private string $key;
    public function __construct(string $path, bool $create=false)
    {
        if (!$create && !is_file($path)) throw new DomainException('ไม่พบทะเบียนกันส่งซ้ำ จึงระงับการส่ง');
        $this->db = new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA synchronous=FULL');
        if ($create) {
            $this->db->exec('CREATE TABLE config (secret TEXT NOT NULL);
                CREATE TABLE attempts (id TEXT PRIMARY KEY, day TEXT NOT NULL, state TEXT NOT NULL);
                CREATE TABLE legacy (day TEXT PRIMARY KEY, bytes INTEGER, digest TEXT);
                CREATE TABLE pending (id TEXT PRIMARY KEY, day TEXT NOT NULL)');
            $this->db->prepare('INSERT INTO config VALUES (?)')->execute([bin2hex(random_bytes(32))]);
        }
        $this->key=(string)$this->db->query('SELECT secret FROM config')->fetchColumn();
        if (strlen($this->key)!==64) throw new DomainException('ทะเบียนกันส่งซ้ำไม่สมบูรณ์');
        $this->db->exec("CREATE TABLE IF NOT EXISTS delivery_runs (
            seq INTEGER PRIMARY KEY, id TEXT NOT NULL, day TEXT NOT NULL, scope TEXT NOT NULL,
            state TEXT NOT NULL, started TEXT DEFAULT CURRENT_TIMESTAMP);
            CREATE INDEX IF NOT EXISTS delivery_by_visit ON delivery_runs(id,seq)");
    }
    private function id(string $visitId): string
    {
        return hash_hmac('sha256',$visitId,$this->key);
    }
    public function import(string $day,string $history,array $blocked,array $remaining): void
    {
        if (PHP_SAPI !== 'cli') throw new LogicException();
        $this->db->beginTransaction();
        $this->db->prepare('INSERT INTO legacy VALUES (?,?,?)')->execute([$day,strlen($history),hash('sha256',$history)]);
        $insert=$this->db->prepare("INSERT INTO attempts VALUES (?,?,'legacy')");
        foreach ($blocked as $row) $insert->execute([$this->id($row['visit_id']),$day]);
        $insert=$this->db->prepare('INSERT INTO pending VALUES (?,?)');
        foreach ($remaining as $row) $insert->execute([$this->id($row['visit_id']),$day]);
        $this->db->commit();
    }
    public function select(string $day,array $rows,string $history): array
    {
        $query=$this->db->prepare('SELECT * FROM legacy WHERE day=?');
        $query->execute([$day]);
        $legacy=$query->fetch(PDO::FETCH_ASSOC);
        $log=is_file($history)?file_get_contents($history):'';
        if ($log===false || ($legacy && hash('sha256',substr($log,0,$legacy['bytes']))!==$legacy['digest'])) {
            throw new DomainException('ประวัติการส่งเดิมไม่ตรงกับทะเบียน จึงหยุดเพื่อป้องกันการส่งซ้ำ');
        }
        $later=substr($log,$legacy['bytes']??0);
        foreach (explode("\n",trim($later)) as $line) {
            if ($line==='') continue;
            $entry=json_decode($line,true);
            if (($entry['dispatch']??null)!==1) throw new DomainException('พบประวัติที่ยังตรวจราย VN ไม่ได้ จึงระงับการส่ง');
        }
        $attempted=$this->db->prepare('SELECT 1 FROM attempts WHERE id=?');
        $pending=$this->db->prepare('SELECT 1 FROM pending WHERE id=? AND day=?');
        $selected=[];
        foreach ($rows as $row) {
            $id=$this->id($row['visit_id']);
            $attempted->execute([$id]);
            if ($attempted->fetchColumn()) continue;
            if ($legacy) {
                $pending->execute([$id,$day]);
                if (!$pending->fetchColumn()) continue;
            }
            $selected[]=$row;
        }
        return $selected;
    }
    // Commit before handing the request to cURL. A timeout or crash must
    // never put uncertain visits back into the unsent pool.
    public function retryRows(string $day,array $rows,string $scope,string $vn=''): array
    {
        if (!in_array($scope,['one','timeout','all'],true)) throw new DomainException('โหมดส่งซ้ำไม่ถูกต้อง');
        $q=$this->db->prepare('SELECT (SELECT state FROM delivery_runs r WHERE r.id=a.id ORDER BY seq DESC LIMIT 1) AS latest FROM attempts a WHERE a.day=? AND a.id=?');
        $out=[];
        foreach ($rows as $r) {
            if ($scope==='one' && (string)$r['vn']!==$vn) continue;
            $q->execute([$day,$this->id($r['visit_id'])]);
            $record=$q->fetch(PDO::FETCH_ASSOC);
            if (!$record) continue;
            if ($scope==='timeout' && $record['latest']!=='timeout') continue;
            $out[]=$r;
        }
        if ($scope==='one' && count($out)!==1) throw new DomainException('กรุณาระบุ VN ที่มีประวัติส่งในวันที่เลือกเพียงหนึ่งรายการ');
        return $out;
    }
    public function reserve(array $batch,string $scope='first'): void
    {
        $this->db->beginTransaction();
        try {
            $stmt=$this->db->prepare("INSERT INTO attempts VALUES (?,?,'attempted')");
            $check=$this->db->prepare('SELECT 1 FROM attempts WHERE id=? AND day=?');
            $log=$this->db->prepare("INSERT INTO delivery_runs(id,day,scope,state) VALUES (?,?,?,'unknown')");
            $rows=json_decode($batch['json'],true,512,JSON_THROW_ON_ERROR)['data'];
            if (!in_array($scope,['first','pending'],true) &&
                $this->retryRows($rows[0]['visit_date'],$rows,$scope,(string)$rows[0]['vn'])!==$rows) throw new LogicException();
            foreach ($rows as $row) {
                $args=[$this->id($row['visit_id']),$row['visit_date']];
                if (in_array($scope,['first','pending'],true)) $stmt->execute($args);
                else {
                    $check->execute($args);
                    if (!$check->fetchColumn()) throw new LogicException();
                }
                $log->execute([...$args,$scope]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw new DomainException('ไม่สามารถจองชุดส่งได้ พบรายการซ้ำหรือทะเบียนไม่พร้อม');
        }
    }
    public function finish(array $batch,array $items,?int $error): void
    {
        $this->db->beginTransaction();
        try {
            $update=$this->db->prepare('UPDATE delivery_runs SET state=? WHERE seq=(SELECT MAX(seq) FROM delivery_runs WHERE id=?)');
            foreach (json_decode($batch['json'],true,512,JSON_THROW_ON_ERROR)['data'] as $i=>$row) {
                if ($items[$i]['vn']!==$row['vn']) throw new LogicException();
                $update->execute([$error===28?'timeout':$items[$i]['state'],$this->id($row['visit_id'])]);
                if ($update->rowCount()!==1) throw new LogicException();
            }
            $this->db->commit();
        } catch(Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
