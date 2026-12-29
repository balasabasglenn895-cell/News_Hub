<?php
declare(strict_types=1);

/*
 * PH SEISMIC WATCH
 * Data source: official DOST-PHIVOLCS latest earthquake bulletin page.
 * This backend reads publicly published bulletin HTML. It is not an official
 * PHIVOLCS API and is not affiliated with DOST-PHIVOLCS.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

const PHIVOLCS_HOST = 'earthquake.phivolcs.dost.gov.ph';
const PHIVOLCS_LATEST = 'https://earthquake.phivolcs.dost.gov.ph/';

function respond(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function clean_text(string $value): string {
    $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = preg_replace('/[\x{00A0}\s]+/u', ' ', $value) ?? $value;
    return trim($value);
}

function fetch_phivolcs(string $url): string {
    if (!function_exists('curl_init')) {
        respond(['success' => false, 'error' => 'PHP cURL extension is required on this server.'], 500);
    }

    $parts = parse_url($url);
    if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' ||
        strtolower($parts['host'] ?? '') !== PHIVOLCS_HOST) {
        respond(['success' => false, 'error' => 'Only official PHIVOLCS HTTPS pages are allowed.'], 400);
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'PHSeismicWatch/1.0 (independent public bulletin viewer)',
        CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_ENCODING => ''
    ]);

    $body = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $finalUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $error = curl_error($ch);
    curl_close($ch);

    $finalParts = parse_url($finalUrl);
    if (!$finalParts || strtolower($finalParts['host'] ?? '') !== PHIVOLCS_HOST ||
        strtolower($finalParts['scheme'] ?? '') !== 'https') {
        respond(['success' => false, 'error' => 'PHIVOLCS redirected to an unexpected host; request blocked.'], 502);
    }

    if ($body === false || $http < 200 || $http >= 300) {
        respond(['success' => false, 'error' => 'Could not retrieve the PHIVOLCS website (HTTP ' . $http . '). ' . $error], 502);
    }

    return (string) $body;
}

function load_dom(string $html): DOMDocument {
    if (!class_exists('DOMDocument')) {
        respond(['success' => false, 'error' => 'PHP DOM extension is required on this server.'], 500);
    }
    $previous = libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $ok = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$ok) {
        respond(['success' => false, 'error' => 'Could not parse the PHIVOLCS bulletin page.'], 502);
    }
    return $dom;
}

function first_number(string $text): ?float {
    if (preg_match('/-?\d+(?:\.\d+)?/', $text, $m)) {
        return (float) $m[0];
    }
    return null;
}

function bulletin_url(string $href): string {
    $href = trim($href);
    if ($href === '') return PHIVOLCS_LATEST;

    if (preg_match('#^https://#i', $href)) {
        $url = $href;
    } elseif (str_starts_with($href, '/')) {
        $url = 'https://' . PHIVOLCS_HOST . $href;
    } else {
        $url = PHIVOLCS_LATEST . ltrim($href, '/');
    }

    $parts = parse_url($url);
    if (!$parts || strtolower($parts['host'] ?? '') !== PHIVOLCS_HOST ||
        strtolower($parts['scheme'] ?? '') !== 'https') {
        return PHIVOLCS_LATEST;
    }
    return $url;
}

function parse_latest(): array {
    $html = fetch_phivolcs(PHIVOLCS_LATEST);
    $dom = load_dom($html);
    $xpath = new DOMXPath($dom);
    $rows = $xpath->query('//tr');

    $events = [];
    $timezone = new DateTimeZone('Asia/Manila');

    foreach ($rows as $row) {
        $cells = $xpath->query('./td', $row);
        if (!$cells || $cells->length < 6) continue;

        $dateCell = $cells->item(0);
        $dateText = clean_text($dateCell->textContent);

        if (!preg_match('/^\d{1,2}\s+[A-Za-z]+\s+\d{4}\s*-\s*\d{1,2}:\d{2}\s*[AP]M$/i', $dateText)) {
            continue;
        }

        $date = DateTime::createFromFormat('!j F Y - g:i A', $dateText, $timezone);
        if (!$date) {
            $date = DateTime::createFromFormat('!d F Y - h:i A', $dateText, $timezone);
        }
        if (!$date) continue;

        $lat = first_number(clean_text($cells->item(1)->textContent));
        $lon = first_number(clean_text($cells->item(2)->textContent));
        $depth = first_number(clean_text($cells->item(3)->textContent));
        $magnitude = first_number(clean_text($cells->item(4)->textContent));
        $location = clean_text($cells->item(5)->textContent);

        if ($lat === null || $lon === null || $depth === null ||
            $magnitude === null || $location === '') {
            continue;
        }

        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) continue;

        $anchors = $dateCell->getElementsByTagName('a');
        $href = $anchors->length ? $anchors->item(0)->getAttribute('href') : '';
        $url = bulletin_url($href);

        $timestamp = $date->getTimestamp() * 1000;
        $id = hash('sha256', $url . '|' . $timestamp . '|' . $lat . '|' . $lon . '|' . $magnitude);

        $events[] = [
            'id' => $id,
            'timestamp' => $timestamp,
            'date_time' => $dateText,
            'latitude' => $lat,
            'longitude' => $lon,
            'depth' => $depth,
            'magnitude' => $magnitude,
            'location' => $location,
            'url' => $url
        ];
    }

    usort($events, static fn($a, $b) => $b['timestamp'] <=> $a['timestamp']);

    if (count($events) === 0) {
        respond([
            'success' => false,
            'error' => 'The PHIVOLCS page was reached, but no earthquake rows could be parsed. The source page layout may have changed.'
        ], 502);
    }

    return $events;
}

function extract_field(string $text, string $label, array $nextLabels): string {
    $start = stripos($text, $label);
    if ($start === false) return '';
    $start += strlen($label);
    $tail = substr($text, $start);
    $end = strlen($tail);

    foreach ($nextLabels as $next) {
        $pos = stripos($tail, $next);
        if ($pos !== false && $pos < $end) $end = $pos;
    }

    $value = substr($tail, 0, $end);
    $value = preg_replace('/^[\s:：\-|]+/u', '', $value) ?? $value;
    return trim($value, " \t\n\r\0\x0B:：|");
}

function parse_detail(string $url): array {
    $parts = parse_url($url);
    $path = $parts['path'] ?? '';

    // Accept only PHIVOLCS earthquake bulletin HTML paths.
    if (!preg_match('#^/\d{4}_Earthquake_Information/[^?#]+\.html?$#i', $path)) {
        respond(['success' => false, 'error' => 'This link is not a recognized PHIVOLCS earthquake bulletin HTML page.'], 400);
    }

    $html = fetch_phivolcs($url);
    $dom = load_dom($html);
    $text = clean_text($dom->textContent);

    $labels = [
        'Location', 'Depth of Focus', 'Origin', 'Magnitude',
        'Reported Intensities', 'Instrumental Intensities',
        'Expecting Damage', 'Expecting Aftershocks', 'Issued On', 'Prepared by'
    ];

    $dateTime = extract_field($text, 'Date/Time', $labels);
    $location = extract_field($text, 'Location', array_slice($labels, 1));
    $depth = extract_field($text, 'Depth of Focus', array_slice($labels, 2));
    $origin = extract_field($text, 'Origin', array_slice($labels, 3));
    $magnitude = extract_field($text, 'Magnitude', array_slice($labels, 4));
    $reported = extract_field($text, 'Reported Intensities', array_slice($labels, 5));
    $instrumental = extract_field($text, 'Instrumental Intensities', array_slice($labels, 6));
    $damage = extract_field($text, 'Expecting Damage', array_slice($labels, 7));
    $aftershocks = extract_field($text, 'Expecting Aftershocks', array_slice($labels, 8));
    $issued = extract_field($text, 'Issued On', array_slice($labels, 9));
    $prepared = extract_field($text, 'Prepared by', ['IMPORTANT']);

    preg_match('/EARTHQUAKE INFORMATION\s*NO\.?\s*:\s*([0-9]+)/i', $text, $no);

    return [
        'date_time' => $dateTime,
        'location' => $location,
        'depth' => $depth,
        'origin' => $origin,
        'magnitude' => $magnitude,
        'reported_intensities' => $reported,
        'instrumental_intensities' => $instrumental,
        'expecting_damage' => $damage,
        'expecting_aftershocks' => $aftershocks,
        'issued_on' => $issued,
        'prepared_by' => $prepared,
        'bulletin_number' => $no[1] ?? ''
    ];
}

$action = $_GET['action'] ?? 'latest';

if ($action === 'detail') {
    $url = (string) ($_GET['url'] ?? '');
    if ($url === '') respond(['success' => false, 'error' => 'Missing bulletin URL.'], 400);
    $details = parse_detail($url);
    respond([
        'success' => true,
        'source' => $url,
        'fetched_at' => gmdate('c'),
        'details' => $details
    ]);
}

if ($action !== 'latest') {
    respond(['success' => false, 'error' => 'Unknown API action.'], 400);
}

$events = parse_latest();

respond([
    'success' => true,
    'source' => PHIVOLCS_LATEST,
    'fetched_at' => date('c'),
    'count' => count($events),
    'events' => $events,
    'note' => 'Live data is read from the public PHIVOLCS latest-earthquake bulletin page. Older catalogue records may require the official monthly archive.'
]);
