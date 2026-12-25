<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Signeringsbeviset (sidan «Signering» sist i den signerade PDF:en) för ALLA e-signeringar, v1 och v2.
 *
 * Ett stycke per punkt:
 *  1) ungefärlig ort och region från IP, 2) internetleverantör (båda via flow_ev_geo),
 *  3) aktivitetslogg: skapad, skickad, öppnad, läst, signerad, förseglad, med tid (Europe/Stockholm), vem, enhet, IP och ort,
 *  4) enhetens tidszon, språk och skärmstorlek (klienten skickar dem, servern validerar och kapar),
 *  5) SHA-256 på det ifyllda och signerade dokumentet (sidorna före bevissidan, som en egen PDF-fil),
 *  6) mejladress och mobilnummer som länken gick till.
 * Ingen BankID och ingen MAC-adress. «Läst» = dokumentsidan har varit synlig i minst 5 sekunder (samma signal som
 * fullmakt/assets/app.js skickar till viewed.php). Alla fält som saknas visas som «saknas» eller utelämnas.
 *
 * Bevissidan byggs i två steg: byggarna i fullmakt/lib/pdf.php och src/esign_sign.php körs med flow_ev_body_only(true)
 * (ingen egen signeringssida), hashen räknas på de bytes som då kommer ut, och flow_ev_seal_body() lägger till bevissidan.
 */

const FLOW_EV_GEO_URL = 'https://ipwho.is/';
const FLOW_EV_GEO_TTL = 2592000;
const FLOW_EV_GEO_FAIL_TTL = 600;
const FLOW_EV_GEO_BUDGET = 2.5;
const FLOW_EV_GEO_TIMEOUT = 2.0;

/** Sant medan en byggare ska hoppa över sin egen signeringssida. */
function flow_ev_body_only(?bool $set = null): bool
{
    static $on = false;
    if ($set !== null) {
        $on = $set;
    }

    return $on;
}

function flow_ev_clip(string $value, int $max): string
{
    $value = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '');
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $max, 'UTF-8');
    }

    return substr($value, 0, $max);
}

function flow_ev_latin(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $out = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);

    return is_string($out) ? $out : $text;
}

// ---------------------------------------------------------------------------------------------------------------------
// 4) Enhetens tidszon, språk och skärmstorlek
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Validerar och kapar det klienten skickade (dev_tz, dev_lang, dev_scr). Ogiltigt värde blir tomt.
 *
 * @param array<string, mixed> $post
 * @return array{tz:string,lang:string,screen:string}
 */
function flow_ev_client_from_post(array $post): array
{
    $tz = flow_ev_clip((string) ($post['dev_tz'] ?? ''), 64);
    if (preg_match('~^[A-Za-z][A-Za-z0-9_+\-]*(?:/[A-Za-z0-9_+\-]+){0,2}$~', $tz) !== 1) {
        $tz = '';
    }
    $lang = flow_ev_clip((string) ($post['dev_lang'] ?? ''), 35);
    if (preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,3}$/', $lang) !== 1) {
        $lang = '';
    }
    $screen = flow_ev_clip((string) ($post['dev_scr'] ?? ''), 12);
    if (preg_match('/^([1-9][0-9]{1,4})x([1-9][0-9]{1,4})$/', $screen, $m) !== 1 || (int) $m[1] > 20000 || (int) $m[2] > 20000) {
        $screen = '';
    }

    return ['tz' => $tz, 'lang' => $lang, 'screen' => $screen];
}

/** @param array{tz:string,lang:string,screen:string} $client */
function flow_ev_client_detail(array $client): string
{
    return 'tz=' . $client['tz'] . ';lang=' . $client['lang'] . ';scr=' . $client['screen'];
}

