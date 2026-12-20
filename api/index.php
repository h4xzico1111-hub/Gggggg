<?php
/*
================================================================================
 TELEGRAM VIDEO HOST - STREAM + DOWNLOAD LINK GENERATOR  (single file: index.php)
 --------------------------------------------------------------------------------
 Kya karta hai:
   Bot ko koi Video / Document / Audio bhejo -> bot turant ye links deta hai:
     * Direct Stream Link   (HTTP Range / 206 support - VLC, MX Player, ExoPlayer)
     * Direct Download Link (Browser / IDM / ADM)
     * Watch Online page    (built-in HTML5 player)
   Links HMAC-SHA256 se signed hain (koi guess / scrape nahi kar sakta).

 Setup (koi installation nahi):
   1. Is index.php ko kisi bhi PHP hosting (PHP 7.4+, cURL ON, HTTPS) par upload karo.
   2. Browser mein kholo:  https://tumhara-domain.com/index.php?a=setup
   3. Bas! Bot ko ek video bhejo.

 Zaroori limit (Telegram Bot API ki wajah se):
   Cloud Bot API sirf 20 MB tak ki files download karne deta hai. Isliye is single
   PHP file se 20 MB tak ki files ke links bante hain. 20 MB se badi files ke liye
   MTProto (Python/Pyrogram) server chahiye - jo PHP single file mein possible nahi.
================================================================================
*/

error_reporting(E_ALL);
ini_set('display_errors', '0');

// ------------------------------------------------------------------------------
// CONFIG
// ------------------------------------------------------------------------------
define('BOT_TOKEN', getenv('BOT_TOKEN') ?: '9086008716:AAH6Ko4YaHx_A3DW9gCAU-Yh3deagYOJtyI');

// Sirf ye Telegram user IDs bot se link bana sakte hain. Khali = sabko allow.
// Example: [123456789, 987654321]
define('ALLOWED_USERS', []);

// Khali chhodo = auto-detect. Agar chahiye to https://example.com/index.php likho.
define('BASE_URL_OVERRIDE', '');

define('CHANNEL_URL', 'https://t.me/CARTOONFUNNY04');
define('TG_MAX_BYTES', 20 * 1024 * 1024);

// ------------------------------------------------------------------------------
// HELPERS
// ------------------------------------------------------------------------------
function secret_key(): string { return hash('sha256', 'tg-host|' . BOT_TOKEN); }
function webhook_secret(): string { return substr(secret_key(), 0, 32); }
function sign(string $fid): string { return substr(hash_hmac('sha256', $fid, secret_key()), 0, 16); }
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec(string $s): string {
    $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $r === false ? '' : $r;
}

function human_size(int $b): string {
    if ($b <= 0) return '0 B';
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = min((int)floor(log($b, 1024)), count($u) - 1);
    return number_format($b / pow(1024, $i), 2) . ' ' . $u[$i];
}

function base_url(): string {
    if (BASE_URL_OVERRIDE !== '') return rtrim(BASE_URL_OVERRIDE, '/');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') == '443');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    return ($https ? 'https' : 'http') . '://' . $host . $path;
}

function make_link(string $kind, string $fid, string $name): string {
    return base_url() . '?a=' . $kind . '&id=' . b64u($fid) . '&s=' . sign($fid) . '&n=' . rawurlencode($name);
}

function safe_name(string $n): string {
    $n = preg_replace('/[\x00-\x1F\x7F"\\\\\/:*?<>|]+/u', '_', $n);
    return trim((string)$n);
}

function mime_for(string $name): string {
    $map = [
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mkv' => 'video/x-matroska', 'webm' => 'video/webm',
        'mov' => 'video/quicktime', 'avi' => 'video/x-msvideo', '3gp' => 'video/3gpp', 'ts' => 'video/mp2t',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'opus' => 'audio/ogg',
        'flac' => 'audio/flac', 'wav' => 'audio/wav', 'gif' => 'image/gif', 'pdf' => 'application/pdf',
    ];
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return $map[$ext] ?? 'application/octet-stream';
}

