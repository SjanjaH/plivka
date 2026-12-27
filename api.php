<?php
// Проявлення плівки: збір імен з телефонів. Потрібен PHP 7.4 або новіший, база даних не потрібна.
// Кімнати лежать у теці data поруч і видаляються через 24 години.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const HEAD = "<?php exit; ?>\n";
const LIFE = 86400;
const MAX_PEOPLE = 200;
const MAX_ROOMS = 500;
$dir = __DIR__ . '/data';

function out($d, $code = 200) {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}
function name_of($s) {
    $s = is_string($s) ? preg_replace('/[\p{C}\s]+/u', ' ', $s) : '';
    $s = trim((string)$s);
    preg_match('/^.{0,40}/us', $s, $m);
    return trim($m[0] ?? '');
}
// Читає кімнату під замком; якщо $fn повернула true, записує зміни
function room($code, $fn) {
    global $dir;
    if (!is_string($code) || !preg_match('/^[A-Z2-9]{5}$/', $code)) out(['error' => 'room'], 404);
    $f = "$dir/$code.php";
    $h = is_file($f) ? fopen($f, 'r+') : false;
    if (!$h) out(['error' => 'room'], 404);
    flock($h, LOCK_EX);
    $r = json_decode(substr((string)stream_get_contents($h), strlen(HEAD)), true);
    if (!is_array($r) || $r['t'] < time() - LIFE) { fclose($h); out(['error' => 'room'], 404); }
    $res = $fn($r);
    if ($res['save'] ?? false) {
        rewind($h);
        ftruncate($h, 0);
        fwrite($h, HEAD . json_encode($r, JSON_UNESCAPED_UNICODE));
        fflush($h);
    }
    fclose($h);
    out($res['out'], $res['code'] ?? 200);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['film' => 1]);
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 200000), true);
if (!is_array($in)) out(['error' => 'bad'], 400);
$a = $in['a'] ?? '';
$code = $in['room'] ?? '';
$key = is_string($in['key'] ?? null) ? $in['key'] : '';

if ($a === 'new') {
    if (!is_dir($dir)) @mkdir($dir, 0755);
    $all = glob("$dir/*.php") ?: [];
    foreach ($all as $f) if (filemtime($f) < time() - LIFE) @unlink($f);
    if (count($all) > MAX_ROOMS) out(['error' => 'busy'], 503);
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($try = 0; $try < 20; $try++) {
        $c = '';
        for ($i = 0; $i < 5; $i++) $c .= $abc[random_int(0, 31)];
        $h = @fopen("$dir/$c.php", 'x');
        if ($h) {
            $k = bin2hex(random_bytes(16));
            fwrite($h, HEAD . json_encode(['t' => time(), 'key' => $k, 'n' => 0, 'people' => [], 'frames' => []]));
            fclose($h);
            out(['room' => $c, 'key' => $k]);
        }
    }
    out(['error' => 'write'], 500);
}

// Телефон: додати або виправити своє імʼя
if ($a === 'join') {
    $name = name_of($in['name'] ?? '');
    if ($name === '') out(['error' => 'name'], 400);
    room($code, function (&$r) use ($name, $key) {
        foreach ($r['people'] as &$p) if ($key !== '' && hash_equals($p['key'], $key)) {
            $p['name'] = $name;
            return ['save' => true, 'out' => ['key' => $key, 'name' => $name]];
        }
        unset($p);
        if (count($r['people']) >= MAX_PEOPLE) return ['out' => ['error' => 'full'], 'code' => 409];
        $k = bin2hex(random_bytes(16));
        $r['people'][] = ['id' => ++$r['n'], 'key' => $k, 'name' => $name];
        return ['save' => true, 'out' => ['key' => $k, 'name' => $name]];
    });
}
// Телефон: чи проявився вже мій кадр
if ($a === 'me') {
    room($code, function (&$r) use ($key) {
        foreach ($r['people'] as $p) if ($key !== '' && hash_equals($p['key'], $key)) {
            foreach ($r['frames'] as $f) if (in_array($p['id'], $f['ids'], true)) {
                unset($f['ids']);
                return ['out' => ['name' => $p['name'], 'frame' => $f]];
            }
            return ['out' => ['name' => $p['name'], 'frame' => null]];
        }
        return ['out' => ['name' => null, 'frame' => null]];
    });
}

// Ведучий: усе нижче потребує ключа кімнати
if (in_array($a, ['list', 'drop', 'frames'], true)) {
    room($code, function (&$r) use ($a, $in, $key) {
        if ($key === '' || !hash_equals($r['key'], $key)) return ['out' => ['error' => 'key'], 'code' => 403];
        $save = false;
        if ($a === 'drop') {
            $ids = array_map('intval', array_filter((array)($in['ids'] ?? []), 'is_scalar'));
            $r['people'] = array_values(array_filter($r['people'], function ($p) use ($ids) { return !in_array($p['id'], $ids, true); }));
            $save = true;
        }
        if ($a === 'frames') {
            $r['frames'] = [];
            foreach (array_slice((array)($in['frames'] ?? []), 0, 200) as $f) if (is_array($f)) {
                $r['frames'][] = [
                    'no' => (int)($f['no'] ?? 0),
                    'pic' => preg_replace('/[^a-z0-9]/', '', is_string($f['pic'] ?? null) ? $f['pic'] : ''),
                    'flip' => empty($f['flip']) ? 0 : 1,
                    'who' => array_values(array_map('name_of', array_slice((array)($f['who'] ?? []), 0, 400))),
                    'ids' => array_map('intval', array_filter((array)($f['ids'] ?? []), 'is_scalar')),
                ];
            }
            $save = true;
        }
        $people = array_map(function ($p) { return ['id' => $p['id'], 'name' => $p['name']]; }, $r['people']);
        return ['save' => $save, 'out' => ['people' => $people]];
    });
}
out(['error' => 'bad'], 400);
