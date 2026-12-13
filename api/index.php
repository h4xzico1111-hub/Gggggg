<?php
/**
 * ==========================================================
 *  Movie Site — Single File (PHP)
 *  Data: watchhindi.net (Movies, TV, Dubbed, Dramas)
 *  Poster fallback: FM-DB (Free Movie Database) — NO API KEY
 *  Features: Infinite scroll, Season/Episode, Retry,
 *            Black-thumbnail detection (client + server)
 * ==========================================================
 */

// ---------- CONFIG ----------
// कोई API key नहीं चाहिए — सब कुछ keyless है
$FREE_API_BASE = 'https://imdb.iamidiotareyoutoo.com';

// ---- CATEGORIES ----
$CATEGORIES = [
    'movies'  => ['label' => 'Movies',        'url' => 'https://watchhindi.net/movies.php'],
    'tv'      => ['label' => 'TV Series',     'url' => 'https://watchhindi.net/tv.php'],
    'dubbed'  => ['label' => 'Hindi Dubbed',  'url' => 'https://watchhindi.net/dubbed.php'],
    'dramas'  => ['label' => 'Dramas',        'url' => 'https://watchhindi.net/dramas.php'],
];

// ============================================================
//  RELIABLE FETCH (retry + fallback)
// ============================================================

function fetchHtml(string $url): string {
    $attempts = 3;
    $delay    = 1;

    for ($i = 0; $i < $attempts; $i++) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            CURLOPT_HTTPHEADER     => [
                'Accept: text/html,application/xhtml+xml',
                'Accept-Language: en-US,en;q=0.9',
                'Referer: https://watchhindi.net/',
            ],
        ]);
        $html = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($html && $code === 200) return $html;
        sleep($delay);
        $delay *= 2;
    }

    // अंतिम fallback
    $ctx = stream_context_create([
        'http' => [
            'timeout' => 20,
            'header'  => "User-Agent: Mozilla/5.0\r\nReferer: https://watchhindi.net/\r\n",
        ],
    ]);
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
//  KEYLESS POSTER FETCH — FM-DB (Free Movie Database)
// ============================================================

function getPosterFromFreeApi(string $title, string $year = ''): string {
    global $FREE_API_BASE;
    if (!$title) return '';

    // FM-DB /search endpoint — कोई key नहीं चाहिए
    $url = $FREE_API_BASE . '/search?' . http_build_query([
        'q' => $title,
        'v' => '1',          // API version
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_USERAGENT      => 'Mozilla/5.0',
    ]);
    $json = curl_exec($ch);
    curl_close($ch);

    $data = json_decode($json, true);
    if (!$data || !is_array($data)) return '';

    // FM-DB आमतौर पर results को 'description' या सीधे array में देता है
    // पहला result उठाओ और उसमें से poster URL निकालो
    $first = $data[0] ?? $data['description'][0] ?? null;
    if (!$first) return '';

    // संभावित poster fields
    $poster = $first['#IMG_POSTER']
           ?? $first['image']
           ?? $first['poster']
           ?? $first['i']['imageUrl']
           ?? '';

    return $poster ?: '';
}

