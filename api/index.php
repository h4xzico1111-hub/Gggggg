<?php
// Ek hi file. Login aur user ka data private GitHub repo mein save hota hai.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('X-Content-Type-Options: nosniff');

// SECRET: is file ko GitHub par commit na karein, kisi ko na bhejein. Environment variables ho to wahi chalenge.
define('WORKER_URL', getenv('WORKER_URL') ?: 'https://akaianimelogin.xoje.workers.dev');
define('WORKER_KEY', getenv('WORKER_KEY') ?: 'b21e66ecf00afedcb01c5f143e873ecd1abc573a99317579a612ccc06dc7c109');
define('APP_KEY', getenv('APP_SECRET') ?: '7901d2dea7f6834be1c6fd27b5de0c24f0e5ecb04b6fbb69b796f633872949f4');

// Sirf in domains ki DKIM-pass mail payment maani jayegi
const TRUSTED = ['famapp.in','hdfcbank.net','hdfcbank.bank.in','icicibank.com','icici.bank.in','sbi.co.in','sbi.bank.in',
  'axisbank.com','axis.bank.in','kotak.com','kotak.bank.in','paytm.com','phonepe.com'];
const AMOUNT_RE = [
  '/your payment of\s*(?:Rs\.?|INR|₹)\s*(\d[\d,]*(?:\.\d{1,2})?)\s*is successful/iu',
  '/(?:Rs\.?|INR|₹)\s*(\d[\d,]*(?:\.\d{1,2})?)\s*(?:has been |is )?(?:successfully )?(?:credited|received)/iu',
  '/you(?:\'ve| have)? (?:successfully )?(?:received|been credited with)\s*(?:an amount of )?(?:Rs\.?|INR|₹)\s*(\d[\d,]*(?:\.\d{1,2})?)/iu',
];
const UTR_RE = '/(?:UPI|UTR|Ref|Transaction ID)\D{0,40}(?<!\d)(\d{12})(?!\d)/i';

// Official brand page se icon ki image URL yahan daalein (khali = sirf naam)
const ICONS = [
  'gpay'=>'https://img.icons8.com/color/1200/google-pay.jpg',
  'phonepe'=>'https://play-lh.googleusercontent.com/ARGoCZk-5QCKPpyTsGhn1WahhPbVMa95T1U7clwnI8gjtW-YNY96rAANqFkuENbU35IbYF2Gjg2UjZXA495x0A=s0-br30',
  'paytm'=>'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcQ3iee35m9fLu1ELN3jc0pXJREzJezG3zBmREFThREtew',
];


function out($d, $code = 200) { http_response_code($code); header('Content-Type: application/json'); echo json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE); exit; }

// UTF-8 akshar beech mein na kate
function cut($s, $n) { return preg_match('/^.{0,'.(int)$n.'}/us', (string)$s, $m) ? $m[0] : ''; }
// Simple file-based rate limit (per server)
function rateLimit($bucket, $max, $window) {
  $f = @fopen(sys_get_temp_dir().'/rl_'.hash('sha256', APP_KEY.'|'.$bucket), 'c+');
  if (!$f) return;
  flock($f, LOCK_EX);
  $now = time();
  $hits = array_values(array_filter((array)json_decode((string)stream_get_contents($f), true), function ($t) use ($now, $window) { return $t > $now - $window; }));
  $blocked = count($hits) >= $max;
  if (!$blocked) $hits[] = $now;
  ftruncate($f, 0); rewind($f); fwrite($f, json_encode($hits)); fclose($f);
  if ($blocked) out(['error'=>'Too many requests. Please try again shortly.'], 429);
}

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
  throw new Exception('Gmail connection closed');
}
function literal($r) {
  return preg_match('/\{(\d+)\}\r\n/', $r, $m, PREG_OFFSET_CAPTURE) ? substr($r, $m[0][1] + strlen($m[0][0]), (int)$m[1][0]) : '';
}
function text($raw, $depth = 0) {
  if ($depth > 8) return '';
  [$h, $b] = array_pad(preg_split("/\r?\n\r?\n/", $raw, 2), 2, '');
  $h = preg_replace("/\r?\n[ \t]+/", ' ', $h);
  if (preg_match('/^Content-Type:\s*multipart\/.*?boundary="?([^";\r\n]+)/mi', $h, $m)) {
    $t = ''; foreach (array_slice(explode('--'.$m[1], $b), 1) as $p) $t .= ' '.text(ltrim($p), $depth + 1); return $t;
  }
  if (preg_match('/^Content-Transfer-Encoding:\s*base64/mi', $h)) $b = base64_decode($b);
  elseif (preg_match('/^Content-Transfer-Encoding:\s*quoted-printable/mi', $h)) $b = quoted_printable_decode($b);
  if (preg_match('/^Content-Type:[^\n]*?charset="?([\w.:-]+)/mi', $h, $c) && strcasecmp($c[1], 'utf-8') && function_exists('iconv'))
    $b = @iconv($c[1], 'UTF-8//IGNORE', $b) ?: $b;
  $b = preg_replace('/<(style|script)\b.*?<\/\1>/is', ' ', $b);
  $b = html_entity_decode(strip_tags(str_replace('<', ' <', $b)), ENT_QUOTES, 'UTF-8');
  return preg_replace('/[\s\x{00A0}]+/u', ' ', $b) ?? $b;
}
function domains($head) { // sirf Gmail ka sabse upar wala result
  $head = preg_replace("/\r?\n[ \t]+/", ' ', $head);
  if (!preg_match('/^Authentication-Results:\s*mx\.google\.com(.*)$/mi', $head, $m)) return [];
  // Quoted text aur comments hatao: inmein bhejne wala nakli "dkim=pass" chhupa sakta hai
  $v = preg_replace('/"(?:\\\\.|[^"\\\\])*"/', '""', $m[1]);
  do { $v = preg_replace('/\([^()]*\)/', ' ', $v, -1, $n); } while ($n);
  $found = [];
  foreach (explode(';', $v) as $part)
    if (preg_match('/^\s*dkim=pass\b/i', $part) && preg_match_all('/\sheader\.(?:i|d)=(?:[^@\s]*@)?([\w.-]+)/i', $part, $d))
      $found = array_merge($found, $d[1]);
  return $found;
}
function trusted($list) {
  foreach ($list as $d) foreach (TRUSTED as $t)
    if (strtolower($d) === $t || substr(strtolower($d), -strlen($t) - 1) === ".$t") return true;
  return false;
}
// Sirf trusted domains ki mail
function mails($gmail, $pass, $days = 30, $extra = '', $limit = 20) {
  $s = @stream_socket_client('ssl://imap.gmail.com:993', $no, $err, 8);
  if (!$s) throw new Exception("This host could not connect to Gmail: $err");
  stream_set_timeout($s, 8);
  if (strpos((string)fgets($s), '* OK') !== 0) throw new Exception('Gmail did not respond');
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
    $res[] = ['subject'=>trim((function_exists('iconv_mime_decode') ? @iconv_mime_decode($sj[1] ?? '', 2, 'UTF-8') : '') ?: ($sj[1] ?? '')), 'id'=>$uid, 'time'=>strtotime($d[1]), 'paise'=>$paise, 'utr'=>preg_match(UTR_RE, $t, $u) ? $u[1] : null,
      'txn'=>preg_match_all('/(?:transaction|txn|order|reference)\s*(?:id|no\.?|number)?\s*(?:is\s+)?[:#\-]?\s*((?=[A-Z]*\d)[A-Z0-9]{10,35})\b/i', $t, $x) ? array_map('strtoupper', $x[1]) : [],
      'domain'=>$dom[0] ?? null, 'trusted'=>trusted($dom)];
  }
  fclose($s);
  return $res;
}

// Payment link ko encrypt karne wali key
function key_() {
  if (APP_KEY === '') throw new RuntimeException('APP_KEY is not set');
  return hash('sha256', APP_KEY, true);
}
function sealKey($u) {
  $u = array_map(function ($x) { return preg_replace('/[\x00-\x1F\x7F]/', '', (string)$x); }, $u); // newline se field na khiske
  $v = implode("\n", ['K', preg_replace('/@gmail\.com$/i', '', $u['g']), preg_replace('/[^A-Za-z]/', '', $u['a']), $u['u'], $u['n'] === 'Anisol' ? '' : $u['n'], $u['pl'] ?? '', bin2hex(random_bytes(6))]);
  $iv = substr(hash_hmac('sha256', $v, key_(), true), 0, 12);
  $c = openssl_encrypt($v, 'aes-256-gcm', key_(), OPENSSL_RAW_DATA, $iv, $tag);
  return rtrim(strtr(base64_encode($iv.$tag.$c), '+/', '-_'), '=');
}
function seal($d) { // link ke andar ki jankari encrypted
  $iv = random_bytes(12);
  $c = openssl_encrypt(json_encode($d, JSON_THROW_ON_ERROR), 'aes-256-gcm', key_(), OPENSSL_RAW_DATA, $iv, $tag);
  return rtrim(strtr(base64_encode($iv.$tag.$c), '+/', '-_'), '=');
}
function unseal($t) {
  $r = base64_decode(strtr($t, '-_', '+/'));
  $j = strlen($r) > 28 ? openssl_decrypt(substr($r, 28), 'aes-256-gcm', key_(), OPENSSL_RAW_DATA, substr($r, 0, 12), substr($r, 12, 16)) : false;
  if ($j === false) throw new Exception('Invalid or old payment link');
  if (substr($j, 0, 2) === "K\n") {
    [, $g, $a, $u, $n, $pl] = array_pad(explode("\n", $j), 7, '');
    return ['g'=>strpos($g, '@') === false ? "$g@gmail.com" : $g, 'a'=>$a, 'u'=>$u, 'n'=>$n ?: 'Anisol', 'k'=>1, 'pl'=>$pl];
  }
  $d = json_decode($j, true);
  if (!is_array($d)) throw new Exception('Invalid or old payment link');
  return $d;
}

// Ek hi token ke alag-alag roop (extra akshar) ek hi ID banein
function canon($t) { return rtrim(strtr(base64_encode((string)base64_decode(strtr((string)$t, '-_', '+/'))), '+/', '-_'), '='); }
function kid($key) { return substr(hash('sha256', canon($key)), 0, 32); }
function adminSecret($key) { return hash_hmac('sha256', 'admin|'.canon($key), key_()); }
function keyAlive($db, $id) { if (isset($db['revoked_keys'][$id])) throw new Exception('This API key has been disabled'); }

// Is key se aaya paisa: aaj, 7 days, 30 days (India ke din ke hisaab se, aaj shamil)
function payStats($orders, $id) {
  $day = (new DateTime('today', new DateTimeZone('Asia/Kolkata')))->getTimestamp();
  $from = ['today'=>$day, 'days_7'=>$day - 6*86400, 'days_30'=>$day - 29*86400];
  $sum = array_fill_keys(array_keys($from), ['count'=>0, 'paise'=>0]);
  foreach ($orders as $o) {
    if (($o['kid'] ?? '') !== $id) continue;
    foreach ($from as $k => $t) if (($o['at'] ?? 0) >= $t) { $sum[$k]['count']++; $sum[$k]['paise'] += (int)round((float)$o['amount'] * 100); }
  }
  return array_map(function ($x) { return ['count'=>$x['count'], 'amount'=>number_format($x['paise']/100, 2, '.', '')]; }, $sum);
}