/** @return array{tz:string,lang:string,screen:string} */
function flow_ev_client_parse_detail(string $detail): array
{
    $post = [];
    foreach (explode(';', $detail) as $part) {
        [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
        if ($k === 'tz') {
            $post['dev_tz'] = $v;
        } elseif ($k === 'lang') {
            $post['dev_lang'] = $v;
        } elseif ($k === 'scr') {
            $post['dev_scr'] = $v;
        }
    }

    return flow_ev_client_from_post($post);
}

// ---------------------------------------------------------------------------------------------------------------------
// Enhet ur User-Agent
// ---------------------------------------------------------------------------------------------------------------------

/** «Chrome 120 på Android (smartmobil)». Tom User-Agent ger «saknas». */
function flow_ev_device_label(string $ua): string
{
    $ua = flow_ev_clip($ua, 300);
    if ($ua === '') {
        return 'saknas';
    }
    $browser = 'okänd webbläsare';
    $rules = [
        ['/(?:Edg|EdgA|EdgiOS)\/(\d+)/', 'Edge'],
        ['/OPR\/(\d+)/', 'Opera'],
        ['/SamsungBrowser\/(\d+)/', 'Samsung Internet'],
        ['/(?:Firefox|FxiOS)\/(\d+)/', 'Firefox'],
        ['/(?:Chrome|CriOS)\/(\d+)/', 'Chrome'],
        ['/Version\/(\d+)[^ ]* (?:Mobile\/\S+ )?Safari/', 'Safari'],
    ];
    foreach ($rules as [$re, $name]) {
        if (preg_match($re, $ua, $m) === 1) {
            $browser = $name . ' ' . $m[1];
            break;
        }
    }
    $os = 'okänt OS';
    if (preg_match('/Android/i', $ua) === 1) {
        $os = 'Android';
    } elseif (preg_match('/iPhone|iPad|iPod/i', $ua) === 1) {
        $os = 'iOS';
    } elseif (preg_match('/Windows/i', $ua) === 1) {
        $os = 'Windows';
    } elseif (preg_match('/Macintosh|Mac OS X/i', $ua) === 1) {
        $os = 'macOS';
    } elseif (preg_match('/CrOS/i', $ua) === 1) {
        $os = 'ChromeOS';
    } elseif (preg_match('/Linux|X11/i', $ua) === 1) {
        $os = 'Linux';
    }
    $kind = 'dator';
    if (preg_match('/iPad|Tablet/i', $ua) === 1 || (preg_match('/Android/i', $ua) === 1 && preg_match('/Mobile/i', $ua) !== 1)) {
        $kind = 'surfplatta';
    } elseif (preg_match('/Mobile|iPhone|iPod|Android/i', $ua) === 1) {
        $kind = 'smartmobil';
    }

    return $browser . ' på ' . $os . ' (' . $kind . ')';
}

// ---------------------------------------------------------------------------------------------------------------------
// 1) och 2) Ort, region och internetleverantör från IP
// ---------------------------------------------------------------------------------------------------------------------

function flow_ev_public_ip(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

function flow_ev_geo_dir(): string
{
    $base = defined('FULLMAKT_TMP') ? (string) FULLMAKT_TMP : sys_get_temp_dir() . '/flow-evidence';
    $dir = $base . '/ipgeo';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }

    return $dir;
}

/**
 * Uppslag mot ipwho.is (gratis, utan nyckel, bara IP:n skickas). Cachas per IP i 30 dygn (miss 10 min).
 * Aldrig fler än FLOW_EV_GEO_BUDGET sekunder per request och aldrig ett undantag: vid fel blir allt «okänd».
 * CLI gör inget nätanrop (CI och ticks) om inte $GLOBALS['_FLOW_EV_GEO_FETCH'] (callable) är satt.
 *
 * @return array{ok:bool,city:string,region:string,country:string,isp:string}
 */
function flow_ev_geo(string $ip): array
{
    static $memo = [];
    static $spent = 0.0;
    $none = ['ok' => false, 'city' => '', 'region' => '', 'country' => '', 'isp' => ''];
    $ip = trim($ip);
    if ($ip === '' || !flow_ev_public_ip($ip)) {
        return $none;
    }
    if (isset($memo[$ip])) {
        return $memo[$ip];
    }
    $file = '';
    try {
        $file = flow_ev_geo_dir() . '/' . hash('sha256', 'ipgeo|' . $ip) . '.json';
        if (is_file($file)) {
            $cached = json_decode((string) file_get_contents($file), true);
            if (is_array($cached) && isset($cached['t'])) {
                $age = time() - (int) $cached['t'];
                if (is_array($cached['d'] ?? null) && $age < FLOW_EV_GEO_TTL) {
                    return $memo[$ip] = flow_ev_geo_clean($cached['d']);
                }
                if (($cached['d'] ?? null) === null && $age < FLOW_EV_GEO_FAIL_TTL) {
                    return $memo[$ip] = $none;
                }
            }
        }
    } catch (Throwable) {
    }
    $fetch = $GLOBALS['_FLOW_EV_GEO_FETCH'] ?? null;
    if (!is_callable($fetch) && PHP_SAPI === 'cli') {
        return $none;
    }
    $left = FLOW_EV_GEO_BUDGET - $spent;
    if ($left < 0.2) {
        return $memo[$ip] = $none;
    }
    $started = microtime(true);
    $data = null;
    try {
        $data = is_callable($fetch) ? $fetch($ip) : flow_ev_geo_http($ip, min(FLOW_EV_GEO_TIMEOUT, $left));
    } catch (Throwable) {
        $data = null;
    }
    $spent += microtime(true) - $started;
    $clean = is_array($data) ? flow_ev_geo_clean($data) : $none;
    try {
        if ($file !== '') {
            @file_put_contents($file, json_encode(['t' => time(), 'd' => $clean['ok'] ? $clean : null]), LOCK_EX);
            @chmod($file, 0600);
            if (random_int(1, 40) === 1) {
                // Städning av gamla cachefiler (äldre än giltigheten plus 10 dygn).
                foreach (glob(dirname($file) . '/*.json') ?: [] as $old) {
                    if (is_file($old) && filemtime($old) < time() - FLOW_EV_GEO_TTL - 864000) {
                        @unlink($old);
                    }
                }
            }
        }
    } catch (Throwable) {
    }

    return $memo[$ip] = $clean;
}

/**
 * @param array<string, mixed> $d
 * @return array{ok:bool,city:string,region:string,country:string,isp:string}
 */
function flow_ev_geo_clean(array $d): array
{
    $city = flow_ev_clip((string) ($d['city'] ?? ''), 80);
    $region = flow_ev_clip((string) ($d['region'] ?? ''), 80);
    $country = flow_ev_clip((string) ($d['country'] ?? ''), 80);
    $isp = flow_ev_clip((string) ($d['isp'] ?? ''), 100);

    return ['ok' => ($city . $region . $country . $isp) !== '', 'city' => $city, 'region' => $region, 'country' => $country, 'isp' => $isp];
}

/** @return array<string, mixed>|null */
function flow_ev_geo_http(string $ip, float $timeout): ?array
{
    $url = FLOW_EV_GEO_URL . rawurlencode($ip) . '?fields=success,country,region,city,connection';
    $body = false;
    if (function_exists('flow_pdo_release_if_idle')) {
        flow_pdo_release_if_idle();
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) round($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) round(min($timeout, 1.0) * 1000),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'flowstack-signeringsbevis',
        ]);
        $body = flow_isolation_curl_exec($ch, 'esign_geo');
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => 'flowstack-signeringsbevis']]);
        $body = flow_isolation_http_get($url, false, $ctx, 'esign_geo');
    }
    if (!is_string($body) || $body === '' || strlen($body) > 20000) {
        return null;
    }
    $json = json_decode($body, true);
    if (!is_array($json) || empty($json['success'])) {
        return null;
    }
    $conn = is_array($json['connection'] ?? null) ? $json['connection'] : [];

    return [
        'city' => (string) ($json['city'] ?? ''),
        'region' => (string) ($json['region'] ?? ''),
        'country' => (string) ($json['country'] ?? ''),
        'isp' => (string) ($conn['isp'] ?? $conn['org'] ?? ''),
    ];
}

