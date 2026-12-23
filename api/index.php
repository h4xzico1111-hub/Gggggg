<?php
// Ek hi file. Server par kuch save nahi hota.
ini_set('display_errors', '0');

// Sirf in domains ki DKIM-pass mail payment maani jayegi
const TRUSTED = ['famapp.in','hdfcbank.net','hdfcbank.bank.in','icicibank.com','icici.bank.in','sbi.co.in','sbi.bank.in',
  'axisbank.com','axis.bank.in','kotak.com','kotak.bank.in','paytm.com','phonepe.com'];
const AMOUNT_RE = [
  '/your payment of\s*(?:Rs\.?|INR|₹)\s*([\d,]+(?:\.\d{1,2})?)\s*is successful/iu',
  '/(?:Rs\.?|INR|₹)\s*([\d,]+(?:\.\d{1,2})?)\s*(?:has been |is )?(?:successfully )?(?:credited|received)/iu',
  '/you(?:\'ve| have)? (?:successfully )?(?:received|been credited with)\s*(?:an amount of )?(?:Rs\.?|INR|₹)\s*([\d,]+(?:\.\d{1,2})?)/iu',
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
function mails($gmail, $pass, $days = 30, $extra = '', $limit = 20) {
  $s = @stream_socket_client('ssl://imap.gmail.com:993', $no, $err, 8);
  if (!$s) throw new Exception("Is hosting se Gmail tak connection nahi bana: $err");
  stream_set_timeout($s, 8); fgets($s);
  $q = function ($v) { return '"'.addcslashes(str_replace(["\r","\n"], '', $v), '"\\').'"'; };
  cmd($s, 'LOGIN '.$q($gmail).' '.$q(preg_replace('/[^A-Za-z]/', '', $pass)));
  cmd($s, 'EXAMINE INBOX');
  $raw = 'newer_than:'.$days.'d from:('.implode(' OR ', TRUSTED).') '.$extra;
  preg_match('/\* SEARCH([\d ]*)/', cmd($s, 'UID SEARCH X-GM-RAW '.$q($raw)), $m);
  $ids = preg_split('/\s+/', trim($m[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
  $res = [];
  foreach (array_slice(array_reverse($ids), 0, $limit) as $uid) {
    $f = cmd($s, "UID FETCH $uid (INTERNALDATE BODY.PEEK[])");
    if (!preg_match('/INTERNALDATE "([^"]+)"/', $f, $d)) continue;
    $msg = literal($f);
    $dom = domains(preg_split("/\r?\n\r?\n/", $msg, 2)[0]);
    $t = text($msg); $paise = null;
    foreach (AMOUNT_RE as $re) if (preg_match($re, $t, $a)) { $paise = (int)round(str_replace(',', '', $a[1]) * 100); break; }
    preg_match('/^Subject:\s*(.+(?:\r?\n[ \t].+)*)/mi', $msg, $sj);
    $res[] = ['subject'=>trim(@iconv_mime_decode($sj[1] ?? '', 2, 'UTF-8') ?: ($sj[1] ?? '')), 'id'=>$uid, 'time'=>strtotime($d[1]), 'paise'=>$paise, 'utr'=>preg_match(UTR_RE, $t, $u) ? $u[1] : null,
      'domain'=>$dom[0] ?? null, 'trusted'=>trusted($dom)];
  }
  fclose($s);
  return $res;
}

// Payment link ko encrypt karne wali key. Is file ko kisi se share na karein.
const APP_KEY = '7901d2dea7f6834be1c6fd27b5de0c24f0e5ecb04b6fbb69b796f633872949f4';
function key_() { return hash('sha256', getenv('APP_SECRET') ?: APP_KEY, true); }
function seal($d) { // link ke andar ki jankari encrypted
  $iv = random_bytes(12);
  $c = openssl_encrypt(json_encode($d), 'aes-256-gcm', key_(), OPENSSL_RAW_DATA, $iv, $tag);
  return rtrim(strtr(base64_encode($iv.$tag.$c), '+/', '-_'), '=');
}
function unseal($t) {
  $r = base64_decode(strtr($t, '-_', '+/'));
  $j = strlen($r) > 28 ? openssl_decrypt(substr($r, 28), 'aes-256-gcm', key_(), OPENSSL_RAW_DATA, substr($r, 0, 12), substr($r, 12, 16)) : false;
  if ($j === false) throw new Exception('Payment link galat ya purana hai');
  return json_decode($j, true);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  header('Cache-Control: no-store');
  try {
    $p = function ($k) { return trim((string)($_POST[$k] ?? '')); };
    $a = $p('action');
    $link = function ($t) { return 'https://'.$_SERVER['HTTP_HOST'].strtok($_SERVER['REQUEST_URI'], '?').'#p='.$t; };
    $amount = function () use ($p) {
      $r = (int)$p('amount');
      if ($r < 1 || $r > 100000) throw new Exception('Rakam 1 se 100000 tak rakhein');
      return $r*100 - 1;
    };
    if ($a === 'history') {
      $days = in_array((int)$p('days'), [1, 7, 30], true) ? (int)$p('days') : 7;
      $list = [];
      foreach (mails($p('gmail'), $p('app_password'), $days, '', 40) as $x)
        if ($x['trusted'] && $x['paise'] !== null) $list[] = ['id'=>$x['id'], 'amount'=>number_format($x['paise']/100, 2), 'utr'=>$x['utr'], 'at'=>$x['time'], 'subject'=>$x['subject']];
      out(['list'=>$list]);
    }
    if ($a === 'apikey' || $a === 'create') {
      if ($p('upi_id') === '' || $p('payee_name') === '') throw new Exception('UPI ID aur naam bharein');
      $u = ['g'=>$p('gmail'), 'a'=>$p('app_password'), 'u'=>$p('upi_id'), 'n'=>$p('payee_name')];
      mails($u['g'], $u['a'], 1, '', 1); // login jaanch
      if ($a === 'apikey') out(['key'=>seal($u + ['k'=>1])]);
      out(['token'=>seal($u + ['p'=>$amount(), 'c'=>time(), 'd'=>0, 'r'=>''])]);
    }
    if ($a === 'api_create') {
      $u = unseal($p('key'));
      if (empty($u['k'])) throw new Exception('API key galat hai');
      unset($u['k']);
      $paise = $amount();
      $t = seal($u + ['p'=>$paise, 'c'=>time(), 'd'=>max(0, min(3660, (int)$p('plan_days'))), 'r'=>substr($p('ref'), 0, 60)]);
      out(['token'=>$t, 'url'=>$link($t), 'amount'=>number_format($paise/100, 2, '.', '')]);
    }
    if ($a === 'info' || $a === 'check' || $a === 'api_status') {
      $o = unseal($p('token'));
      if (empty($o['p'])) throw new Exception('Payment link galat hai');
      if ($a === 'info') out(['amount'=>number_format($o['p']/100, 2, '.', ''), 'upi'=>$o['u'], 'name'=>$o['n']]);
      $utr = $p('utr');
      if (!preg_match('/^\d{12}$/', $utr)) throw new Exception('12 ank ka sahi UTR daalein');
      foreach (mails($o['g'], $o['a'], 30, $utr, 5) as $m)
        if ($m['trusted'] && $m['utr'] === $utr && $m['paise'] === $o['p'] && $m['time'] >= $o['c'] - 30) {
          $days = $o['d'] ?? 0;
          out(['status'=>'paid', 'utr'=>$utr, 'at'=>$m['time'], 'amount'=>number_format($o['p']/100, 2, '.', ''),
            'ref'=>$o['r'] ?? '', 'plan_days'=>$days, 'valid_till'=>$days ? $m['time'] + $days*86400 : null]);
        }
      out(['status'=>'pending']);
    }
    throw new Exception('Unknown action');
  } catch (Throwable $e) { out(['error'=>$e->getMessage()], 400); }
}
?>
<!doctype html>
<html lang="hi">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>Secure UPI Payment</title>
<style>
:root{--bg:#f3e9df;--card:#fffaf5;--ink:#3b2416;--mute:#8a6a55;--line:#e4d0bf;--field:#fff;--go:#7a4522;--go2:#a8672f;--ok:#3f7d4a;color-scheme:light}
@media(prefers-color-scheme:dark){:root{--bg:#1b110b;--card:#2a1b12;--ink:#f6e9de;--mute:#c4a48d;--line:#4a3222;--field:#21150e;--go:#8d5129;--go2:#b9773c;--ok:#4f9a5c;color-scheme:dark}}
*{box-sizing:border-box}[hidden]{display:none!important}
body{margin:0;min-height:100vh;padding:20px 14px;background:radial-gradient(circle at top,var(--line),var(--bg) 70%);color:var(--ink);font:16px/1.5 system-ui,sans-serif}
main{max-width:400px;margin:auto;padding:26px 22px;background:var(--card);border:1px solid var(--line);border-top:6px solid var(--go);border-radius:22px;box-shadow:0 14px 36px #3b241633;text-align:center}
h1{font-size:22px;margin:0 0 18px}
input,select,button,.btn{display:block;width:100%;padding:14px;margin:10px 0;font:inherit;border-radius:12px;border:1.5px solid var(--line);background:var(--field);color:var(--ink);text-decoration:none}
input:focus{outline:2px solid var(--go2);border-color:transparent}
button,.btn{cursor:pointer;font-weight:600}
.main{background:linear-gradient(135deg,var(--go),var(--go2));border:0;color:#fff;box-shadow:0 6px 16px #7a452255}
button:active,.btn:active{transform:scale(.98)}button:disabled{opacity:.6}
.amt{font-size:46px;font-weight:800;color:var(--go2)}.mute{color:var(--mute);font-size:14px}
#qr{display:inline-block;background:#fff;padding:14px;border:4px solid var(--go);border-radius:18px;margin:14px 0}
.tick{width:92px;height:92px;margin:14px auto;border-radius:50%;background:var(--ok);color:#fff;font-size:54px;line-height:92px;animation:pop .4s ease-out}
@keyframes pop{from{transform:scale(0)}80%{transform:scale(1.1)}}
.row{display:flex;justify-content:space-between;gap:10px;text-align:left;padding:12px;margin:8px 0;border:1px solid var(--line);border-radius:12px;background:var(--field)}
.row button{width:auto;margin:4px 0 0;padding:2px 10px;font-size:12px}
.row b{color:var(--ok);white-space:nowrap;font-size:18px}.row small{display:block;color:var(--mute)}
#msg{font-weight:600}
#log{white-space:pre-wrap;text-align:left;font-size:13px;overflow-wrap:anywhere;color:var(--mute)}
</style>
</head>
<body>
<main>
  <section id="admin" hidden>
    <h1>☕ Payment link banayein</h1>
    <form id="f">
      <input name="gmail" type="email" placeholder="Aapka Gmail" required>
      <input name="app_password" type="password" placeholder="Gmail App Password" required>
      <input name="upi_id" placeholder="Aapki UPI ID" required>
      <input name="payee_name" placeholder="Dukaan ka naam" required>
      <input name="amount" type="number" min="1" placeholder="Rakam (₹), link ke liye">
      <button class="main">Link banayein</button>
      <button type="button" id="mkkey">API key banayein</button>
      <select id="days"><option value="1">Aaj / 24 ghante</option><option value="7" selected>Pichhle 7 din</option><option value="30">Pichhle 30 din</option></select>
      <button type="button" id="hist">Payments dekhein</button>
    </form>
    <div id="list"></div>
    <div id="made" hidden>
      <input id="url" readonly>
      <button id="share" class="main">Link bhejein</button>
      <a id="open" class="btn" target="_blank">Link kholein</a>
    </div>
  </section>
  <section id="pay" hidden>
    <div class="mute">Payment karein</div>
    <h1 id="name"></h1>
    <div class="amt" id="amt"></div>
    <div id="box">
      <div id="qr"></div>
      <a id="gpay" class="btn main">Google Pay</a>
      <a id="phonepe" class="btn main">PhonePe</a>
      <a id="paytm" class="btn main">Paytm</a>
      <a id="upi" class="btn">Koi aur UPI app</a>
      <p class="mute">Theek itni hi rakam bhejein. Page khula rakhein.</p>
    </div>
    <div id="done" hidden><div class="tick">✓</div><h1>Payment successful</h1><p class="mute" id="ref"></p></div>
    <p id="msg"></p>
    <form id="vf">
      <p class="mute">Pay karne ke baad UTR / UPI Ref No. daalein</p>
      <input id="utr" inputmode="numeric" maxlength="12" pattern="\d{12}" placeholder="12 ank ka UTR" required>
      <button class="main">Payment verify karein</button>
    </form>
  </section>
  <p id="log"></p>
</main>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
const $ = id => document.getElementById(id);
const log = t => $('log').textContent = t;
async function api(data) {
  const r = await fetch(location.pathname, {method:'POST', body:new URLSearchParams(data)});
  const t = await r.text();
  let d;
  try { d = JSON.parse(t); } catch { throw new Error('Server error ' + r.status); }
  if (d.error) throw new Error(d.error);
  return d;
}
const token = new URLSearchParams(location.hash.slice(1)).get('p');
window.onhashchange = () => location.reload();

if (!token) {
  $('admin').hidden = false;
  const f = $('f');
  try { const c = JSON.parse(localStorage.getItem('cfg')); for (const k in c) if (f.elements[k]) f.elements[k].value = c[k]; } catch {}
  const data = () => Object.fromEntries(new FormData(f));
  const run = async (action, then) => {
    const b = f.querySelectorAll('button'); b.forEach(x => x.disabled = true); log('Ruk jaiye…');
    try {
      const d = data(), res = await api({action, ...d});
      delete d.amount; try { localStorage.setItem('cfg', JSON.stringify(d)); } catch {}
      log(''); then(res);
    } catch (x) { log(x.message); }
    b.forEach(x => x.disabled = false);
  };
  f.onsubmit = e => { e.preventDefault(); run('create', d => {
    const url = location.origin + location.pathname + '#p=' + d.token;
    $('url').value = $('open').href = url; $('made').hidden = false;
  }); };
  $('mkkey').onclick = () => { if (f.reportValidity()) run('apikey', d => log('Aapki API key (gupt rakhein):\n' + d.key)); };
  let hidden = []; try { hidden = JSON.parse(localStorage.getItem('hidden')) || []; } catch {}
  $('hist').onclick = async () => {
    log('Ruk jaiye…');
    try {
      const d = await api({action:'history', days:$('days').value, ...data()});
      const list = d.list.filter(x => !hidden.includes(x.id));
      $('list').replaceChildren(...list.map(x => {
        const el = n => document.createElement(n), row = el('div'), info = el('div'), side = el('div'), sm = el('small'), amt = el('b'), del = el('button');
        const age = Math.floor((Date.now()/1000 - x.at) / 86400);
        row.className = 'row'; info.textContent = x.subject; amt.textContent = '₹' + x.amount; del.textContent = 'Delete'; del.type = 'button';
        sm.textContent = (age ? age + ' din pehle' : '24 ghante ke andar') + ' · ' + new Date(x.at*1000).toLocaleString('en-IN') + (x.utr ? ' · UTR ' + x.utr : '');
        del.onclick = () => { if (del.textContent === 'Delete') return del.textContent = 'Pakka?'; hidden.push(x.id); try { localStorage.setItem('hidden', JSON.stringify(hidden.slice(-500))); } catch {} row.remove(); };
        info.append(sm); side.append(amt, del); row.append(info, side); return row;
      }));
      log(list.length ? list.length + ' payments' : 'Koi payment nahi mili.');
    } catch (x) { log(x.message); }
  };
  $('share').onclick = async () => {
    try {
      if (navigator.share) await navigator.share({title:'Payment link', url:$('url').value});
      else { await navigator.clipboard.writeText($('url').value); log('Link copy ho gaya.'); }
    } catch {}
  };
} else {
  $('pay').hidden = false;
  let timer;
  const key = 'utr:' + token.slice(0, 24);
  const show = d => {
    $('box').hidden = $('vf').hidden = true; $('done').hidden = false; $('msg').textContent = ''; log('');
    $('ref').textContent = 'UTR: ' + d.utr + ' · ' + new Date(d.at * 1000).toLocaleString('en-IN');
  };
  const verify = async (utr, tries) => {
    clearTimeout(timer);
    try {
      const d = await api({action:'check', token, utr});
      if (d.status === 'paid') return show(d);
      log(tries > 1 ? 'UTR jaanch rahe hain…' : 'Yeh UTR abhi match nahi hua. UTR aur rakam jaanch kar dobara try karein.');
    } catch (x) { log(x.message); }
    if (tries > 1) timer = setTimeout(verify, 6000, utr, tries - 1);
  };
  $('vf').onsubmit = e => {
    e.preventDefault();
    const utr = $('utr').value;
    try { localStorage.setItem(key, utr); } catch {}
    log('UTR jaanch rahe hain…'); verify(utr, 15);
  };
  api({action:'info', token}).then(d => {
    $('name').textContent = d.name; $('amt').textContent = '₹' + d.amount;
    const link = 'upi://pay?pa=' + encodeURIComponent(d.upi).replace('%40','@') + '&pn=' + encodeURIComponent(d.name) + '&am=' + d.amount + '&cu=INR';
    const q = link.slice(link.indexOf('?'));
    $('upi').href = link; $('gpay').href = 'tez://upi/pay' + q; $('phonepe').href = 'phonepe://pay' + q; $('paytm').href = 'paytmmp://pay' + q;
    new QRCode($('qr'), {text: link, width: 220, height: 220, colorDark: '#3b2416', colorLight: '#ffffff'});
        let saved; try { saved = localStorage.getItem(key); } catch {}
    if (saved) { $('utr').value = saved; verify(saved, 1); }
  }).catch(x => log(x.message));
}
</script>
</body>
</html>