function tg(string $method, array $params = [], int $timeout = 25): array {
    $ch = curl_init('https://api.telegram.org/bot' . BOT_TOKEN . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
    ]);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) return ['ok' => false, 'description' => 'cURL: ' . $err];
    $j = json_decode($res, true);
    return is_array($j) ? $j : ['ok' => false, 'description' => 'Bad response from Telegram'];
}

function file_info(string $fid): array {
    $cf = sys_get_temp_dir() . '/tghost_' . md5($fid) . '.json';
    if (is_file($cf) && time() - (int)@filemtime($cf) < 1800) {
        $d = json_decode((string)@file_get_contents($cf), true);
        if (is_array($d) && !empty($d['path'])) return $d;
    }
    $r = tg('getFile', ['file_id' => $fid]);
    if (!($r['ok'] ?? false)) return ['error' => (string)($r['description'] ?? 'getFile failed')];
    $path = (string)($r['result']['file_path'] ?? '');
    if ($path === '') return ['error' => 'file_path missing'];
    $d = ['path' => $path, 'size' => (int)($r['result']['file_size'] ?? 0)];
    @file_put_contents($cf, json_encode($d));
    return $d;
}

function fail(int $code, string $msg): void {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

// ------------------------------------------------------------------------------
// STREAM / DOWNLOAD  (HTTP Range -> 206)
// ------------------------------------------------------------------------------
function serve_file(bool $download): void {
    @set_time_limit(0);
    @ignore_user_abort(false);
    @ini_set('zlib.output_compression', '0');
    if (function_exists('apache_setenv')) { @apache_setenv('no-gzip', '1'); }

    $fid = b64u_dec((string)($_GET['id'] ?? ''));
    $sig = strtolower((string)($_GET['s'] ?? ''));
    if ($fid === '' || !hash_equals(sign($fid), $sig)) fail(403, 'Invalid signature');

    $info = file_info($fid);
    if (isset($info['error'])) {
        $big = stripos($info['error'], 'too big') !== false;
        fail($big ? 413 : 404, $big ? 'File 20 MB se badi hai (Bot API limit).' : 'File not found: ' . $info['error']);
    }

    $path = $info['path'];
    $size = (int)$info['size'];
    $url  = 'https://api.telegram.org/file/bot' . BOT_TOKEN . '/' . $path;

    // Size unknown? upstream se pooch lo
    if ($size <= 0) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        curl_exec($c);
        $size = (int)curl_getinfo($c, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
        curl_close($c);
        if ($size <= 0) fail(502, 'Could not determine file size');
    }

    $name = safe_name((string)($_GET['n'] ?? ''));
    if ($name === '') $name = basename($path);
    $mime = mime_for($name);

    // ---- Range parse ----
    $start = 0; $end = $size - 1; $partial = false;
    $rh = $_SERVER['HTTP_RANGE'] ?? '';
    if ($rh !== '' && preg_match('/^bytes=(\d*)-(\d*)/i', $rh, $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') {
            $start = max(0, $size - (int)$m[2]);
        } else {
            $start = (int)$m[1];
            if ($m[2] !== '') $end = min((int)$m[2], $size - 1);
        }
        if ($start >= $size || $start > $end) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $partial = true;
    }
    $length = $end - $start + 1;

    $send_headers = function () use ($partial, $start, $end, $size, $length, $mime, $name, $download): void {
        http_response_code($partial ? 206 : 200);
        header('Content-Type: ' . $mime);
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . $length);
        if ($partial) header("Content-Range: bytes $start-$end/$size");
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $name);
        header('Content-Disposition: ' . ($download ? 'attachment' : 'inline')
            . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: Range, Content-Type, Accept');
        header('Access-Control-Expose-Headers: Content-Range, Content-Length, Accept-Ranges');
        header('Cache-Control: public, max-age=86400');
        header('X-Accel-Buffering: no');
    };

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        $send_headers();
        exit;
    }

    while (ob_get_level() > 0) { @ob_end_clean(); }

    $sent = false; $skip = 0; $remain = $length; $failed = false;
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 0,
        CURLOPT_BUFFERSIZE     => 262144,
        CURLOPT_WRITEFUNCTION  => function ($c, string $data) use (&$sent, &$skip, &$remain, &$failed, $start, $send_headers): int {
            if (!$sent) {
                $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
                if ($code !== 200 && $code !== 206) { $failed = true; return 0; }
                if ($code === 200 && $start > 0) $skip = $start;   // upstream ne Range ignore kiya
                $send_headers();
                $sent = true;
            }
            $inLen = strlen($data);
            if ($skip > 0) {
                if ($inLen <= $skip) { $skip -= $inLen; return $inLen; }
                $data = substr($data, $skip);
                $skip = 0;
            }
            if (strlen($data) > $remain) $data = substr($data, 0, $remain);
            if ($data !== '') {
                echo $data;
                $remain -= strlen($data);
                @flush();
            }
            if (connection_aborted()) return 0;
            if ($remain <= 0) return 0;     // pura bhej diya - upstream band karo
            return $inLen;
        },
    ];
    if ($partial) $opts[CURLOPT_HTTPHEADER] = ["Range: bytes=$start-$end"];
    curl_setopt_array($ch, $opts);
    curl_exec($ch);
    curl_close($ch);

    if ($failed && !$sent) fail(502, 'Telegram file server error');
    exit;
}