/** «Filial, Skåne län, Sweden» eller «okänd». */
function flow_ev_place(array $geo): string
{
    $parts = array_values(array_filter([(string) ($geo['city'] ?? ''), (string) ($geo['region'] ?? ''), (string) ($geo['country'] ?? '')], static fn (string $p): bool => $p !== ''));

    return $parts === [] ? 'okänd' : implode(', ', $parts);
}

// ---------------------------------------------------------------------------------------------------------------------
// Underlag: händelser och signatärer
// ---------------------------------------------------------------------------------------------------------------------

function flow_ev_when(string $iso): string
{
    $iso = trim($iso);
    if ($iso === '') {
        return 'saknas';
    }
    try {
        return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('Europe/Stockholm'))->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return 'saknas';
    }
}

function flow_ev_doc_id(array $doc): string
{
    if (function_exists('flow_esign_certificate_doc_id')) {
        $id = flow_esign_certificate_doc_id($doc);
        if ($id !== '') {
            return $id;
        }
    }
    $token = (string) ($doc['token'] ?? '');

    return $token === '' ? '' : substr(hash('sha256', 'flow-signed-v1:' . $token), 0, 24);
}

/** @return list<array<string, mixed>> */
function flow_ev_db_events(string $docToken): array
{
    try {
        if (!function_exists('flow_esign_events')) {
            $store = __DIR__ . '/esign_store.php';
            if (is_file($store) && function_exists('flow_data_pdo')) {
                require_once $store;
            }
        }

        return function_exists('flow_esign_events') ? flow_esign_events($docToken) : [];
    } catch (Throwable) {
        return [];
    }
}

/**
 * Hämtar enhetens tidszon, språk och skärm som loggades som händelsen «device» (senaste per signatär, null = v1).
 *
 * @param list<array<string, mixed>> $events
 * @return array{tz:string,lang:string,screen:string}
 */
function flow_ev_client_from_events(array $events, ?int $signerId): array
{
    $found = ['tz' => '', 'lang' => '', 'screen' => ''];
    foreach ($events as $ev) {
        if ((string) ($ev['event'] ?? '') !== 'device') {
            continue;
        }
        $sid = (int) ($ev['signer_id'] ?? 0);
        if (($signerId === null && $sid > 0) || ($signerId !== null && $sid !== $signerId)) {
            continue;
        }
        $found = flow_ev_client_parse_detail((string) ($ev['detail'] ?? ''));
    }

    return $found;
}

/**
 * Loggar enhetsuppgifterna som en händelse (inga nya kolumner). Kastar aldrig.
 *
 * @param array<string, mixed> $post
 */
function flow_ev_log_device(string $docToken, ?int $signerId, array $post): void
{
    try {
        $client = flow_ev_client_from_post($post);
        if ($client['tz'] . $client['lang'] . $client['screen'] === '' || !function_exists('flow_esign_event')) {
            return;
        }
        flow_esign_event($docToken, $signerId, 'device', ['actor' => 'signer', 'detail' => flow_ev_client_detail($client)]);
    } catch (Throwable) {
    }
}

/**
 * Händelserna fields_saved (placerade fält) som rader till bevisbladet: tid, aktör, antal och hela SHA-256-hashen.
 * Bara detaljer på exakt formen «antal=N; sha256=<64 hex>» tas med; allt annat hoppas över. Äldst först.
 * Loggen läses bara, aldrig ändras.
 *
 * @param list<array<string, mixed>> $events
 * @return list<array{at:string,actor:string,count:int,sha256:string}>
 */
