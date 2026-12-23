<?php
function load_config() {
// Yahan kuch edit nahi karna; sab UI se save hota hai
$defaults = [
  'gmail'=>'', 'app_password'=>'', 'upi_id'=>'', 'payee_name'=>'', 
  // In domains ki DKIM-pass mail hi payment maani jayegi (apne bank ka na ho to jodein)
  'trusted'=>['hdfcbank.net','hdfcbank.bank.in','icicibank.com','icici.bank.in','sbi.co.in','sbi.bank.in',
    'axisbank.com','axis.bank.in','kotak.com','kotak.bank.in','paytm.com','phonepe.com'],
  'amount_regex' => '/(?:Rs\.?|INR|₹)\s*([\d,]+(?:\.\d{1,2})?)\s*(?:has been |is )?(?:successfully )?credited/iu',
  'utr_regex'    => '/(?:UPI|UTR|Ref)\D{0,40}(\d{12})/i',
];
$file = __DIR__.'/data/settings.php';
return array_merge($defaults, is_file($file) ? include $file : []);
}

if (!function_exists('str_ends_with')) { function str_ends_with($h, $n) { return $n === '' || substr($h, -strlen($n)) === $n; } }
date_default_timezone_set('Asia/Kolkata');
$C = load_config();

function db() {
  static $db;
  if ($db) return $db;
  $dir = __DIR__.'/data';
  if (!is_dir($dir)) mkdir($dir, 0700);
  if (!file_exists("$dir/.htaccess")) file_put_contents("$dir/.htaccess", "Require all denied\n");
  $db = new PDO("sqlite:$dir/pay.sqlite");
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->exec("PRAGMA busy_timeout=5000");
  $db->exec("CREATE TABLE IF NOT EXISTS orders(id TEXT PRIMARY KEY, paise INT, created INT, expires INT, status TEXT, utr TEXT UNIQUE, mail_uid INT UNIQUE)");
  return $db;
}

function imap_cmd($s, $cmd) {
  static $n = 0;
  $tag = 'A'.(++$n);
  fwrite($s, "$tag $cmd\r\n");
  $out = '';
  while (($line = fgets($s)) !== false) {
    if (strpos($line, "$tag ") === 0) {
      if (strpos($line, "$tag OK") !== 0) throw new Exception('IMAP error: '.trim($line));
      return $out;
    }
    $out .= $line;
    if (preg_match('/\{(\d+)\}\r\n$/', $line, $m)) {
      $left = (int)$m[1];
      while ($left > 0 && ($chunk = fread($s, min($left, 8192))) !== false && $chunk !== '') {
        $out .= $chunk; $left -= strlen($chunk);
      }
    }
  }
  throw new Exception('IMAP connection बंद हो गया');
}

function mail_text($raw) {
  [$head, $body] = array_pad(preg_split("/\r?\n\r?\n/", $raw, 2), 2, '');
  $head = preg_replace("/\r?\n[ \t]+/", ' ', $head);
  if (preg_match('/^Content-Type:\s*multipart\/.*?boundary="?([^";\r\n]+)/mi', $head, $m)) {
    $t = '';
    foreach (array_slice(explode('--'.$m[1], $body), 1) as $p) $t .= ' '.mail_text(ltrim($p));
    return $t;
  }
  if (preg_match('/^Content-Transfer-Encoding:\s*base64/mi', $head)) $body = base64_decode($body);
  elseif (preg_match('/^Content-Transfer-Encoding:\s*quoted-printable/mi', $head)) $body = quoted_printable_decode($body);
  $body = preg_replace('/<(style|script)\b.*?<\/\1>/is', ' ', $body);
  $body = html_entity_decode(strip_tags(str_replace('<', ' <', $body)), ENT_QUOTES, 'UTF-8');
  return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $body) ?? $body);
}

// Gmail ke sabse upar wale Authentication-Results se DKIM-pass domain
function dkim_domains($head) {
  $head = preg_replace("/\r?\n[ \t]+/", ' ', $head);
  if (!preg_match('/^Authentication-Results:\s*mx\.google\.com(.*)$/mi', $head, $m)) return [];
  preg_match_all('/dkim=pass[^;]*?header\.(?:i|d)=(?:[^@\s;]*@)?([\w.-]+)/i', $m[1], $d);
  return $d[1];
}
function trusted($domains) {
  global $C;
  foreach ($domains as $d) foreach ($C['trusted'] as $t)
    if (strcasecmp($d, $t) === 0 || str_ends_with(strtolower($d), ".$t")) return true;
  return false;
}

