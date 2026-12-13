<?php
/**
 * ==========================================================
 *  Movie Site — Ultimate Fix Edition
 *  Features: Free API Poster Fallback, Auto Infinite Scroll,
 *            Smart Search, Season/Episode Auto-Load
 * ==========================================================
 */

// ---------- CONFIG ----------
$CATEGORIES = [
    'movies'  => ['label' => 'Movies',        'url' => 'https://watchhindi.net/movies.php'],
    'tv'      => ['label' => 'TV Series',     'url' => 'https://watchhindi.net/tv.php'],
    'dubbed'  => ['label' => 'Hindi Dubbed',  'url' => 'https://watchhindi.net/dubbed.php'],
    'dramas'  => ['label' => 'Dramas',        'url' => 'https://watchhindi.net/dramas.php'],
];

// ============================================================
//  HELPERS
// ============================================================

function fetchHtml(string $url): string {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xhtml+xml', 'Referer: https://watchhindi.net/'],
    ]);
    $html = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($html && $code === 200) return $html;
    
    $ctx = stream_context_create(['http' => ['timeout' => 15, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
    return @file_get_contents($url, false, $ctx) ?: '';
}

function loadDom(string $html): DOMXPath {
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    return new DOMXPath($dom);
}

// ============================================================
//  KEYLESS FREE POSTER API (TVMaze + iTunes + Jikan)
// ============================================================

function get_free_poster($title) {
    // सफाई: "Hindi Dubbed", साल, सीजन आदि हटा दें ताकि सही नाम मिले
    $title = preg_replace('/\b(Hindi Dubbed|Tamil Dubbed|Telugu Dubbed|Season \d+|Episode \d+|\(\d{4}\))\b/i', '', $title);
    $title = trim($title);
    if(!$title) return '';

    $encoded = urlencode($title);

    // 1. TVMaze (सीरीज और ड्रामा के लिए बेस्ट)
    $tv = @file_get_contents("https://api.tvmaze.com/search/shows?q=$encoded");
    if ($tv) {
        $tvData = json_decode($tv, true);
        if (!empty($tvData[0]['show']['image']['original'])) {
            return $tvData[0]['show']['image']['original'];
        }
    }

    // 2. iTunes (मूवीज के लिए)
    $it = @file_get_contents("https://itunes.apple.com/search?term=$encoded&entity=movie&limit=1");
    if ($it) {
        $itData = json_decode($it, true);
        if (!empty($itData['results'][0]['artworkUrl100'])) {
            // हाई क्वालिटी इमेज के लिए 100x100 को 600x600 में बदलें
            return str_replace('100x100bb', '600x600bb', $itData['results'][0]['artworkUrl100']);
        }
    }

    // 3. Jikan (एशियन ड्रामा / एनीमे के लिए)
    $jk = @file_get_contents("https://api.jikan.moe/v4/anime?q=$encoded&limit=1");
    if ($jk) {
        $jkData = json_decode($jk, true);
        if (!empty($jkData['data'][0]['images']['jpg']['large_image_url'])) {
            return $jkData['data'][0]['images']['jpg']['large_image_url'];
        }
    }

    return '';
}

// ब्लैक इमेज चेकर (सर्वर पर इमेज डाउनलोड करके चेक करता है)
function is_image_black($url) {
    if(!$url) return true;
    if(stripos($url, 'placeholder') !== false || stripos($url, 'blank') !== false) return true;

    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => false]);
    $data = curl_exec($ch);
    curl_close($ch);

    if (!$data || strlen($data) < 3000) return true; // छोटी इमेज = ब्लैक

    if (function_exists('imagecreatefromstring')) {
        $im = @imagecreatefromstring($data);
        if ($im) {
            $w = imagesx($im); $h = imagesy($im);
            $dark_pixels = 0; $total_pixels = 0;
            for ($x = 0; $x < $w; $x += max(1, floor($w/10))) {
                for ($y = 0; $y < $h; $y += max(1, floor($h/10))) {
                    $rgb = imagecolorat($im, $x, $y);
                    $r = ($rgb >> 16) & 0xFF; $g = ($rgb >> 8) & 0xFF; $b = $rgb & 0xFF;
                    if ($r < 30 && $g < 30 && $b < 30) $dark_pixels++;
                    $total_pixels++;
                }
            }
            imagedestroy($im);
            if ($total_pixels > 0 && ($dark_pixels / $total_pixels) > 0.85) return true; // 85% से ज्यादा काला है
        }
    }
    return false;
}

// ============================================================
//  GRID PARSER
// ============================================================