// ------------------------------------------------------------------------------
// WATCH PAGE
// ------------------------------------------------------------------------------
function watch_page(): void {
    $fid = b64u_dec((string)($_GET['id'] ?? ''));
    $sig = strtolower((string)($_GET['s'] ?? ''));
    if ($fid === '' || !hash_equals(sign($fid), $sig)) fail(403, 'Invalid signature');
    $name = safe_name((string)($_GET['n'] ?? '')) ?: 'video.mp4';
    $info = file_info($fid);
    if (isset($info['error'])) fail(404, 'File not found: ' . $info['error']);

    $stream = make_link('stream', $fid, $name);
    $dl     = make_link('dl', $fid, $name);
    $sizeS  = human_size((int)$info['size']);
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($name) ?></title>
<style>
body{margin:0;background:#050811;color:#f8fafc;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;display:flex;justify-content:center;padding:20px}
.card{width:100%;max-width:960px;background:#0d1526;border:1px solid #243556;border-radius:16px;padding:20px}
h1{font-size:19px;margin:0 0 6px;word-break:break-all}.meta{color:#94a3b8;font-size:14px;margin-bottom:14px}
video{width:100%;aspect-ratio:16/9;background:#000;border-radius:12px;margin-bottom:16px}
.actions{display:flex;flex-wrap:wrap;gap:12px}
.btn{flex:1;min-width:180px;text-align:center;padding:12px 16px;border-radius:10px;font-weight:700;font-size:15px;text-decoration:none;border:0;cursor:pointer}
.dl{background:#10b981;color:#04130d}.cp{background:#24A1DE;color:#fff}
</style></head><body><div class="card">
<h1><?= h($name) ?></h1><div class="meta">Size: <?= h($sizeS) ?></div>
<video controls autoplay preload="metadata" src="<?= h($stream) ?>"></video>
<div class="actions">
<a class="btn dl" href="<?= h($dl) ?>">Download (<?= h($sizeS) ?>)</a>
<button class="btn cp" onclick="navigator.clipboard.writeText(<?= h(json_encode($stream)) ?>);this.textContent='Copied!'">Copy Stream Link</button>
</div></div></body></html>
    <?php
    exit;
}

// ------------------------------------------------------------------------------
// TELEGRAM WEBHOOK (bot logic)
// ------------------------------------------------------------------------------
function send_msg($chat, string $html, ?array $markup = null, ?int $reply_to = null): void {
    $p = ['chat_id' => $chat, 'text' => $html, 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true'];
    if ($markup) $p['reply_markup'] = json_encode($markup);
    if ($reply_to) $p['reply_to_message_id'] = $reply_to;
    tg('sendMessage', $p);
}

function handle_update(array $u): void {
    $m = $u['message'] ?? null;
    if (!$m || ($m['chat']['type'] ?? '') !== 'private') return;

    $chat = $m['chat']['id'];
    $uid  = (int)($m['from']['id'] ?? 0);
    $mid  = (int)($m['message_id'] ?? 0);
    $text = trim((string)($m['text'] ?? ''));

    if ($text !== '' && preg_match('#^/(start|help)#i', $text)) {
        send_msg($chat,
            "🚀 <b>Telegram Video Host LIVE hai!</b>\n\n"
            . "Koi bhi <b>Video / Document / Audio</b> bhejo (max 20 MB) aur main turant dunga:\n"
            . "• 🚀 Direct Stream Link (VLC / MX / ExoPlayer)\n"
            . "• 📥 Direct Download Link\n"
            . "• ▶️ Watch Online Web Player\n\n"
            . "📢 Channel: @CARTOONFUNNY04",
            ['inline_keyboard' => [[['text' => '📢 Join Channel', 'url' => CHANNEL_URL]]]]);
        return;
    }

    // media nikalo
    $media = null; $default = 'file';
    foreach (['video' => 'video.mp4', 'document' => 'file', 'audio' => 'audio.mp3', 'animation' => 'animation.mp4'] as $k => $def) {
        if (!empty($m[$k]['file_id'])) { $media = $m[$k]; $default = $def; break; }
    }
    if (!$media) return;

    if (ALLOWED_USERS && !in_array($uid, ALLOWED_USERS, true)) {
        send_msg($chat, '⛔ <b>Access Restricted:</b> Aapka Telegram ID allowed list mein nahi hai.', null, $mid);
        return;
    }

    $size = (int)($media['file_size'] ?? 0);
    if ($size > TG_MAX_BYTES) {
        send_msg($chat,
            "⚠️ Ye file <b>" . h(human_size($size)) . "</b> ki hai. Telegram Bot API sirf <b>20 MB</b> tak ki files "
            . "download karne deta hai, isliye is PHP version se iska link nahi ban sakta.",
            null, $mid);
        return;
    }

    $fid  = (string)$media['file_id'];
    $name = safe_name((string)($media['file_name'] ?? ''));
    if ($name === '') $name = $default;
    if (pathinfo($name, PATHINFO_EXTENSION) === '') {
        $mt  = (string)($media['mime_type'] ?? '');
        $ext = ['video/mp4' => '.mp4', 'video/x-matroska' => '.mkv', 'video/webm' => '.webm', 'audio/mpeg' => '.mp3'][$mt] ?? '.mp4';
        $name .= $ext;
    }

    $stream = make_link('stream', $fid, $name);
    $dl     = make_link('dl', $fid, $name);
    $watch  = make_link('watch', $fid, $name);

    $txt = "✅ <b>Aapki file ready hai!</b>\n\n"
        . "🎬 <b>Name:</b> <code>" . h($name) . "</code>\n"
        . "📦 <b>Size:</b> <code>" . h(human_size($size)) . "</code>\n\n"
        . "🚀 <b>Stream Link:</b>\n<code>" . h($stream) . "</code>\n\n"
        . "📥 <b>Download Link:</b>\n<code>" . h($dl) . "</code>";

    $markup = null;
    if (strpos(base_url(), 'https://') === 0) {
        $markup = ['inline_keyboard' => [[
            ['text' => '▶️ Watch Online', 'url' => $watch],
            ['text' => '📥 Download', 'url' => $dl],
        ]]];
    }
    send_msg($chat, $txt, $markup, $mid);
}

function webhook(): void {
    $hdr = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
    if (!hash_equals(webhook_secret(), $hdr)) fail(403, 'Forbidden');
    $raw = file_get_contents('php://input');
    $u = json_decode((string)$raw, true);
    header('Content-Type: text/plain');
    echo 'ok';
    if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
    if (is_array($u)) {
        try { handle_update($u); } catch (Throwable $e) { error_log('[tghost] ' . $e->getMessage()); }
    }
    exit;
}

// ------------------------------------------------------------------------------
// SETUP + LANDING PAGE
// ------------------------------------------------------------------------------
function page_start(string $title): void {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . h($title) . '</title><style>'
        . 'body{margin:0;background:#050811;color:#f8fafc;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;display:flex;justify-content:center;padding:24px}'
        . '.card{width:100%;max-width:640px;background:#0d1526;border:1px solid #243556;border-radius:16px;padding:24px}'
        . 'h1{font-size:22px;margin:0 0 14px}p,li{color:#cbd5e1;line-height:1.6;font-size:15px}code{background:#16233f;padding:2px 6px;border-radius:6px;word-break:break-all}'
        . '.ok{color:#34d399;font-weight:700}.bad{color:#f87171;font-weight:700}'
        . '.btn{display:inline-block;margin-top:10px;background:#24A1DE;color:#fff;padding:12px 18px;border-radius:10px;font-weight:700;text-decoration:none}'
        . '</style></head><body><div class="card">';
}
function page_end(): void { echo '</div></body></html>'; exit; }

function setup_page(): void {
    $url = base_url();
    page_start('Setup');
    echo '<h1>⚙️ Webhook Setup</h1>';
    if (strpos($url, 'https://') !== 0) {
        echo '<p class="bad">Telegram webhook ke liye HTTPS zaroori hai. Apni hosting par SSL ON karke https:// se ye page kholo.</p>';
        page_end();
    }
    $r = tg('setWebhook', [
        'url'                  => $url,
        'secret_token'         => webhook_secret(),
        'allowed_updates'      => json_encode(['message']),
        'drop_pending_updates' => 'true',
        'max_connections'      => 40,
    ]);
    if ($r['ok'] ?? false) {
        echo '<p class="ok">✅ Webhook set ho gaya!</p><p>URL: <code>' . h($url) . '</code></p>'
           . '<p>Ab Telegram mein apne bot ko ek video bhejo.</p>';
    } else {
        echo '<p class="bad">❌ Setup fail: ' . h((string)($r['description'] ?? 'unknown error')) . '</p>';
    }
    echo '<a class="btn" href="' . h($url) . '">← Status page</a>';
    page_end();
}

function landing_page(): void {
    $me = tg('getMe', [], 10);
    $wh = tg('getWebhookInfo', [], 10);
    $url = base_url();
    $botOk = (bool)($me['ok'] ?? false);
    $whUrl = (string)($wh['result']['url'] ?? '');
    $whOk = $whUrl !== '';

    page_start('Telegram Video Host');
    echo '<h1>🚀 Telegram Video Host</h1>';
    if ($botOk) {
        $un = (string)($me['result']['username'] ?? '');
        echo '<p>Bot: <span class="ok">@' . h($un) . '</span> (token valid)</p>';
    } else {
        echo '<p class="bad">Bot token invalid / Telegram se connect nahi ho paya: ' . h((string)($me['description'] ?? '')) . '</p>';
    }
    if ($whOk) {
        echo '<p>Webhook: <span class="ok">ACTIVE</span><br><code>' . h($whUrl) . '</code></p>';
        if (!empty($wh['result']['last_error_message'])) {
            echo '<p class="bad">Last error: ' . h((string)$wh['result']['last_error_message']) . '</p>';
        }
    } else {
        echo '<p>Webhook: <span class="bad">SET NAHI HAI</span></p>';
    }
    echo '<a class="btn" href="' . h($url) . '?a=setup">' . ($whOk ? '🔄 Webhook dobara set karo' : '⚙️ Webhook set karo') . '</a>';
    echo '<p style="margin-top:18px">Bot ko Video / Document / Audio (max 20 MB) bhejo - stream, download aur watch links mil jayenge.</p>';
    page_end();
}

// ------------------------------------------------------------------------------
// ROUTER
// ------------------------------------------------------------------------------
$action = (string)($_GET['a'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'OPTIONS') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Range, Content-Type, Accept');
    http_response_code(204);
    exit;
}

switch ($action) {
    case 'stream': serve_file(false); break;
    case 'dl':     serve_file(true);  break;
    case 'watch':  watch_page();      break;
    case 'setup':  setup_page();      break;
    default:
        if ($method === 'POST') webhook();
        landing_page();
}
