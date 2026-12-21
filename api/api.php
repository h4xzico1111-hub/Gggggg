<?php
// ===== Secret: is file ko GitHub par upload mat karna =====
const DATA_TOKEN    = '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';   // Akai-anime-India-login repo (Contents: Read and write)

const APP_SECRET = 'ca0b0220f43fd42f30221e86080cb912fc71b04e17785d80';
const OWNER = 'h4xzico1111-hub';

function stop($code) { http_response_code($code); exit('Not found'); }

function gh($repo, $path, $token, $accept, $put = null) {
    $c = curl_init('https://api.github.com/repos/' . OWNER . "/$repo/contents/$path");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => [
        "Authorization: Bearer $token", "Accept: $accept", 'User-Agent: movetok-php']]);
    if ($put !== null) {
        curl_setopt($c, CURLOPT_CUSTOMREQUEST, 'PUT');
        curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($put));
    }
    $body = curl_exec($c);
    $code = curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return [$code, $body];
}

// 1 IP se 1 minute me max 40 request
$f = sys_get_temp_dir() . '/mt_' . md5($_SERVER['REMOTE_ADDR'] ?? 'x') . '_' . floor(time() / 60);
$n = (int)@file_get_contents($f) + 1;
@file_put_contents($f, $n, LOCK_EX);
if ($n > 40) stop(429);

$path = $_SERVER['PATH_INFO'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
$ts = (int)($_SERVER['HTTP_X_TS'] ?? 0);
$sig = $_SERVER['HTTP_X_SIG'] ?? '';
$body = $method === 'POST' ? file_get_contents('php://input') : '';
header('Cache-Control: no-store');

if ($method !== 'POST' || $path !== '/demand' || strlen($body) > 3000) stop(404);
$signed = "/demand|$ts|$body";

if (abs(time() - $ts) > 60 || !hash_equals(hash_hmac('sha256', $signed, APP_SECRET), $sig)) {
    header('X-Server-Time: ' . time());
    stop(403);
}

$d = json_decode($body, true);
if (!is_array($d)) stop(400);
for ($i = 0; $i < 3; $i++) {   // koi aur beech me likh de to dobara try
    [$code, $res] = gh('Akai-anime-India-login', 'appdata.json', DATA_TOKEN, 'application/vnd.github+json');
    if ($code !== 200) stop(502);
    $file = json_decode($res);
    $text = trim(base64_decode($file->content));
    $data = $text === '' ? new stdClass() : json_decode($text);
    if (!is_object($data)) stop(502);
    if (!isset($data->demands)) $data->demands = [];
    $data->demands[] = ['anime' => substr((string)($d['anime'] ?? ''), 0, 100), 'text' => substr((string)($d['text'] ?? ''), 0, 500), 't' => time() * 1000];
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    [$code] = gh('Akai-anime-India-login', 'appdata.json', DATA_TOKEN, 'application/vnd.github+json',
        ['message' => 'New demand', 'content' => base64_encode($json), 'sha' => $file->sha]);
    if ($code === 200) exit('ok');
}
stop(502);