// Admin: panel (login + us key ka Gmail/App Password) ya server (key + admin_secret)
function adminAction($a, $p) {
  $key = $p('key'); $k = unseal($key);
  if (empty($k['k'])) throw new Exception('Invalid API key');
  if ($p('admin_secret') !== '') {
    if (!hash_equals(adminSecret($key), $p('admin_secret'))) throw new Exception('Invalid admin key');
    if ($a !== 'key_revoke') { [$db] = ghRead('appdata.json'); keyAlive($db, kid($key)); }
  } else {
    $g = strtolower($p('gmail')); if (strpos($g, '@') === false) $g .= '@gmail.com';
    if (!me() || $g !== strtolower($k['g']) || !hash_equals(preg_replace('/[^A-Za-z]/', '', $k['a']), preg_replace('/[^A-Za-z]/', '', $p('app_password'))))
      throw new Exception('You do not have admin access for this API key');
  }
  $id = kid($key);
  if ($a === 'admin_secret') {
    $full = 'adm_'.canon($key).'.'.adminSecret($key);
    $short = 'a'.substr(hash('sha256', 'short|'.adminSecret($key)), 0, 24); // API key se andaza nahi lag sakta
    ghUpdate('appdata.json', function ($all) use ($short, $full) { $all['keys'][$short] = seal(['adm'=>$full]); return $all; });
    out(['admin_key'=>$short]);
  }
  if ($a === 'key_revoke') {
    ghUpdate('appdata.json', function ($all) use ($id) { $all['revoked_keys'][$id] = time(); return $all; });
    out(['ok'=>1]);
  }
  if ($a === 'sub_revoke' || $a === 'sub_restore') {
    $oid = $p('id');
    ghUpdate('appdata.json', function ($all) use ($id, $oid, $a) {
      if (($all['orders'][$oid]['kid'] ?? '') !== $id) throw new Exception('Subscription not found');
      if ($a === 'sub_revoke') $all['orders'][$oid]['revoked'] = time(); else unset($all['orders'][$oid]['revoked']);
      return $all;
    });
    error_log("akai: $a key=$id order=$oid");
    out(['ok'=>1]);
  }
  [$db] = ghRead('appdata.json');
  $pay = payStats($db['orders'] ?? [], $id);
  if ($a === 'stats') out(['payments'=>$pay]);
  $list = []; $n = ['active'=>0, 'expired'=>0, 'revoked'=>0]; $users = [];
  foreach ($db['orders'] ?? [] as $oid => $o) {
    if (($o['kid'] ?? '') !== $id || empty($o['plan_days'])) continue;
    $st = !empty($o['revoked']) ? 'revoked' : (($o['valid_till'] ?? 0) > time() ? 'active' : 'expired');
    $n[$st]++; if ($st === 'active') $users[$o['ref'] ?? ''] = 1;
    $list[] = ['id'=>(string)$oid, 'ref'=>$o['ref'] ?? '', 'plan_days'=>$o['plan_days'], 'amount'=>$o['amount'], 'paid_at'=>$o['at'], 'valid_till'=>$o['valid_till'], 'status'=>$st];
  }
  usort($list, function ($x, $y) { return $y['paid_at'] <=> $x['paid_at']; });
  out($n + ['payments'=>$pay, 'total'=>count($list), 'active_users'=>count($users), 'list'=>$list]);
}

// ===== GitHub storage =====
function http($url, $method = 'GET', $head = [], $body = null) {
  static $c;
  if ($c) curl_reset($c); else $c = curl_init(); // connection dobara use = tez
  curl_setopt_array($c, [CURLOPT_URL=>$url, CURLOPT_RETURNTRANSFER=>true, CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_HTTPHEADER=>$head, CURLOPT_USERAGENT=>'AkaiAnimeIndia', CURLOPT_TIMEOUT=>15, CURLOPT_CONNECTTIMEOUT=>6]);
  if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $body);
  $r = curl_exec($c); $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
  if ($r === false) throw new Exception('Could not connect to the server');
  return [$code, json_decode($r, true)];
}
function gh($path, $method = 'GET', $body = null) {
  if (!WORKER_URL) throw new Exception('Worker URL is not set');
  [$code, $r] = http(rtrim(trim(WORKER_URL), '/')."/$path", $method, ['X-Key: '.WORKER_KEY, 'Content-Type: application/json'], $body === null ? null : json_encode($body));
  if ($code === 403 && $r === null) throw new Exception('Worker key and website key do not match');
  if ($code === 401) throw new Exception('The Worker GitHub token is invalid or revoked');
  return [$code, $r];
}
function ghRead($file) {
  [$code, $r] = gh("contents/$file");
  if ($code === 404) return [[], null];
  if ($code !== 200) throw new Exception("Could not load data from GitHub ($code)");
  if (!isset($r['sha'], $r['content'])) throw new Exception("Incomplete reply from GitHub"); // adhoore data se overwrite na ho
  $b = $r['content'];
  if ($b === '' && (($r['encoding'] ?? '') === 'none' || ($r['size'] ?? 0) > 0)) { // 1MB se badi file
    [$c2, $blob] = gh("git/blobs/{$r['sha']}");
    if ($c2 !== 200 || empty($blob['content'])) throw new Exception("Could not read the large file from GitHub");
    $b = $blob['content'];
  }
  if (($r['encoding'] ?? '') === 'none') { // 1 MB se badi file
    [$code, $x] = gh('git/blobs/'.$r['sha']);
    if ($code !== 200) throw new Exception("Could not load data from GitHub ($code)");
    $b = $x['content'];
  }
  $raw = trim((string)base64_decode($b));
  $d = $raw === '' ? [] : json_decode($raw, true);
  if (!is_array($d)) throw new Exception("$file has invalid JSON");
  return [$d, $r['sha']];
}
function ghUpdate($file, $change) {
  // lock: do request ek saath likhkar ek hi UTR do baar darj na kar dein
  $lock = fopen(sys_get_temp_dir().'/akai_'.hash('sha256', APP_KEY.$file).'.lock', 'c');
  if (!$lock || !flock($lock, LOCK_EX)) throw new Exception('Server is busy, please try again');
  for ($i = 0; $i < 6; $i++) {
    [$d, $sha] = ghRead($file);
    $d = $change($d);
    $body = ['message'=>"Update $file", 'content'=>base64_encode(json_encode($d, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR))];
    if ($sha) $body['sha'] = $sha;
    [$code] = gh("contents/$file", 'PUT', $body);
    if ($code === 200 || $code === 201) { fclose($lock); return; } // exception par PHP lock khud chhod deta hai
    if ($code !== 409 && $code !== 422) break;
    usleep(random_int(200000, 700000));
  }
  throw new Exception("Could not save to GitHub ($code)");
}

define('LINK_MIN', 30); // link kitne minute chalega
function shortLink($token) {
  $abc = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789'; $id = '';
  for ($i = 0; $i < 8; $i++) $id .= $abc[random_int(0, strlen($abc) - 1)];
  ghUpdate('appdata.json', function ($all) use ($id, $token) {
    foreach ($all['links'] ?? [] as $k => $l) if ($l['x'] < time() - 3*86400) unset($all['links'][$k]);
    if (isset($all['links'][$id])) throw new Exception('Please try again');
    $all['links'][$id] = ['t'=>$token, 'x'=>time() + LINK_MIN*60];
    return $all;
  });
  return $id;
}

