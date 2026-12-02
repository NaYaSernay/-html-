<?php
// 允许跨域，解决前端报错
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Content-Type: application/json; charset=utf-8');

// 处理浏览器的预检请求 (OPTIONS)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// 上游 API 地址
$apiBase = 'https://music.nekocore.cn';
$token   = 'nkc_pub_b2b41a1a70e64687a74a';

// 统一返回
function respond($data, $status = 200)
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// 发起 cURL 请求
function request($url, $method = 'GET', $body = null, $token = '')
{
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($token !== '') {
        $headers[] = 'Authorization: ' . $token;
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    $response = curl_exec($ch);
    $error    = curl_error($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false) {
        return [false, 502, null, 'CURL请求失败: ' . $error];
    }
    return [true, $status, $response, null];
}

// 读取前端参数：支持 JSON body、POST 表单和 GET
$input = file_get_contents('php://input');
$payload = [];
if ($input !== '' && $input !== false) {
    $decoded = json_decode($input, true);
    if (is_array($decoded)) {
        $payload = $decoded;
    } else {
        parse_str($input, $payload);
    }
}
$payload = array_merge($payload, isset($_GET) && is_array($_GET) ? $_GET : []);

$action  = isset($payload['action']) ? strtolower(trim((string) $payload['action'])) : 'search';
$query   = isset($payload['query']) ? trim((string) $payload['query']) : (isset($payload['keyword']) ? trim((string) $payload['keyword']) : '');
$id      = isset($payload['id']) ? trim((string) $payload['id']) : (isset($payload['songId']) ? trim((string) $payload['songId']) : '');
$quality = isset($payload['quality']) ? trim((string) $payload['quality']) : '';

switch ($action) {
    case 'file':
    case 'play':
        // 获取歌曲播放地址
        if ($id === '' || !ctype_digit($id)) {
            respond(['success' => false, 'message' => '缺少有效的歌曲 ID'], 400);
        }
        $url = $apiBase . '/api/music/file/' . $id;
        if ($quality !== '') {
            $url .= '?quality=' . rawurlencode($quality);
        }
        list($ok, $status, $body, $error) = request($url, 'GET', null, $token);
        if (!$ok) {
            respond(['success' => false, 'message' => $error], 502);
        }
        if ($status < 200 || $status >= 300) {
            respond(['success' => false, 'message' => '上游返回 HTTP ' . $status], 502);
        }
        $json = json_decode($body, true);
        if (!is_array($json)) {
            respond(['success' => false, 'message' => '上游返回了无法解析的数据'], 502);
        }
        respond($json);

    case 'info':
        // 获取歌曲详情（含歌词等）
        if ($id === '' || !ctype_digit($id)) {
            respond(['success' => false, 'message' => '缺少有效的歌曲 ID'], 400);
        }
        list($ok, $status, $body, $error) = request($apiBase . '/api/music/info/' . $id, 'GET', null, $token);
        if (!$ok) {
            respond(['success' => false, 'message' => $error], 502);
        }
        $json = json_decode($body, true);
        if (!is_array($json)) {
            respond(['success' => false, 'message' => '上游返回了无法解析的数据'], 502);
        }
        respond($json);

    case 'playlists_search':
        // 搜索 Neko 歌单
        if ($query === '') {
            respond(['success' => false, 'message' => '请输入歌单关键词'], 400);
        }
        $body = json_encode(['query' => $query], JSON_UNESCAPED_UNICODE);
        list($ok, $status, $response, $error) = request($apiBase . '/api/playlists/search', 'POST', $body, $token);
        if (!$ok) {
            respond(['success' => false, 'message' => $error], 502);
        }
        if ($status < 200 || $status >= 300) {
            respond(['success' => false, 'message' => '上游返回 HTTP ' . $status], 502);
        }
        $json = json_decode($response, true);
        if (!is_array($json)) {
            respond(['success' => false, 'message' => '上游返回了无法解析的数据'], 502);
        }
        respond($json);

    case 'playlist_add':
        // 将歌曲添加到 Neko 歌单（需要用户 Token）
        $playlistId = isset($payload['playlistId']) ? trim((string) $payload['playlistId']) : '';
        $musicId    = isset($payload['musicId']) ? trim((string) $payload['musicId']) : '';
        $userToken  = isset($payload['token']) ? trim((string) $payload['token']) : '';
        if ($userToken === '') {
            $userToken = trim((string) ($_SERVER['HTTP_X_NEKO_TOKEN'] ?? ''));
        }
        if ($playlistId === '' || !ctype_digit($playlistId) || $musicId === '' || !ctype_digit($musicId)) {
            respond(['success' => false, 'message' => '缺少有效的歌单或歌曲 ID'], 400);
        }
        if ($userToken === '') {
            respond(['success' => false, 'message' => '缺少 Neko Token'], 401);
        }
        $body = json_encode([
            'playlistId' => (int) $playlistId,
            'musicId'    => (int) $musicId,
        ], JSON_UNESCAPED_UNICODE);
        list($ok, $status, $response, $error) = request($apiBase . '/api/user/playlist/music/add', 'POST', $body, $userToken);
        if (!$ok) {
            respond(['success' => false, 'message' => $error], 502);
        }
        $json = json_decode($response, true);
        if ($status < 200 || $status >= 300) {
            if (is_array($json)) {
                respond($json, $status);
            }
            respond(['success' => false, 'message' => '上游返回 HTTP ' . $status], 502);
        }
        if (!is_array($json)) {
            respond(['success' => false, 'message' => '上游返回了无法解析的数据'], 502);
        }
        respond($json);

    case 'playlist_info':
        // 获取 Neko 歌单详情
        if ($id === '' || !ctype_digit($id)) {
            respond(['success' => false, 'message' => '缺少有效的歌单 ID'], 400);
        }
        list($ok, $status, $response, $error) = request($apiBase . '/api/playlist/' . $id, 'GET', null, $token);
        if (!$ok) {
            respond(['success' => false, 'message' => $error], 502);
        }
        if ($status < 200 || $status >= 300) {
            respond(['success' => false, 'message' => '上游返回 HTTP ' . $status], 502);
        }
        $json = json_decode($response, true);
        if (!is_array($json)) {
            respond(['success' => false, 'message' => '上游返回了无法解析的数据'], 502);
        }
        respond($json);

    case 'playlist_music':
        // 获取 Neko 歌单内的音乐列表
        if ($id === '' || !ctype_digit($id)) {
            respond(['success' => false, 'message' => '缺少有效的歌单 ID'], 400);
        }
        list($ok, $status, $response, $error) = request($apiBase . '/api/user/playlist/music/' . $id, 'GET', null, $token);
        if (!$ok) {
            respond(['success' => false, 'message' => $error], 502);
        }
        if ($status < 200 || $status >= 300) {
            respond(['success' => false, 'message' => '上游返回 HTTP ' . $status], 502);
        }
        $json = json_decode($response, true);
        if (!is_array($json)) {
            respond(['success' => false, 'message' => '上游返回了无法解析的数据'], 502);
        }
        respond($json);

    case 'search':
    default:
        // 搜索歌曲
        if ($query === '') {
            respond(['success' => false, 'message' => '请输入搜索关键词'], 400);
        }
        $body = json_encode(['query' => $query], JSON_UNESCAPED_UNICODE);
        list($ok, $status, $response, $error) = request($apiBase . '/api/music/search', 'POST', $body, $token);
        if (!$ok) {
            respond(['success' => false, 'message' => $error], 502);
        }
        if ($status < 200 || $status >= 300) {
            respond(['success' => false, 'message' => '上游返回 HTTP ' . $status], 502);
        }
        $json = json_decode($response, true);
        if (!is_array($json)) {
            respond(['success' => false, 'message' => '上游返回了无法解析的数据'], 502);
        }
        respond($json);
}
