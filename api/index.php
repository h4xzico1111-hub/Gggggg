<?php
/**
 * ==========================================================
 *  Pure JSON API (No UI) - Ultra Fast + Real-Time Search
 *  Source: watchhindi.net
 * ==========================================================
 */

set_time_limit(300); 
ini_set('memory_limit', '1024M'); 
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

// ---------- FAST FETCH (Single URL) ----------
function fetchHtml($url) {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        CURLOPT_HTTPHEADER     => ['Referer: https://watchhindi.net/'],
    ]);
    $html = curl_exec($ch);
    curl_close($ch);
    return $html ?: '';
}

// ---------- SUPER FAST FETCH (Multiple Pages Parallel) ----------
function fetchMultiplePages($baseUrl, $numPages) {
    $mh = curl_multi_init();
    $handles = [];
    
    for ($i = 1; $i <= $numPages; $i++) {
        $url = $baseUrl . ($i > 1 ? "?page=$i" : "");
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
            CURLOPT_HTTPHEADER     => ['Referer: https://watchhindi.net/'],
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$i] = $ch;
    }

    $running = null;
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.1);
    } while ($running > 0);

    $results = [];
    foreach ($handles as $i => $ch) {
        $html = curl_multi_getcontent($ch);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        if ($html) $results[] = $html;
    }
    curl_multi_close($mh);
    return $results;
}

// ---------- PARSER: MOVIES LIST ----------
function parseMovies($html) {
    if (!$html) return [];
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    // लोडिंग को फास्ट करने के लिए LIBXML_COMPACT
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_COMPACT | LIBXML_NOBLANKS);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);

    $movies = [];
    // सर्च रिजल्ट में कभी-कभी क्लास "card" नहीं होती, इसलिए ब्रॉड सर्च
    foreach ($xp->query('//a[contains(@class,"card") or contains(@class,"item")]') as $card) {
        $href = $card->getAttribute('href');
        if (strpos($href, '/') === 0) $href = 'https://watchhindi.net' . $href;
        
        $nameNode = $xp->query('.//div[contains(@class,"name") or contains(@class,"title")]', $card)->item(0);
        $title = $nameNode ? trim($nameNode->textContent) : '';
        if (!$title) continue;

        $subNode = $xp->query('.//div[contains(@class,"sub")]', $card)->item(0);
        $sub = $subNode ? trim($subNode->textContent) : '';
        
        $img = $xp->query('.//img', $card)->item(0);
        $poster = $img ? $img->getAttribute('src') : '';
        
        $q = $xp->query('.//span[contains(@class,"badge") and contains(@class,"q")]', $card)->item(0);
        $quality = $q ? trim($q->textContent) : '';
        
        $t = $xp->query('.//span[contains(@class,"badge") and contains(@class,"t")]', $card)->item(0);
        $type = $t ? trim($t->textContent) : '';

        $movies[] = [
            'title'   => $title,
            'poster'  => $poster,
            'quality' => $quality,
            'type'    => $type,
            'meta'    => $sub,
            'page_url' => $href,
        ];
    }
    return $movies;
}

// ---------- PARSER: DETAIL ----------
function parseDetail($html) {
    if (!$html) return [];
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_COMPACT);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);

    $data = ['title' => '', 'poster' => '', 'plot' => '', 'embed_link' => '', 'episodes' => []];

    $h1 = $xp->query('//h1')->item(0);
    if ($h1) $data['title'] = trim($h1->textContent);

    $img = $xp->query('//div[contains(@class,"info-poster")]//img')->item(0);
    if (!$img) $img = $xp->query('//meta[@property="og:image"]')->item(0);
    if ($img instanceof DOMElement) $data['poster'] = $img->getAttribute('src') ?: $img->getAttribute('content');

    $metaDesc = $xp->query('//meta[@name="description"]')->item(0);
    if ($metaDesc) $data['plot'] = trim($metaDesc->getAttribute('content'));

    $iframe = $xp->query('//iframe[@id="playerFrame"]')->item(0);
    if ($iframe instanceof DOMElement) $data['embed_link'] = $iframe->getAttribute('src');
    
    if (!$data['embed_link']) {
        foreach ($xp->query('//iframe') as $f) {
            $src = $f->getAttribute('src');
            if ($src && preg_match('/(embed|vidrift|vidly|stream|player|filemoon|voe|dood)/i', $src)) { 
                if (!preg_match('/(google|facebook|doubleclick|adsystem)/i', $src)) {
                    $data['embed_link'] = $src; break; 
                }
            }
        }
    }

    $epLinks = $xp->query('//a[contains(translate(@href, "EPISODE", "episode"), "episode") or contains(translate(text(), "EPISODE", "episode"), "episode")]');
    foreach ($epLinks as $a) {
        $href = $a->getAttribute('href');
        if (strpos($href, '/') === 0) $href = 'https://watchhindi.net' . $href;
        $data['episodes'][] = ['title' => trim($a->textContent) ?: "Episode", 'page_url' => $href];
    }

    return $data;
}

// ============================================================
//  ROUTING LOGIC
// ============================================================

// 1. Detail API
if (isset($_GET['url']) && !empty($_GET['url'])) {
    $url = $_GET['url'];
    if (strpos($url, '/') === 0) $url = 'https://watchhindi.net' . $url;
    echo json_encode(parseDetail(fetchHtml($url)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// 2. Real-Time Search API
if (isset($_GET['q']) && !empty($_GET['q'])) {
    $q = trim($_GET['q']);
    // watchhindi.net पर सर्च के लिए ?s= या search.php?q= दोनों ट्राई करें
    $searchHtml = fetchHtml("https://watchhindi.net/search.php?q=" . urlencode($q));
    if (strpos($searchHtml, 'card') === false) {
        // अगर पहले वाले में नहीं मिला तो दूसरा तरीका
        $searchHtml = fetchHtml("https://watchhindi.net/?s=" . urlencode($q));
    }
    
    echo json_encode(parseMovies($searchHtml), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// 3. Default API (Auto-Loads 50 Pages)
$totalPages = 50; 
$baseUrl = "https://watchhindi.net/movies.php";
$htmls = fetchMultiplePages($baseUrl, $totalPages); 

$allMovies = [];
$seenLinks = []; 

foreach ($htmls as $html) {
    $movies = parseMovies($html);
    foreach ($movies as $m) {
        if (!isset($seenLinks[$m['page_url']])) {
            $seenLinks[$m['page_url']] = true;
            $allMovies[] = $m;
        }
    }
}

echo json_encode($allMovies, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);