// ===== Login session =====
function setSession($value, $expires) { setcookie('__Host-akai', $value, ['expires'=>$expires, 'path'=>'/', 'secure'=>true, 'httponly'=>true, 'samesite'=>'Strict']); }
function startSession($email) { $x = time() + 7*86400; setSession(seal(['s'=>$email, 'x'=>$x]), $x); }
function me() {
  try { $s = unseal($_COOKIE['__Host-akai'] ?? ''); } catch (Throwable $e) { return null; }
  return !empty($s['s']) && ($s['x'] ?? 0) > time() ? $s['s'] : null;
}
function cacheFile($email) { return sys_get_temp_dir().'/u_'.hash('sha256', $email); }
function userData($email) {
  $f = cacheFile($email);
  if (is_file($f) && time() - filemtime($f) < 60) try { return unseal(file_get_contents($f)); } catch (Throwable $e) {}
  [$d] = ghRead('appdata.json');
  if (!isset($d['data'][$email])) return [];
  @file_put_contents($f, $d['data'][$email]);
  return unseal($d['data'][$email]);
}
// Mata/Pita ka naam: space aur capital-small ka farak nahi padta
function recName($v) { return substr(hash('sha256', strtolower(preg_replace('/\s+/u', '', (string)$v))), 0, 64); }
function recCheck($p) {
  if (!in_array($p('parent'), ['maa', 'papa'], true) || strlen(preg_replace('/\s+/u', '', $p('parent_name'))) < 2) throw new Exception('Choose Mother or Father and enter the name');
  return ['q'=>$p('parent'), 'rec'=>password_hash(recName($p('parent_name')), PASSWORD_DEFAULT)];
}
function authAction($a, $p) {
  if (isset($_SERVER['HTTP_ORIGIN']) && parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_HOST) !== strtok($_SERVER['HTTP_HOST'], ':'))
    throw new Exception('Galat origin');
  if ($a === 'logout') { setSession('', 1); out(['ok'=>1]); }
  if ($a === 'save') {
    $email = me();
    if (!$email) throw new Exception('Please log in again');
    $raw = $p('data'); $d = json_decode($raw, true);
    if (!is_array($d) || strlen($raw) > 200000) throw new Exception('Invalid data');
    $blob = seal(array_intersect_key($d, ['cfg'=>1, 'apis'=>1, 'hidden'=>1, 'theme'=>1])); // encrypted save
    $c = is_array($d['cfg'] ?? null) ? $d['cfg'] : [];
    $apis = array_values(array_filter(is_array($d['apis'] ?? null) ? $d['apis'] : [], 'is_array'));
    $info = ['email'=>$email, 'gmail'=>$c['gmail'] ?? '', 'app_password'=>empty($c['app_password']) ? 'not added' : 'saved (encrypted)',
      'upi_id'=>$c['upi_id'] ?? '', 'dukaan'=>$c['payee_name'] ?? '', 'api_count'=>count($apis),
      'apis'=>array_map(function ($k) { return ['naam'=>$k['name'] ?? '', 'plans'=>$k['plans'] ?? [], 'bani'=>gmdate('Y-m-d H:i', (int)(($k['at'] ?? 0) / 1000) + 19800).' IST']; }, $apis)];
    ghUpdate('appdata.json', function ($all) use ($email, $blob, $info) { $all['users'][$email] = $info; $all['data'][$email] = $blob; return $all; });
    @file_put_contents(cacheFile($email), $blob);
    out(['ok'=>1]);
  }
  if ($a === 'recovery') { // purane account: login ke baad naam jodein
    $email = me();
    if (!$email) throw new Exception('Please log in again');
    [$db] = ghRead('Login.json');
    if (!password_verify($p('password'), $db['users'][$email]['pass'] ?? '')) throw new Exception('Wrong password');
    $r = recCheck($p);
    ghUpdate('Login.json', function ($db) use ($email, $r) { $db['users'][$email] = array_merge($db['users'][$email], $r); return $db; });
    out(['ok'=>1]);
  }
  $email = strtolower($p('email')); $pw = $p('password');
  if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pw) < 8 || strlen($pw) > 72) throw new Exception('Enter a valid email and a password of at least 8 characters');
  if ($a === 'signup') {
    $name = cut($p('name'), 60); $r = recCheck($p);
    ghUpdate('Login.json', function ($db) use ($email, $pw, $name, $r) {
      if (isset($db['users'][$email])) throw new Exception('An account with this email already exists');
      $db['users'][$email] = ['email'=>$email, 'name'=>$name, 'pass'=>password_hash($pw, PASSWORD_DEFAULT), 'created'=>time()] + $r;
      return $db;
    });
  } elseif ($a === 'reset') {
    rateLimit('reset|'.$email, 5, 3600); // ek account par ghante mein 5 koshish
    [$db] = ghRead('Login.json'); $u = $db['users'][$email] ?? [];
    $ok = password_verify(recName($p('parent_name')), $u['rec'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi')
      && !empty($u['rec']) && $p('parent') === $u['q'];
    if (!$ok) throw new Exception('Details do not match');
    ghUpdate('Login.json', function ($db) use ($email, $pw) {
      $db['users'][$email]['pass'] = password_hash($pw, PASSWORD_DEFAULT);
      unset($db['users'][$email]['fail'], $db['users'][$email]['lock']);
      return $db;
    });
  } else {
    [$db] = ghRead('Login.json'); $u = $db['users'][$email] ?? [];
    if (($u['lock'] ?? 0) > time()) throw new Exception('Too many wrong attempts. Try again in 5 minutes.');
    // account na ho tab bhi utna hi samay lage
    $ok = password_verify($pw, $u['pass'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi') && !empty($u['pass']);
    if (!$ok && $u) ghUpdate('Login.json', function ($db) use ($email) {
      $n = ($db['users'][$email]['fail'] ?? 0) + 1;
      $db['users'][$email]['fail'] = $n % 5;
      if ($n >= 5) $db['users'][$email]['lock'] = time() + 300;
      return $db;
    });
    if (!$ok) throw new Exception('Wrong email or password');
    if (!empty($u['fail']) || !empty($u['lock'])) ghUpdate('Login.json', function ($db) use ($email) {
      unset($db['users'][$email]['fail'], $db['users'][$email]['lock']);
      return $db;
    });
  }
  startSession($email);
  out(['ok'=>1]);
}

if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 450000) out(['error'=>'Request is too large'], 413);
if (is_string($_GET['key'] ?? null) && preg_match('/^k([a-f0-9]{12}|[a-f0-9]{20})$/', $_GET['key'])) {
  try { [$all] = ghRead('appdata.json'); $v = $all['keys'][$_GET['key']] ?? ''; $_GET['key'] = $v ? (unseal($v)['k'] ?? '') : ''; } catch (Throwable $e) { $_GET['key'] = ''; }
}
// Browser/GET se bhi: ?key=..&pay=ID ya &user=ID
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['key']) && array_intersect_key($_GET, ['pay'=>1, 'user'=>1, 'token'=>1])) {
  $_POST = array_intersect_key($_GET, ['key'=>1, 'pay'=>1, 'user'=>1, 'token'=>1, 'plan_days'=>1, 'utr'=>1]);
  $_SERVER['REQUEST_METHOD'] = 'POST';
}
if (!isset($_SERVER['HTTP_X_AKAI'])) {
  header('Access-Control-Allow-Origin: *');
  header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
  header('Access-Control-Allow-Headers: Content-Type');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') { // JSON body bhi chalegi; CORS nahi, API sirf server se
  if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === 0)
    $_POST = array_filter((array)json_decode(file_get_contents('php://input'), true), 'is_scalar');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  header('Cache-Control: no-store');
  try {
    if (!isset($_POST['key']) && is_string($_GET['key'] ?? null)) $_POST['key'] = $_GET['key']; // har key ka apna endpoint
    $p = function ($k) { $v = $_POST[$k] ?? ''; return is_scalar($v) ? trim((string)$v) : ''; };
    if (preg_match('/^k([a-f0-9]{12}|[a-f0-9]{20})$/', $p('key'))) { [$all] = ghRead('appdata.json'); $v = $all['keys'][$p('key')] ?? ''; $_POST['key'] = $v ? (unseal($v)['k'] ?? '') : ''; }
    $a = $p('action');
    // Aasaan API: action likhne ki zaroorat nahi
    if ($a === '' && isset($_GET['key'])) {
      if ($p('pay') !== '') { $a = 'api_create'; $_POST['ref'] = $p('pay'); }
      elseif ($p('user') !== '') { $a = 'api_sub'; $_POST['ref'] = $p('user'); }
      elseif ($p('token') !== '') $a = 'api_status';
    }
    set_time_limit(60);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (preg_match('/^a[a-f0-9]{24}$/', $p('admin_key'))) { [$all] = ghRead('appdata.json'); $v = $all['keys'][$p('admin_key')] ?? ''; $_POST['admin_key'] = $v ? (unseal($v)['adm'] ?? '') : ''; if ($_POST['admin_key'] === '') throw new Exception('Invalid admin key'); }
    if (strpos($p('admin_key'), 'adm_') === 0) [$_POST['key'], $_POST['admin_secret']] = array_pad(explode('.', substr($p('admin_key'), 4), 2), 2, '-');
    rateLimit("all|$ip", 240, 60);
    if ($a === 'api_create') rateLimit("new|$ip", 30, 60);
    $admin = in_array($a, ['stats', 'subs', 'sub_revoke', 'sub_restore', 'key_revoke', 'admin_secret'], true);
    // CSRF: cookie wale kaam sirf hamare apne page se
    if ((in_array($a, ['signup', 'login', 'reset', 'recovery', 'logout', 'save', 'history', 'apikey', 'create', 'shortkey'], true) || ($admin && $p('admin_secret') === '')) && ($_SERVER['HTTP_X_AKAI'] ?? '') !== '1')
      throw new Exception('Request not allowed');
    if ($admin) { rateLimit("adm|$ip", 60, 60); adminAction($a, $p); }
    if (in_array($a, ['signup', 'login', 'reset', 'recovery'], true)) rateLimit("auth|$ip", 15, 300);
    if (in_array($a, ['history', 'apikey', 'create', 'shortkey'], true)) rateLimit("admin|$ip", 30, 60);
    if ($a === 'check') rateLimit("check|$ip|".$p('token'), 20, 60);
    if ($a === 'api_status') rateLimit('status|'.$p('token'), 30, 60);
    if (in_array($a, ['signup', 'login', 'reset', 'recovery', 'logout', 'save'], true)) authAction($a, $p);
    if (in_array($a, ['history', 'apikey', 'create', 'shortkey'], true) && !me()) throw new Exception('Please log in first');
    if ($a === 'shortkey') {
      $long = $p('key'); unseal($long); $id = 'k'.substr(hash('sha256', 'short|'.$long), 0, 12);
      ghUpdate('appdata.json', function ($all) use ($id, $long) { $all['keys'][$id] = seal(['k'=>$long]); return $all; });
      out(['short'=>$id]);
    }
    $link = function ($t) { return 'https://'.$_SERVER['HTTP_HOST'].strtok($_SERVER['REQUEST_URI'], '?').'#p='.$t; };
    $amount = function () use ($p) {
      $r = round((float)$p('amount'), 2);
      if ($r < 1 || $r > 100000) throw new Exception('Amount must be between 1 and 100000');
      return (int)round($r * 100);
    };
    if ($a === 'api_history') throw new Exception('This API is disabled');
    if ($a === 'history') {
      $g = $p('gmail'); $pw = $p('app_password');
      $days = in_array((int)$p('days'), [1, 7, 30], true) ? (int)$p('days') : 7;
      $list = [];
      foreach (mails($g, $pw, $days, '', 40) as $x)
        if ($x['trusted'] && $x['paise'] !== null) $list[] = ['id'=>$x['id'], 'amount'=>number_format($x['paise']/100, 2), 'utr'=>$x['utr'], 'at'=>$x['time'], 'subject'=>$x['subject']];
      out(['list'=>$list]);
    }
    if ($a === 'apikey' || $a === 'create') {
      if ($p('upi_id') === '' || $p('payee_name') === '') throw new Exception('Enter UPI ID and name');
      $u = ['g'=>$p('gmail'), 'a'=>$p('app_password'), 'u'=>$p('upi_id'), 'n'=>$p('payee_name')];
      mails($u['g'], $u['a'], 1, '', 0); // sirf login jaanch
      if ($a === 'apikey') {
        if (!preg_match('/^\d+:\d+(,\d+:\d+)*$/', $p('plans'))) throw new Exception('Choose a plan and price');
        foreach (explode(',', $p('plans')) as $x) {
          [$d, $r] = array_map('intval', explode(':', $x));
          if ($d < 1 || $d > 3660 || $r < 1 || $r > 100000) throw new Exception('Invalid plan days or price');
        }
        out(['key'=>sealKey($u + ['pl'=>$p('plans')])]);
      }
      out(['token'=>shortLink(seal($u + ['p'=>$amount(), 'c'=>time(), 'd'=>0, 'r'=>'']))]);
    }
    if ($a === 'api_create') {
      $u = unseal($p('key'));
      if (empty($u['k'])) throw new Exception('Invalid API key');
      unset($u['k']);
      [$db] = ghRead('appdata.json'); keyAlive($db, kid($p('key')));
      $num = function ($k, $def, $max) use ($p) { return $p($k) === '' ? $def : max(0, min($max, (int)$p($k))); };
      $days = max(0, min(3660, (int)$p('plan_days')));
      $map = []; // keemat sirf key ke andar se
      foreach (array_filter(explode(',', $u['pl'] ?? '')) as $x) { [$d, $r] = explode(':', $x); $map[(int)$d] = (int)$r; }
      if ($p('plan_days') === '' && $map) { reset($map); $days = key($map); } // plan na bhejein to pehla plan
      if (empty($map[$days])) throw new Exception('This plan is not in this API key');
      $paise = $map[$days]*100;
      unset($u['pl']);
      $t = seal($u + ['p'=>$paise, 'c'=>time(), 'd'=>$days, 'r'=>cut($p('ref'), 60), 'm'=>$num('retries', 2, 10), 'l'=>$num('lock_seconds', 120, 3600), 'kid'=>kid($p('key'))]);
      $s = shortLink($t);
      out(['token'=>$s, 'url'=>$link($s), 'expires_in'=>LINK_MIN*60, 'amount'=>number_format($paise/100, 2, '.', '')]);
    }
    if ($a === 'api_sub') { // user ka subscription abhi chalu hai?
      $k = unseal($p('key'));
      if (empty($k['k'])) throw new Exception('Invalid API key');
      $id = kid($p('key')); $ref = cut($p('ref'), 60);
      if ($ref === '') throw new Exception('Send ref');
      [$db] = ghRead('appdata.json'); keyAlive($db, $id);
      $till = 0;
      foreach ($db['orders'] ?? [] as $o)
        if (($o['kid'] ?? '') === $id && ($o['ref'] ?? '') === $ref && empty($o['revoked'])) $till = max($till, (int)($o['valid_till'] ?? 0));
      out(['ref'=>$ref, 'active'=>$till > time(), 'valid_till'=>$till ?: null]);
    }
    if ($a === 'info' || $a === 'api_info' || $a === 'check' || $a === 'api_status') {
      $left = null;
      if (preg_match('/^[A-Za-z0-9]{8}$/', $p('token'))) {
        [$all] = ghRead('appdata.json'); $l = $all['links'][$p('token')] ?? [];
        if (empty($l['t'])) throw new Exception('Invalid link');
        $left = $l['x'] - time();
        // pay karne wale ko verify ke liye 30 minute extra
        if (($a === 'info' || $a === 'api_info') ? $left <= 0 : ($a === 'check' && $left <= -1800)) throw new Exception('This link has expired. Ask for a new link.');
        $_POST['token'] = $l['t'];
      }
      $o = unseal($p('token'));
      if (empty($o['p'])) throw new Exception('Invalid payment link');
      if ($a === 'info' || $a === 'api_info') rateLimit("info|$ip", 60, 60);
      if (($a === 'info' || $a === 'api_info') && !empty($o['kid'])) { [$db] = ghRead('appdata.json'); keyAlive($db, $o['kid']); }
      if ($a === 'info' || $a === 'api_info') out(['amount'=>number_format($o['p']/100, 2, '.', ''), 'upi'=>$o['u'], 'name'=>$o['n'], 'retries'=>$o['m'] ?? 2, 'lock'=>$o['l'] ?? 120, 'ref'=>$o['r'] ?? '', 'plan_days'=>$o['d'] ?? 0, 'created'=>$o['c'], 'left'=>$left]);
      $oid = hash('sha256', canon($p('token')));
      if ($a === 'api_status') { // sirf isi dukaan ka server
        $k = unseal($p('key'));
        if (empty($k['k']) || strcasecmp($k['g'], $o['g']) !== 0) throw new Exception('Invalid API key');
      }
      [$db] = ghRead('appdata.json');
      if ($a === 'api_status') keyAlive($db, kid($p('key')));
      if ($paid = $db['orders'][$oid] ?? null) {
        if (!empty($paid['revoked'])) out(['status'=>'revoked', 'reason'=>'This subscription was disabled by the admin', 'ref'=>$paid['ref'] ?? '']);
        // public page par success sirf usi device ko jisne verify kiya tha
        if ($a === 'api_status' || (!empty($paid['dev']) && $p('did') !== '' && hash_equals($paid['dev'], hash('sha256', $p('did'))))) { unset($paid['dev']); out($paid); }
        throw new Exception('This UTR or link was already used. Create a new link for each payment.');
      }
      if (!empty($o['kid'])) keyAlive($db, $o['kid']);
      if ($a === 'api_status' && $p('utr') === '' && $p('txn_id') === '') out(['status'=>'pending']);
      $utr = strtoupper($p('utr') !== '' ? $p('utr') : $p('txn_id'));
      if (!preg_match('/^[A-Z0-9]{10,35}$/', $utr)) throw new Exception('Enter a valid UTR or Transaction ID');
      $span = max(1, min(30, (int)ceil((time() - $o['c']) / 86400) + 1));
      $found = mails($o['g'], $o['a'], $span, $utr, 5);
      foreach ($found as $m)
        if ($m['trusted'] && ($m['utr'] === $utr || in_array($utr, $m['txn'], true)) && $m['paise'] === $o['p'] && $m['time'] >= $o['c'] - 30) {
          // Ek UTR sirf ek baar: GitHub mein darj, do log ek saath bhejein tab bhi ek hi pass hoga
          // UTR, Transaction ID aur mail teeno darj, taaki ek payment doosri ID se dobara pass na ho
          $g = strtolower($o['g']);
          [$local, $host] = array_pad(explode('@', $g, 2), 2, 'gmail.com');
          if ($host === 'gmail.com' || $host === 'googlemail.com') { $local = str_replace('.', '', explode('+', $local)[0]); $host = 'gmail.com'; }
          $ids = [];
          foreach (array_unique([$g, "$local@$host"]) as $box) // purane record aur Gmail alias dono
            foreach (array_unique(array_filter([$utr, $m['utr'], 'mail|'.$m['id']])) as $x) $ids[] = hash('sha256', $box.'|'.$x);
          foreach (array_unique(array_filter([$utr, strtoupper($m['utr'])])) as $x) $ids[] = hash('sha256', 'any|'.$x); // kisi bhi dukaan/link par dobara nahi
          $days = $o['d'] ?? 0;
          $res = ['status'=>'paid', 'utr'=>$m['utr'] ?: $utr, 'id'=>$utr, 'at'=>$m['time'], 'amount'=>number_format($o['p']/100, 2, '.', ''),
            'ref'=>$o['r'] ?? '', 'plan_days'=>$days, 'valid_till'=>$days ? $m['time'] + $days*86400 : null, 'kid'=>$o['kid'] ?? ''];
          $dev = $a === 'check' && $p('did') !== '' ? hash('sha256', $p('did')) : '';
          ghUpdate('appdata.json', function ($all) use ($ids, $o, $oid, $res, $dev) {
            if (isset($all['orders'][$oid])) throw new Exception('This link is already paid');
            if (!empty($o['kid'])) keyAlive($all, $o['kid']);
            foreach ($ids as $id) if (isset($all['used'][$id])) throw new Exception('This payment is already verified');
            foreach ($ids as $id) $all['used'][$id] = ['at'=>time(), 'amount'=>$o['p']/100, 'ref'=>$o['r'] ?? ''];
            $all['orders'][$oid] = $res + ['dev'=>$dev];
            return $all;
          });
          out($res);
        }
      $why = 'Bank email for this ID not found yet. Retry in 1-2 minutes.';
      foreach ($found as $m) {
        if ($m['utr'] !== $utr && !in_array($utr, $m['txn'], true)) $why = 'Email found, but the ID could not be read.';
        elseif (!$m['trusted']) $why = 'Email found, but the sender is not trusted.';
        elseif ($m['paise'] === null) $why = 'Email found, but the amount could not be read.';
        elseif ($m['paise'] !== $o['p']) $why = 'Amount mismatch: email shows ₹'.number_format($m['paise']/100, 2).', link is ₹'.number_format($o['p']/100, 2).'.';
        else $why = 'This payment was made before the link was created. Pay again on a new link.';
      }
      out(['status'=>'pending', 'reason'=>$why]);
    }
    throw new Exception('Unknown action');
  } catch (Error | JsonException $e) { // andar ki galti bahar na dikhayein
    error_log('akai: '.$e);
    out(['error'=>'Server error. Please try again shortly.'], 500);
  } catch (Exception $e) { out(['error'=>$e->getMessage()], 400); }
}
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('Cross-Origin-Opener-Policy: same-origin');
if (!empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') header('Strict-Transport-Security: max-age=31536000');
$nonce = base64_encode(random_bytes(16));
if (isset($_GET['key'])) { // browser mein endpoint kholne par: sirf jaankari, koi kaam nahi hota
  try { $u = unseal((string)$_GET['key']); } catch (Throwable $e) { $u = []; }
  if (empty($u['k'])) out(['ok'=>false, 'error'=>'Invalid API key'], 400);
  $plans = [];
  foreach (array_filter(explode(',', $u['pl'] ?? '')) as $x) { [$d, $r] = explode(':', $x); $plans[] = ['plan_days'=>(int)$d, 'amount'=>(int)$r]; }
  out(['ok'=>true, 'message'=>'API is live. Send a POST to this URL.', 'payment_link'=>['pay'=>'user123'], 'check_user'=>['user'=>'user123'], 'plans'=>$plans]);
}
if (($_GET['page'] ?? '') === 'terms') { header('Content-Type: text/html; charset=utf-8'); ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Terms &amp; Conditions | Anisol</title>
<style>body{margin:0;background:#f5f8f4;color:#12261a;font:15px/1.65 system-ui,sans-serif}header{background:#08793e;color:#fff;padding:12px 18px;text-align:center}h1{margin:0;font-size:18px}header a{color:#fff}main{max-width:560px;margin:auto;padding:18px;animation:in .35s ease-out}ol{padding:0;list-style-position:inside}li{background:#fff;border:1px solid #dfe7df;border-radius:14px;padding:14px 16px;margin-bottom:10px}@keyframes in{from{opacity:0;transform:translateY(18px)}}body{background:#e9efe8;color:#12201a}header{background:#fffdf7;color:#0f4c3a;border-bottom:2px solid #c6a55c}h1{font-family:Georgia,serif}li{background:#fffdf7;border:1px solid #c6a55c;border-radius:8px}</style></head>
<body><header><h1>Terms &amp; Conditions</h1></header><main><ol>
    <li>Anisol is an independent service. It is not affiliated with or endorsed by FamPay / FamApp.</li>
    <li>Money goes directly to the seller’s UPI ID. Anisol does not hold your money.</li>
    <li>A payment is confirmed by matching the seller’s bank email with your UTR or Transaction ID.</li>
    <li>Payment links expire in 30 minutes. Do not pay on an expired link.</li>
    <li>Refunds and product or service issues are handled by the seller.</li>
    <li>Sellers connect their own Gmail with an App Password, which is stored encrypted and used to read payment emails.</li>
    <li>Do not use Anisol for illegal goods, fraud or gambling. Such accounts may be blocked.</li>
  </ol></main></body></html>
<?php exit; }
$me = me(); $cloud = null; $cloudError = '';
if ($me) try { $cloud = (object)userData($me); } catch (Throwable $e) { $cloudError = $e->getMessage(); }
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'unsafe-inline'; img-src 'self' https: data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>Anisol · Payments</title>
<style>
:root{--bg:#f4e9de;--card:#fffaf4;--field:#fff;--ink:#3b2416;--mute:#8a6a55;--line:#e6d3c1;--go:#8b5030;--go2:#b5743f;--ok:#2f7d46;color-scheme:light}
*{box-sizing:border-box}[hidden]{display:none!important}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,sans-serif}
header{color:#fff;padding:18px;background:linear-gradient(135deg,#6b3a1f,var(--go2));font-size:20px;font-weight:800;text-align:center}
main{max-width:520px;margin:auto;padding:14px}
nav{display:flex;gap:6px;margin-bottom:12px}
nav button{margin:0;padding:10px 4px;font-size:13px}
.card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px;margin-bottom:12px}
h2{margin:0 0 8px;font-size:17px}
input,select,button,.btn{display:block;width:100%;padding:12px;margin:8px 0;font:inherit;border-radius:10px;border:1px solid var(--line);background:var(--field);color:var(--ink);text-align:center;text-decoration:none}
button,.btn{cursor:pointer;font-weight:600}button:disabled{opacity:.6}
.main,nav .on{background:linear-gradient(135deg,var(--go),var(--go2));border-color:var(--go2);color:#fff}
.stats{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:12px;text-align:center}
.stats .card{margin:0;padding:12px 4px}.stats b{display:block;font-size:19px;color:var(--ok)}
.mute,small{color:var(--mute);font-size:13px;display:block}
.row{display:flex;justify-content:space-between;gap:10px;padding:12px 0;border-top:1px solid var(--line)}
.row b{color:var(--ok);font-size:17px;white-space:nowrap}
.mini{width:auto;display:inline-block;margin:4px 6px 0 0;padding:4px 12px;font-size:12px}
pre{background:var(--field);border:1px solid var(--line);border-radius:10px;padding:10px;white-space:pre-wrap;overflow-wrap:anywhere;font-size:12px;margin:8px 0 0}
.plan{display:flex;align-items:center;gap:8px;padding:6px 0}
.plan input{margin:0;width:auto}.plan input[type=number]{width:96px;margin-left:auto}
pre:empty{display:none}
#pop{position:fixed;inset:0;background:#000b;display:flex;align-items:center;justify-content:center;padding:20px;text-align:center}
#pop .card{max-width:340px;margin:0}
#pay{text-align:center}.amt{font-size:42px;font-weight:800;color:var(--go)}
.badge{display:inline-block;margin:4px 6px 0 0;padding:3px 10px;border-radius:20px;background:var(--bg);font-size:13px;font-weight:600}
#qr{display:inline-block;background:#fff;padding:14px;border-radius:16px;margin:12px 0}
.btn img{height:22px;vertical-align:middle;margin-right:8px}
.tick{width:88px;height:88px;margin:10px auto;border-radius:50%;background:#2f8a4a;font-size:52px;line-height:88px}
</style>
<style>
:root,:root[data-mode=dark]{--bg:#0f1115;--card:#171a21;--field:#12151b;--ink:#e8eaef;--mute:#939aa8;--line:#282d38;--go:#3d63dd;--go2:#3d63dd;--ok:#46c079;color-scheme:dark}
:root[data-mode=light]{--bg:#f6f7f9;--card:#fff;--field:#fff;--ink:#171a21;--mute:#5f6675;--line:#dfe2e8;--ok:#18794e;color-scheme:light}
body{min-height:100vh;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
main{padding-top:62px;padding-bottom:92px}
.card{border:1px solid var(--line);border-radius:12px;box-shadow:none;padding:20px}
h2{font-size:17px;font-weight:600;text-align:left;margin-top:0}
input,select{border:1px solid var(--line);border-radius:8px;min-height:46px;text-align:left;font-size:15px}
input:focus,select:focus{outline:2px solid var(--go);outline-offset:-1px}
button,.btn{border:1px solid var(--line);border-radius:8px;min-height:46px;font-size:15px;font-weight:550;background:var(--card);color:var(--ink);box-shadow:none}
button:active,.btn:active{opacity:.75}
button:focus-visible,.btn:focus-visible{outline:2px solid var(--go);outline-offset:2px}
.main{background:var(--go);border-color:var(--go);color:#fff}
.mini{min-height:36px;font-size:13px}
#auth{max-width:380px;margin:6vh auto 0;padding:28px 22px}#auth h2{font-size:22px}
#af .mini{width:auto;border:0;background:none;color:var(--mute);padding:0;min-height:30px}
nav{position:fixed;left:0;right:0;bottom:0;z-index:8;display:flex;margin:0;padding:4px 8px calc(4px + env(safe-area-inset-bottom,0px));background:var(--card);border-top:1px solid var(--line)}
nav button{flex:1;margin:0;border:0;background:none;color:var(--mute);font-size:12px;min-height:52px;padding:4px}
nav .on{background:none;color:var(--go)}
.stats{grid-template-columns:1fr 1fr;gap:10px}.stats .card{padding:14px;text-align:left}
.stats .card:first-child{grid-column:1/-1}.stats .card:first-child b{font-size:32px}
.stats b{color:var(--ink);font-variant-numeric:tabular-nums}
#pay{max-width:420px;margin-inline:auto;text-align:center}#pay h2{text-align:center}
#pay .amt{font-size:40px;font-weight:700;color:var(--ink);margin-bottom:16px;font-variant-numeric:tabular-nums}
#qr{background:#fff;padding:12px;border:1px solid var(--line);border-radius:10px;width:max-content;max-width:100%;margin:0 auto 16px}
#box .btn{display:flex;align-items:center;justify-content:center;gap:10px;margin-top:8px}
#mbtn{position:fixed;top:calc(10px + env(safe-area-inset-top,0px));right:12px;width:40px;height:40px;min-height:40px;margin:0;padding:0;z-index:9;display:flex;align-items:center;justify-content:center}
#top{position:fixed;inset:0 0 auto;z-index:8;display:flex;align-items:center;gap:10px;padding:calc(10px + env(safe-area-inset-top,0px)) 16px 10px;background:color-mix(in srgb,var(--card) 85%,transparent);border-bottom:1px solid var(--line)}
#top span{width:40px;height:40px;border-radius:12px;display:grid;place-items:center;background:linear-gradient(135deg,#3d63dd,#b0176a);color:#fff;font-weight:800;font-size:20px}
#top b{display:block;font-size:18px;line-height:1.2}#top small{color:var(--mute);font-size:12px}
main{padding-top:calc(78px + env(safe-area-inset-top,0px))}
#box .btn img{width:28px;height:28px;object-fit:contain;border-radius:7px;background:#fff;margin:0}
button,.btn{min-height:42px;font-size:14px}
#box:not([hidden]){display:flex;flex-wrap:wrap;justify-content:center;column-gap:14px}#qr{flex-basis:max-content}
#box:not([hidden])>:not(a){flex-basis:100%}#qr canvas,#qr img{margin-inline:auto}
#box #gpay,#box #phonepe,#box #paytm{display:flex;flex-direction:column;gap:6px;width:76px;min-height:0;margin:0;padding:10px 4px;background:var(--field);border:1px solid var(--line);border-radius:14px;color:var(--ink);font-size:11px;font-weight:500}
#box #gpay .ic,#box #phonepe .ic,#box #paytm .ic{margin:0;width:36px;height:36px}
#box .btn img{width:36px;height:36px}
#box #upi{flex-basis:100%;min-height:36px;margin-top:8px;background:none;border:0;color:var(--mute);font-size:13px;text-decoration:underline}
#box #upi .ic{display:none}
.tick{width:110px;height:110px;margin:8px auto 14px;border-radius:50%;background:color-mix(in srgb,var(--ok) 14%,transparent);display:grid;place-items:center;animation:ring 1.2s ease-out 2}
.tick svg{width:76px;height:76px;fill:none;stroke-linecap:round;stroke-linejoin:round;animation:pop .5s cubic-bezier(.2,1.4,.4,1)}
.tick .seal{fill:var(--ok);stroke:var(--ok);stroke-width:1.5}.tick .chk{stroke:#fff;stroke-width:2.2;stroke-dasharray:14;animation:draw .45s .4s ease-out both}
@keyframes pop{from{transform:scale(0) rotate(-30deg)}}
@keyframes draw{from{stroke-dashoffset:14}}
@keyframes ring{from{box-shadow:0 0 0 0 color-mix(in srgb,var(--ok) 55%,transparent)}to{box-shadow:0 0 0 28px transparent}}
body:has(#pay:not([hidden])) #top,body:has(#pay:not([hidden])) #mbtn{display:none}
body:has(#pay:not([hidden])) main{padding-top:calc(16px + env(safe-area-inset-top,0px))}
.how{display:grid;gap:10px;margin:18px 0 12px;text-align:center}
.how div{padding:14px 10px;border-radius:14px;color:#fff}
.how .fam{background:linear-gradient(120deg,#b45309,#c2185b)}.how .oth{background:linear-gradient(120deg,#1d4ed8,#0f766e)}
.how b,.how span,.how small{display:block;color:#fff}.how b{font-size:17px}.how span{font-size:23px;font-weight:800;line-height:1.3}
.how em{font-style:normal;color:#ffe45c}.how small{font-size:14px;margin-top:2px}
.tiles{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin-bottom:16px}
.tiles div{border:1px solid rgba(128,128,128,.3);border-radius:12px;padding:10px;display:flex;flex-direction:column;gap:2px;overflow-wrap:anywhere}
#subq,#subf{width:100%;margin-bottom:8px;box-sizing:border-box}
</style>
</head>
<body>
<div id="top"><span>A</span><div><b>Anisol</b><small>Payment Gateway for FamPay Users</small></div></div>
<main>
<style>#af [hidden]{display:none!important}#af,#rec,#af .grp{display:grid;gap:10px}#af select,#rec select{width:100%;padding:12px;border-radius:10px;font:inherit;background:Canvas;color:CanvasText}</style>
<section id="auth" class="card" hidden><h2 id="atitle">Login</h2>
  <form id="af">
    <input name="name" data-m="signup" placeholder="Your name">
    <input name="email" type="email" placeholder="Email" autocomplete="email" required>
    <input name="password" type="password" placeholder="Password (min 8 characters)" minlength="8" required>
    <div class="grp" data-m="signup reset">
      <select name="parent" required><option value="">Choose Mother or Father</option><option value="maa">Mother’s name</option><option value="papa">Father’s name</option></select>
      <input name="parent_name" placeholder="Their name" maxlength="60" autocomplete="off" required>
      <small data-m="signup">You will need this name to reset your password.</small>
    </div>
    <button class="main" id="ago">Login</button>
    <button type="button" data-go="signup" data-m="login">Create an account</button>
    <button type="button" data-go="reset" data-m="login">Forgot password?</button>
    <button type="button" data-go="login" data-m="signup reset">Back to login</button>
  </form>
</section>
<div id="admin" hidden>
  <nav>
    <button data-tab="home" class="on">Dashboard</button><button data-tab="link">Link</button><button data-tab="api">API</button><button data-tab="set">Settings</button>
  </nav>
  <section id="t-home">
    <div class="stats"><div class="card"><b id="sTotal">–</b><small>Total</small></div><div class="card"><b id="sCount">–</b><small>Payments</small></div><div class="card"><b id="sToday">–</b><small>24 hours</small></div></div>
    <div class="card"><h2>Payments</h2>
      <select id="days"><option value="1">24 hours</option><option value="7" selected>7 days</option><option value="30">30 days</option></select>
      <button id="hist" class="main">Refresh</button><div id="list"></div></div>
  </section>
  <section id="t-link" class="card" hidden><h2>Payment link</h2>
    <p class="hint">Each link works for 30 minutes.</p>
    <input id="amount" type="number" min="1" placeholder="Amount (₹)">
    <button id="create" class="main">Create link</button>
    <div id="made" hidden><pre id="url"></pre><button data-copy="url">Copy link</button><a id="open" class="btn" target="_blank">Open link</a><button type="button" id="share" class="main">Share link</button></div>
  </section>
  <section id="t-api" hidden>
    <div class="card"><h2>1. Choose plans</h2>
      <label class="plan"><input type="checkbox" data-days="7" data-name="Weekly" checked>Weekly (7 days)<input type="number" min="1" value="29"></label>
      <label class="plan"><input type="checkbox" data-days="30" data-name="Monthly" checked>Monthly (30 days)<input type="number" min="1" value="99"></label>
      <label class="plan"><input type="checkbox" data-days="90" data-name="Quarterly">3 months<input type="number" min="1" value="249"></label>
      <label class="plan"><input type="checkbox" data-days="365" data-name="Yearly">Yearly<input type="number" min="1" value="799"></label>
      <input id="kname" maxlength="30" placeholder="API name (e.g. Website)">
      <button id="mkkey" class="main">2. Create API</button></div>
    <div class="card"><h2>My API keys</h2><div id="keys"></div></div>
    <div class="card" id="subbox" hidden>
      <h2 id="subhead">Dashboard</h2>
      <div class="tiles" id="tiles"></div>
      <h2 id="subcount">Subscriptions</h2>
      <input id="subq" type="search" placeholder="Search by user ID" aria-label="Search by user ID">
      <select id="subf" aria-label="Status"><option value="">All</option><option value="active">Active</option><option value="expired">Expired</option><option value="revoked">Disabled</option></select>
      <div id="subs"></div>
    </div>
  </section>
  <section id="t-set" class="card" hidden><h2>Settings</h2>
    <form id="f">
      <input name="gmail" type="email" placeholder="Gmail" required>
      <input name="app_password" type="password" placeholder="Gmail App Password" required>
      <input name="upi_id" placeholder="UPI ID" required>
      <input name="payee_name" value="Anisol" placeholder="Shop name" required>
      <button class="main">Save</button>
    </form>
    <h2>Password recovery</h2>
    <form id="rec">
      <input name="password" type="password" placeholder="Current password" required>
      <select name="parent" required><option value="">Choose Mother or Father</option><option value="maa">Mother’s name</option><option value="papa">Father’s name</option></select>
      <input name="parent_name" placeholder="Their name" maxlength="60" autocomplete="off" required>
      <button class="main">Save recovery</button>
    </form>
    <button id="logout">Logout</button>
  </section>
</div>
<section id="pay" class="card" hidden>
  <h2 id="name"></h2><div class="amt" id="amt"></div>
  <div id="box"><div id="qr"></div>
    <button type="button" id="dlqr" class="main">Download QR code</button>
    <ol class="steps"><li>Download the QR code</li><li>Open your UPI app and tap Scan</li><li>Pick this QR from your gallery and pay</li></ol>
    <details><summary>Pay directly in an app</summary><small>Some UPI IDs show a "daily limit" error here. Use the QR above instead.</small>
    <div class="apps"><a id="gpay" class="btn">Google Pay</a><a id="phonepe" class="btn">PhonePe</a><a id="paytm" class="btn">Paytm</a><a id="upi" class="btn">Other UPI app</a></div></details></div>
  <div id="done" hidden><div class="tick">✓</div><h2>Payment successful</h2><small id="ref"></small></div>
  <form id="vf"><div class="how">
    <p class="ask">After paying, what should you enter?</p>
    <div class="pick"><span>Paid with</span><strong>FamPay / FamApp</strong><span>enter</span><em>Transaction ID</em></div>
    <div class="pick"><span>Paid with</span><strong>GPay, PhonePe, Paytm or other UPI</strong><span>enter</span><em>UTR number</em></div>
  </div><input id="utr" maxlength="35" pattern="\s*[A-Za-z0-9]{10,35}\s*" placeholder="Transaction ID or UTR" autocomplete="off" required><button class="main">Verify</button></form>
</section>
<button id="retry" class="main" hidden>Retry</button>
<div id="pop" hidden><div class="card"><h2>Sorry 🙏</h2><p>Our server is a bit slow. Check your UTR and try again shortly. If money was debited, do not pay again.</p><h2 id="left"></h2><button id="popok">OK</button></div></div>
<pre id="log"></pre><button id="copylog" data-copy="log" class="mini" hidden>Copy reply</button>
<a class="tlink" href="?page=terms">Terms &amp; Conditions</a>
</main>
<script nonce="<?= $nonce ?>" src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script nonce="<?= $nonce ?>">
const $ = id => document.getElementById(id);
const log = t => { $('log').textContent = t; $('copylog').hidden = !t; };
const ME = <?= json_encode($me, JSON_HEX_TAG) ?>, CLOUD = <?= json_encode($cloud, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const KEYS = ['cfg', 'apis', 'hidden', 'theme'];
const deviceId = () => {
  let d = store('did');
  if (!d) { d = [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, '0')).join(''); put('did', d); }
  return d;
};
const mem = {}; // storage band ho tab bhi data na khoye
const put = (k, v) => { mem[k] = v; try { v === null ? localStorage.removeItem(k) : localStorage.setItem(k, JSON.stringify(v)); } catch {} };
const store = (k, v) => {
  if (v !== undefined) { put(k, v); if (KEYS.includes(k)) push(); return null; }
  if (k in mem) return mem[k];
  try { return JSON.parse(localStorage.getItem(k)); } catch { return null; }
};
// Pehle wala browser mein rakha token mita do
try { localStorage.removeItem('ghtoken'); } catch {}
document.cookie = 'ght=; path=/; max-age=0';
let timer;
const flush = () => {
  clearTimeout(timer);
  const data = Object.fromEntries(KEYS.map(k => [k, store(k)]).filter(x => x[1] !== null));
  return api({action:'save', data:JSON.stringify(data)}).then(() => true, x => { log('Not saved: ' + x.message); return false; });
};
function push() { if (ME && CLOUD) { clearTimeout(timer); timer = setTimeout(flush, 500); } }
const el = (tag, text, cls) => { const n = document.createElement(tag); n.textContent = text || ''; if (cls) n.className = cls; return n; };
async function copy(text, btn) {
  const old = btn.dataset.label || (btn.dataset.label = btn.textContent);
  try { await navigator.clipboard.writeText(text); btn.textContent = 'Copied ✓'; } catch { btn.textContent = 'Copy failed'; }
  setTimeout(() => btn.textContent = old, 1500);
}
document.addEventListener('click', e => { const id = e.target.dataset.copy; if (id) copy($(id).textContent, e.target); });
document.addEventListener('click', async e => {
  if (!e.target.closest('#share')) return;
  const url = document.getElementById('url').textContent;
  if (!navigator.share) return copy(url, document.getElementById('share'));
  try { await navigator.share({title:'Payment link', text:'Pay securely. This link expires in 30 minutes.', url}); } catch (x) {}
});
async function api(data) {
  const r = await fetch(location.pathname, {method:'POST', headers:{'X-Akai':'1'}, body:new URLSearchParams(data)});
  let d; try { d = await r.json(); } catch { throw new Error('Server error ' + r.status); }
  if (d.error) throw new Error(d.error);
  return d;
}
for (const [id, src] of Object.entries(<?= json_encode(ICONS) ?>)) {
  if (!src) continue;
  const i = el('img'); i.src = src; i.alt = ''; i.onerror = () => i.remove(); $(id).prepend(i);
}
const token = new URLSearchParams(location.hash.slice(1)).get('p');
window.onhashchange = () => location.reload();

if (!token && !CLOUD) {
  $('auth').hidden = false;
  log(<?= json_encode($cloudError, JSON_HEX_TAG) ?>);
  const enter = async data => { log('Please wait…'); try { await api(data); location.reload(); } catch (x) { log(x.message); } };
  let mode = 'login';
  const show = m => {
    mode = m; log('');
    $('af').querySelectorAll('[data-m]').forEach(e => {
      e.hidden = !e.dataset.m.split(' ').includes(m);
      e.querySelectorAll('input,select').forEach(i => i.disabled = e.hidden);
      if (e.name === 'name') e.disabled = e.hidden;
    });
    const t = {login:['Login', 'Login'], signup:['Create an account', 'Create account'], reset:['Password reset', 'Save new password']}[m];
    $('atitle').textContent = t[0]; $('ago').textContent = t[1];
    $('af').password.placeholder = m === 'reset' ? 'New password (min 8 characters)' : 'Password (min 8 characters)';
  };
  $('af').querySelectorAll('[data-go]').forEach(b => b.onclick = () => show(b.dataset.go));
  $('af').onsubmit = e => { e.preventDefault(); enter({...Object.fromEntries(new FormData($('af'))), action:mode}); };
  show('login');
} else if (!token) {
  // Account ka data is phone par lao; pehla account purana data upload karega
  const mine = [null, ME].includes(store('owner'));
  if (!Object.keys(CLOUD).length && mine) { if (KEYS.some(k => store(k) !== null)) push(); }
  else for (const k of KEYS) put(k, k in CLOUD ? CLOUD[k] : null);
  store('owner', ME);
  $('logout').onclick = async () => {
    if (!await flush()) return; // save fail ho to local data mat mitao
    try { await api({action:'logout'}); } catch (x) { return log(x.message); }
    [...KEYS, 'owner'].forEach(k => put(k, null)); location.reload();
  };
  $('admin').hidden = false;
  $('rec').onsubmit = async e => {
    e.preventDefault();
    try { await api({...Object.fromEntries(new FormData($('rec'))), action:'recovery'}); $('rec').reset(); log('Recovery saved.'); } catch (x) { log(x.message); }
  };
  const f = $('f'), saved = store('cfg');
  for (const k in saved || {}) if (f.elements[k]) f.elements[k].value = saved[k];
  const tab = name => document.querySelectorAll('[data-tab]').forEach(b => {
    const on = b.dataset.tab === name; b.classList.toggle('on', on); $('t-' + b.dataset.tab).hidden = !on;
  });
  document.querySelectorAll('[data-tab]').forEach(b => b.onclick = () => { log(''); tab(b.dataset.tab); });
  const run = async (btn, data, then) => {
    if (!f.checkValidity()) { tab('set'); f.reportValidity(); return; }
    if (btn) btn.disabled = true; log('Please wait…');
    try { const d = await api({...Object.fromEntries(new FormData(f)), ...data}); log(''); then(d); } catch (x) { log(x.message); }
    if (btn) btn.disabled = false;
  };
  const hidden = store('hidden') || [];
  const history = () => run($('hist'), {action:'history', days:$('days').value}, d => {
    const list = d.list.filter(x => !hidden.includes(x.id)), now = Date.now() / 1000;
    const sum = a => '₹' + a.reduce((t, x) => t + parseFloat(x.amount.replace(/,/g, '')), 0).toFixed(2);
    const totals = () => { const l = list.filter(x => !hidden.includes(x.id)); $('sTotal').textContent = sum(l); $('sCount').textContent = l.length; $('sToday').textContent = sum(l.filter(x => now - x.at < 86400)); };
    totals();
    $('list').replaceChildren(...list.map(x => {
      const row = el('div', '', 'row'), info = el('div'), side = el('div'), age = Math.floor((now - x.at) / 86400);
      const cp = el('button', 'Copy', 'mini'), del = el('button', 'Delete', 'mini');
      cp.onclick = () => copy(`₹${x.amount} | UTR ${x.utr || '-'} | ${new Date(x.at*1000).toLocaleString('en-IN')}`, cp);
      del.onclick = () => { if (del.textContent === 'Delete') return del.textContent = 'Confirm?'; hidden.push(x.id); store('hidden', hidden.slice(-500)); row.remove(); totals(); };
      info.append(el('div', x.subject), el('small', (age ? age + ' days ago' : 'Today') + ' · ' + new Date(x.at*1000).toLocaleString('en-IN')), el('small', 'UTR ' + (x.utr || '-')), cp, del);
      side.append(el('b', '₹' + x.amount)); row.append(info, side); return row;
    }));
    if (!list.length) log('No payments found.');
  });
  $('hist').onclick = history; $('days').onchange = history;
  f.onsubmit = e => { e.preventDefault(); store('cfg', Object.fromEntries(new FormData(f))); tab('home'); history(); };
  $('create').onclick = () => run($('create'), {action:'create', amount:$('amount').value}, d => {
    $('url').textContent = $('open').href = location.origin + location.pathname + '#p=' + d.token; $('made').hidden = false;
  });
  let apis = store('apis') || [];
  const promptFor = k => {
    const url = location.origin + location.pathname;
    const u = `${url}?key=${k.short || encodeURIComponent(k.key)}`;
    return `Add Anisol payments to my website. There are only 2 steps.

API URL (keep it in server code only):
${u}

Plans:
${k.plans.map(p => `- ${p.name}: plan_days=${p.days}, Rs ${p.price}`).join('\n')}

This key is safe in frontend code: it can only create payment links (prices are fixed on the Anisol server) and check a user's status. It cannot mark anything as paid.

USER_ID = your logged-in user's ID (use a long, hard-to-guess one).

const API = "${u}";

async function premium(userId) {
  const d = await (await fetch(API + "&user=" + encodeURIComponent(userId))).json();
  return d.active === true;
}

async function buy(userId, onActive) {
  const tab = window.open("about:blank");
  const d = await (await fetch(API + "&plan_days=${k.plans[0]?.days ?? 30}&pay=" + encodeURIComponent(userId))).json();
  if (d.error) { tab.close(); return alert(d.error); }
  tab.location = d.url;
  const timer = setInterval(async () => {
    if (await premium(userId)) { clearInterval(timer); onActive(); }
  }, 5000);
  setTimeout(() => clearInterval(timer), 30 * 60 * 1000);
}

Call buy() from the Buy button and premium() when the app opens.
If premium content comes from your own server, check premium on that server too.

If the reply has an "error", show that message.`;
  };
  const STATUS = {active:'Active', expired:'Expired', revoked:'Disabled'};
  const showSubs = (k, btn) => run(btn, {action:'subs', key:k.key}, d => {
    $('subbox').hidden = false;
    $('subhead').textContent = k.name + ' · Dashboard';
    $('tiles').replaceChildren(...[['Today', 'today'], ['7 days', 'days_7'], ['30 days', 'days_30']].map(([label, key]) => {
      const t = el('div'), x = d.payments[key];
      t.append(el('small', label), el('b', '₹' + x.amount), el('small', x.count + ' payment'));
      return t;
    }));
    $('subcount').textContent = `Subscriptions: ${d.active} active`;
    const list = () => {
      const q = $('subq').value.trim().toLowerCase(), f = $('subf').value;
      const rows = d.list.filter(x => (!f || x.status === f) && String(x.ref).toLowerCase().includes(q));
      $('subs').replaceChildren(...rows.slice(0, 100).map(x => {
        const row = el('div', '', 'row'), info = el('div'), off = x.status === 'revoked';
        const b = el('button', off ? 'Enable again' : 'Disable', 'mini');
        b.type = 'button';
        b.onclick = () => { if (b.textContent !== 'Confirm?') return b.textContent = 'Confirm?'; run(b, {action: off ? 'sub_restore' : 'sub_revoke', key:k.key, id:x.id}, () => showSubs(k)); };
        info.append(el('div', x.ref || '(no ref)'), el('small', `${STATUS[x.status]} · ${x.plan_days} days · ${new Date(x.valid_till * 1000).toLocaleDateString('en-IN')}`), b);
        row.append(info, el('b', '₹' + x.amount)); return row;
      }));
      if (!rows.length) $('subs').append(el('small', 'No subscriptions found.'));
    };
    $('subq').oninput = $('subf').onchange = list;
    list();
  });
  const asked = new Set();
  const draw = () => {
    $('keys').replaceChildren(...apis.map((k, i) => {
      const box = el('div', '', 'row'), body = el('div');
      body.style.minWidth = 0; body.style.width = '100%';
      if ((!k.short || k.short.length > 13) && !asked.has(k.key)) { asked.add(k.key); api({action:'shortkey', key:k.key}).then(d => { k.short = d.short; store('apis', apis); draw(); }).catch(e => log(e.message)); }
      const pub = k.short || k.key; const tail = pub.slice(0, 4) + '••••' + pub.slice(-4);
      const code = el('pre', tail), show = el('button', 'Show', 'mini'), ck = el('button', 'Key copy', 'mini'), cpr = el('button', 'Prompt copy', 'mini'), del = el('button', 'Delete', 'mini');
      show.onclick = () => { const open = code.textContent === tail; code.textContent = open ? pub : tail; show.textContent = open ? 'Hide' : 'Show'; };
      ck.onclick = () => copy(pub, ck);
      cpr.onclick = () => copy(promptFor(k), cpr);
      del.textContent = 'Disable key';
      del.onclick = () => { if (del.textContent !== 'Confirm?') return del.textContent = 'Confirm?'; run(del, {action:'key_revoke', key:k.key}, () => { apis.splice(i, 1); store('apis', apis); $('subbox').hidden = true; draw(); log('API key disabled.'); }); };
      const sub = el('button', 'Open dashboard', 'mini'), sec = el('button', 'Admin key copy', 'mini'), apr = el('button', 'Admin prompt copy', 'mini');
      sub.onclick = () => showSubs(k, sub);
      sec.onclick = () => run(sec, {action:'admin_secret', key:k.key}, d => copy(d.admin_key, sec));
      apr.onclick = () => run(apr, {action:'admin_secret', key:k.key}, d => copy(`Build a subscription admin panel using this API.

URL: ${location.origin + location.pathname}
Method: POST, header Content-Type: application/json

Admin key: ask the admin to type it into the panel and keep it only in that browser. Never write it in the code.
It is: ${d.admin_key}

Bodies:
{"action":"stats","admin_key":KEY}  payment totals
{"action":"subs","admin_key":KEY}  list of subscriptions
{"action":"sub_revoke","admin_key":KEY,"id":ID}  stop a subscription
{"action":"sub_restore","admin_key":KEY,"id":ID}  start it again
{"action":"key_revoke","admin_key":KEY}  disable the API key forever (ask to confirm)

If the reply has an "error", show it.`, apr));
      body.append(el('b', k.name), el('small', 'Bani: ' + new Date(k.at).toLocaleString('en-IN')), ...k.plans.map(p => el('span', `${p.name} · ₹${p.price}`, 'badge')), code, show, ck, cpr, sub, sec, apr, del);
      const base = location.origin + location.pathname + '?key=';
      const full = base + (k.short || encodeURIComponent(k.key));
      const ep = el('pre', full), epc = el('button', 'Endpoint copy', 'mini');
      ep.style.cssText = 'white-space:pre-wrap;word-break:break-all';
      epc.onclick = () => copy(full, epc);
      body.append(el('small', 'Endpoint for this key'), ep, epc);
      box.append(body); return box;
    }));
    if (!apis.length) $('keys').append(el('small', 'No API keys yet.'));
  };
  draw();
  $('mkkey').onclick = () => {
    const plans = [...document.querySelectorAll('.plan')].map(p => {
      const [c, a] = p.querySelectorAll('input');
      return c.checked && +a.value >= 1 ? {name:c.dataset.name, days:+c.dataset.days, price:Math.floor(+a.value)} : null;
    }).filter(Boolean);
    if (!plans.length) return log('Choose at least one plan.');
    run($('mkkey'), {action:'apikey', plans:plans.map(p => p.days + ':' + p.price).join(',')}, d => {
      const name = $('kname').value.trim() || 'API ' + (apis.length + 1);
      apis = [{name, key:d.key, plans, at:Date.now()}, ...apis.filter(k => k.key !== d.key)];
      store('apis', apis); draw(); log('API key saved.');
    });
  };
  if (saved) history(); else tab('set');
} else {
  $('pay').hidden = false;
  const key = 'utr:' + token.slice(0, 24), lk = 'lock:' + token.slice(0, 24);
  let max = 2, lockSec = 120, st = store(lk) || {used:0, until:0}, busy = false, clock;
  const wait = ms => new Promise(r => setTimeout(r, ms));
  const locked = () => Date.now() < st.until;
  const lockScreen = () => {
    $('pop').hidden = false; $('retry').hidden = true;
    const b = $('vf').querySelector('button'); b.disabled = true; clearInterval(clock);
    const step = () => {
      const s = Math.ceil((st.until - Date.now()) / 1000);
      if (s > 0) return $('left').textContent = Math.floor(s/60) + ':' + String(s%60).padStart(2,'0');
      clearInterval(clock); st = {used:0, until:0}; store(lk, st);
      $('pop').hidden = true; b.disabled = false; $('retry').hidden = false; log('You can try again now.');
    };
    clock = setInterval(step, 1000); step();
  };
  $('popok').onclick = () => $('pop').hidden = true;
  const showPaid = d => {
    $('box').hidden = $('vf').hidden = true; $('done').hidden = false; $('retry').hidden = true; log(''); store(lk, {used:0, until:0});
    $('ref').textContent = 'UTR: ' + d.utr + ' · ' + new Date(d.at * 1000).toLocaleString('en-IN');
  };
  const verify = async () => {
    if (busy) return;
    if (locked()) return lockScreen();
    if (!$('vf').reportValidity()) return;
    const utr = $('utr').value.trim(), b = $('vf').querySelector('button');
    busy = b.disabled = true; $('retry').hidden = true; store(key, utr);
    let err = 'Payment has not matched yet.';
    for (let i = 0; i < 3; i++) {
      log('Checking payment…');
      try {
        const d = await api({action:'check', token, utr, did:deviceId()});
        if (d.status === 'paid') {
          store(key + ':paid', d); showPaid(d); return;
        }
        err = d.reason || err;
      } catch (x) { err = x.message; break; }
      if (i < 2) await wait(3000);
    }
    busy = b.disabled = false;
    if (st.used >= max) { st.until = Date.now() + lockSec * 1000; store(lk, st); log(err); return lockScreen(); }
    $('retry').hidden = false; $('retry').textContent = 'Retry (' + (max - st.used) + ' baaki)'; log(err);
  };
  $('dlqr').onclick = () => {
    const src = $('qr').querySelector('canvas'); if (!src) return log('QR is not ready yet');
    const c = document.createElement('canvas'), x = c.getContext('2d'); c.width = 600; c.height = 720;
    x.fillStyle = '#fff'; x.fillRect(0, 0, 600, 720); x.drawImage(src, 60, 60, 480, 480);
    x.fillStyle = '#000'; x.textAlign = 'center';
    x.font = 'bold 52px sans-serif'; x.fillText($('amt').textContent, 300, 620);
    x.font = '28px sans-serif'; x.fillText($('name').textContent, 300, 670, 540);
    const a = document.createElement('a'); a.href = c.toDataURL('image/png'); a.download = 'upi-qr.png';
    document.body.append(a); a.click(); a.remove();
  };
  $('vf').onsubmit = e => { e.preventDefault(); verify(); };
  $('retry').onclick = () => { if (!busy && !locked() && $('vf').checkValidity()) { st.used++; store(lk, st); } verify(); };
  api({action:'info', token}).then(d => {
    $('name').textContent = d.name; $('amt').textContent = '₹' + d.amount;
    const q = '?pa=' + encodeURIComponent(d.upi).replace('%40','@') + '&pn=' + encodeURIComponent(d.name) + '&am=' + d.amount + '&cu=INR';
    $('upi').href = 'upi://pay' + q; $('gpay').href = 'tez://upi/pay' + q; $('phonepe').href = 'phonepe://pay' + q; $('paytm').href = 'paytmmp://pay' + q;
    try { new QRCode($('qr'), {text:'upi://pay' + q, width:220, height:220, colorDark:'#000000', colorLight:'#ffffff'}); }
    catch { $('qr').textContent = 'QR did not load. Reload the page.'; }
    max = d.retries; lockSec = d.lock;
    if (d.left > 0) {
      const t = document.createElement('div'), end = Date.now() + d.left * 1000; t.id = 'timer'; $('amt').after(t);
      const tick = () => { const n = Math.max(0, Math.round((end - Date.now()) / 1000)); t.textContent = n ? `Link ${Math.floor(n / 60)}:${String(n % 60).padStart(2, '0')} left before expiry` : 'Link expired'; if (n) setTimeout(tick, 1000); };
      tick();
    }
    const done = store(key + ':paid'); if (done) return showPaid(done);
    const s = store(key); if (s) $('utr').value = s;
    if (locked()) lockScreen(); else if (s) verify();
  }).catch(x => log(x.message));
}
</script>
<script nonce="<?= $nonce ?>">
(() => {
  document.documentElement.dataset.mode = 'light';
  const pw = $('af').password, eye = document.createElement('button');
  eye.type = 'button'; eye.className = 'mini'; eye.textContent = 'Show password';
  eye.onclick = () => { const h = pw.type === 'password'; pw.type = h ? 'text' : 'password'; eye.textContent = h ? 'Hide password' : 'Show password'; };
  pw.after(eye);
})();
</script>
<style>
.ic{width:1.2em;height:1.2em;flex:none;vertical-align:-.22em;margin-right:7px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round;pointer-events:none}
nav .ic{display:block;margin:0 auto 3px;width:22px;height:22px}
#tbtn .ic,.tick .ic{margin:0}#tbtn .ic{width:26px;height:26px}.tick .ic{width:48px;height:48px;stroke-width:3;vertical-align:middle;color:#fff}
header .ic{width:28px;height:28px}
</style>
<script nonce="<?= $nonce ?>">
(() => {
  const D = {
    torii:'M3 5q9 3 18 0M5 10h14M7 6v15M17 6v15M12 7v3', home:'M3 11l9-8 9 8M5 10v10h14V10M10 20v-6h4v6',
    link:'M10 14a5 5 0 007 0l3-3a5 5 0 00-7-7l-1 1M14 10a5 5 0 00-7 0l-3 3a5 5 0 007 7l1-1',
    key:'M14 10a5 5 0 10-3 4.6L13 17h2v2h2v2h4v-4l-7-7M7.5 8.5h.01', gear:'M12 9a3 3 0 100 6 3 3 0 000-6M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2',
    enter:'M14 3h6v18h-6M3 12h12M11 8l4 4-4 4', logout:'M10 3H4v18h6M9 12h12M17 8l4 4-4 4', user:'M9 11a4 4 0 100-8 4 4 0 000 8M2 21a7 7 0 0114 0M19 8v6M16 11h6',
    save:'M5 3h11l3 3v15H5zM8 3v5h7V3M8 21v-7h8v7', sync:'M20 8a8 8 0 00-15 1M4 4v5h5M4 16a8 8 0 0015-1M20 20v-5h-5',
    copy:'M9 9h11v11H9zM5 15H4V4h11v1', open:'M14 4h6v6M20 4l-9 9M18 14v6H4V6h6', plus:'M12 5v14M5 12h14',
    trash:'M4 7h16M9 7V4h6v3M6 7l1 14h10l1-14', eye:'M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12M12 9a3 3 0 100 6 3 3 0 000-6',
    check:'M4 12l5 5L20 6', phone:'M7 2h10v20H7zM11 18h2', palette:'M12 3a9 9 0 000 18c2 0 1-2 2-3s7 1 7-5c0-5-4-10-9-10M7 11h.01M10 7h.01M15 7h.01',
    money:'M6 4h12M6 9h12M9 4c7 0 7 10 0 10H6l8 7', list:'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01', clock:'M12 3a9 9 0 100 18 9 9 0 000-18M12 7v5l3 2',
    info:'M12 3a9 9 0 100 18 9 9 0 000-18M12 11v5M12 8h.01'
  };
  const svg = n => `<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="${D[n]}"/></svg>`;
  const tab = {home:'home', link:'link', api:'key', set:'gear'};
  const words = [[/copy/i,'copy'], [/logout/i,'logout'], [/login/i,'enter'], [/account/i,'user'], [/token|key|api/i,'key'], [/save/i,'save'],
    [/refresh|retry|renew/i,'sync'], [/delete|hata|remove|mita/i,'trash'], [/verify|theek/i,'check'], [/password|show|hide/i,'eye'],
    [/kholein|open/i,'open'], [/link/i,'link'], [/pay|upi|phonepe/i,'phone'], [/banay|create/i,'plus']];
  const heads = [[/login/i,'enter'], [/payments/i,'list'], [/payment link/i,'link'], [/plan/i,'clock'], [/key/i,'key'], [/setting/i,'gear'], [/theme/i,'palette'], [/sorry/i,'info']];
  const add = (el, n) => el.insertAdjacentHTML('afterbegin', svg(n));
  function paint() {
    document.querySelectorAll('button,a.btn,h2:not(#name,#left)').forEach(el => {
      if (el.id === 'tbtn' || el.id === 'mbtn' || el.closest('#sw') || el.querySelector('svg,img') || !el.textContent.trim()) return;
      const hit = (el.tagName === 'H2' ? heads : words).find(w => w[0].test(el.textContent));
      const n = tab[el.dataset.tab] || (hit && hit[1]);
      if (n) add(el, n);
    });
    [['#sTotal','money'], ['#sCount','list'], ['#sToday','clock']].forEach(([id, n]) => {
      const s = document.querySelector(id).parentElement.querySelector('small'); if (!s.querySelector('svg')) add(s, n); });
  }
  document.querySelector('.tick').innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path class="seal" d="M3.85 8.62a4 4 0 0 1 4.78-4.77 4 4 0 0 1 6.74 0 4 4 0 0 1 4.78 4.78 4 4 0 0 1 0 6.74 4 4 0 0 1-4.77 4.78 4 4 0 0 1-6.75 0 4 4 0 0 1-4.78-4.77 4 4 0 0 1 0-6.76Z"/><path class="chk" d="m8.5 12.2 2.4 2.4 4.6-4.8"/></svg>';
  document.querySelector('#pop h2').textContent = 'Sorry';
  paint();
  new MutationObserver(paint).observe(document.body, {childList:true, subtree:true});
})();
</script>

<style>
html:root,html:root[data-mode=light],html:root[data-mode=dark]{--bg:#f5f8f4;--card:#fff;--field:#f9fbf8;--ink:#12261a;--mute:#566158;--line:#dfe7df;--go:#d95300;--go2:#08793e;--ok:#08793e;color-scheme:light}
html body{background:var(--bg);color:var(--ink)}
html #top{position:relative;inset:auto;background:#08793e;color:#fff;padding:calc(20px + env(safe-area-inset-top,0px)) 18px 22px;border:0;border-bottom:5px solid;border-image:linear-gradient(90deg,#ff6a13 33.3%,#fff 33.3% 66.6%,#0a8f4a 66.6%) 1;box-shadow:none;backdrop-filter:none}
html #top small{color:#e2f3e7}html #top span{background:#fff;color:#12261a;border-radius:14px}
html main,html body:has(#pay:not([hidden])) main{padding-top:16px;padding-bottom:110px}
html .card{background:var(--card);border:1px solid var(--line);border-radius:20px;padding:20px;margin-bottom:16px;box-shadow:0 10px 28px -18px #12261a66}
html h2{font-size:19px;font-weight:800}html h2 .ic{color:var(--go)}
html input,html select,html pre{background:var(--field);color:var(--ink);border:1.5px solid var(--line);border-radius:12px;box-shadow:none}
html input:focus{border-color:#08793e;outline:3px solid #08793e22}
html button,html .btn{position:relative;overflow:hidden;background:#fff;color:var(--ink);border:1.5px solid #cbd8cc;border-radius:12px;box-shadow:none;transition:transform .12s;-webkit-tap-highlight-color:transparent}
html button:active,html .btn:active{transform:scale(.97)}
html .main{background:var(--go);border-color:var(--go);color:#fff;box-shadow:0 10px 20px -10px #d95300}
html :focus-visible{outline:3px solid #08793e;outline-offset:2px}
.rip{position:absolute;border-radius:50%;background:currentColor;opacity:.25;pointer-events:none;transform:scale(0);animation:rip .5s ease-out forwards}
@keyframes rip{to{transform:scale(2.6);opacity:0}}
html .stats{grid-template-columns:1fr 1fr;gap:12px}.stats .card:first-child{grid-column:1/-1;background:#08793e;border:0;color:#fff}
.stats .card:first-child small{color:#e2f3e7}html .stats .card:first-child b{font-size:38px;color:#fff}
html nav{left:12px;right:12px;bottom:calc(10px + env(safe-area-inset-bottom,0px));padding:7px;background:#fff;border:1px solid var(--line);border-radius:22px;box-shadow:0 12px 30px -12px #12261a55}
html nav button{border:0;background:none;box-shadow:none;color:var(--mute);z-index:1;transition:color .25s}html nav button.on{background:none;color:#fff}
#pill{position:absolute;top:7px;bottom:7px;left:0;border-radius:16px;background:#08793e;transition:transform .28s cubic-bezier(.3,1.25,.5,1)}
.enter{animation:slide .32s cubic-bezier(.2,.8,.2,1) backwards}.enter.card,.enter>*{--dx:44px}.enter.back,.enter.back>*{--dx:-44px}
@keyframes slide{from{opacity:0;transform:translateX(var(--dx,44px))}}
#pay,#auth{animation:rise .4s ease-out}@keyframes rise{from{opacity:0;transform:translateY(20px)}}
.plan input[type=checkbox]{position:absolute;opacity:0;width:1px;height:1px}
html .plan{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:6px 8px 6px 16px;margin:10px 0;border:1.5px solid var(--line);border-radius:14px;font-weight:700;cursor:pointer}
html .plan:has(:checked){border-color:var(--go2);background:#e8f6ee}.plan:has(:focus-visible){outline:3px solid #08793e}
html .plan input[type=number]{width:96px;flex:none;margin:0;background:#fff}
.seg{display:flex;gap:8px;margin:8px 0}html .seg button{flex:1;margin:0;padding:10px 4px;font-size:13px}html .seg button[aria-pressed=true]{background:#08793e;border-color:#08793e;color:#fff}
.hint{color:var(--mute);font-size:13px;margin:0 0 8px}
html .how{display:grid;grid-template-columns:1fr 1fr;gap:10px;background:none;border:0;padding:0}.how .ask{grid-column:1/-1;text-align:center;font-weight:800;margin:6px 0 0}
html .how .fam,html .how .oth{display:flex;flex-direction:column;align-items:center;gap:6px;padding:14px 8px;border:1.5px solid var(--line);border-top:4px solid #ff6a13;border-radius:16px;background:#fff;color:var(--ink);text-align:center}html .how .oth{border-top-color:#0a8f4a}
.how i{display:none}.how b{font-size:13px}html .how em{font-style:normal;font-weight:900;color:var(--ink);background:none}
#timer{display:inline-block;padding:7px 14px;border-radius:99px;background:#fff1e6;color:#a33e00;font-size:13px;font-weight:700;font-variant-numeric:tabular-nums;margin-bottom:12px}
.steps{text-align:left;color:var(--mute);font-size:14px}details{text-align:center}summary{cursor:pointer;color:var(--mute);padding:10px}
.apps{display:flex;flex-wrap:wrap;justify-content:center;gap:10px}.apps #upi{flex-basis:100%}
.tlink{display:block;text-align:center;color:var(--mute);padding:12px;font-size:13px}
#copylog{display:none!important}
@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
</style>

<script nonce="<?= $nonce ?>">
(() => {
  document.addEventListener('pointerdown', e => {
    const b = e.target.closest('button,.btn'); if (!b) return;
    const r = b.getBoundingClientRect(), d = Math.max(r.width, r.height), i = document.createElement('span');
    i.className = 'rip'; i.style.cssText = `width:${d}px;height:${d}px;left:${e.clientX - r.left - d / 2}px;top:${e.clientY - r.top - d / 2}px`;
    b.append(i); setTimeout(() => i.remove(), 600);
  });
  document.querySelectorAll('select').forEach(sel => {
    const g = document.createElement('div'); g.className = 'seg';
    const sync = () => [...g.children].forEach(c => c.setAttribute('aria-pressed', c.dataset.v === sel.value));
    [...sel.options].filter(o => o.value).forEach(o => {
      const c = document.createElement('button'); c.type = 'button'; c.textContent = o.text; c.dataset.v = o.value;
      c.onclick = () => { sel.value = c.dataset.v; sync(); sel.dispatchEvent(new Event('change', {bubbles:true})); };
      g.append(c);
    });
    sel.required = false; sel.hidden = true; sel.after(g); sync();
    sel.form?.addEventListener('reset', () => setTimeout(sync));
  });
  const tabs = [...document.querySelectorAll('[data-tab]')], nav = document.querySelector('nav');
  if (!nav || !tabs.length) return;
  const pill = document.createElement('div'); pill.id = 'pill'; nav.prepend(pill);
  const at = () => Math.max(0, tabs.findIndex(b => b.classList.contains('on')));
  const move = () => { const b = tabs[at()]; pill.style.width = b.offsetWidth + 'px'; pill.style.transform = `translateX(${b.offsetLeft}px)`; };
  tabs.forEach((b, n) => {
    const old = b.onclick;
    b.onclick = () => {
      const back = n < at(); old(); move(); scrollTo(0, 0);
      const t = document.getElementById('t-' + b.dataset.tab);
      if (t) { t.classList.remove('enter', 'back'); void t.offsetWidth; t.classList.add('enter'); if (back) t.classList.add('back'); }
    };
  });
  let x = 0, y = 0;
  addEventListener('touchstart', e => { x = e.touches[0].clientX; y = e.touches[0].clientY; }, {passive:true});
  addEventListener('touchend', e => {
    if (e.target.closest('input,select,pre')) return;
    const dx = e.changedTouches[0].clientX - x, dy = e.changedTouches[0].clientY - y;
    if (Math.abs(dx) > 70 && Math.abs(dx) > 2 * Math.abs(dy)) tabs[at() + (dx < 0 ? 1 : -1)]?.click();
  }, {passive:true});
  addEventListener('resize', move); new ResizeObserver(move).observe(nav);
})();
</script>

<style>.how .pick{display:flex;flex-direction:column;align-items:center;gap:5px;padding:14px 8px;border:2px solid #d95300;border-radius:16px;text-align:center;background:#fff}.how .pick+.pick{border-color:#08793e}html .how .pick span{font-size:12px;color:var(--mute)}.how .pick strong{font-size:14px}</style>
<style>
html #top{background:linear-gradient(90deg,#c84b00 0 50%,#08793e 50% 100%);border:0;border-image:none;padding:calc(12px + env(safe-area-inset-top,0px)) 16px 12px}
html #top small{color:#fff}
html .main{background:linear-gradient(90deg,#c84b00 0 50%,#08793e 50% 100%);border:0;color:#fff;box-shadow:none}
html .stats .card:first-child{background:linear-gradient(90deg,#c84b00 0 50%,#08793e 50% 100%)}.stats .card:first-child small{color:#fff}
#pill{background:linear-gradient(90deg,#c84b00 0 50%,#08793e 50% 100%)}
</style>
<style>
html #top{background:#fff;color:#14211a;border-bottom:1px solid #e3e8e3}html #top small{color:#08793e;font-weight:600}html #top span{background:#c84b00;color:#fff}
html .main{background:#c84b00;border-color:#c84b00}
html .stats .card:first-child{background:#08793e}.stats .card:first-child small{color:#e2f3e7}
#pill{background:#e4f2e9}html nav button.on{color:#06632f}
html h2 .ic{color:#c84b00}
</style>
<style>
html:root,html:root[data-mode=light],html:root[data-mode=dark]{--bg:#e9efe8;--card:#fffdf7;--field:#fffefa;--ink:#12201a;--mute:#56625b;--line:#d8d9cc;--go:#0f4c3a;--go2:#0f4c3a;--ok:#0f4c3a;--gold:#c6a55c}
html body{background:var(--bg);color:var(--ink)}
html h1,html h2,html #name,html #amt,html .stats b,html #top b,html .how .ask{font-family:"Playfair Display",Georgia,"Times New Roman",serif;letter-spacing:0}
html #top{background:var(--card);color:var(--ink);border-bottom:2px solid var(--gold);text-align:left}
html #top small{color:var(--mute);font-weight:400}html #top span{background:var(--go);color:#fff8e6;border:1px solid var(--gold);border-radius:8px}
html .card{background:var(--card);border:1px solid var(--gold);outline:1px solid var(--gold);outline-offset:4px;border-radius:12px;box-shadow:none;margin-bottom:22px}
html h2 .ic{color:var(--gold)}
html input,html select,html pre{background:var(--field);border:1px solid var(--line);border-radius:6px}
html input:focus{border-color:var(--go);outline:2px solid var(--gold)}
html button,html .btn{background:var(--card);color:var(--go);border:1px solid var(--gold);border-radius:6px}
html .main{background:var(--go);border-color:var(--gold);color:#fff8e6;box-shadow:none}
html :focus-visible{outline:2px solid var(--go)}
html .stats .card{margin-bottom:6px}html .stats .card:first-child{background:var(--go);color:#fff8e6}.stats .card:first-child small{color:#e8d9ae}html .stats .card:first-child b{color:#fff8e6}
html nav{background:var(--card);border:1px solid var(--gold);border-radius:12px;box-shadow:0 8px 20px -14px #0f4c3a}
#pill{background:var(--go);border-radius:8px}html nav button{background:none;border:0;color:var(--mute)}html nav button.on{background:none;color:#fff8e6}
html .seg button[aria-pressed=true]{background:var(--go);border-color:var(--gold);color:#fff8e6}
html .plan{border-color:var(--line);border-radius:6px}html .plan:has(:checked){border-color:var(--go);background:#eef4ee;color:var(--go)}
html .how .pick,html .how .pick+.pick{border:1px solid var(--gold);border-radius:8px;background:var(--field)}
html #timer{background:#f6efdc;color:#6b5217;border:1px solid var(--gold)}
</style>
</body>
</html>
