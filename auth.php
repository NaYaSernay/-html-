<?php
// 那雅银月 · 账户后端（注册 / 登录 / 会话）
// 无需数据库，用户数据保存在同目录 data/users.json
// 依赖：PHP 7.3+（password_hash / session cookie 参数）
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

const USERS_FILE = __DIR__ . '/data/users.json';
const MAX_USERS  = 10000;

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function start_session(): void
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

function read_payload(): array
{
    $input   = file_get_contents('php://input');
    $payload = [];
    if ($input !== '' && $input !== false) {
        $decoded = json_decode($input, true);
        if (is_array($decoded)) {
            $payload = $decoded;
        } else {
            parse_str($input, $payload);
        }
    }
    if (isset($_POST) && is_array($_POST)) {
        $payload = array_merge($payload, $_POST);
    }
    if (isset($_GET) && is_array($_GET)) {
        $payload = array_merge($payload, $_GET);
    }
    return $payload;
}

function str_field(array $p, array $keys): string
{
    foreach ($keys as $k) {
        if (isset($p[$k]) && is_string($p[$k])) {
            return trim($p[$k]);
        }
    }
    return '';
}

function raw_field(array $p, array $keys): string
{
    foreach ($keys as $k) {
        if (isset($p[$k]) && is_string($p[$k])) {
            return $p[$k];
        }
    }
    return '';
}

