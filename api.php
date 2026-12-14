<?php
/* Punto Hispano · Fichaje — API compartida (PHP + MySQL).
   Las claves (base de datos, secreto, contraseña del panel) NO están aquí:
   se leen de fichaje-config.php, fuera de la carpeta pública. */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
date_default_timezone_set('Europe/Zurich');

function out($d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $m, int $code = 400): void { out(['error' => $m], $code); }

$cfg = null;
foreach ([1, 2, 3, 4] as $up) { $f = dirname(__DIR__, $up) . '/fichaje-config.php'; if (is_file($f)) { $cfg = require $f; break; } }
if (!is_array($cfg)) fail('Falta la configuración del servidor', 500);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Método no permitido', 405);
$in = json_decode(file_get_contents('php://input') ?: '{}', true);
if (!is_array($in)) fail('Petición no válida');
$a = (string)($in['a'] ?? '');

try {
  $db = new PDO('mysql:host=127.0.0.1;port=3306;dbname=' . $cfg['db_name'] . ';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (Throwable $e) { fail('No se pudo conectar con la base de datos', 500); }

/* ---------- tablas (se crean solas la primera vez) ---------- */
$db->exec("CREATE TABLE IF NOT EXISTS emps (
  n INT PRIMARY KEY, name VARCHAR(80) NOT NULL, role VARCHAR(80) NOT NULL DEFAULT '', dept VARCHAR(60) NOT NULL DEFAULT '',
  dept2 VARCHAR(60) NOT NULL DEFAULT '', pin_hash VARCHAR(255) NOT NULL, pin_ver INT NOT NULL DEFAULT 1, hours INT NOT NULL DEFAULT 45,
  remote TINYINT NOT NULL DEFAULT 0, active TINYINT NOT NULL DEFAULT 1, fails INT NOT NULL DEFAULT 0, lock_until BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE IF NOT EXISTS punches (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, emp INT NOT NULL, type VARCHAR(5) NOT NULL, ts BIGINT NOT NULL, loc VARCHAR(10) NOT NULL,
  orig VARCHAR(10) NOT NULL DEFAULT 'ordenador', corr TEXT NULL, created BIGINT NOT NULL, KEY emp_ts (emp, ts), KEY ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE IF NOT EXISTS kv (k VARCHAR(40) PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

if ((int)$db->query('SELECT COUNT(*) FROM emps')->fetchColumn() === 0) {
  $h = password_hash('1234', PASSWORD_DEFAULT);
  $st = $db->prepare('INSERT INTO emps (n,name,role,dept,dept2,pin_hash,hours,remote) VALUES (?,?,?,?,?,?,?,?)');
  foreach ([[1,'Aleu','Comercial','Inmobiliaria','',45,0],[2,'Mar','Responsable','Gestoría y asesoría','',45,0],
            [3,'Silvia','Gestora','Gestoría y asesoría','',45,0],[4,'María','Coordinación y Marketing','Cursos de alemán','Marketing',45,0],
            [5,'Yonathan','Responsable','Soluciones digitales','',45,1],[6,'Iker','Responsable','Taller','',45,0],
            [7,'Santiago','Empleado','Oficina','',45,0]] as $e)
    $st->execute([$e[0],$e[1],$e[2],$e[3],$e[4],$h,$e[5],$e[6]]);
}

/* ---------- utilidades ---------- */
function nowMs(): int { return (int)round(microtime(true) * 1000); }
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function sign(array $p): string { global $cfg; $b = b64u(json_encode($p)); return $b . '.' . b64u(hash_hmac('sha256', $b, $cfg['secret'], true)); }
function verify(string $t): ?array { global $cfg;
  $x = explode('.', $t); if (count($x) !== 2) return null;
  if (!hash_equals(b64u(hash_hmac('sha256', $x[0], $cfg['secret'], true)), $x[1])) return null;
  $p = json_decode(base64_decode(strtr($x[0], '-_', '+/')), true);
  return (is_array($p) && ($p['exp'] ?? 0) > time()) ? $p : null; }
function kvGet(string $k, $def = null) { global $db; $s = $db->prepare('SELECT v FROM kv WHERE k=?'); $s->execute([$k]); $v = $s->fetchColumn(); return $v === false ? $def : $v; }
function kvSet(string $k, string $v): void { global $db; $db->prepare('REPLACE INTO kv (k,v) VALUES (?,?)')->execute([$k, $v]); }
function pubEmp(array $e): array { return ['n'=>(int)$e['n'],'name'=>$e['name'],'role'=>$e['role'],'dept'=>$e['dept'],'dept2'=>$e['dept2'],
  'hours'=>(int)$e['hours'],'remote'=>(bool)$e['remote'],'active'=>(bool)$e['active']]; }
function pubPunch(array $p): array { return ['id'=>(int)$p['id'],'emp'=>(int)$p['emp'],'type'=>$p['type'],'ts'=>(int)$p['ts'],'loc'=>$p['loc'],
  'orig'=>$p['orig'],'corr'=>$p['corr'] ? json_decode($p['corr'], true) : []]; }
function getEmp(int $n): ?array { global $db; $s = $db->prepare('SELECT * FROM emps WHERE n=?'); $s->execute([$n]); $e = $s->fetch(); return $e ?: null; }
function dayStartMs(int $ms): int { $d = new DateTime('@' . intdiv($ms, 1000)); $d->setTimezone(new DateTimeZone('Europe/Zurich')); $d->setTime(0, 0); return $d->getTimestamp() * 1000; }
const TYPES = ['IN', 'PAUSE', 'BACK', 'OUT'];
const LOCS = ['oficina', 'taller', 'remoto'];

function meData(array $e): array { global $db;
  $s = $db->prepare('SELECT * FROM punches WHERE emp=? AND ts>=? ORDER BY ts');
  $s->execute([(int)$e['n'], nowMs() - 70 * 86400000]);
  return ['me' => pubEmp($e), 'punches' => array_map('pubPunch', $s->fetchAll())]; }
function allData(): array { global $db, $in;
  $since = max(0, (int)($in['since'] ?? 0)) ?: nowMs() - 400 * 86400000;
  $s = $db->prepare('SELECT * FROM punches WHERE ts>=? ORDER BY ts'); $s->execute([$since]);
  return ['emps' => array_map('pubEmp', $db->query('SELECT * FROM emps ORDER BY n')->fetchAll()),
          'punches' => array_map('pubPunch', $s->fetchAll()), 'since' => $since, 'now' => nowMs()]; }
function needEmp(): array { global $in;
  $p = verify((string)($in['token'] ?? '')); if (!$p || ($p['r'] ?? '') !== 'e') fail('Sesión caducada, vuelve a entrar', 401);
  $e = getEmp((int)$p['n']); if (!$e || !$e['active'] || (int)$e['pin_ver'] !== (int)$p['v']) fail('Sesión caducada, vuelve a entrar', 401);
  return $e; }
function needAdmin(): void { global $in;
  $p = verify((string)($in['token'] ?? '')); if (!$p || ($p['r'] ?? '') !== 'a' || (int)$p['v'] !== (int)kvGet('admin_ver', '1')) fail('Sesión del panel caducada', 401); }
function adminHash(): string { global $cfg; return (string)kvGet('admin_hash', $cfg['admin_hash']); }

/* ---------- acciones ---------- */
switch ($a) {
case 'login': {
  $n = (int)($in['n'] ?? 0); $e = getEmp($n);
  if (!$e) fail('Ese número de empleado no existe');
  if (!$e['active']) fail('Este usuario está dado de baja');
  if ((int)$e['lock_until'] > time()) fail('Demasiados intentos. Prueba de nuevo en unos minutos');
  if (!password_verify((string)($in['pin'] ?? ''), $e['pin_hash'])) {
    $f = (int)$e['fails'] + 1;
    $db->prepare('UPDATE emps SET fails=?, lock_until=? WHERE n=?')->execute([$f >= 5 ? 0 : $f, $f >= 5 ? time() + 900 : 0, $n]);
    fail($f >= 5 ? 'Demasiados intentos. Prueba de nuevo en 15 minutos' : 'PIN incorrecto'); }
  $db->prepare('UPDATE emps SET fails=0, lock_until=0 WHERE n=?')->execute([$n]);
  out(['token' => sign(['r' => 'e', 'n' => $n, 'v' => (int)$e['pin_ver'], 'exp' => time() + 30 * 86400])] + meData($e)); }
case 'me': out(meData(needEmp()));
case 'punch': {
  $e = needEmp(); $type = (string)($in['type'] ?? ''); $loc = (string)($in['loc'] ?? '');
  if (!in_array($type, TYPES, true)) fail('Tipo de fichaje no válido');
  if (!in_array($loc, LOCS, true) || ($loc === 'remoto' && !$e['remote'])) fail('Lugar no válido');
  $now = nowMs();
  $db->beginTransaction();
  $s = $db->prepare('SELECT type, loc FROM punches WHERE emp=? AND ts>=? ORDER BY ts DESC, id DESC LIMIT 1 FOR UPDATE');
  $s->execute([(int)$e['n'], dayStartMs($now)]); $last = $s->fetch();
  $stt = !$last || $last['type'] === 'OUT' ? 'fuera' : ($last['type'] === 'PAUSE' ? 'pausa' : 'dentro');
  $ok = ['fuera' => ['IN'], 'dentro' => ['PAUSE', 'OUT'], 'pausa' => ['BACK', 'OUT']][$stt];
  if (!in_array($type, $ok, true)) { $db->rollBack(); fail('Ese fichaje ya no toca: actualiza la página'); }
  if ($stt !== 'fuera') $loc = $last['loc'];
  $db->prepare('INSERT INTO punches (emp,type,ts,loc,orig,corr,created) VALUES (?,?,?,?,?,?,?)')
     ->execute([(int)$e['n'], $type, $now, $loc, 'ordenador', '[]', $now]);
  $db->commit();
  out(['ts' => $now] + meData($e)); }

case 'admin_login': {
  if ((int)kvGet('admin_lock', '0') > time()) fail('Demasiados intentos. Prueba de nuevo en unos minutos');
  if (!password_verify((string)($in['pass'] ?? ''), adminHash())) {
    $f = (int)kvGet('admin_fails', '0') + 1;
    kvSet('admin_fails', (string)($f >= 5 ? 0 : $f)); if ($f >= 5) kvSet('admin_lock', (string)(time() + 900));
    fail('Contraseña incorrecta'); }
  kvSet('admin_fails', '0');
  out(['token' => sign(['r' => 'a', 'v' => (int)kvGet('admin_ver', '1'), 'exp' => time() + 12 * 3600])] + allData()); }
case 'all': needAdmin(); out(allData());
case 'admin_pass': {
  needAdmin(); $new = (string)($in['new'] ?? '');
  if (!password_verify((string)($in['old'] ?? ''), adminHash())) fail('La contraseña actual no es correcta');
  if (mb_strlen($new) < 8) fail('La nueva contraseña necesita al menos 8 caracteres');
  kvSet('admin_hash', password_hash($new, PASSWORD_DEFAULT)); $v = (int)kvGet('admin_ver', '1') + 1; kvSet('admin_ver', (string)$v);
  out(['token' => sign(['r' => 'a', 'v' => $v, 'exp' => time() + 12 * 3600])] + allData()); }
case 'add_punch': {
  needAdmin(); $n = (int)($in['emp'] ?? 0); $type = (string)($in['type'] ?? ''); $loc = (string)($in['loc'] ?? '');
  $ts = (int)($in['ts'] ?? 0); $mot = trim((string)($in['motivo'] ?? ''));
  if (!getEmp($n)) fail('Empleado no encontrado'); if (!in_array($type, TYPES, true) || !in_array($loc, LOCS, true)) fail('Datos no válidos');
  if ($mot === '') fail('Indica el motivo'); if ($ts <= 0 || $ts > nowMs() + 86400000) fail('Fecha u hora no válida');
  $corr = [['prev' => null, 'next' => $ts, 'motivo' => mb_substr($mot, 0, 200), 'by' => 'Administración', 'at' => nowMs()]];
  $db->prepare('INSERT INTO punches (emp,type,ts,loc,orig,corr,created) VALUES (?,?,?,?,?,?,?)')
     ->execute([$n, $type, $ts, $loc, 'manual', json_encode($corr, JSON_UNESCAPED_UNICODE), nowMs()]);
  out(allData()); }
case 'correct': {
  needAdmin(); $id = (int)($in['id'] ?? 0); $ts = (int)($in['ts'] ?? 0); $mot = trim((string)($in['motivo'] ?? ''));
  if ($mot === '') fail('Indica el motivo');
  $s = $db->prepare('SELECT * FROM punches WHERE id=?'); $s->execute([$id]); $p = $s->fetch(); if (!$p) fail('Fichaje no encontrado');
  if ($ts <= 0 || $ts === (int)$p['ts']) fail('La hora es la misma');
  $corr = $p['corr'] ? json_decode($p['corr'], true) : [];
  $corr[] = ['prev' => (int)$p['ts'], 'next' => $ts, 'motivo' => mb_substr($mot, 0, 200), 'by' => 'Administración', 'at' => nowMs()];
  $db->prepare('UPDATE punches SET ts=?, corr=? WHERE id=?')->execute([$ts, json_encode($corr, JSON_UNESCAPED_UNICODE), $id]);
  out(allData()); }
case 'emp_save': {
  needAdmin(); $n = (int)($in['n'] ?? 0); $isNew = !empty($in['isNew']); $ex = getEmp($n);
  $name = trim((string)($in['name'] ?? '')); $role = trim((string)($in['role'] ?? ''));
  $dept = (string)($in['dept'] ?? ''); $dept2 = (string)($in['dept2'] ?? ''); $hours = (int)($in['hours'] ?? 45);
  $remote = !empty($in['remote']) ? 1 : 0; $pin = (string)($in['pin'] ?? '');
  if ($n < 1 || $n > 999) fail('Indica un número'); if ($name === '' || $role === '') fail('Faltan datos');
  if ($hours < 1 || $hours > 60) fail('Horas no válidas'); if ($pin !== '' && !preg_match('/^\d{4}$/', $pin)) fail('El PIN son 4 cifras');
  if ($dept2 === $dept) $dept2 = '';
  if ($isNew) {
    if ($ex) fail('Ese número ya está en uso'); if ($pin === '') fail('Indica un PIN');
    $db->prepare('INSERT INTO emps (n,name,role,dept,dept2,pin_hash,hours,remote) VALUES (?,?,?,?,?,?,?,?)')
       ->execute([$n, $name, $role, $dept, $dept2, password_hash($pin, PASSWORD_DEFAULT), $hours, $remote]);
  } else {
    if (!$ex) fail('Empleado no encontrado');
    $db->prepare('UPDATE emps SET name=?, role=?, dept=?, dept2=?, hours=?, remote=? WHERE n=?')->execute([$name, $role, $dept, $dept2, $hours, $remote, $n]);
    if ($pin !== '') $db->prepare('UPDATE emps SET pin_hash=?, pin_ver=pin_ver+1, fails=0, lock_until=0 WHERE n=?')->execute([password_hash($pin, PASSWORD_DEFAULT), $n]);
  }
  out(allData()); }
case 'emp_active': {
  needAdmin(); $n = (int)($in['n'] ?? 0); if (!getEmp($n)) fail('Empleado no encontrado');
  $db->prepare('UPDATE emps SET active=? WHERE n=?')->execute([!empty($in['active']) ? 1 : 0, $n]); out(allData()); }
case 'emp_delete': {
  needAdmin(); $n = (int)($in['n'] ?? 0);
  $s = $db->prepare('SELECT COUNT(*) FROM punches WHERE emp=?'); $s->execute([$n]);
  if ((int)$s->fetchColumn() > 0) fail('Tiene fichajes: solo se puede dar de baja');
  $db->prepare('DELETE FROM emps WHERE n=?')->execute([$n]); out(allData()); }
default: fail('Acción desconocida');
}