function parseMovies(string $html, string $category = ''): array {
    $movies = [];
    if (!$html) return $movies;
    $xp = loadDom($html);

    foreach ($xp->query('//a[contains(@class,"card")]') as $card) {
        $href = $card->getAttribute('href');
        if (str_starts_with($href, '/')) $href = 'https://watchhindi.net' . $href;

        $nameNode = $xp->query('.//div[contains(@class,"name")]', $card)->item(0);
        $title    = $nameNode ? trim($nameNode->textContent) : '';
        if (!$title || !$href) continue;

        $subNode = $xp->query('.//div[contains(@class,"sub")]', $card)->item(0);
        $sub     = $subNode ? trim($subNode->textContent) : '';
        $year = ''; $duration = '';
        if (preg_match('/(\d{4})\s*[·•|]\s*(.+)/u', $sub, $m)) {
            $year = $m[1]; $duration = trim($m[2]);
        } elseif (preg_match('/\d{4}/', $sub, $m)) {
            $year = $m[0];
        }

        $img    = $xp->query('.//img', $card)->item(0);
        $poster = $img ? $img->getAttribute('src') : '';

        // 🔴 ब्लैक/खाली पोस्टर का इलाज
        if (is_image_black($poster) && $title) {
            $apiPoster = get_free_poster($title);
            if ($apiPoster) $poster = $apiPoster;
        }

        $q = $xp->query('.//span[contains(@class,"badge") and contains(@class,"q")]', $card)->item(0);
        $quality = $q ? trim($q->textContent) : '';
        $t = $xp->query('.//span[contains(@class,"badge") and contains(@class,"t")]', $card)->item(0);
        $type = $t ? trim($t->textContent) : '';

        $movies[] = [
            'title' => $title, 'year' => $year, 'duration' => $duration,
            'poster' => $poster, 'quality' => $quality, 'type' => $type,
            'link' => $href,
        ];
    }
    return $movies;
}

// ============================================================
//  DETAIL & EPISODES PARSER
// ============================================================

function parseMovieDetail(string $html): array {
    if (!$html) return [];
    $xp = loadDom($html);

    $data = ['title' => '', 'poster' => '', 'year' => '', 'plot' => '', 'embed' => '', 'seasons' => [], 'episodes' => []];

    $h1 = $xp->query('//h1')->item(0);
    if ($h1) $data['title'] = trim($h1->textContent);

    $img = $xp->query('//div[contains(@class,"info-poster")]//img')->item(0);
    if (!$img) $img = $xp->query('//meta[@property="og:image"]')->item(0);
    
    if ($img instanceof DOMElement) {
        $data['poster'] = $img->getAttribute('src') ?: $img->getAttribute('content');
        if (is_image_black($data['poster'])) {
            $data['poster'] = get_free_poster($data['title']);
        }
    }

    if (preg_match('/\b(19|20)\d{2}\b/', $html, $m)) $data['year'] = $m[0];

    $metaDesc = $xp->query('//meta[@name="description"]')->item(0);
    if ($metaDesc) $data['plot'] = trim($metaDesc->getAttribute('content'));

    $iframe = $xp->query('//iframe[@id="playerFrame"]')->item(0);
    if ($iframe instanceof DOMElement) $data['embed'] = $iframe->getAttribute('src');
    if (!$data['embed']) {
        foreach ($xp->query('//iframe') as $f) {
            if (!($f instanceof DOMElement)) continue;
            $src = $f->getAttribute('src');
            if ($src && preg_match('/(embed|vidrift|vidly|stream)/i', $src)) { $data['embed'] = $src; break; }
        }
    }

    // सीजन और एपिसोड (ब्रॉड सर्च)
    $seasonNodes = $xp->query('//select[contains(@class,"season")]/option | //div[contains(@class,"season")]//a | //ul[contains(@class,"season")]//a');
    foreach ($seasonNodes as $node) {
        $val = $node instanceof DOMElement ? ($node->getAttribute('value') ?: trim($node->textContent)) : trim($node->textContent);
        if ($val) $data['seasons'][] = $val;
    }
    $data['seasons'] = array_values(array_unique($data['seasons']));

    $episodeLinks = $xp->query('//a[contains(translate(@href, "EPISODE", "episode"), "episode") or contains(translate(text(), "EPISODE", "episode"), "episode")]');
    foreach ($episodeLinks as $a) {
        if (!($a instanceof DOMElement)) continue;
        $href = $a->getAttribute('href');
        if (!$href) continue;
        if (str_starts_with($href, '/')) $href = 'https://watchhindi.net' . $href;
        
        $text = trim($a->textContent);
        $data['episodes'][] = ['title' => $text ?: "Episode", 'url' => $href];
    }

    return $data;
}