function flow_ev_fields_saved(array $events): array
{
    $rows = [];
    foreach ($events as $ev) {
        if ((string) ($ev['event'] ?? '') !== 'fields_saved') {
            continue;
        }
        if (preg_match('/^antal=(\d{1,6}); sha256=([0-9a-f]{64})$/', trim((string) ($ev['detail'] ?? '')), $m) !== 1) {
            continue;
        }
        $actor = trim((string) ($ev['actor'] ?? ''));
        $rows[] = [
            'at' => (string) ($ev['at'] ?? ''),
            'actor' => ($actor === '' || $actor === 'system') ? '' : flow_ev_clip($actor, 60),
            'count' => (int) $m[1],
            'sha256' => $m[2],
            '_id' => (int) ($ev['id'] ?? 0),
        ];
    }
    usort($rows, static function (array $a, array $b): int {
        return [strtotime($a['at']) ?: 0, $a['_id']] <=> [strtotime($b['at']) ?: 0, $b['_id']];
    });

    return array_map(static function (array $r): array {
        unset($r['_id']);

        return $r;
    }, $rows);
}

/**
 * Normaliserar händelserna till de sex raderna. Äldsta förekomst per (typ, signatär) gäller.
 *
 * @param list<array<string, mixed>> $events rader ur esign_events (event, at, signer_id, ip, ua, actor, detail)
 * @param array<string, string> $fallbackAt typ => ISO-tid ur dokumentets egna fält när händelsen saknas
 * @return list<array{kind:string,at:string,signer:?int,actor:string,detail:string,ip:string,ua:string}>
 */
function flow_ev_timeline(array $events, array $fallbackAt, ?array $signed = null): array
{
    $map = ['created' => 'created', 'sent' => 'sent', 'opened' => 'opened', 'viewed' => 'read', 'signed' => 'signed'];
    $seen = [];
    $rows = [];
    foreach ($events as $ev) {
        $kind = $map[(string) ($ev['event'] ?? '')] ?? '';
        if ($kind === '') {
            continue;
        }
        $sid = (int) ($ev['signer_id'] ?? 0);
        $key = $kind . '|' . ($kind === 'created' ? 0 : $sid);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $evIp = trim((string) ($ev['ip'] ?? ''));
        $rows[] = [
            'kind' => $kind,
            'at' => (string) ($ev['at'] ?? ''),
            'signer' => $sid > 0 ? $sid : null,
            'actor' => (string) ($ev['actor'] ?? ''),
            'detail' => (string) ($ev['detail'] ?? ''),
            // Skickad och skapad görs av servern eller personalen: utan IP är avsändaren «system».
            'ip' => ($evIp === '' && ($kind === 'sent' || $kind === 'created')) ? 'system' : $evIp,
            'ua' => (string) ($ev['ua'] ?? ''),
        ];
    }
    foreach (['created', 'sent', 'opened', 'read'] as $kind) {
        $has = false;
        foreach ($rows as $row) {
            if ($row['kind'] === $kind) {
                $has = true;
                break;
            }
        }
        if (!$has && trim((string) ($fallbackAt[$kind] ?? '')) !== '') {
            $rows[] = ['kind' => $kind, 'at' => (string) $fallbackAt[$kind], 'signer' => null, 'actor' => '', 'detail' => '', 'ip' => '', 'ua' => ''];
        }
    }
    if ($signed !== null && !isset($seen['signed|0'])) {
        $rows[] = [
            'kind' => 'signed',
            'at' => (string) ($signed['at'] ?? ''),
            'signer' => $signed['signer'] ?? null,
            'actor' => 'signer',
            'detail' => '',
            'ip' => (string) ($signed['ip'] ?? ''),
            'ua' => (string) ($signed['ua'] ?? ''),
        ];
    }
    usort($rows, static function (array $a, array $b): int {
        $ta = strtotime($a['at']) ?: 0;
        $tb = strtotime($b['at']) ?: 0;
        if ($ta === $tb) {
            $order = ['created' => 0, 'sent' => 1, 'opened' => 2, 'read' => 3, 'signed' => 4];

            return ($order[$a['kind']] ?? 9) <=> ($order[$b['kind']] ?? 9);
        }

        return $ta <=> $tb;
    });

    return $rows;
}

/**
 * v1 (fullmakt, överlägg och de egna blanketterna). Byggs i samma request som signeringen: IP, webbläsare och klockslag
 * tas ur requesten om dokumentet inte redan har dem.
 *
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $post $_POST
 * @param array{doc_lines?:list<string>,note?:string} $info typspecifika rader (mallens hash, var namnteckningarna sitter)
 * @return array<string, mixed>
 */