function bank_mails() { // pichhle 2 din ki saari mail
  global $C;
  $s = stream_socket_client('ssl://imap.gmail.com:993', $no, $err, 15);
  if (!$s) throw new Exception("Gmail से connect नहीं हुआ: $err");
  stream_set_timeout($s, 15);
  fgets($s);
  $q = fn($v) => '"'.addcslashes($v, '"\\').'"';
  imap_cmd($s, 'LOGIN '.$q($C['gmail']).' '.$q(str_replace(' ', '', $C['app_password'])));
  imap_cmd($s, 'EXAMINE INBOX'); // read-only
  $r = imap_cmd($s, 'UID SEARCH SINCE '.gmdate('d-M-Y', time() - 2*86400));
  preg_match('/\* SEARCH([\d ]*)/', $r, $m);
  $uids = preg_split('/\s+/', trim($m[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
  $mails = [];
  foreach (array_reverse($uids) as $uid) {
    $h = imap_cmd($s, "UID FETCH $uid (BODY.PEEK[HEADER])"); // pehle sirf header
    if (!preg_match('/\{(\d+)\}\r\n/', $h, $l, PREG_OFFSET_CAPTURE)) continue;
    $domains = dkim_domains(substr($h, $l[0][1] + strlen($l[0][0]), (int)$l[1][0]));
    if (!trusted($domains)) { $mails[] = ['domain'=>$domains[0] ?? null, 'trusted'=>false]; continue; }
    $f = imap_cmd($s, "UID FETCH $uid (INTERNALDATE BODY.PEEK[])");
    if (!preg_match('/INTERNALDATE "([^"]+)"/', $f, $d)) continue;
    if (!preg_match('/\{(\d+)\}\r\n/', $f, $l, PREG_OFFSET_CAPTURE)) continue;
    $raw = substr($f, $l[0][1] + strlen($l[0][0]), (int)$l[1][0]);
    $text = mail_text($raw);
    $amt = preg_match($C['amount_regex'], $text, $a) ? (int)round(str_replace(',', '', $a[1]) * 100) : null;
    $utr = preg_match($C['utr_regex'], $text, $u) ? $u[1] : null;
    $mails[] = ['uid'=>(int)$uid, 'time'=>strtotime($d[1]), 'paise'=>$amt, 'utr'=>$utr, 'domain'=>$domains[0], 'trusted'=>true];
  }
  fclose($s);
  return $mails;
}

function mark_paid($orderId, $mail) {
  try {
    $st = db()->prepare("UPDATE orders SET status='paid', utr=?, mail_uid=? WHERE id=? AND status!='paid'");
    $st->execute([$mail['utr'], $mail['uid'], $orderId]);
    return $st->rowCount() > 0;
  } catch (PDOException $e) { return false; } // mail/UTR पहले इस्तेमाल हो चुका
}

function check_pending() {
  $lock = fopen(__DIR__.'/data/check.lock', 'c+');
  if (!flock($lock, LOCK_EX | LOCK_NB)) return;
  if (time() - (int)stream_get_contents($lock) < 4) return;
  $orders = db()->query("SELECT * FROM orders WHERE status='pending'")->fetchAll(PDO::FETCH_ASSOC);
  if ($orders) {
    $mails = bank_mails();
    foreach ($orders as $o) {
      $paid = false;
      foreach ($mails as $m) {
        if ($m['trusted'] && $m['paise'] === (int)$o['paise'] && $m['time'] >= $o['created'] - 30
            && $m['time'] <= $o['expires'] + 30 && mark_paid($o['id'], $m)) { $paid = true; break; }
      }
      // देर से पहुँचने वाली mail के लिए 60 सेकंड की छूट
      if (!$paid && time() > $o['expires'] + 60)
        db()->prepare("UPDATE orders SET status='expired' WHERE id=? AND status='pending'")->execute([$o['id']]);
    }
  }
  ftruncate($lock, 0); rewind($lock); fwrite($lock, (string)time());
}

if (isset($_GET['action'])) {
header('Content-Type: application/json');

function out($d, $code = 200) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function order($id) {
  $st = db()->prepare('SELECT * FROM orders WHERE id=?');
  $st->execute([$id]);
  return $st->fetch(PDO::FETCH_ASSOC) ?: out(['error'=>'Order नहीं मिला'], 404);
}

try {
  $a = $_GET['action'] ?? '';
  if ($a === 'info') out(['setup'=>$C['app_password'] !== '']);
  if ($a === 'save') { // sirf ek baar, uske baad lock
    if ($C['app_password'] !== '') out(['error'=>'Settings lock hain. Badalne ke liye data/settings.php delete karein'], 403);
    $new = [];
    foreach (['gmail','app_password','upi_id','payee_name'] as $f) {
      $v = trim($_POST[$f] ?? '');
      if ($v === '' || preg_match('/[\r\n]/', $v)) out(['error'=>"$f bharein"], 400);
      $new[$f] = $C[$f] = $v;
    }
    try { bank_mails(); } catch (Exception $e) { out(['error'=>'Gmail connect nahi hua: email, App Password ya hosting check karein'], 400); }
    db();
    if (file_put_contents(__DIR__.'/data/settings.php', '<?php return '.var_export($new, true).';', LOCK_EX) === false)
      out(['error'=>'Save nahi hua, folder permission dekhein'], 500);
    if (function_exists('opcache_invalidate')) opcache_invalidate(__DIR__.'/data/settings.php', true);
    out(['ok'=>true]);
  }
  if ($a === 'create') {
    if ($C['app_password'] === '') out(['error'=>'Pehle Gmail connect karein'], 400);
    $rupees = (int)($_POST['amount'] ?? 0);
    if ($rupees < 1 || $rupees > 100000) out(['error'=>'रकम 1 से 100000 के बीच रखें'], 400);
    $db = db();
    $db->exec('BEGIN IMMEDIATE');
    $st = $db->prepare("SELECT paise FROM orders WHERE status='pending' OR expires > ?");
    $st->execute([time() - 1800]);
    $used = $st->fetchAll(PDO::FETCH_COLUMN);
    $free = array_diff(range($rupees*100 + 1, $rupees*100 + 99), $used);
    if (!$free) { $db->exec('ROLLBACK'); out(['error'=>'थोड़ी देर बाद कोशिश करें'], 429); }
    $paise = $free[array_rand($free)];
    $id = bin2hex(random_bytes(8));
    $db->prepare("INSERT INTO orders(id,paise,created,expires,status) VALUES(?,?,?,?,'pending')")->execute([$id, $paise, time(), time()+300]);
    $db->exec('COMMIT');
    $am = number_format($paise/100, 2, '.', '');
    $upi = 'upi://pay?'.http_build_query(['pa'=>$C['upi_id'], 'pn'=>$C['payee_name'], 'am'=>$am, 'cu'=>'INR', 'tn'=>"Order $id"], '', '&', PHP_QUERY_RFC3986);
    out(['id'=>$id, 'amount'=>$am, 'upi'=>str_replace('%40', '@', $upi), 'seconds'=>300]);
  }
  if ($a === 'status') {
    $id = (string)($_GET['id'] ?? '');
    order($id);
    check_pending();
    out(['status'=>order($id)['status']]);
  }
  if ($a === 'utr') { // देर से आई payment
    $o = order((string)($_POST['id'] ?? ''));
    $utr = trim($_POST['utr'] ?? '');
    if (!preg_match('/^\d{12}$/', $utr)) out(['error'=>'UTR 12 अंकों का होता है'], 400);
    foreach (bank_mails() as $m)
      if ($m['trusted'] && $m['utr'] === $utr && $m['paise'] === (int)$o['paise'] && $m['time'] >= $o['created']-30 && mark_paid($o['id'], $m))
        out(['status'=>'paid']);
    out(['status'=>order($o['id'])['status']]);
  }
  if ($a === 'test') { // mail ka text ya poora UTR nahi dikhata
    $list = array_map(fn($m) => ['domain'=>$m['domain'], 'trusted'=>$m['trusted'],
      'amount_mila'=>isset($m['paise']), 'utr_mila'=>isset($m['utr'])], bank_mails());
    out(['total'=>count($list), 'mails'=>array_slice($list, 0, 15)]);
  }
  out(['error'=>'Unknown action'], 404);
} catch (Throwable $e) {
  error_log($e->getMessage());
  out(['error'=>'Server error: log देखें'], 500);
}
  exit;
}
?>
<!doctype html>
<html lang="hi">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>UPI Payment</title>
<style>
:root{--bg:#eef3f1;--card:#fff;--ink:#10231d;--go:#08775a;color-scheme:light}
@media(prefers-color-scheme:dark){:root{--bg:#0d1714;--card:#16241f;--ink:#e6f1ed;--go:#2fae87;color-scheme:dark}}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 system-ui,sans-serif}
main{max-width:360px;margin:24px auto;padding:24px;background:var(--card);border-radius:14px;text-align:center}
input,button,a.pay{box-sizing:border-box;width:100%;padding:12px;margin:6px 0;font:inherit;border-radius:8px;border:1px solid #8aa;background:transparent;color:inherit}
button,a.pay{display:block;background:var(--go);border:0;color:#fff;text-decoration:none}
#qr{display:inline-block;background:#fff;padding:12px}
.big{font-size:40px;font-weight:700;font-variant-numeric:tabular-nums}
</style>
</head>
<body>
<main>
  <form id="s">
    <h2>1. Gmail connect karein</h2>
    <div id="fields">
      <input name="gmail" type="email" placeholder="Aapka Gmail" required>
      <input name="app_password" type="password" placeholder="Gmail App Password" required>
      <input name="upi_id" placeholder="Aapki UPI ID" required>
      <input name="payee_name" placeholder="Dukaan ka naam" required>
      <button>Connect karein</button>
    </div>
    <button type="button" id="test">2. Test karein</button>
  </form>
  <form id="f">
    <h2>3. QR banayein</h2>
    <input name="amount" type="number" min="1" placeholder="रकम (₹)" required>
    <button>QR बनाएँ</button>
  </form>
  <div id="pay" hidden>
    <div class="big" id="amt"></div>
    <p>ठीक इतनी ही रकम भेजें</p>
    <div id="qr"></div>
    <a class="pay" id="link">UPI app में खोलें</a>
    <p id="msg"></p>
    <div id="late" hidden>
      <input id="utr" inputmode="numeric" maxlength="12" placeholder="12 अंकों का UTR">
      <button id="chk">UTR से जाँचें</button>
    </div>
  </div>
  <pre id="log" style="white-space:pre-wrap;text-align:left"></pre>
</main>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
const $ = id => document.getElementById(id);
let id, end, done = false;
const api = async (q, body) => {
  const r = await fetch('?action=' + q, body ? {method:'POST', body} : {cache:'no-store'});
  const d = await r.json();
  if (d.error) throw new Error(d.error);
  return d;
};
const form = o => { const f = new FormData(); for (const k in o) f.append(k, o[k]); return f; };

$('f').onsubmit = async e => {
  e.preventDefault();
  try {
    const data = new FormData(e.target); 
    const d = await api('create', data);
    id = d.id; end = Date.now() + d.seconds * 1000;
    $('f').hidden = $('s').hidden = true; $('pay').hidden = false; $('log').textContent = '';
    $('amt').textContent = '₹' + d.amount;
    $('link').href = d.upi;
    new QRCode($('qr'), {text: d.upi, width: 220, height: 220});
    tick(); poll();
  } catch (x) { $('log').textContent = x.message; }
};
function tick() {
  if (done) return;
  const s = Math.max(0, Math.ceil((end - Date.now()) / 1000));
  $('msg').textContent = s ? `इंतज़ार है… ${Math.floor(s/60)}:${String(s%60).padStart(2,'0')}` : 'आखिरी जाँच हो रही है…';
  setTimeout(tick, 1000);
}
function show(status) {
  if (status === 'pending') return false;
  done = true;
  $('msg').textContent = status === 'paid' ? '✅ Payment verify हो गया' : 'समय खत्म। पैसे कट गए हों तो UTR डालें।';
  $('late').hidden = status === 'paid';
  $('qr').hidden = $('link').hidden = true;
  return true;
}
async function poll() {
  try { if (show((await api('status&id=' + id)).status)) return; } catch (x) { $('log').textContent = x.message; }
  setTimeout(poll, 5000);
}
$('chk').onclick = async () => {
  try {
    const d = await api('utr', form({id, utr: $('utr').value}));
    if (d.status === 'paid') show('paid'); else $('log').textContent = 'इस UTR की mail अभी नहीं मिली।';
  } catch (x) { $('log').textContent = x.message; }
};
$('test').onclick = async () => {
  $('log').textContent = 'जाँच रहा है…';
  try { $('log').textContent = JSON.stringify(await api('test', form({})), null, 2); }
  catch (x) { $('log').textContent = x.message; }
};
const connected = () => { $('fields').hidden = true; $('log').textContent = 'Gmail connected hai.'; };
$('s').onsubmit = async e => {
  e.preventDefault();
  $('log').textContent = 'Connect ho raha hai…';
  try { await api('save', new FormData(e.target)); connected(); }
  catch (x) { $('log').textContent = x.message; }
};
api('info').then(d => { if (d.setup) connected(); }).catch(x => $('log').textContent = x.message);
</script>
</body>
</html>