/** Black / blank poster detect (server-side heuristic) */
function isBlankPoster(string $poster): bool {
    if (!$poster) return true;
    $lower = strtolower($poster);
    if (str_contains($lower, 'black') || str_contains($lower, 'placeholder') || str_contains($lower, 'no-image')) {
        return true;
    }
    if (str_starts_with($lower, 'data:image') && strlen($poster) < 200) return true;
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

        // ---- Keyless fallback ----
        if (isBlankPoster($poster) && $title) {
            $freePoster = getPosterFromFreeApi($title, $year);
            if ($freePoster) $poster = $freePoster;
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
//  DETAIL + PLAYER + EPISODES
// ============================================================

function parseMovieDetail(string $html): array {
    if (!$html) return [];
    $xp = loadDom($html);

    $data = [
        'title'    => '',
        'poster'   => '',
        'year'     => '',
        'plot'     => '',
        'embed'    => '',
        'seasons'  => [],
        'episodes' => [],
    ];

    $h1 = $xp->query('//h1')->item(0);
    if ($h1) $data['title'] = trim($h1->textContent);

    $img = $xp->query('//div[contains(@class,"info-poster")]//img')->item(0);
    if ($img) {
        $data['poster'] = $img->getAttribute('src');
    } else {
        $m = $xp->query('//meta[@property="og:image"]')->item(0);
        if ($m instanceof DOMElement) $data['poster'] = $m->getAttribute('content');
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
            if ($src && preg_match('/(embed|vidrift|vidly|stream)/i', $src)) {
                $data['embed'] = $src;
                break;
            }
        }
    }

    // ---- seasons ----
    $seasonNodes = $xp->query(
        '//select[contains(@class,"season")]/option' .
        ' | //div[contains(@class,"season")]//a' .
        ' | //ul[contains(@class,"season")]//a'
    );
    foreach ($seasonNodes as $node) {
        if ($node instanceof DOMElement) {
            $val = $node->getAttribute('value') ?: trim($node->textContent);
            if ($val) $data['seasons'][] = $val;
        } elseif ($node instanceof DOMNode) {
            $val = trim($node->textContent);
            if ($val) $data['seasons'][] = $val;
        }
    }
    $data['seasons'] = array_values(array_unique($data['seasons']));

    // ---- episodes ----
    $episodeLinks = $xp->query(
        '//a[contains(@href,"episode")]' .
        ' | //div[contains(@class,"episodes")]//a' .
        ' | //ul[contains(@class,"episodes")]//a'
    );
    foreach ($episodeLinks as $a) {
        if (!($a instanceof DOMElement)) continue;
        $href  = $a->getAttribute('href');
        $text  = trim($a->textContent);
        if (!$href) continue;
        if (str_starts_with($href, '/')) $href = 'https://watchhindi.net' . $href;

        $season  = '';
        $episode = '';
        if (preg_match('/S(\d+)\s*E(\d+)/i', $text, $m)) {
            $season = $m[1]; $episode = $m[2];
        } elseif (preg_match('/season[-\s]*(\d+).*?episode[-\s]*(\d+)/i', $href, $m)) {
            $season = $m[1]; $episode = $m[2];
        } elseif (preg_match('/episode[-\s]*(\d+)/i', $text, $m)) {
            $episode = $m[1];
        }

        $data['episodes'][] = [
            'season'  => $season,
            'episode' => $episode,
            'title'   => $text ?: "Episode {$episode}",
            'url'     => $href,
        ];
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

// ---------- AJAX: keyless poster ----------
if (isset($_GET['ajax']) && $_GET['ajax'] === 'poster') {
    $title = $_GET['title'] ?? '';
    $year  = $_GET['year']  ?? '';
    $poster = getPosterFromFreeApi($title, $year);
    header('Content-Type: application/json');
    echo json_encode(['poster' => $poster]);
    exit;
}

// ---------- AJAX: episodes ----------
if (isset($_GET['ajax']) && $_GET['ajax'] === 'episodes') {
    $url    = $_GET['url']    ?? '';
    $season = $_GET['season'] ?? '';

    if (str_starts_with($url, '/')) $url = 'https://watchhindi.net' . $url;
    $html = fetchHtml($url . ($season ? '?season=' . urlencode($season) : ''));
    $detail = parseMovieDetail($html);

    header('Content-Type: application/json');
    echo json_encode([
        'seasons'  => $detail['seasons'],
        'episodes' => $detail['episodes'],
    ]);
    exit;
}

// ---------- MOVIE VIEW ----------
if ($view === 'movie' && $movieUrl) {
    if (str_starts_with($movieUrl, '/')) {
        $movieUrl = 'https://watchhindi.net' . $movieUrl;
    }

    if (!preg_match('#^https?://(www\.)?watchhindi\.net/(movie|drama|tv|series|show|episode)/#i', $movieUrl)) {
        die('Invalid URL: ' . htmlspecialchars($movieUrl));
    }

    $html   = fetchHtml($movieUrl);
    $movie  = parseMovieDetail($html);
    $embed  = $movie['embed'] ?? '';

    if (isBlankPoster($movie['poster']) && $movie['title']) {
        $free = getPosterFromFreeApi($movie['title'], $movie['year']);
        if ($free) $movie['poster'] = $free;
    }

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
      body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--text);padding:16px}
      .back{display:inline-block;margin-bottom:14px;color:var(--muted);text-decoration:none;font-size:14px}
      .back:hover{color:var(--gold)}
      .player-wrap{position:relative;width:100%;max-width:1000px;margin:0 auto;aspect-ratio:16/9;background:#000;border-radius:12px;overflow:hidden;border:1px solid var(--line)}
      .player-wrap iframe{width:100%;height:100%;border:0;display:block}
      .info{max-width:1000px;margin:22px auto 0;display:flex;gap:18px;flex-wrap:wrap}
      .poster{width:150px;flex-shrink:0}
      .poster img{width:100%;border-radius:10px;border:1px solid var(--line)}
      .details{flex:1;min-width:220px}
      .details h1{font-size:22px;margin:0 0 6px}
      .details .meta{color:var(--muted);font-size:14px;margin-bottom:10px}
      .details p{line-height:1.6;color:#cfd3da;font-size:14.5px}
      .season-bar{display:flex;gap:8px;flex-wrap:wrap;margin:18px 0}
      .season-bar button{padding:7px 14px;border-radius:8px;border:1px solid var(--line);background:#16161e;color:var(--text);cursor:pointer;font-size:14px}
      .season-bar button.active{background:var(--gold);color:#000;font-weight:700;border-color:var(--gold)}
      .episode-list{display:flex;flex-direction:column;gap:8px;margin-top:12px}
      .episode-list a{padding:10px 14px;background:var(--card);border-radius:8px;border:1px solid var(--line);color:var(--text);text-decoration:none;font-size:14px}
      .episode-list a:hover{border-color:var(--gold)}
      .error{padding:40px;text-align:center;color:var(--red);background:#1a0d0d;border-radius:12px;max-width:700px;margin:40px auto}
      .error a{color:var(--gold)}
      @media(max-width:600px){.poster{width:100px}.details h1{font-size:18px}}
    </style>
    </head>
    <body>

    <a class="back" href="index.php?cat=<?= urlencode($category) ?>">← Back</a>

    <?php if ($embed): ?>
      <div class="player-wrap">
        <iframe src="<?= htmlspecialchars($embed) ?>"
                allow="autoplay; fullscreen; encrypted-media; picture-in-picture"
                allowfullscreen referrerpolicy="no-referrer" loading="lazy"></iframe>
      </div>

      <div class="info">
        <?php if (!empty($movie['poster'])): ?>
          <div class="poster"><img src="<?= htmlspecialchars($movie['poster']) ?>" alt=""></div>
        <?php endif; ?>
        <div class="details">
          <h1><?= htmlspecialchars($movie['title'] ?: 'Movie') ?></h1>
          <?php if (!empty($movie['year'])): ?>
            <div class="meta"><?= htmlspecialchars($movie['year']) ?></div>
          <?php endif; ?>
          <?php if (!empty($movie['plot'])): ?>
            <p><?= htmlspecialchars($movie['plot']) ?></p>
          <?php endif; ?>
        </div>
      </div>

      <?php if (!empty($movie['seasons']) || !empty($movie['episodes'])): ?>
        <?php if (!empty($movie['seasons'])): ?>
          <div class="season-bar" id="seasonBar">
            <?php foreach ($movie['seasons'] as $i => $s): ?>
              <button class="<?= $i === 0 ? 'active' : '' ?>"
                      data-season="<?= htmlspecialchars($s) ?>">
                Season <?= htmlspecialchars($s) ?>
              </button>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <div class="episode-list" id="episodeList">
          <?php
            $episodes = $movie['episodes'];
            if ($episodes) {
                foreach ($episodes as $ep) {
                    ?>
                    <a href="<?= htmlspecialchars($ep['url']) ?>">
                        <?= htmlspecialchars($ep['title']) ?>
                    </a>
                    <?php
                }
            } else {
                echo '<div style="color:var(--muted)">No episodes found for this season.</div>';
            }
          ?>
        </div>
      <?php endif; ?>

    <?php else: ?>
      <div class="error">
        😕 This title could not be loaded.<br><br>
        <a href="index.php?cat=<?= urlencode($category) ?>">← Go back</a>
      </div>
    <?php endif; ?>

    <script>
    document.querySelectorAll('#seasonBar button').forEach(btn => {
      btn.addEventListener('click', () => {
        document.querySelectorAll('#seasonBar button').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');

        const season = btn.dataset.season;
        const url    = <?= json_encode($movieUrl) ?>;

        fetch(`?ajax=episodes&url=${encodeURIComponent(url)}&season=${encodeURIComponent(season)}`)
          .then(r => r.json())
          .then(data => {
            const list = document.getElementById('episodeList');
            list.innerHTML = '';
            if (data.episodes && data.episodes.length) {
              data.episodes.forEach(ep => {
                const a = document.createElement('a');
                a.href = ep.url;
                a.textContent = ep.title;
                list.appendChild(a);
              });
            } else {
              list.innerHTML = '<div style="color:var(--muted)">No episodes found for this season.</div>';
            }
          });
      });
    });
    </script>
    </body>
    </html>
    <?php
    exit;
}

// ---------- LIST VIEW ----------

if (!isset($CATEGORIES[$category])) $category = 'movies';
$baseUrl   = $CATEGORIES[$category]['url'];
$pageUrl   = $page > 1 ? $baseUrl . '?page=' . $page : $baseUrl;
$html      = fetchHtml($pageUrl);
$movies    = parseMovies($html, $category);

// ---- AJAX: grid cards ----
if ($isAjax) {
    foreach ($movies as $m) {
        ?>
        <a class="card"
           href="?view=movie&cat=<?= urlencode($category) ?>&url=<?= urlencode($m['link']) ?>"
           data-title="<?= htmlspecialchars(strtolower($m['title'])) ?>"
           data-omdb-title="<?= htmlspecialchars($m['title']) ?>"
           data-omdb-year="<?= htmlspecialchars($m['year']) ?>">
          <div class="poster">
            <img src="<?= htmlspecialchars($m['poster']) ?>" alt="<?= htmlspecialchars($m['title']) ?>" loading="lazy">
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

// ---- NORMAL HTML ----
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
  body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--text);padding:16px}
  header{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;margin-bottom:16px}
  h1{font-size:20px;margin:0}
  h1 span{color:var(--muted);font-weight:400;font-size:14px;margin-left:6px}
  #search{padding:9px 14px;border-radius:8px;border:1px solid var(--line);background:#101018;color:var(--text);min-width:220px;outline:none}
  #search:focus{border-color:var(--gold)}
  .tabs{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px}
  .tabs a{padding:8px 16px;border-radius:8px;background:#16161e;color:var(--text);text-decoration:none;border:1px solid var(--line);font-size:14px;transition:.15s}
  .tabs a.active{background:var(--gold);color:#000;font-weight:700;border-color:var(--gold)}
  .tabs a:hover:not(.active){border-color:#333}
  .grid{display:grid;gap:16px;grid-template-columns:repeat(auto-fill,minmax(150px,1fr))}
  .card{background:var(--card);border-radius:12px;overflow:hidden;text-decoration:none;color:var(--text);transition:.18s;display:block;border:1px solid var(--line)}
  .card:hover{transform:translateY(-3px);border-color:#333}
  .poster{position:relative;aspect-ratio:2/3;overflow:hidden;background:#000}
  .poster img{width:100%;height:100%;object-fit:cover;display:block}
  .badge{position:absolute;top:8px;padding:2px 7px;border-radius:4px;font-size:10px;font-weight:700;letter-spacing:.3px}
  .badge.q{right:8px;background:var(--gold);color:#000}
  .badge.t{left:8px;background:var(--red);color:#fff}
  .meta{padding:9px 10px 12px}
  .name{font-size:13.5px;font-weight:600;line-height:1.25;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;min-height:34px}
  .sub{font-size:11.5px;color:var(--muted);margin-top:5px}
  .empty{padding:40px;text-align:center;color:var(--muted)}
  footer{text-align:center;color:#555;font-size:12px;margin-top:30px;padding:20px}
  #sentinel{height:1px}
  #loader{text-align:center;padding:24px;color:var(--muted);font-size:14px;display:none}
  #loader.show{display:block}
</style>
</head>
<body>

<header>
  <h1>🎬 <?= htmlspecialchars($CATEGORIES[$category]['label']) ?> <span id="countLabel">(<?= count($movies) ?> titles)</span></h1>
  <input id="search" type="text" placeholder="🔍 Search title...">
</header>

<div class="tabs">
  <?php foreach ($CATEGORIES as $slug => $cat): ?>
    <a href="?cat=<?= urlencode($slug) ?>"
       class="<?= $slug === $category ? 'active' : '' ?>">
      <?= htmlspecialchars($cat['label']) ?>
    </a>
  <?php endforeach; ?>
</div>

<?php if (!$movies): ?>
  <div class="empty">😕 No data found. Please refresh after a moment.</div>
<?php else: ?>
  <div class="grid" id="grid">
  <?php foreach ($movies as $m): ?>
    <a class="card"
       href="?view=movie&cat=<?= urlencode($category) ?>&url=<?= urlencode($m['link']) ?>"
       data-title="<?= htmlspecialchars(strtolower($m['title'])) ?>"
       data-omdb-title="<?= htmlspecialchars($m['title']) ?>"
       data-omdb-year="<?= htmlspecialchars($m['year']) ?>">
      <div class="poster">
        <img src="<?= htmlspecialchars($m['poster']) ?>" alt="<?= htmlspecialchars($m['title']) ?>" loading="lazy">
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

  <div id="loader">⏳ Loading more...</div>
  <div id="sentinel"></div>
<?php endif; ?>

<footer>Data source: watchhindi.net · Free poster API: FM-DB (keyless)</footer>

<script>
(function () {
  const grid     = document.getElementById('grid');
  const sentinel = document.getElementById('sentinel');
  const loader   = document.getElementById('loader');
  const countLbl = document.getElementById('countLabel');
  const search   = document.getElementById('search');

  if (!grid || !sentinel || !loader) return;

  const category = <?= json_encode($category) ?>;
  let   page     = 1;
  let   isLoading = false;
  let   hasMore   = true;

  const observer = new IntersectionObserver((entries) => {
    if (entries[0].isIntersecting && !isLoading && hasMore) loadNextPage();
  }, { rootMargin: '400px' });

  observer.observe(sentinel);

  function loadNextPage() {
    if (isLoading || !hasMore) return;
    isLoading = true;
    loader.classList.add('show');

    page++;
    const url = `?cat=${encodeURIComponent(category)}&page=${page}&ajax=1`;

    fetch(url)
      .then(res => res.text())
      .then(html => {
        if (!html.trim()) {
          hasMore = false;
          loader.textContent = '✅ All items loaded';
          return;
        }
        grid.insertAdjacentHTML('beforeend', html);
        updateCount();
        attachBlackDetector();
      })
      .catch(() => {
        hasMore = false;
        loader.textContent = '⚠️ Failed to load more';
      })
      .finally(() => {
        isLoading = false;
        if (hasMore) loader.classList.remove('show');
      });
  }

  function updateCount() {
    if (!countLbl) return;
    const n = grid.querySelectorAll('.card').length;
    countLbl.textContent = `(${n} titles)`;
  }

  search?.addEventListener('input', e => {
    const q = e.target.value.toLowerCase().trim();
    document.querySelectorAll('#grid .card').forEach(card => {
      card.style.display = card.dataset.title.includes(q) ? '' : 'none';
    });
  });

  // ---- BLACK THUMBNAIL DETECTION (client-side) ----
  function attachBlackDetector() {
    document.querySelectorAll('.card .poster img').forEach(img => {
      if (img.dataset.checked) return;
      img.dataset.checked = '1';

      const canvas = document.createElement('canvas');
      const ctx    = canvas.getContext('2d');

      const check = () => {
        try {
          canvas.width  = img.naturalWidth;
          canvas.height = img.naturalHeight;
          ctx.drawImage(img, 0, 0);

          const data = ctx.getImageData(0, 0, canvas.width, canvas.height).data;
          let dark = 0, total = 0;
          for (let i = 0; i < data.length; i += 40) {
            total++;
            if (data[i] < 30 && data[i+1] < 30 && data[i+2] < 30) dark++;
          }
          if (dark / total > 0.85) {
            const card  = img.closest('.card');
            const title = card.dataset.omdbTitle;
            const year  = card.dataset.omdbYear || '';
            fetch(`?ajax=poster&title=${encodeURIComponent(title)}&year=${encodeURIComponent(year)}`)
              .then(r => r.json())
              .then(d => { if (d.poster) img.src = d.poster; });
          }
        } catch (_) {}
      };

      if (img.complete) check();
      else img.addEventListener('load', check, { once: true });
    });
  }

  attachBlackDetector();
})();
</script>
</body>
</html>