function flow_ev_collect_v1(array $doc, string $signaturePng, string $method, array $post, array $info = []): array
{
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    $events = $token !== '' ? flow_ev_db_events($token) : [];
    $ip = trim((string) ($doc['ip'] ?? ''));
    if ($ip === '') {
        $ip = function_exists('fullmakt_client_ip') ? fullmakt_client_ip() : trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    }
    $ua = trim((string) ($doc['ua'] ?? ''));
    if ($ua === '') {
        $ua = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }
    $at = trim((string) ($doc['signed_at'] ?? ''));
    if ($at === '') {
        $at = function_exists('fullmakt_now') ? fullmakt_now()->format(DateTimeInterface::ATOM) : gmdate('c');
    }
    $client = flow_ev_client_from_post($post);
    if ($client['tz'] . $client['lang'] . $client['screen'] === '') {
        $client = flow_ev_client_from_events($events, null);
    }
    $sentTo = '';
    foreach ($events as $ev) {
        $detail = trim((string) ($ev['detail'] ?? ''));
        if ((string) ($ev['event'] ?? '') === 'sent' && filter_var($detail, FILTER_VALIDATE_EMAIL) !== false) {
            $sentTo = $detail;
            break;
        }
    }
    $email = $sentTo !== '' ? $sentTo : trim((string) ($doc['invite_epost'] ?? $doc['epost'] ?? ''));
    $mode = (string) ($doc['sign_mode'] ?? ($post['sign_mode'] ?? ''));
    $methodLabel = $mode === 'skriv' ? 'Skriven signatur' : 'Ritad signatur';
    $docLines = array_values(array_filter(array_map('strval', (array) ($info['doc_lines'] ?? []))));
    $note = (string) ($info['note'] ?? '');
    if ($docLines === [] && $token !== '' && function_exists('fullmakt_original_pdf_path')) {
        $src = fullmakt_original_pdf_path($token);
        if (is_file($src)) {
            $docLines[] = 'SHA-256 original: ' . (string) hash_file('sha256', $src);
        }
    }
    $title = trim((string) ($doc['title'] ?? ''));
    if ($title === '' && function_exists('fullmakt_copy')) {
        $title = fullmakt_copy($doc, 'title');
    }
    $signer = [
        'key' => null,
        'name' => (string) ($doc['namn'] ?? ''),
        'email' => $email,
        'phone' => (string) ($doc['telefon'] ?? ''),
        'phone_role' => 'angivet på dokumentet',
        'ip' => $ip,
        'ua' => $ua,
        'signed_at' => $at,
        'method' => $methodLabel,
        'consent' => '',
        'client' => $client,
    ];
    $fallback = [
        'created' => (string) ($doc['created_at'] ?? ''),
        'sent' => (string) ($doc['sent_at'] ?? ''),
        'opened' => (string) ($doc['viewed_at'] ?? ''),
    ];
    $isTest = function_exists('fullmakt_doc_is_test') && fullmakt_doc_is_test($doc);

    return [
        'title' => $title !== '' ? $title : 'Dokument',
        'doc_id' => flow_ev_doc_id($doc),
        'doc_lines' => $docLines,
        'note' => $note,
        'is_test' => $isTest,
        'signers' => [$signer],
        'timeline' => flow_ev_timeline($events, $fallback, ['at' => $at, 'ip' => $ip, 'ua' => $ua, 'signer' => null]),
        'fields_saved' => flow_ev_fields_saved($events),
        'png' => $signaturePng,
        'method' => $method,
    ];
}

/**
 * v2 (signatärlänkar). $events är redan kompletterad med den som signerar just nu.
 *
 * @param array<string, mixed> $doc
 * @param list<array<string, mixed>> $signers
 * @param list<array<string, mixed>> $events
 * @return array<string, mixed>
 */
