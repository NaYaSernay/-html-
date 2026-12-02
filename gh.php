<?php
// 那雅银月 · 用户上传音乐后端（上传 / 搜索 / 播放）
// 音频文件保存在同目录 uploads/，元数据保存在 data/uploads.json
// 依赖：PHP 7.3+
declare(strict_types=1);

const UPLOADS_DIR     = __DIR__ . '/uploads';
const UPLOADS_FILE    = __DIR__ . '/data/uploads.json';
const MAX_AUDIO_BYTES = 52428800; // 50MB
const MAX_COVER_BYTES = 2097152;  // 2MB
const MAX_LRC_BYTES   = 1048576;  // 1MB
const MAX_TRACKS      = 5000;

const AUDIO_TYPES = [
    'mp3'  => 'audio/mpeg',
    'flac' => 'audio/flac',
    'wav'  => 'audio/wav',
    'ogg'  => 'audio/ogg',
    'oga'  => 'audio/ogg',
    'm4a'  => 'audio/mp4',
    'aac'  => 'audio/aac',
];

function gh_json(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function gh_session(): void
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

function gh_strlen(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function gh_lower(string $s): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

function gh_ensure_dir(): void
{
    if (!is_dir(UPLOADS_DIR)) {
        @mkdir(UPLOADS_DIR, 0775, true);
    }
    if (!is_dir(dirname(UPLOADS_FILE))) {
        @mkdir(dirname(UPLOADS_FILE), 0775, true);
    }
    $htaccess = UPLOADS_DIR . '/.htaccess';
    if (is_dir(UPLOADS_DIR) && !file_exists($htaccess)) {
        @file_put_contents(
            $htaccess,
            "<FilesMatch \"\\.(php|phtml|phar)$\">\n    Require all denied\n    Deny from all\n</FilesMatch>\nOptions -Indexes\n"
        );
    }
    if (!file_exists(UPLOADS_FILE)) {
        @file_put_contents(UPLOADS_FILE, "{}\n", LOCK_EX);
    }
}

function gh_load(): array
{
    gh_ensure_dir();
    if (!is_file(UPLOADS_FILE)) {
        return [];
    }
    $raw = @file_get_contents(UPLOADS_FILE);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function gh_with_lock(callable $fn): void
{
    gh_ensure_dir();
    $fp = @fopen(UPLOADS_FILE, 'c+');
    if (!$fp) {
        gh_json(['success' => false, 'message' => '无法读写上传数据，请检查 data 目录权限'], 500);
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        gh_json(['success' => false, 'message' => '数据繁忙，请稍后重试'], 503);
    }

    $raw  = stream_get_contents($fp);
    $data = [];
    if ($raw !== false && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }

    $result = $fn($data);
    $body   = is_array($result) ? ($result[0] ?? []) : [];
    $status = is_array($result) ? ($result[1] ?? 200) : 200;
    $commit = is_array($result) ? ($result[2] ?? false) : false;

    if ($commit) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
        fflush($fp);
    }

    flock($fp, LOCK_UN);
    fclose($fp);
    gh_json($body, $status);
}

function gh_require_login(): string
{
    gh_session();
    if (empty($_SESSION['naya_user'])) {
        gh_json(['success' => false, 'message' => '请先登录'], 401);
    }
    return (string) $_SESSION['naya_user'];
}

function gh_track_path(array $track): string
{
    $name = isset($track['file']) ? basename((string) $track['file']) : '';
    return $name === '' ? '' : UPLOADS_DIR . '/' . $name;
}

function gh_cover_path(array $track): string
{
    $name = isset($track['cover']) ? basename((string) $track['cover']) : '';
    return $name === '' ? '' : UPLOADS_DIR . '/' . $name;
}

function gh_sync_users_meta(string $id, string $title, string $artist): void
{
    $file = __DIR__ . '/data/users.json';
    if (!is_file($file)) {
        return;
    }
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return;
    }

    $raw  = stream_get_contents($fp);
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return;
    }

    $changed = false;
    foreach ($data as &$user) {
        if (!is_array($user)) {
            continue;
        }
        if (isset($user['favorites']) && is_array($user['favorites'])) {
            foreach ($user['favorites'] as &$song) {
                if (is_array($song) && (string) ($song['id'] ?? '') === $id) {
                    $song['title']  = $title;
                    $song['artist'] = $artist;
                    $changed = true;
                }
            }
            unset($song);
        }
        if (isset($user['playlists']) && is_array($user['playlists'])) {
            foreach ($user['playlists'] as &$pl) {
                if (!is_array($pl) || !isset($pl['songs']) || !is_array($pl['songs'])) {
                    continue;
                }
                foreach ($pl['songs'] as &$song) {
                    if (is_array($song) && (string) ($song['id'] ?? '') === $id) {
                        $song['title']  = $title;
                        $song['artist'] = $artist;
                        $changed = true;
                    }
                }
                unset($song);
            }
            unset($pl);
        }
    }
    unset($user);

    if ($changed) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
        fflush($fp);
    }

    flock($fp, LOCK_UN);
    fclose($fp);
}