// ============================================================
//  ROUTER
// ============================================================

$view     = $_GET['view'] ?? 'list';
$movieUrl = $_GET['url']  ?? '';
$category = $_GET['cat']  ?? 'movies';
$page     = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$isAjax   = isset($_GET['ajax']) && $_GET['ajax'] === '1';

// ---------- AJAX: पोस्टर फॉलबैक ----------
if (isset($_GET['ajax']) && $_GET['ajax'] === 'poster') {
    header('Content-Type: application/json');
    echo json_encode(['poster' => get_free_poster($_GET['title'] ?? '')]);
    exit;
}

// ---------- AJAX: सर्च (सर्वर साइड) ----------
if (isset($_GET['ajax']) && $_GET['ajax'] === 'search') {
    $q = trim($_GET['q'] ?? '');
    if(!$q) exit;
    
    // सोर्स साइट के सर्च पेज से डेटा लाएं
    $searchHtml = fetchHtml('https://watchhindi.net/search.php?q=' . urlencode($q));
    if(!$searchHtml) $searchHtml = fetchHtml('https://watchhindi.net/?s=' . urlencode($q));
    
    $movies = parseMovies($searchHtml, $category);
    foreach ($movies as $m) {
        ?>
        <a class="card" href="?view=movie&cat=<?= urlencode($category) ?>&url=<?= urlencode($m['link']) ?>">
          <div class="poster">
            <img src="<?= htmlspecialchars($m['poster']) ?>" loading="lazy">
            <?php if ($m['quality']): ?><span class="badge q"><?= htmlspecialchars($m['quality']) ?></span><?php endif; ?>
          </div>
          <div class="meta">
            <div class="name"><?= htmlspecialchars($m['title']) ?></div>
          </div>
        </a>
        <?php
    }
    exit;
}

// ---------- AJAX: एपिसोड ----------
if (isset($_GET['ajax']) && $_GET['ajax'] === 'episodes') {
    $url    = $_GET['url']    ?? '';
    $season = $_GET['season'] ?? '';
    if (str_starts_with($url, '/')) $url = 'https://watchhindi.net' . $url;
    
    $html = fetchHtml($url . ($season ? '?season=' . urlencode($season) : ''));
    $detail = parseMovieDetail($html);

    header('Content-Type: application/json');
    echo json_encode(['seasons' => $detail['seasons'], 'episodes' => $detail['episodes']]);
    exit;
}

