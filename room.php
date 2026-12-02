<?php
// 那雅银月 · 一起听房间后端（文件存储，无需数据库）
// 依赖：PHP 7.3+，data/ 目录可写
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$DATA_DIR   = __DIR__ . '/data';
$ROOMS_FILE = $DATA_DIR . '/rooms.json';
$USERS_FILE = $DATA_DIR . '/users.json';
$MAX_ROOMS  = 2000;
$MAX_MEMBERS = 50;
$MAX_MESSAGES = 100;
$ROOM_TTL   = 43200;

function respond($data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function read_payload(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) return [];
    $json = json_decode($raw, true);
    return is_array($json) ? $json : [];
}

function u_cut($value, int $len): string
{
    $value = (string) $value;
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $len, 'UTF-8');
    }
    return substr($value, 0, $len);
}

function start_room_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_name('naya_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    @session_start();
}

function room_user(): ?array
{
    start_room_session();
    if (empty($_SESSION['naya_user'])) {
        return null;
    }
    $key  = (string) $_SESSION['naya_user'];
    $file = __DIR__ . '/data/users.json';
    $raw  = '';
    if (is_file($file)) {
        $fp = @fopen($file, 'r');
        if ($fp) {
            @flock($fp, LOCK_SH);
            $raw = stream_get_contents($fp);
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
    $users = json_decode((string) $raw, true);
    if (!is_array($users) || !isset($users[$key])) {
        unset($_SESSION['naya_user']);
        return null;
    }
    $name = trim((string) ($users[$key]['name'] ?? $key));
    if ($name === '') {
        $name = $key;
    }
    return ['key' => $key, 'name' => u_cut($name, 40)];
}

function member_id(): string
{
    return 'mb_' . bin2hex(random_bytes(6));
}

function msg_id(): string
{
    return 'msg_' . bin2hex(random_bytes(6));
}

function ensure_data_dir(string $dir): void
{
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $ht = $dir . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "Require all denied\nDeny from all\n");
    }
}