function gh_lrc_path(array $track): string
{
    $name = isset($track['lrc']) ? basename((string) $track['lrc']) : '';
    if ($name !== '' && is_file(UPLOADS_DIR . '/' . $name)) {
        return UPLOADS_DIR . '/' . $name;
    }

    $title = isset($track['title']) ? trim((string) $track['title']) : '';
    if ($title !== '') {
        foreach ([$title . '.lrc', $title . '.LRC'] as $candidate) {
            if (is_file(UPLOADS_DIR . '/' . $candidate)) {
                return UPLOADS_DIR . '/' . $candidate;
            }
        }
    }

    $base = isset($track['file'])
        ? pathinfo(basename((string) $track['file']), PATHINFO_FILENAME)
        : '';
    if ($base !== '') {
        foreach ([$base . '.lrc', $base . '.LRC'] as $candidate) {
            if (is_file(UPLOADS_DIR . '/' . $candidate)) {
                return UPLOADS_DIR . '/' . $candidate;
            }
        }
    }

    return '';
}

$action = isset($_GET['action'])
    ? (string) $_GET['action']
    : (isset($_POST['action']) ? (string) $_POST['action'] : 'search');

switch ($action) {
    case 'upload':
        $uploader = gh_require_login();

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            gh_json(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }
        if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
            gh_json(['success' => false, 'message' => '请选择要上传的音频文件'], 400);
        }

        $file = $_FILES['file'];
        $err  = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            $msg = ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE)
                ? '文件超过服务器上传限制'
                : '文件上传失败，请重试';
            gh_json(['success' => false, 'message' => $msg], 400);
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0) {
            gh_json(['success' => false, 'message' => '音频文件为空'], 400);
        }
        if ($size > MAX_AUDIO_BYTES) {
            gh_json(['success' => false, 'message' => '音频大小需在 50MB 以内'], 400);
        }

        $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (!isset(AUDIO_TYPES[$ext])) {
            gh_json(['success' => false, 'message' => '仅支持 MP3 / FLAC / WAV / OGG / M4A / AAC'], 400);
        }

        $title  = trim((string) ($_POST['title'] ?? ''));
        $artist = trim((string) ($_POST['artist'] ?? ''));
        if ($title === '') {
            $title = pathinfo((string) ($file['name'] ?? ''), PATHINFO_FILENAME);
        }
        if ($title === '') {
            $title = '未命名歌曲';
        }
        if ($artist === '') {
            $artist = '未知歌手';
        }
        if (gh_strlen($title) > 100 || gh_strlen($artist) > 100) {
            gh_json(['success' => false, 'message' => '歌名或歌手最多 100 个字符'], 400);
        }

        $id       = 'gh_' . bin2hex(random_bytes(8));
        $fileName = $id . '.' . $ext;
        $dest     = UPLOADS_DIR . '/' . $fileName;

        gh_ensure_dir();

        $lrcName = '';
        if (isset($_FILES['lrc']) && is_array($_FILES['lrc'])
            && (int) ($_FILES['lrc']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $lrc   = $_FILES['lrc'];
            $lsize = (int) ($lrc['size'] ?? 0);
            $lext  = strtolower(pathinfo((string) ($lrc['name'] ?? ''), PATHINFO_EXTENSION));
            if ($lext !== 'lrc' || $lsize <= 0 || $lsize > MAX_LRC_BYTES) {
                gh_json(['success' => false, 'message' => '歌词文件需为 .lrc 且不超过 1MB'], 400);
            }
            $lrcName = $id . '.lrc';
            if (!move_uploaded_file((string) $lrc['tmp_name'], UPLOADS_DIR . '/' . $lrcName)) {
                gh_json(['success' => false, 'message' => '保存歌词文件失败，请检查 uploads 目录权限'], 500);
            }
        } else {
            $baseName = pathinfo((string) ($file['name'] ?? ''), PATHINFO_FILENAME);
            if ($baseName !== '') {
                foreach ([$baseName . '.lrc', $baseName . '.LRC'] as $candidate) {
                    $candidatePath = UPLOADS_DIR . '/' . $candidate;
                    if (is_file($candidatePath)) {
                        $lrcName = $id . '.lrc';
                        if (!@copy($candidatePath, UPLOADS_DIR . '/' . $lrcName)) {
                            $lrcName = '';
                        }
                        break;
                    }
                }
            }
        }

        if ($lrcName === '') {
            gh_json(['success' => false, 'message' => '请上传与歌曲同名的 .lrc 歌词文件'], 400);
        }

        if (!move_uploaded_file((string) $file['tmp_name'], $dest)) {
            @unlink(UPLOADS_DIR . '/' . $lrcName);
            gh_json(['success' => false, 'message' => '保存文件失败，请检查 uploads 目录权限'], 500);
        }

        $coverName = '';
        if (isset($_FILES['cover']) && is_array($_FILES['cover'])
            && (int) ($_FILES['cover']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $cover = $_FILES['cover'];
            $csize = (int) ($cover['size'] ?? 0);
            $cext  = strtolower(pathinfo((string) ($cover['name'] ?? ''), PATHINFO_EXTENSION));
            if ($csize > 0 && $csize <= MAX_COVER_BYTES && in_array($cext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $coverName = $id . '_cover.' . $cext;
                if (!move_uploaded_file((string) $cover['tmp_name'], UPLOADS_DIR . '/' . $coverName)) {
                    $coverName = '';
                }
            }
        }

        $track = [
            'id'       => $id,
            'title'    => $title,
            'artist'   => $artist,
            'album'    => '',
            'file'     => $fileName,
            'cover'    => $coverName,
            'lrc'      => $lrcName,
            'size'     => $size,
            'uploader' => $uploader,
            'created'  => time(),
        ];

        gh_with_lock(function (array &$data) use ($track): array {
            if (count($data) >= MAX_TRACKS) {
                return [['success' => false, 'message' => '上传数量已达上限'], 400, false];
            }
            $data[$track['id']] = $track;
            return [['success' => true, 'message' => '上传成功', 'data' => ['id' => $track['id']]], 200, true];
        });
        break;

    case 'search':
        $q    = trim((string) ($_GET['q'] ?? $_POST['q'] ?? $_GET['keyword'] ?? ''));
        $data = gh_load();

        uasort($data, function ($a, $b) {
            return ((int) ($b['created'] ?? 0)) <=> ((int) ($a['created'] ?? 0));
        });

        $needle  = $q === '' ? '' : gh_lower($q);
        $results = [];

        foreach ($data as $item) {
            $title  = (string) ($item['title'] ?? '');
            $artist = (string) ($item['artist'] ?? '');

            if ($needle !== '') {
                $hay = gh_lower($title . ' ' . $artist);
                if (strpos($hay, $needle) === false) {
                    continue;
                }
            }

            $results[] = [
                'id'       => (string) ($item['id'] ?? ''),
                'title'    => $title,
                'artist'   => $artist,
                'album'    => (string) ($item['album'] ?? ''),
                'cover'    => !empty($item['cover'])
                    ? './gh.php?action=cover&id=' . rawurlencode((string) $item['id'])
                    : '',
                'source'   => '那雅银月',
                'provider' => 'gh',
            ];

            if (count($results) >= 50) {
                break;
            }
        }

        gh_json(['success' => true, 'results' => $results]);
        break;

    case 'mine':
        $uploader = gh_require_login();
        $data     = gh_load();
        $list     = [];

        foreach ($data as $item) {
            if ((string) ($item['uploader'] ?? '') !== $uploader) {
                continue;
            }
            $list[] = [
                'id'       => (string) ($item['id'] ?? ''),
                'title'    => (string) ($item['title'] ?? ''),
                'artist'   => (string) ($item['artist'] ?? ''),
                'album'    => (string) ($item['album'] ?? ''),
                'cover'    => !empty($item['cover'])
                    ? './gh.php?action=cover&id=' . rawurlencode((string) $item['id'])
                    : '',
                'source'   => '那雅银月',
                'provider' => 'gh',
                'created'  => (int) ($item['created'] ?? 0),
            ];
        }

        usort($list, function ($a, $b) {
            return $b['created'] <=> $a['created'];
        });

        gh_json(['success' => true, 'data' => $list]);
        break;

    case 'update':
        $uploader = gh_require_login();

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            gh_json(['success' => false, 'message' => '请使用 POST 请求'], 405);
        }

        $raw = file_get_contents('php://input');
        $payload = json_decode((string) $raw, true);
        if (!is_array($payload)) {
            $payload = $_POST;
        }

        $id     = trim((string) ($payload['id'] ?? ''));
        $title  = trim((string) ($payload['title'] ?? ''));
        $artist = trim((string) ($payload['artist'] ?? ''));

        if ($id === '') {
            gh_json(['success' => false, 'message' => '缺少歌曲 ID'], 400);
        }
        if ($title === '') {
            gh_json(['success' => false, 'message' => '歌名不能为空'], 400);
        }
        if (gh_strlen($title) > 100 || gh_strlen($artist) > 100) {
            gh_json(['success' => false, 'message' => '歌名或歌手最多 100 个字符'], 400);
        }
        if ($artist === '') {
            $artist = '未知歌手';
        }

        gh_with_lock(function (array &$data) use ($id, $uploader, $title, $artist): array {
            if (!isset($data[$id])) {
                return [['success' => false, 'message' => '歌曲不存在'], 404, false];
            }
            if ((string) ($data[$id]['uploader'] ?? '') !== $uploader) {
                return [['success' => false, 'message' => '只能修改自己上传的歌曲'], 403, false];
            }
            $data[$id]['title']  = $title;
            $data[$id]['artist'] = $artist;
            gh_sync_users_meta($id, $title, $artist);
            return [[
                'success' => true,
                'message' => '已保存',
                'data'    => ['id' => $id, 'title' => $title, 'artist' => $artist],
            ], 200, true];
        });
        break;

    case 'lyric':
        $id   = (string) ($_GET['id'] ?? '');
        $data = gh_load();
        if ($id === '' || !isset($data[$id])) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo '';
            exit;
        }

        $path = gh_lrc_path($data[$id]);
        if ($path === '' || !is_file($path)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo '';
            exit;
        }

        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: public, max-age=86400');
        readfile($path);
        exit;

    case 'file':
        $id   = (string) ($_GET['id'] ?? '');
        $data = gh_load();
        if ($id === '' || !isset($data[$id])) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo '歌曲不存在';
            exit;
        }

        $path = gh_track_path($data[$id]);
        if ($path === '' || !is_file($path)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo '文件不存在';
            exit;
        }

        $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = AUDIO_TYPES[$ext] ?? 'application/octet-stream';
        $size = (int) filesize($path);
        $start = 0;
        $end   = $size - 1;

        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/i', (string) $_SERVER['HTTP_RANGE'], $m)) {
            if ($m[1] !== '') {
                $start = (int) $m[1];
            }
            if ($m[2] !== '') {
                $end = (int) $m[2];
            }
            if ($end > $size - 1) {
                $end = $size - 1;
            }
            if ($start > $end || $start >= $size) {
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                exit;
            }
            http_response_code(206);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        } else {
            http_response_code(200);
        }

        header('Content-Type: ' . $mime);
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . ($end - $start + 1));
        header('Cache-Control: public, max-age=86400');

        $fp = fopen($path, 'rb');
        if ($fp === false) {
            exit;
        }
        fseek($fp, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($fp)) {
            $chunk = fread($fp, (int) min(8192, $remaining));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
        }
        fclose($fp);
        exit;

    case 'cover':
        $id   = (string) ($_GET['id'] ?? '');
        $data = gh_load();
        if ($id === '' || !isset($data[$id])) {
            http_response_code(404);
            exit;
        }

        $path = gh_cover_path($data[$id]);
        if ($path === '' || !is_file($path)) {
            http_response_code(404);
            exit;
        }

        $ext   = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mimes = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

        header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: public, max-age=86400');
        readfile($path);
        exit;

    default:
        gh_json(['success' => false, 'message' => '未知操作'], 400);
}