function flow_ev_collect_v2(array $doc, array $signers, array $events): array
{
    $token = (string) ($doc['token'] ?? '');
    $meta = function_exists('flow_esign_meta_get') ? flow_esign_meta_get($token) : [];
    $docLines = [];
    $upload = trim((string) ($doc['upload_sha256'] ?? $meta['upload_sha256'] ?? ''));
    $norm = trim((string) ($doc['normalized_sha256'] ?? $meta['normalized_sha256'] ?? ''));
    if ($upload !== '') {
        $docLines[] = 'SHA-256 uppladdad fil: ' . $upload;
    }
    if ($norm !== '' && $norm !== $upload) {
        $docLines[] = 'SHA-256 fil som signerades: ' . $norm;
    }
    $out = [];
    $firstSigned = null;
    foreach ($signers as $row) {
        if ((string) ($row['role'] ?? 'signer') === 'viewer') {
            continue;
        }
        $sid = (int) ($row['id'] ?? 0);
        $phone = trim((string) ($row['phone'] ?? ''));
        $out[] = [
            'key' => $sid,
            'name' => (string) ($row['name'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'phone' => $phone,
            'phone_role' => !empty($row['require_otp']) ? 'SMS-kod skickades hit' : 'angivet för signatären',
            'ip' => (string) ($row['ip'] ?? ''),
            'ua' => (string) ($row['ua'] ?? ''),
            'signed_at' => (string) ($row['signed_at'] ?? ''),
            'method' => function_exists('flow_esign_method_label') ? flow_esign_method_label((string) ($row['method'] ?? '')) : (string) ($row['method'] ?? ''),
            'consent' => (string) ($row['consent_text'] ?? ''),
            'client' => flow_ev_client_from_events($events, $sid),
        ];
        if ($firstSigned === null) {
            $firstSigned = $sid;
        }
    }
    $fallback = [
        'created' => (string) ($doc['created_at'] ?? ''),
        'sent' => (string) ($doc['sent_at'] ?? ''),
    ];
    $isTest = function_exists('fullmakt_doc_is_test') && fullmakt_doc_is_test($doc);
    $title = trim((string) ($doc['title'] ?? ''));

    return [
        'title' => $title !== '' ? $title : 'Dokument',
        'doc_id' => flow_ev_doc_id($doc),
        'doc_lines' => $docLines,
        'note' => '',
        'is_test' => $isTest,
        'signers' => $out,
        'timeline' => flow_ev_timeline($events, $fallback),
        'fields_saved' => flow_ev_fields_saved($events),
        'png' => '',
        'method' => 'esign_v2',
    ];
}

// ---------------------------------------------------------------------------------------------------------------------
// Sidan
// ---------------------------------------------------------------------------------------------------------------------

/**
 * @param array<string, mixed> $in
 * @return list<array{at:string,text:string,ua:string,ip:string,sealed?:bool}>
 */
function flow_ev_timeline_rows(array $in): array
{
    $byKey = [];
    foreach ($in['signers'] as $s) {
        $byKey[$s['key'] === null ? 0 : (int) $s['key']] = $s;
    }
    $first = $in['signers'][0] ?? ['name' => '', 'email' => ''];
    $rows = [];
    $multi = count($in['signers']) > 1;
    foreach ($in['timeline'] as $ev) {
        $sid = (int) ($ev['signer'] ?? 0);
        if ($ev['kind'] !== 'created' && !isset($byKey[$sid]) && ($sid > 0 || ($multi && $ev['kind'] !== 'sent'))) {
            // Läsare (viewer) och okända personer skrivs aldrig på en signatär.
            continue;
        }
        $who = $byKey[$sid] ?? $first;
        if ($sid === 0 && $multi && $ev['kind'] === 'sent') {
            // Utskick utan namngiven mottagare på ett dokument med flera signatärer: bara adressen, om den loggades.
            $who = ['name' => '', 'email' => filter_var(trim((string) $ev['detail']), FILTER_VALIDATE_EMAIL) !== false ? trim((string) $ev['detail']) : ''];
        }
        $name = trim((string) ($who['name'] ?? ''));
        $email = trim((string) ($who['email'] ?? ''));
        $person = trim($name . ($email !== '' ? ' (' . $email . ')' : ''));
        if ($person === '') {
            $person = $ev['kind'] === 'sent' ? 'mottagarna' : 'okänd person';
        }
        $actor = trim((string) $ev['actor']);
        $text = match ($ev['kind']) {
            'created' => 'Dokumentet skapades' . ($actor !== '' && $actor !== 'system' ? ' av ' . $actor : ''),
            'sent' => 'Dokumentet skickades till ' . $person,
            'opened' => 'Dokumentet öppnades av ' . $person,
            'read' => 'Dokumentet lästes igenom av ' . $person,
            'signed' => 'Dokumentet signerades av ' . $person,
            default => 'Händelse',
        };
        $rows[] = ['at' => (string) $ev['at'], 'text' => $text, 'ua' => (string) $ev['ua'], 'ip' => (string) $ev['ip']];
    }
    $rows[] = ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'text' => 'Dokumentet förseglades av Flowstack (system)', 'ua' => '', 'ip' => '', 'system' => true, 'sealed' => true];

    return $rows;
}

/**
 * Ritar sidan «Signering» (en eller flera sidor) och förseglingen sist.
 *
 * @param array<string, mixed> $in
 */
function flow_ev_draw(\FPDF $pdf, array $in): void
{
    $L = 'flow_ev_latin';
    $pageH = method_exists($pdf, 'GetPageHeight') ? $pdf->GetPageHeight() : 297.0;
    $pdf->SetAutoPageBreak(true, 16);
    $pdf->AddPage('P', 'A4');
    $pdf->SetMargins(16, 16);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetXY(16, 16);
    $pdf->SetFont('Helvetica', 'B', 16);
    $pdf->Cell(0, 8, $L('Signering'), 0, 1);
    $pdf->SetFont('Helvetica', '', 9);
    $pdf->Ln(1);
    $ensure = static function (float $h) use ($pdf, $pageH): void {
        if ($pdf->GetY() + $h > $pageH - 16) {
            $pdf->AddPage('P', 'A4');
            $pdf->SetXY(16, 16);
        }
    };
    $para = static function (string $text, float $size = 9, float $h = 4.4, string $style = '') use ($pdf, $L): void {
        $pdf->SetFont('Helvetica', $style, $size);
        $pdf->SetX(16);
        $pdf->MultiCell(0, $h, $L($text));
    };
    $head = static function (string $text) use ($pdf, $L, $ensure): void {
        $ensure(14);
        $pdf->Ln(2);
        $pdf->SetFont('Helvetica', 'B', 11);
        $pdf->SetX(16);
        $pdf->Cell(0, 6, $L($text), 0, 1);
    };

    $para('Dokument: ' . $in['title']);
    $para('Dokument-id: ' . $in['doc_id']);
    if (!empty($in['is_test'])) {
        $pdf->SetTextColor(220, 0, 0);
        $para('TESTDOKUMENT - inte en riktig signering', 9, 4.4, 'B');
        $pdf->SetTextColor(0, 0, 0);
    }
    foreach ($in['doc_lines'] as $line) {
        $para($line, 8);
    }

    $geoNote = false;
    foreach ($in['signers'] as $s) {
        $head('Signatär' . (count($in['signers']) > 1 ? ' ' . trim((string) $s['name']) : ''));
        $geo = flow_ev_geo((string) $s['ip']);
        $client = $s['client'];
        $phone = trim((string) $s['phone']);
        $lines = [
            'Namn: ' . ($s['name'] !== '' ? $s['name'] : 'saknas'),
            'E-post (länken skickades hit): ' . ($s['email'] !== '' ? $s['email'] : 'saknas'),
            'Mobilnummer: ' . ($phone !== '' ? $phone . ' (' . $s['phone_role'] . '; länken skickas inte via SMS)' : 'saknas (länken skickades bara via e-post)'),
            'Tid: ' . flow_ev_when((string) $s['signed_at']) . ' (Europe/Stockholm)',
            'Metod: ' . ($s['method'] !== '' ? $s['method'] : 'saknas'),
        ];
        if ($s['consent'] !== '') {
            $lines[] = 'Samtycke: ' . $s['consent'];
        }
        $lines[] = 'IP-nummer: ' . ($s['ip'] !== '' ? $s['ip'] : 'saknas');
        $lines[] = 'Ungefärlig ort (bygger på IP-adressen): ' . flow_ev_place($geo);
        $lines[] = 'Internetleverantör: ' . ($geo['isp'] !== '' ? $geo['isp'] : 'okänd');
        $lines[] = 'Enhet: ' . flow_ev_device_label((string) $s['ua']);
        $ua = flow_ev_clip((string) $s['ua'], 180);
        if ($ua !== '') {
            $lines[] = 'Webbläsare (User-Agent): ' . $ua;
        }
        $lines[] = 'Enhetens tidszon: ' . ($client['tz'] !== '' ? $client['tz'] : 'saknas');
        $lines[] = 'Enhetens språk: ' . ($client['lang'] !== '' ? $client['lang'] : 'saknas');
        $lines[] = 'Skärmstorlek: ' . ($client['screen'] !== '' ? $client['screen'] . ' px' : 'saknas');
        foreach ($lines as $line) {
            $ensure(5);
            $para($line, 9, 4.4);
        }
        $geoNote = true;
    }

    $png = (string) ($in['png'] ?? '');
    if ($png !== '' && is_file($png)) {
        $ensure(30);
        $pdf->Ln(2);
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->SetX(16);
        $pdf->Cell(0, 5, $L('Underskrift'), 0, 1);
        $w = 70.0;
        $h = 22.0;
        $dim = @getimagesize($png);
        if (is_array($dim) && $dim[0] > 0 && $dim[1] > 0) {
            $w = $h * ($dim[0] / $dim[1]);
            if ($w > 70.0) {
                $w = 70.0;
                $h = $w * ($dim[1] / $dim[0]);
            }
        }
        $pdf->Image($png, 16, $pdf->GetY() + 1, $w, $h, 'PNG');
        $pdf->SetY($pdf->GetY() + $h + 3);
    }

    $placed = (array) ($in['fields_saved'] ?? []);
    if ($placed !== []) {
        $head('Placerade fält');
        $para('Fälten som sparades i placeraren före signeringen. Hashen är SHA-256 över de lagrade fälten (typ, sida, läge, storlek, fältetikett och signatärens ordning, inga ifyllda värden); samma hash i två rader betyder samma fält.', 7.5, 3.8);
        $shown = array_slice($placed, -5);
        if (count($placed) > count($shown)) {
            $para('Visar de ' . count($shown) . ' senaste av ' . count($placed) . ' sparningar.', 7.5, 3.8);
        }
        foreach ($shown as $p) {
            $ensure(14);
            $who = (string) $p['actor'] !== '' ? ', ' . $p['actor'] : '';
            $para(flow_ev_when((string) $p['at']) . ' - Fält placerade' . $who . ', antal fält: ' . (int) $p['count'], 8, 4, 'B');
            $pdf->SetFont('Courier', '', 7.4);
            $pdf->SetX(16);
            $pdf->Cell(0, 3.8, 'SHA-256: ' . (string) $p['sha256'], 0, 1);
            $pdf->Ln(1);
        }
    }

    $head('Kontrollsumma (SHA-256)');
    $hash = (string) $in['body_sha256'];
    $para('Ifyllt och signerat dokument: ' . $hash, 8.5, 4.2, 'B');
    $para('Hashen är räknad på dokumentets sidor, alltså originalet med ifyllda fält och underskrifter, som en egen PDF-fil innan den här sidan lades till. En fil kan inte innehålla sin egen kontrollsumma, så SHA-256 på hela den färdiga filen lagras i systemet.', 7.5, 3.8);

    $head('Aktivitetslogg');
    $ensure(10);
    $y = $pdf->GetY();
    $pdf->SetFont('Helvetica', 'B', 8);
    $pdf->SetXY(16, $y);
    $pdf->Cell(38, 4.5, $L('Tid (Europe/Stockholm)'), 0, 0);
    $pdf->Cell(0, 4.5, $L('Händelse, enhet, IP-nummer och ungefärlig plats'), 0, 1);
    $pdf->Line(16, $pdf->GetY(), 194, $pdf->GetY());
    $pdf->Ln(1);
    foreach (flow_ev_timeline_rows($in) as $row) {
        $ensure(17);
        $y = $pdf->GetY();
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->SetXY(16, $y);
        $pdf->Cell(38, 4, $L(flow_ev_when((string) $row['at'])), 0, 0);
        $pdf->SetXY(54, $y);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->MultiCell(140, 4, $L($row['text']));
        $pdf->SetFont('Helvetica', '', 7.5);
        $device = (!empty($row['sealed']) || ($row['ip'] === 'system' && $row['ua'] === '')) ? 'server' : ($row['ua'] !== '' ? flow_ev_device_label((string) $row['ua']) : 'saknas');
        $pdf->SetX(54);
        $pdf->MultiCell(140, 3.7, $L('Enhet: ' . $device));
        $ipText = trim((string) $row['ip']);
        if (!empty($row['sealed']) || $ipText === 'system') {
            $pdf->SetX(54);
            $pdf->MultiCell(140, 3.7, $L('IP-nummer: system'));
        } elseif ($ipText === '') {
            $pdf->SetX(54);
            $pdf->MultiCell(140, 3.7, $L('IP-nummer: saknas'));
        } else {
            $pdf->SetX(54);
            $pdf->MultiCell(140, 3.7, $L('IP-nummer: ' . $ipText . ' - IP-plats (ungefärlig): ' . flow_ev_place(flow_ev_geo($ipText))));
        }
        $pdf->Ln(1.5);
    }
    if ($geoNote) {
        $para('Orten är ungefärlig. Den bygger bara på IP-adressen (uppslag mot ipwho.is, där bara IP-numret skickas) och kan ligga fel, till exempel via mobilnät, VPN eller företagsnät. «okänd» betyder att uppslaget inte gav något svar. Händelsen «läst» betyder att dokumentet varit synligt i minst 5 sekunder.', 7, 3.6);
    }
    if (trim((string) ($in['note'] ?? '')) !== '') {
        $para((string) $in['note'] . ' Den här sidan är spåret för signeringen.', 7.5, 3.8);
    }

    $ensure(32);
    $pdf->Ln(4);
    $x = 16.0;
    $y = $pdf->GetY();
    $pdf->SetDrawColor(30, 110, 60);
    $pdf->SetLineWidth(0.6);
    $pdf->Rect($x, $y, 178, 27);
    $pdf->SetLineWidth(0.2);
    $pdf->Rect($x + 1.5, $y + 1.5, 175, 24);
    $pdf->SetTextColor(30, 110, 60);
    $pdf->SetFont('Helvetica', 'B', 13);
    $pdf->SetXY($x + 4, $y + 3);
    $pdf->Cell(170, 6, $L('SIGNERAT DIGITALT VIA FLOWSTACK'), 0, 1);
    $pdf->SetFont('Helvetica', '', 8.5);
    $pdf->SetX($x + 4);
    $pdf->Cell(170, 4.6, $L('Dokumentet är förseglat. Dokument-id: ' . $in['doc_id']), 0, 1);
    $pdf->SetX($x + 4);
    $pdf->Cell(170, 4.6, $L('Kontrollsumma SHA-256 (ifyllt och signerat dokument):'), 0, 1);
    $pdf->SetFont('Courier', '', 7.8);
    $pdf->SetX($x + 4);
    $pdf->Cell(170, 4.4, $hash, 0, 1);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetDrawColor(0, 0, 0);
    $pdf->SetY($y + 28);
}

/**
 * Lägger bevissidan efter dokumentets sidor. Hashen räknas på $bodyPdf, de bytes som kommer in.
 *
 * @param array<string, mixed> $in underlaget från flow_ev_collect_v1/v2
 */
function flow_ev_seal_body(string $bodyPdf, array $in): string
{
    $root = defined('FULLMAKT_ROOT') ? FULLMAKT_ROOT : dirname(__DIR__) . '/fullmakt';
    require_once $root . '/vendor/fpdf/fpdf.php';
    require_once $root . '/vendor/fpdi/autoload.php';
    if (strncmp($bodyPdf, '%PDF-', 5) !== 0) {
        throw new RuntimeException('Kunde inte stämpla PDF');
    }
    $in['body_sha256'] = hash('sha256', $bodyPdf);
    $tmp = tempnam(sys_get_temp_dir(), 'flow-ev-');
    if ($tmp === false || file_put_contents($tmp, $bodyPdf) === false) {
        throw new RuntimeException('Kunde inte stämpla PDF');
    }
    try {
        $pdf = new \setasign\Fpdi\Fpdi('P', 'mm', 'A4');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetCompression(true);
        $count = $pdf->setSourceFile($tmp);
        if ($count < 1) {
            throw new RuntimeException('Kunde inte stämpla PDF');
        }
        for ($i = 1; $i <= $count; $i++) {
            $tpl = $pdf->importPage($i);
            $size = $pdf->getTemplateSize($tpl);
            $pdf->AddPage(((float) $size['width'] > (float) $size['height']) ? 'L' : 'P', [$size['width'], $size['height']]);
            $pdf->useTemplate($tpl);
        }
        flow_ev_draw($pdf, $in);
        $out = $pdf->Output('S');
    } finally {
        @unlink($tmp);
    }
    if (!is_string($out) || strncmp($out, '%PDF-', 5) !== 0) {
        throw new RuntimeException('Kunde inte stämpla PDF');
    }

    return $out;
}
