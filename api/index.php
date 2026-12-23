<?php
// Ek hi file. Server par kuch save nahi hota.
ini_set('display_errors', '0');

// Sirf in domains ki DKIM-pass mail payment maani jayegi
const TRUSTED = ['famapp.in','hdfcbank.net','hdfcbank.bank.in','icicibank.com','icici.bank.in','sbi.co.in','sbi.bank.in',
  'axisbank.com','axis.bank.in','kotak.com','kotak.bank.in','paytm.com','phonepe.com'];
const AMOUNT_RE = [
  '/(?:Rs\.?|INR|₹)\s*([\d,]+(?:\.\d{1,2})?)\s*(?:has been |is )?(?:successfully )?(?:credited|received)/iu',
  '/(?:you(?:\'ve| have)? )?(?:received|credited with)\s*(?:an amount of )?(?:Rs\.?|INR|₹)\s*([\d,]+(?:\.\d{1,2})?)/iu',
];
const UTR_RE = '/(?:UPI|UTR|Ref|Transaction ID)\D{0,40}(\d{12})/i';

function out($d, $code = 200) { http_response_code($code); header('Content-Type: application/json'); echo json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE); exit; }

function cmd($s, $c) {
  static $n = 0; $tag = 'A'.(++$n); fwrite($s, "$tag $c\r\n"); $o = '';
  while (($l = fgets($s)) !== false) {
    if (strpos($l, "$tag ") === 0) {
      if (strpos($l, "$tag OK") !== 0) throw new Exception('Gmail: '.trim(substr($l, strlen($tag))));
      return $o;
    }
    $o .= $l;
    if (preg_match('/\{(\d+)\}\r\n$/', $l, $m)) {
      $left = (int)$m[1];
      while ($left > 0 && ($x = fread($s, min($left, 8192))) !== false && $x !== '') { $o .= $x; $left -= strlen($x); }
    }
  }
  throw new Exception('Gmail connection band ho gaya');
}
function literal($r) {
  return preg_match('/\{(\d+)\}\r\n/', $r, $m, PREG_OFFSET_CAPTURE) ? substr($r, $m[0][1] + strlen($m[0][0]), (int)$m[1][0]) : '';
}
function text($raw) {
  [$h, $b] = array_pad(preg_split("/\r?\n\r?\n/", $raw, 2), 2, '');
  $h = preg_replace("/\r?\n[ \t]+/", ' ', $h);
  if (preg_match('/^Content-Type:\s*multipart\/.*?boundary="?([^";\r\n]+)/mi', $h, $m)) {
    $t = ''; foreach (array_slice(explode('--'.$m[1], $b), 1) as $p) $t .= ' '.text(ltrim($p)); return $t;
  }
  if (preg_match('/^Content-Transfer-Encoding:\s*base64/mi', $h)) $b = base64_decode($b);
  elseif (preg_match('/^Content-Transfer-Encoding:\s*quoted-printable/mi', $h)) $b = quoted_printable_decode($b);
  $b = preg_replace('/<(style|script)\b.*?<\/\1>/is', ' ', $b);
  $b = html_entity_decode(strip_tags(str_replace('<', ' <', $b)), ENT_QUOTES, 'UTF-8');
  return preg_replace('/[\s\x{00A0}]+/u', ' ', $b) ?? $b;
}
function domains($head) { // sirf Gmail ka sabse upar wala result
  $head = preg_replace("/\r?\n[ \t]+/", ' ', $head);
  if (!preg_match('/^Authentication-Results:\s*mx\.google\.com(.*)$/mi', $head, $m)) return [];
  preg_match_all('/dkim=pass[^;]*?header\.(?:i|d)=(?:[^@\s;]*@)?([\w.-]+)/i', $m[1], $d);
  return $d[1];
}
function trusted($list) {
  foreach ($list as $d) foreach (TRUSTED as $t)
    if (strtolower($d) === $t || substr(strtolower($d), -strlen($t) - 1) === ".$t") return true;
  return false;
}
// $all = true: test ke liye aakhri 10 mail, warna sirf trusted domains ki
function mails($gmail, $pass, $all = false) {
  $s = @stream_socket_client('ssl://imap.gmail.com:993', $no, $err, 8);
  if (!$s) throw new Exception("Is hosting se Gmail tak connection nahi bana: $err");
  stream_set_timeout($s, 8); fgets($s);
  $q = function ($v) { return '"'.addcslashes(str_replace(["\r","\n"], '', $v), '"\\').'"'; };
  cmd($s, 'LOGIN '.$q($gmail).' '.$q(preg_replace('/[^A-Za-z]/', '', $pass)));
  cmd($s, 'EXAMINE INBOX');
  $raw = $all ? 'newer_than:2d' : 'newer_than:2d from:('.implode(' OR ', TRUSTED).')';
  preg_match('/\* SEARCH([\d ]*)/', cmd($s, 'UID SEARCH X-GM-RAW '.$q($raw)), $m);
  $ids = preg_split('/\s+/', trim($m[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
  $res = [];
  foreach (array_slice(array_reverse($ids), 0, $all ? 10 : 20) as $uid) {
    $f = cmd($s, "UID FETCH $uid (INTERNALDATE BODY.PEEK[])");
    if (!preg_match('/INTERNALDATE "([^"]+)"/', $f, $d)) continue;
    $msg = literal($f);
    $dom = domains(preg_split("/\r?\n\r?\n/", $msg, 2)[0]);
    $t = text($msg); $paise = null;
    foreach (AMOUNT_RE as $re) if (preg_match($re, $t, $a)) { $paise = (int)round(str_replace(',', '', $a[1]) * 100); break; }
    $res[] = ['id'=>$uid, 'time'=>strtotime($d[1]), 'paise'=>$paise, 'utr'=>preg_match(UTR_RE, $t, $u) ? $u[1] : null,
      'domain'=>$dom[0] ?? null, 'trusted'=>trusted($dom)];
  }
  fclose($s);
  return $res;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    $p = function ($k) { return trim((string)($_POST[$k] ?? '')); };
    $a = $p('action');
    if ($a === 'connect' || $a === 'test') {
      $m = mails($p('gmail'), $p('app_password'), true);
      out(['total'=>count($m), 'mails'=>array_map(function ($x) {
        return ['domain'=>$x['domain'], 'trusted'=>$x['trusted'], 'amount_mila'=>$x['paise'] !== null, 'utr_mila'=>$x['utr'] !== null];
      }, $m)]);
    }
    if ($a === 'time') out(['now'=>time()]);
    if ($a === 'check') {
      $used = explode(',', $p('used'));
      $created = (int)$p('created'); $utr = $p('utr');
      foreach (mails($p('gmail'), $p('app_password')) as $m) {
        if (!$m['trusted'] || $m['paise'] !== (int)$p('paise') || $m['time'] < $created - 30) continue;
        if ($utr !== '' ? $m['utr'] !== $utr : $m['time'] > $created + 330) continue;
        $ref = $m['utr'] ?: 'm'.$m['id'];
        if (!in_array($ref, $used, true)) out(['status'=>'paid', 'ref'=>$ref]);
      }
      out(['status'=>'pending']);
    }
    out(['error'=>'Unknown action'], 400);
  } catch (Throwable $e) { out(['error'=>$e->getMessage()], 500); }
}
?>
<!doctype html>
<html lang="hi">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>UPI Payment</title>
<style>
:root{--bg:#eef3f1;--card:#fff;--ink:#10231d;color-scheme:light}
@media(prefers-color-scheme:dark){:root{--bg:#0d1714;--card:#16241f;--ink:#e6f1ed;color-scheme:dark}}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 system-ui,sans-serif}
main{max-width:360px;margin:16px auto;padding:20px;background:var(--card);border-radius:14px;text-align:center}
input,button,a{box-sizing:border-box;width:100%;padding:12px;margin:6px 0;font:inherit;border-radius:8px;border:1px solid #8aa;background:transparent;color:inherit}
button,a{display:block;background:#08775a;border:0;color:#fff;text-decoration:none}
#qr{display:inline-block;background:#fff;padding:12px}
</style>
</head>
<body>
<main>
  <form id="s">
    <h2>1. Gmail connect karein</h2>
    <input name="gmail" type="email" placeholder="Aapka Gmail" required>
    <input name="app_password" type="password" placeholder="Gmail App Password" required>
    <input name="upi_id" placeholder="Aapki UPI ID" required>
    <input name="payee_name" placeholder="Dukaan ka naam" required>
    <button>Connect karein</button>
    <button type="button" id="test">2. Test karein</button>
    <button type="button" id="forget">Disconnect</button>
  </form>
  <form id="f">
    <h2>3. QR banayein</h2>
    <input name="amount" type="number" min="1" placeholder="Rakam (₹)" required>
    <button>QR banayein</button>
  </form>
  <div id="pay" hidden>
    <h2 id="amt"></h2>
    <div id="qr"></div>
    <a id="link">UPI app mein kholein</a>
    <p id="msg"></p>
    <input id="utr" inputmode="numeric" maxlength="12" placeholder="Der ho gayi? 12 ank ka UTR" hidden>
    <button id="chk" hidden>UTR se jaanchein</button>
    <button id="new">Naya payment</button>
  </div>
  <pre id="log" style="white-space:pre-wrap;text-align:left"></pre>
</main>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
const $ = id => document.getElementById(id);
const load = k => { try { return JSON.parse(localStorage.getItem(k)); } catch { return null; } };
const save = (k, v) => localStorage.setItem(k, JSON.stringify(v));
let cfg = load('cfg'), order, timer;
const log = t => $('log').textContent = t;
async function api(data) {
  const body = new FormData();
  for (const k in data) body.append(k, data[k]);
  const r = await fetch(location.pathname, {method:'POST', body});
  const t = await r.text();
  let d;
  try { d = JSON.parse(t); } catch { throw new Error('Server error ' + r.status + ': ' + t.replace(/<[^>]*>/g, ' ').slice(0, 200)); }
  if (d.error) throw new Error(d.error);
  return d;
}
const fields = () => Object.fromEntries(new FormData($('s')));
if (cfg) { for (const k in cfg) $('s').elements[k].value = cfg[k]; log('Gmail connected hai.'); }
$('s').onsubmit = async e => {
  e.preventDefault(); log('Connect ho raha hai…');
  try { const c = fields(); await api({action:'connect', ...c}); cfg = c; save('cfg', c); log('Gmail connect ho gaya.'); }
  catch (x) { log(x.message); }
};
$('test').onclick = async () => {
  log('Jaanch raha hai…');
  try { log(JSON.stringify(await api({action:'test', ...fields()}), null, 2)); } catch (x) { log(x.message); }
};
$('forget').onclick = () => { localStorage.removeItem('cfg'); cfg = null; $('s').reset(); log('Disconnect ho gaya.'); };
$('f').onsubmit = async e => {
  e.preventDefault();
  if (!cfg) return log('Pehle Gmail connect karein.');
  try {
    const rupees = Math.floor(+e.target.elements.amount.value);
    const paise = rupees * 100 + 1 + Math.floor(Math.random() * 99);
    const {now} = await api({action:'time'});
    order = {paise, created: now, end: Date.now() + 300000};
    const am = (paise / 100).toFixed(2);
    const upi = 'upi://pay?pa=' + encodeURIComponent(cfg.upi_id).replace('%40', '@') + '&pn=' + encodeURIComponent(cfg.payee_name) + '&am=' + am + '&cu=INR';
    $('s').hidden = $('f').hidden = true; $('pay').hidden = false; log('');
    $('amt').textContent = 'Theek ₹' + am + ' bhejein';
    $('link').href = upi;
    $('qr').innerHTML = '';
    new QRCode($('qr'), {text: upi, width: 220, height: 220});
    poll();
  } catch (x) { log(x.message); }
};
async function check(utr) {
  const used = load('used') || [];
  const d = await api({action:'check', ...cfg, paise: order.paise, created: order.created, used: used.join(','), utr});
  if (d.status !== 'paid' || order.done) return order.done;
  order.done = true; clearTimeout(timer);
  save('used', [...used, d.ref].slice(-200));
  $('msg').textContent = '✅ Payment verify ho gaya';
  $('qr').innerHTML = ''; $('link').hidden = $('utr').hidden = $('chk').hidden = true;
  return true;
}
async function poll() {
  const mine = order, left = Math.ceil((mine.end - Date.now()) / 1000);
  $('msg').textContent = left > 0 ? 'Intezaar hai… ' + Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0') : 'Aakhri jaanch…';
  try { if (await check('')) return; log(''); } catch (x) { log(x.message); }
  if (mine !== order) return;
  if (left > -60) timer = setTimeout(poll, 5000);
  else { $('msg').textContent = 'Samay khatm. Paise kat gaye hon to UTR daalein.'; $('utr').hidden = $('chk').hidden = false; }
}
$('chk').onclick = async () => {
  if (!/^\d{12}$/.test($('utr').value)) return log('UTR 12 ank ka hota hai.');
  try { if (!await check($('utr').value)) log('Is UTR ki mail nahi mili.'); } catch (x) { log(x.message); }
};
$('new').onclick = () => location.reload();
</script>
</body>
</html>