// ---------- MOVIE VIEW ----------
if ($view === 'movie' && $movieUrl) {
    if (str_starts_with($movieUrl, '/')) $movieUrl = 'https://watchhindi.net' . $movieUrl;
    
    $html   = fetchHtml($movieUrl);
    $movie  = parseMovieDetail($html);
    $embed  = $movie['embed'] ?? '';
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= htmlspecialchars($movie['title'] ?: 'Watch') ?> — Stream</title>
    <style>
      :root{--bg:#0b0b10;--card:#16161e;--line:#22222d;--text:#eee;--muted:#9aa0aa;--gold:#f5c518;--red:#e50914}
      *{box-sizing:border-box}
      body{margin:0;font-family:system-ui,sans-serif;background:var(--bg);color:var(--text);padding:16px}
      .back{display:inline-block;margin-bottom:14px;color:var(--muted);text-decoration:none}
      .player-wrap{aspect-ratio:16/9;background:#000;border-radius:12px;overflow:hidden;border:1px solid var(--line)}
      .player-wrap iframe{width:100%;height:100%;border:0}
      .info{display:flex;gap:18px;flex-wrap:wrap;margin-top:20px}
      .poster img{width:150px;border-radius:10px}
      .details h1{margin:0 0 10px}
      .season-bar{display:flex;gap:8px;margin:20px 0;flex-wrap:wrap}
      .season-bar button{padding:8px 16px;background:#16161e;color:var(--text);border:1px solid var(--line);border-radius:8px;cursor:pointer}
      .season-bar button.active{background:var(--gold);color:#000;font-weight:bold}
      .episode-list a{display:block;padding:12px;background:var(--card);margin-bottom:8px;border-radius:8px;color:var(--text);text-decoration:none}
    </style>
    </head>
    <body>
    <a class="back" href="index.php?cat=<?= urlencode($category) ?>">← Back</a>
    <?php if ($embed): ?>
      <div class="player-wrap"><iframe src="<?= htmlspecialchars($embed) ?>" allowfullscreen></iframe></div>
      <div class="info">
        <div class="poster"><img src="<?= htmlspecialchars($movie['poster']) ?>"></div>
        <div class="details">
          <h1><?= htmlspecialchars($movie['title']) ?></h1>
          <p><?= htmlspecialchars($movie['plot']) ?></p>
        </div>
      </div>
      
      <div class="season-bar" id="seasonBar">
        <?php foreach ($movie['seasons'] as $i => $s): ?>
          <button class="<?= $i===0?'active':'' ?>" data-season="<?= htmlspecialchars($s) ?>">Season <?= htmlspecialchars($s) ?></button>
        <?php endforeach; ?>
      </div>
      
      <div class="episode-list" id="episodeList">
        <?php foreach ($movie['episodes'] as $ep): ?>
          <a href="<?= htmlspecialchars($ep['url']) ?>"><?= htmlspecialchars($ep['title']) ?></a>
        <?php endforeach; ?>
      </div>

      <script>
      document.querySelectorAll('#seasonBar button').forEach(btn => {
        btn.addEventListener('click', () => {
          document.querySelectorAll('#seasonBar button').forEach(b => b.classList.remove('active'));
          btn.classList.add('active');
          fetch(`?ajax=episodes&url=<?= urlencode($movieUrl) ?>&season=${btn.dataset.season}`)
            .then(r=>r.json()).then(d=>{
              let html = '';
              d.episodes.forEach(ep => html += `<a href="${ep.url}">${ep.title}</a>`);
              document.getElementById('episodeList').innerHTML = html || '<p>No episodes found.</p>';
            });
        });
      });
      </script>
    <?php else: ?>
      <p>Player not found. <a href="index.php?cat=<?= urlencode($category) ?>" style="color:gold">Go back</a></p>
    <?php endif; ?>
    </body>
    </html>
    <?php exit;
}

// ---------- LIST VIEW ----------
if (!isset($CATEGORIES[$category])) $category = 'movies';
$pageUrl = $page > 1 ? $CATEGORIES[$category]['url'] . '?page=' . $page : $CATEGORIES[$category]['url'];
$html    = fetchHtml($pageUrl);
$movies  = parseMovies($html, $category);

// AJAX: ग्रिड कार्ड्स
if ($isAjax) {
    foreach ($movies as $m) {
        ?>
        <a class="card" href="?view=movie&cat=<?= urlencode($category) ?>&url=<?= urlencode($m['link']) ?>" data-title="<?= htmlspecialchars(strtolower($m['title'])) ?>">
          <div class="poster">
            <img src="<?= htmlspecialchars($m['poster']) ?>" loading="lazy" onerror="this.src='https://via.placeholder.com/150x225/16161e/eee?text=No+Image'">
            <?php if ($m['quality']): ?><span class="badge q"><?= htmlspecialchars($m['quality']) ?></span><?php endif; ?>
            <?php if ($m['type']): ?><span class="badge t"><?= htmlspecialchars($m['type']) ?></span><?php endif; ?>
          </div>
          <div class="meta">
            <div class="name"><?= htmlspecialchars($m['title']) ?></div>
            <div class="sub"><?= htmlspecialchars(trim($m['year'] . ' ' . ($m['duration'] ? '· ' . $m['duration'] : ''))) ?></div>
          </div>
        </a>
        <?php
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= htmlspecialchars($CATEGORIES[$category]['label']) ?> — Home</title>
<style>
  :root{--bg:#0b0b10;--card:#16161e;--line:#22222d;--text:#eee;--muted:#9aa0aa;--gold:#f5c518;--red:#e50914}
  *{box-sizing:border-box}
  body{margin:0;font-family:system-ui,sans-serif;background:var(--bg);color:var(--text);padding:16px}
  header{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;margin-bottom:16px}
  h1{font-size:20px;margin:0}
  #search{padding:10px 14px;border-radius:8px;border:1px solid var(--line);background:#101018;color:var(--text);min-width:250px;outline:none}
  .tabs{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px}
  .tabs a{padding:8px 16px;background:#16161e;color:var(--text);text-decoration:none;border-radius:8px;border:1px solid var(--line)}
  .tabs a.active{background:var(--gold);color:#000;font-weight:bold}
  .grid{display:grid;gap:16px;grid-template-columns:repeat(auto-fill,minmax(150px,1fr))}
  .card{background:var(--card);border-radius:12px;overflow:hidden;text-decoration:none;color:var(--text);display:block;border:1px solid var(--line)}
  .poster{aspect-ratio:2/3;background:#000;position:relative}
  .poster img{width:100%;height:100%;object-fit:cover}
  .badge{position:absolute;top:8px;padding:2px 7px;border-radius:4px;font-size:10px;font-weight:bold}
  .badge.q{right:8px;background:var(--gold);color:#000}
  .badge.t{left:8px;background:var(--red);color:#fff}
  .meta{padding:10px}
  .name{font-size:14px;font-weight:bold;margin-bottom:4px}
  .sub{font-size:12px;color:var(--muted)}
  #loader{text-align:center;padding:30px;color:var(--muted);display:none}
</style>
</head>
<body>

<header>
  <h1>🎬 <?= htmlspecialchars($CATEGORIES[$category]['label']) ?> <span id="count">(<?= count($movies) ?>)</span></h1>
  <input id="search" type="text" placeholder="🔍 Search all titles...">
</header>

<div class="tabs">
  <?php foreach ($CATEGORIES as $slug => $cat): ?>
    <a href="?cat=<?= urlencode($slug) ?>" class="<?= $slug === $category ? 'active' : '' ?>"><?= htmlspecialchars($cat['label']) ?></a>
  <?php endforeach; ?>
</div>

<div class="grid" id="grid">
  <?php foreach ($movies as $m): ?>
    <a class="card" href="?view=movie&cat=<?= urlencode($category) ?>&url=<?= urlencode($m['link']) ?>" data-title="<?= htmlspecialchars(strtolower($m['title'])) ?>">
      <div class="poster">
        <img src="<?= htmlspecialchars($m['poster']) ?>" loading="lazy">
        <?php if ($m['quality']): ?><span class="badge q"><?= htmlspecialchars($m['quality']) ?></span><?php endif; ?>
        <?php if ($m['type']): ?><span class="badge t"><?= htmlspecialchars($m['type']) ?></span><?php endif; ?>
      </div>
      <div class="meta">
        <div class="name"><?= htmlspecialchars($m['title']) ?></div>
        <div class="sub"><?= htmlspecialchars(trim($m['year'] . ' ' . ($m['duration'] ? '· ' . $m['duration'] : ''))) ?></div>
      </div>
    </a>
  <?php endforeach; ?>
</div>

<div id="loader">⏳ Loading more automatically...</div>

<script>
  const grid = document.getElementById('grid');
  const loader = document.getElementById('loader');
  const searchInput = document.getElementById('search');
  const category = <?= json_encode($category) ?>;
  
  let page = 1;
  let hasMore = true;
  let isLoading = false;

  // 🔴 1. AUTO-LOAD INFINITE SCROLL (जादुई स्क्रॉल)
  window.addEventListener('scroll', () => {
    if (isLoading || !hasMore) return;
    // जब यूजर नीचे से 800px दूर हो, तो अपने आप लोड करो
    if ((window.innerHeight + window.scrollY) >= document.body.offsetHeight - 800) {
      loadMore();
    }
  });

  function loadMore() {
    isLoading = true;
    loader.style.display = 'block';
    page++;
    
    fetch(`?cat=${category}&page=${page}&ajax=1`)
      .then(r => r.text())
      .then(html => {
        if (!html.trim()) {
          hasMore = false;
          loader.innerText = '✅ All titles loaded.';
          return;
        }
        grid.insertAdjacentHTML('beforeend', html);
        document.getElementById('count').innerText = `(${grid.querySelectorAll('.card').length})`;
      })
      .finally(() => {
        isLoading = false;
        if(hasMore) loader.style.display = 'none';
      });
  }

  // 🔴 2. SMART SEARCH (तुरंत रिजल्ट)
  let searchTimeout;
  searchInput.addEventListener('input', (e) => {
    const q = e.target.value.toLowerCase().trim();
    
    // पहले जो लोड हो चुका है उसमें ढूंढो
    let foundCount = 0;
    document.querySelectorAll('.card').forEach(card => {
      const match = card.dataset.title.includes(q);
      card.style.display = match ? 'block' : 'none';
      if (match) foundCount++;
    });

    // अगर सर्च बॉक्स खाली है, तो सब दिखाओ
    if (!q) return;

    // अगर मौजूदा पेज पर नहीं मिला, तो बैकग्राउंड में अगले पेज लोड करके ढूंढो
    if (foundCount === 0) {
      clearTimeout(searchTimeout);
      searchTimeout = setTimeout(() => {
        fetch(`?ajax=search&q=${encodeURIComponent(q)}&cat=${category}`)
          .then(r => r.text())
          .then(html => {
            if (html.trim()) {
              grid.innerHTML = html; // नया रिजल्ट दिखाओ
              document.getElementById('count').innerText = `(Search: ${q})`;
            }
          });
      }, 600); // 600ms रुक कर सर्च करेगा ताकि बार-बार API कॉल न हो
    }
  });
</script>
</body>
</html>