function flush_rooms($fp, array $rooms): void
{
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($rooms, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fflush($fp);
}

function clean_rooms(array $rooms, int $ttl): array
{
    $now = time();
    foreach ($rooms as $id => $room) {
        $updated = isset($room['updated']) ? (int) $room['updated'] : 0;
        if ($updated <= 0 || ($now - $updated) > $ttl) {
            unset($rooms[$id]);
        }
    }
    return $rooms;
}

function valid_song($song): ?array
{
    if (!is_array($song)) return null;
    $id = isset($song['id']) ? trim((string) $song['id']) : '';
    if ($id === '' || strlen($id) > 100) return null;
    return [
        'id'       => $id,
        'title'    => u_cut($song['title'] ?? '', 200),
        'artist'   => u_cut($song['artist'] ?? '', 200),
        'album'    => u_cut($song['album'] ?? '', 200),
        'cover'    => u_cut($song['cover'] ?? '', 2000),
        'source'   => u_cut($song['source'] ?? '', 50),
        'provider' => u_cut($song['provider'] ?? '', 20),
    ];
}

/**
 * 对外公开的房间结构：不包含房主令牌与成员令牌。
 */
function public_room(array $room): array
{
    $members = [];
    $rawMembers = $room['members'] ?? [];
    if (is_array($rawMembers)) {
        foreach ($rawMembers as $token => $m) {
            if (!is_array($m)) continue;
            $mid = (string) ($m['id'] ?? '');
            if ($mid === '') continue;
            $members[] = [
                'id'   => $mid,
                'name' => (string) ($m['name'] ?? ''),
                'host' => ($mid === (string) ($room['hostMember'] ?? '')),
            ];
        }
    }
    $messages = [];
    $rawMessages = $room['messages'] ?? [];
    if (is_array($rawMessages)) {
        foreach ($rawMessages as $msg) {
            if (!is_array($msg)) continue;
            $messages[] = [
                'id'     => (string) ($msg['id'] ?? ''),
                'name'   => (string) ($msg['name'] ?? ''),
                'text'   => (string) ($msg['text'] ?? ''),
                'at'     => (int) ($msg['at'] ?? 0),
                'system' => !empty($msg['system']),
            ];
        }
    }
    return [
        'id'         => (string) ($room['id'] ?? ''),
        'created'    => (int) ($room['created'] ?? 0),
        'updated'    => (int) ($room['updated'] ?? 0),
        'hostMember' => (string) ($room['hostMember'] ?? ''),
        'song'       => $room['song'] ?? null,
        'playing'    => !empty($room['playing']),
        'position'   => (float) ($room['position'] ?? 0),
        'at'         => (int) ($room['at'] ?? 0),
        'members'    => $members,
        'messages'   => $messages,
    ];
}

function add_system_message(array &$room, string $text): void
{
    $messages = $room['messages'] ?? [];
    if (!is_array($messages)) {
        $messages = [];
    }
    $messages[] = [
        'id'     => msg_id(),
        'name'   => '系统',
        'text'   => u_cut($text, 200),
        'at'     => (int) round(microtime(true) * 1000),
        'system' => true,
    ];
    if (count($messages) > 100) {
        $messages = array_slice($messages, -100);
    }
    $room['messages'] = $messages;
}

ensure_data_dir($DATA_DIR);

$method  = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action  = strtolower(trim((string) ($_GET['action'] ?? 'state')));
$id      = trim((string) ($_GET['id'] ?? ''));
$payload = read_payload();

if (isset($payload['action'])) {
    $action = strtolower(trim((string) $payload['action']));
}
if ($id === '' && isset($payload['id'])) {
    $id = trim((string) $payload['id']);
}

$fp = fopen($ROOMS_FILE, 'c+');
if (!$fp) {
    respond(['success' => false, 'message' => '无法打开房间数据'], 500);
}
flock($fp, LOCK_EX);
$raw = stream_get_contents($fp);
$rooms = json_decode($raw ?: '[]', true);
if (!is_array($rooms)) {
    $rooms = [];
}
$rooms = clean_rooms($rooms, $ROOM_TTL);

switch ($action) {
    case 'create':
        if ($method !== 'POST') {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }
        if (count($rooms) >= $MAX_ROOMS) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '房间数量已达上限'], 400);
        }
        $host = trim((string) ($payload['host'] ?? ''));
        if ($host === '' || strlen($host) > 100) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '缺少房间标识'], 400);
        }
        do {
            $rid = 'rm_' . bin2hex(random_bytes(8));
        } while (isset($rooms[$rid]));

        $user       = room_user();
        $members    = [];
        $mid        = member_id();
        $members[$host] = [
            'id'     => $mid,
            'name'   => $user ? $user['name'] : '访客',
            'user'   => $user ? $user['key'] : '',
            'joined' => time(),
        ];
        $hostMember = $mid;

        $now = time();
        $rooms[$rid] = [
            'id'         => $rid,
            'created'    => $now,
            'updated'    => $now,
            'host'       => $host,
            'hostMember' => $hostMember,
            'members'    => $members,
            'messages'   => [],
            'song'       => valid_song($payload['song'] ?? null),
            'playing'    => !empty($payload['playing']),
            'position'   => max(0, min(86400, (float) ($payload['position'] ?? 0))),
            'at'         => (int) round(microtime(true) * 1000),
        ];
        flush_rooms($fp, $rooms);
        flock($fp, LOCK_UN);
        fclose($fp);
        respond([
            'success'  => true,
            'room'     => public_room($rooms[$rid]),
            'memberId' => $hostMember,
        ]);

    case 'join':
        if ($method !== 'POST') {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }
        if ($id === '' || !isset($rooms[$id])) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '房间不存在'], 404);
        }
        $user = room_user();
        if (!$user) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请先登录后再加入房间'], 401);
        }
        $token = trim((string) ($payload['token'] ?? ''));
        if ($token === '' || strlen($token) > 100) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '缺少房间标识'], 400);
        }
        $members = $rooms[$id]['members'] ?? [];
        if (!is_array($members)) {
            $members = [];
        }
        if (isset($members[$token]) && is_array($members[$token])) {
            $members[$token]['name']   = $user['name'];
            $members[$token]['user']   = $user['key'];
            $members[$token]['joined'] = (int) ($members[$token]['joined'] ?? time());
        } else {
            if (count($members) >= $MAX_MEMBERS) {
                flock($fp, LOCK_UN);
                fclose($fp);
                respond(['success' => false, 'message' => '房间人数已满'], 400);
            }
            $members[$token] = [
                'id'     => member_id(),
                'name'   => $user['name'],
                'user'   => $user['key'],
                'joined' => time(),
            ];
        }
        $rooms[$id]['members'] = $members;
        if (empty($rooms[$id]['hostMember'])
            && !empty($rooms[$id]['host'])
            && hash_equals((string) $rooms[$id]['host'], $token)) {
            $rooms[$id]['hostMember'] = $members[$token]['id'];
        }
        $rooms[$id]['updated'] = time();
        flush_rooms($fp, $rooms);
        flock($fp, LOCK_UN);
        fclose($fp);
        respond([
            'success'  => true,
            'room'     => public_room($rooms[$id]),
            'memberId' => (string) $members[$token]['id'],
        ]);

    case 'message':
        if ($method !== 'POST') {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }
        if ($id === '' || !isset($rooms[$id])) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '房间不存在'], 404);
        }
        $user = room_user();
        if (!$user) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请先登录后发消息'], 401);
        }
        $token = trim((string) ($payload['token'] ?? ''));
        $members = $rooms[$id]['members'] ?? [];
        if (!is_array($members)) {
            $members = [];
        }
        if ($token === '' || !isset($members[$token]) || !is_array($members[$token])) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请先加入房间'], 403);
        }
        if ((string) ($members[$token]['user'] ?? '') !== $user['key']) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '登录状态与房间成员不一致'], 403);
        }
        $text = u_cut(trim((string) ($payload['text'] ?? '')), 200);
        if ($text === '') {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '消息不能为空'], 400);
        }
        $msg = [
            'id'   => msg_id(),
            'name' => $user['name'],
            'text' => $text,
            'at'   => (int) round(microtime(true) * 1000),
        ];
        $messages = $rooms[$id]['messages'] ?? [];
        if (!is_array($messages)) {
            $messages = [];
        }
        $messages[] = $msg;
        if (count($messages) > $MAX_MESSAGES) {
            $messages = array_slice($messages, -$MAX_MESSAGES);
        }
        $rooms[$id]['messages'] = $messages;
        $rooms[$id]['updated']  = time();
        flush_rooms($fp, $rooms);
        flock($fp, LOCK_UN);
        fclose($fp);
        respond(['success' => true, 'message' => $msg]);

    case 'transfer':
        if ($method !== 'POST') {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }
        if ($id === '' || !isset($rooms[$id])) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '房间不存在'], 404);
        }
        $user = room_user();
        if (!$user) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请先登录后再转让房主'], 401);
        }
        $host = trim((string) ($payload['host'] ?? ''));
        if ($host === '' || !hash_equals((string) $rooms[$id]['host'], $host)) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '无权转让此房间'], 403);
        }
        $members = $rooms[$id]['members'] ?? [];
        if (!is_array($members)) {
            $members = [];
        }
        $hostToken    = (string) $rooms[$id]['host'];
        $hostMemberId = (string) ($rooms[$id]['hostMember'] ?? '');
        if ($hostMemberId === ''
            || !isset($members[$hostToken])
            || !is_array($members[$hostToken])
            || (string) ($members[$hostToken]['user'] ?? '') !== $user['key']) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请先登录并加入房间后再转让'], 403);
        }
        $targetId = trim((string) ($payload['targetId'] ?? ''));
        if ($targetId === '' || $targetId === $hostMemberId) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请选择其他成员'], 400);
        }
        $targetToken = null;
        $targetName  = '';
        foreach ($members as $tk => $m) {
            if (!is_array($m)) continue;
            if ((string) ($m['id'] ?? '') === $targetId) {
                $targetToken = (string) $tk;
                $targetName  = (string) ($m['name'] ?? '成员');
                break;
            }
        }
        if ($targetToken === null) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '成员不存在'], 404);
        }
        $rooms[$id]['host']       = $targetToken;
        $rooms[$id]['hostMember'] = $targetId;
        add_system_message($rooms[$id], $user['name'] . ' 将房主转让给 ' . $targetName);
        $rooms[$id]['updated'] = time();
        flush_rooms($fp, $rooms);
        flock($fp, LOCK_UN);
        fclose($fp);
        respond([
            'success'  => true,
            'room'     => public_room($rooms[$id]),
            'memberId' => $hostMemberId,
        ]);

    case 'update':
        if ($method !== 'POST') {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }
        if ($id === '' || !isset($rooms[$id])) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '房间不存在'], 404);
        }
        $host = trim((string) ($payload['host'] ?? ''));
        if ($host === '' || !hash_equals((string) $rooms[$id]['host'], $host)) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '无权更新此房间'], 403);
        }
        $song = valid_song($payload['song'] ?? null);
        if ($song !== null) {
            $rooms[$id]['song'] = $song;
        }
        $rooms[$id]['playing']  = !empty($payload['playing']);
        $rooms[$id]['position'] = max(0, min(86400, (float) ($payload['position'] ?? 0)));
        $rooms[$id]['at']       = (int) round(microtime(true) * 1000);
        $rooms[$id]['updated']  = time();
        flush_rooms($fp, $rooms);
        flock($fp, LOCK_UN);
        fclose($fp);
        respond(['success' => true, 'room' => public_room($rooms[$id])]);

    case 'state':
        if ($id === '' || !isset($rooms[$id])) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '房间不存在或已关闭'], 404);
        }
        $room = $rooms[$id];
        flock($fp, LOCK_UN);
        fclose($fp);
        respond(['success' => true, 'room' => public_room($room)]);

    case 'close':
        if ($method !== 'POST') {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }
        if ($id === '' || !isset($rooms[$id])) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '房间不存在'], 404);
        }
        $host = trim((string) ($payload['host'] ?? ''));
        if ($host === '' || !hash_equals((string) $rooms[$id]['host'], $host)) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['success' => false, 'message' => '无权关闭此房间'], 403);
        }
        unset($rooms[$id]);
        flush_rooms($fp, $rooms);
        flock($fp, LOCK_UN);
        fclose($fp);
        respond(['success' => true]);

    default:
        flock($fp, LOCK_UN);
        fclose($fp);
        respond(['success' => false, 'message' => '未知操作'], 400);
}