function ensure_storage(): void
{
    $dir = dirname(USERS_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    // 尽量阻止直接访问数据文件（Apache 生效，Nginx 需自行配置）
    $htaccess = $dir . '/.htaccess';
    if (is_dir($dir) && !file_exists($htaccess)) {
        @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
    }
    if (!file_exists(USERS_FILE)) {
        @file_put_contents(USERS_FILE, "{}\n", LOCK_EX);
    }
}

function load_users(): array
{
    ensure_storage();
    $fp = @fopen(USERS_FILE, 'c+');
    if ($fp === false) {
        respond(['success' => false, 'message' => '无法读写用户数据，请检查 data 目录权限'], 500);
    }
    flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    $users = json_decode((string) $raw, true);
    return is_array($users) ? $users : [];
}

/**
 * 独占锁下执行读-改-写。
 * 回调返回 [响应体, HTTP 状态码, 是否写回文件]。
 */
function with_users_lock(callable $fn): void
{
    ensure_storage();
    $fp = @fopen(USERS_FILE, 'c+');
    if ($fp === false) {
        respond(['success' => false, 'message' => '无法读写用户数据，请检查 data 目录权限'], 500);
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        respond(['success' => false, 'message' => '数据繁忙，请稍后重试'], 503);
    }

    $raw   = stream_get_contents($fp);
    $users = json_decode((string) $raw, true);
    if (!is_array($users)) {
        $users = [];
    }

    $result = $fn($users);
    $body   = is_array($result) ? ($result[0] ?? ['success' => false, 'message' => '未知错误']) : ['success' => false, 'message' => '未知错误'];
    $status = is_array($result) ? (int) ($result[1] ?? 200) : 500;
    $commit = is_array($result) ? (bool) ($result[2] ?? false) : false;

    if ($commit) {
        $out = json_encode($users, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, (string) $out . "\n");
        fflush($fp);
    }

    flock($fp, LOCK_UN);
    fclose($fp);

    respond($body, $status);
}

function u_lower(string $s): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

function u_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function username_key(string $name): string
{
    return u_lower($name);
}

function public_user(string $key, array $row): array
{
    return [
        'username' => (string) ($row['name'] ?? $key),
        'email'    => (string) ($row['email'] ?? ''),
        'avatar'   => (string) ($row['avatar'] ?? ''),
    ];
}

$payload = read_payload();
$action  = strtolower(str_field($payload, ['action']));
if ($action === '') {
    $action = 'me';
}
$method  = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

switch ($action) {
    case 'register':
        if ($method !== 'POST') {
            respond(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }

        $user  = str_field($payload, ['user', 'username']);
        $email = str_field($payload, ['email']);
        $pass  = raw_field($payload, ['pass', 'password']);

        if ($user === '') {
            respond(['success' => false, 'message' => '请输入用户名'], 400);
        }
        if (!preg_match('/^[\p{L}\p{N}_.\-]{3,32}$/u', $user)) {
            respond(['success' => false, 'message' => '用户名需为 3-32 位字母、数字、中文、下划线、点或连字符'], 400);
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || u_len($email) > 120) {
            respond(['success' => false, 'message' => '请输入有效的邮箱'], 400);
        }
        if (u_len($pass) < 6) {
            respond(['success' => false, 'message' => '密码至少 6 位'], 400);
        }
        if (strlen($pass) > 72) {
            respond(['success' => false, 'message' => '密码过长'], 400);
        }

        $key = username_key($user);

        with_users_lock(function (array &$users) use ($key, $user, $email, $pass): array {
            if (isset($users[$key])) {
                return [['success' => false, 'message' => '该用户名已被注册'], 409, false];
            }
            foreach ($users as $r) {
                if (isset($r['email']) && is_string($r['email']) && u_lower($r['email']) === u_lower($email)) {
                    return [['success' => false, 'message' => '该邮箱已被注册'], 409, false];
                }
            }
            if (count($users) >= MAX_USERS) {
                return [['success' => false, 'message' => '注册人数已达上限'], 503, false];
            }

            $users[$key] = [
                'name'      => $user,
                'email'     => $email,
                'pass'      => password_hash($pass, PASSWORD_DEFAULT),
                'created'   => time(),
                'favorites' => [],
                'playlists' => [],
            ];

            start_session();
            session_regenerate_id(true);
            $_SESSION['naya_user'] = $key;

            return [[
                'success' => true,
                'message' => '注册成功',
                'data'    => ['username' => $user, 'email' => $email],
            ], 200, true];
        });
        break;

    case 'login':
        if ($method !== 'POST') {
            respond(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }

        $user = str_field($payload, ['user', 'username']);
        $pass = raw_field($payload, ['pass', 'password']);

        if ($user === '' || $pass === '') {
            respond(['success' => false, 'message' => '请输入用户名和密码'], 400);
        }

        $key   = username_key($user);
        $users = load_users();
        $row   = null;

        if (isset($users[$key])) {
            $row = $users[$key];
        } else {
            $needle = u_lower($user);
            foreach ($users as $k => $r) {
                if (isset($r['email']) && is_string($r['email']) && u_lower($r['email']) === $needle) {
                    $key = (string) $k;
                    $row = $r;
                    break;
                }
            }
        }

        if ($row === null || !password_verify($pass, (string) ($row['pass'] ?? ''))) {
            respond(['success' => false, 'message' => '用户名或密码错误'], 401);
        }

        start_session();
        session_regenerate_id(true);
        $_SESSION['naya_user'] = $key;

        respond([
            'success' => true,
            'message' => '登录成功',
            'data'    => public_user($key, $row),
        ]);
        break;

    case 'me':
        start_session();
        if (empty($_SESSION['naya_user'])) {
            respond(['success' => false, 'message' => '未登录'], 401);
        }

        $key   = (string) $_SESSION['naya_user'];
        $users = load_users();
        if (!isset($users[$key])) {
            unset($_SESSION['naya_user']);
            respond(['success' => false, 'message' => '未登录'], 401);
        }

        respond(['success' => true, 'data' => public_user($key, $users[$key])]);
        break;

    case 'favorites':
        start_session();
        if (empty($_SESSION['naya_user'])) {
            respond(['success' => false, 'message' => '请先登录'], 401);
        }

        $key   = (string) $_SESSION['naya_user'];
        $users = load_users();
        if (!isset($users[$key])) {
            respond(['success' => false, 'message' => '请先登录'], 401);
        }

        $favs = isset($users[$key]['favorites']) && is_array($users[$key]['favorites'])
            ? array_values($users[$key]['favorites'])
            : [];

        respond(['success' => true, 'data' => ['list' => $favs]]);
        break;

    case 'favorite':
        if ($method !== 'POST') {
            respond(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }

        start_session();
        if (empty($_SESSION['naya_user'])) {
            respond(['success' => false, 'message' => '请先登录'], 401);
        }

        $sessionKey = (string) $_SESSION['naya_user'];
        $id         = str_field($payload, ['id']);
        $op         = strtolower(str_field($payload, ['op']));
        if ($op === '') {
            $op = 'add';
        }
        if ($id === '' || u_len($id) > 100) {
            respond(['success' => false, 'message' => '缺少歌曲 ID'], 400);
        }
        if ($op !== 'add' && $op !== 'remove') {
            respond(['success' => false, 'message' => '未知操作'], 400);
        }

        $item = [
            'id'     => $id,
            'title'  => str_field($payload, ['title', 'name']),
            'artist' => str_field($payload, ['artist']),
            'album'  => str_field($payload, ['album']),
            'cover'  => raw_field($payload, ['cover']),
        ];
        if (u_len($item['title']) > 200 || u_len($item['artist']) > 200 || u_len($item['album']) > 200 || u_len($item['cover']) > 2000) {
            respond(['success' => false, 'message' => '歌曲信息过长'], 400);
        }

        with_users_lock(function (array &$users) use ($sessionKey, $id, $op, $item): array {
            if (!isset($users[$sessionKey])) {
                return [['success' => false, 'message' => '请先登录'], 401, false];
            }

            $row  = $users[$sessionKey];
            $favs = isset($row['favorites']) && is_array($row['favorites']) ? $row['favorites'] : [];

            $found = -1;
            foreach ($favs as $i => $f) {
                if (isset($f['id']) && (string) $f['id'] === $id) {
                    $found = $i;
                    break;
                }
            }

            if ($op === 'remove') {
                if ($found >= 0) {
                    array_splice($favs, $found, 1);
                }
                $favorited = false;
                $message   = '已取消收藏';
            } else {
                if ($found >= 0) {
                    $merged = $favs[$found];
                    foreach ($item as $k => $v) {
                        if ($v !== '') {
                            $merged[$k] = $v;
                        }
                    }
                    $favs[$found] = $merged;
                } else {
                    if (count($favs) >= 500) {
                        return [['success' => false, 'message' => '收藏已达上限'], 400, false];
                    }
                    $item['added'] = time();
                    $favs[] = $item;
                }
                $favorited = true;
                $message   = '已收藏';
            }

            $row['favorites'] = array_values($favs);
            $users[$sessionKey] = $row;

            return [[
                'success' => true,
                'message' => $message,
                'data'    => ['favorited' => $favorited, 'list' => $row['favorites']],
            ], 200, true];
        });
        break;

    case 'playlists':
        start_session();
        if (empty($_SESSION['naya_user'])) {
            respond(['success' => false, 'message' => '请先登录'], 401);
        }

        $key   = (string) $_SESSION['naya_user'];
        $users = load_users();
        if (!isset($users[$key])) {
            respond(['success' => false, 'message' => '请先登录'], 401);
        }

        $pls = isset($users[$key]['playlists']) && is_array($users[$key]['playlists'])
            ? array_values($users[$key]['playlists'])
            : [];

        respond(['success' => true, 'data' => ['list' => $pls]]);
        break;

    case 'playlist':
        if ($method !== 'POST') {
            respond(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }

        start_session();
        if (empty($_SESSION['naya_user'])) {
            respond(['success' => false, 'message' => '请先登录'], 401);
        }

        $sessionKey = (string) $_SESSION['naya_user'];
        $op         = strtolower(str_field($payload, ['op']));
        $plId       = str_field($payload, ['pl', 'playlist']);
        $name       = str_field($payload, ['name']);
        $songId     = str_field($payload, ['songId', 'id']);

        if (!in_array($op, ['create', 'delete', 'rename', 'add', 'remove'], true)) {
            respond(['success' => false, 'message' => '未知操作'], 400);
        }
        if ($op === 'create' || $op === 'rename') {
            if ($name === '' || u_len($name) > 40) {
                respond(['success' => false, 'message' => '歌单名称需为 1-40 个字符'], 400);
            }
        }
        if ($op !== 'create' && ($plId === '' || u_len($plId) > 100)) {
            respond(['success' => false, 'message' => '缺少歌单 ID'], 400);
        }
        if (($op === 'add' || $op === 'remove') && ($songId === '' || u_len($songId) > 100)) {
            respond(['success' => false, 'message' => '缺少歌曲 ID'], 400);
        }

        $song = [
            'id'     => $songId,
            'title'  => str_field($payload, ['title']),
            'artist' => str_field($payload, ['artist']),
            'album'  => str_field($payload, ['album']),
            'cover'  => raw_field($payload, ['cover']),
        ];
        if (u_len($song['title']) > 200 || u_len($song['artist']) > 200 || u_len($song['album']) > 200 || u_len($song['cover']) > 2000) {
            respond(['success' => false, 'message' => '歌曲信息过长'], 400);
        }

        with_users_lock(function (array &$users) use ($sessionKey, $op, $plId, $name, $songId, $song): array {
            if (!isset($users[$sessionKey])) {
                return [['success' => false, 'message' => '请先登录'], 401, false];
            }

            $row = $users[$sessionKey];
            $pls = isset($row['playlists']) && is_array($row['playlists']) ? $row['playlists'] : [];

            if ($op === 'create') {
                if (count($pls) >= 100) {
                    return [['success' => false, 'message' => '歌单数量已达上限'], 400, false];
                }
                $pls[] = [
                    'id'      => 'pl_' . bin2hex(random_bytes(6)),
                    'name'    => $name,
                    'created' => time(),
                    'songs'   => [],
                ];
                $message = '歌单已创建';
            } else {
                $idx = -1;
                foreach ($pls as $i => $pl) {
                    if (isset($pl['id']) && (string) $pl['id'] === $plId) {
                        $idx = $i;
                        break;
                    }
                }
                if ($idx < 0) {
                    return [['success' => false, 'message' => '歌单不存在'], 404, false];
                }

                if ($op === 'delete') {
                    array_splice($pls, $idx, 1);
                    $message = '歌单已删除';
                } elseif ($op === 'rename') {
                    $pls[$idx]['name'] = $name;
                    $message = '歌单已重命名';
                } else {
                    $songs = isset($pls[$idx]['songs']) && is_array($pls[$idx]['songs']) ? $pls[$idx]['songs'] : [];
                    $found = -1;
                    foreach ($songs as $i => $s) {
                        if (isset($s['id']) && (string) $s['id'] === $songId) {
                            $found = $i;
                            break;
                        }
                    }
                    if ($op === 'remove') {
                        if ($found >= 0) {
                            array_splice($songs, $found, 1);
                        }
                        $message = '已从歌单移除';
                    } else {
                        if ($found >= 0) {
                            $merged = $songs[$found];
                            foreach ($song as $k => $v) {
                                if ($v !== '') {
                                    $merged[$k] = $v;
                                }
                            }
                            $songs[$found] = $merged;
                            $message = '已在歌单中';
                        } else {
                            if (count($songs) >= 500) {
                                return [['success' => false, 'message' => '歌单歌曲已达上限'], 400, false];
                            }
                            $song['added'] = time();
                            $songs[] = $song;
                            $message = '已添加到歌单';
                        }
                    }
                    $pls[$idx]['songs'] = array_values($songs);
                }
            }

            $row['playlists'] = array_values($pls);
            $users[$sessionKey] = $row;

            return [[
                'success' => true,
                'message' => $message,
                'data'    => ['list' => $row['playlists']],
            ], 200, true];
        });
        break;

    case 'update':
        if ($method !== 'POST') {
            respond(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }

        start_session();
        if (empty($_SESSION['naya_user'])) {
            respond(['success' => false, 'message' => '请先登录'], 401);
        }

        $sessionKey = (string) $_SESSION['naya_user'];
        $newName    = str_field($payload, ['name', 'username']);
        $avatar     = raw_field($payload, ['avatar']);
        $oldPass    = raw_field($payload, ['oldpass', 'old_pass']);
        $newPass    = raw_field($payload, ['newpass', 'new_pass']);

        if ($newName === '' && $avatar === '' && $newPass === '' && $oldPass === '') {
            respond(['success' => false, 'message' => '没有需要修改的内容'], 400);
        }

        with_users_lock(function (array &$users) use ($sessionKey, $newName, $avatar, $oldPass, $newPass): array {
            if (!isset($users[$sessionKey])) {
                return [['success' => false, 'message' => '请先登录'], 401, false];
            }

            $key     = $sessionKey;
            $row     = $users[$key];
            $changed = false;

            if ($newName !== '' && $newName !== (string) ($row['name'] ?? '')) {
                if (!preg_match('/^[\p{L}\p{N}_.\-]{3,32}$/u', $newName)) {
                    return [['success' => false, 'message' => '昵称需为 3-32 位字母、数字、中文、下划线、点或连字符'], 400, false];
                }
                $newKey = username_key($newName);
                if ($newKey !== $key && isset($users[$newKey])) {
                    return [['success' => false, 'message' => '该昵称已被使用'], 409, false];
                }
                $row['name'] = $newName;
                if ($newKey !== $key) {
                    unset($users[$key]);
                    $key = $newKey;
                }
                $changed = true;
            }

            if ($avatar !== '') {
                if (u_len($avatar) > 400000) {
                    return [['success' => false, 'message' => '头像文件过大'], 413, false];
                }
                if (!preg_match('#^data:image/(png|jpe?g|webp|gif);base64,[A-Za-z0-9+/=]+$#', $avatar)) {
                    return [['success' => false, 'message' => '头像格式不支持'], 400, false];
                }
                $row['avatar'] = $avatar;
                $changed = true;
            }

            if ($newPass !== '' || $oldPass !== '') {
                if ($newPass === '') {
                    return [['success' => false, 'message' => '请输入新密码'], 400, false];
                }
                if (!password_verify($oldPass, (string) ($row['pass'] ?? ''))) {
                    return [['success' => false, 'message' => '当前密码不正确'], 403, false];
                }
                if (u_len($newPass) < 6) {
                    return [['success' => false, 'message' => '新密码至少 6 位'], 400, false];
                }
                if (strlen($newPass) > 72) {
                    return [['success' => false, 'message' => '新密码过长'], 400, false];
                }
                $row['pass'] = password_hash($newPass, PASSWORD_DEFAULT);
                $changed = true;
            }

            if (!$changed) {
                return [['success' => true, 'message' => '没有需要修改的内容', 'data' => public_user($key, $row)], 200, false];
            }

            $users[$key] = $row;
            $_SESSION['naya_user'] = $key;

            return [[
                'success' => true,
                'message' => '资料已更新',
                'data'    => public_user($key, $row),
            ], 200, true];
        });
        break;

    case 'logout':
        start_session();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        @session_destroy();
        respond(['success' => true, 'message' => '已退出登录']);
        break;

    default:
        respond(['success' => false, 'message' => '未知操作'], 400);
}
