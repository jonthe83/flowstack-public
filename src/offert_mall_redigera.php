<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Sparad text och bilagor för offertermallarna på Utskick.
 * Standardtexten ligger kvar i koden. En sparad version vinner vid utskick.
 * Bilagebyten ligger i SQL, inte under data/.
 * Frågorna mot offert_mall_* ligger i FlowNotisRepository.
 */

function flow_offert_mall_repo(): ?FlowNotisRepository
{
    $pdo = flow_offert_mall_pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    if (!function_exists('flow_notis_repo')) {
        require_once __DIR__ . '/notiser/NotisRepository.php';
    }

    return flow_notis_repo($pdo);
}

function flow_offert_mall_max(): int
{
    return 8 * 1024 * 1024;
}

/** @return list<array{id:string,name:string,key:string,offer:string,company:string,variant:string,subject:string}> */
function flow_offert_mall_katalog(): array
{
    return [
        ['id' => 'sol_kopt', 'name' => 'Sol köpt lead', 'key' => 'sol_hq', 'offer' => 'sol', 'company' => 'hq', 'variant' => 'kopt', 'subject' => 'Solceller med batteri'],
        ['id' => 'sol_eget', 'name' => 'Sol eget lead', 'key' => 'sol_hq', 'offer' => 'sol', 'company' => 'hq', 'variant' => 'eget', 'subject' => 'Solceller med batteri'],
        ['id' => 'batteri_hq', 'name' => 'Batteri', 'key' => 'batteri_hq', 'offer' => 'batteri', 'company' => 'hq', 'variant' => '', 'subject' => 'Offert batteri'],
        ['id' => 'laddbox_hq', 'name' => 'Elbilsladdare', 'key' => 'laddbox_hq', 'offer' => 'laddbox', 'company' => 'hq', 'variant' => '', 'subject' => 'Offert Elbilsladdare'],
        ['id' => 'batteri_branch', 'name' => 'Batteri Filial', 'key' => 'batteri_branch', 'offer' => 'batteri', 'company' => 'branch', 'variant' => '', 'subject' => 'Offert batteri'],
        ['id' => 'laddbox_branch', 'name' => 'Elbilsladdare Filial', 'key' => 'laddbox_branch', 'offer' => 'laddbox', 'company' => 'branch', 'variant' => '', 'subject' => 'Offert Elbilsladdare'],
        ['id' => 'sol_branch_kopt', 'name' => 'Sol köpt lead Filial', 'key' => 'sol_branch', 'offer' => 'sol', 'company' => 'branch', 'variant' => 'kopt', 'subject' => 'Solceller med batteri'],
        ['id' => 'sol_branch_eget', 'name' => 'Sol eget lead Filial', 'key' => 'sol_branch', 'offer' => 'sol', 'company' => 'branch', 'variant' => 'eget', 'subject' => 'Solceller med batteri'],
    ];
}

/** Visningsnamn i listan. Katalogens name och id lämnas orörda. */
function flow_offert_mall_listnamn(array $item): string
{
    $offer = (string) ($item['offer'] ?? '');
    $variant = (string) ($item['variant'] ?? '');
    if ($offer === 'sol') {
        return $variant === 'kopt' ? 'Mall A (köpt lead)' : ($variant === 'eget' ? 'Mall B (eget lead)' : 'Sol');
    }
    if ($offer === 'batteri') {
        return 'Batteri';
    }
    if ($offer === 'laddbox') {
        return 'Elbilsladdare';
    }

    return (string) ($item['name'] ?? '');
}

/** @return array{id:string,name:string,key:string,offer:string,company:string,variant:string,subject:string}|null */
function flow_offert_mall_post(string $id): ?array
{
    foreach (flow_offert_mall_katalog() as $item) {
        if ($item['id'] === $id) {
            return $item;
        }
    }

    return null;
}

function flow_offert_mall_id(string $key, string $variant): string
{
    if ($key === 'sol_hq' && $variant === 'kopt') {
        return 'sol_kopt';
    }
    if ($key === 'sol_hq' && $variant === 'eget') {
        return 'sol_eget';
    }
    if ($key === 'sol_branch' && $variant === 'kopt') {
        return 'sol_branch_kopt';
    }
    if ($key === 'sol_branch' && $variant === 'eget') {
        return 'sol_branch_eget';
    }
    if (flow_offert_mall_post($key) !== null) {
        return $key;
    }

    return '';
}

/** Notis-id som hör till en mall i katalogen. */
function flow_offert_mall_id_fran_notis(string $id): string
{
    foreach (flow_offert_mall_katalog() as $item) {
        if (flow_offert_mall_notis_id($item) === $id) {
            return (string) $item['id'];
        }
    }

    return '';
}

function flow_offert_mall_vem(): string
{
    $email = function_exists('flow_auth_user_email') ? trim((string) (flow_auth_user_email() ?? '')) : '';
    if ($email === '' && !empty($_SESSION['flow_email'])) {
        $email = trim((string) $_SESSION['flow_email']);
    }
    if ($email === '' || !str_contains($email, '@')) {
        return 'inloggad';
    }

    return mb_substr($email, 0, 191);
}

function flow_offert_mall_pdo(): ?PDO
{
    if (!function_exists('flow_store') || !function_exists('flow_ensure_offert_mall')) {
        return null;
    }
    try {
        $store = flow_store();
    } catch (Throwable $e) {
        unset($e);

        return null;
    }
    if (!$store instanceof FlowPdoStore) {
        return null;
    }
    $pdo = $store->pdo();
    $driver = function_exists('flow_driver') && flow_driver() === 'mysql' ? 'mysql' : 'sqlite';
    flow_ensure_offert_mall($pdo, $driver);

    return $pdo;
}

function flow_offert_mall_glom(): void
{
    unset($GLOBALS['_FLOW_MALL_VARM'], $GLOBALS['_FLOW_MALL_TEXT'], $GLOBALS['_FLOW_MALL_FIL'], $GLOBALS['_FLOW_MALL_DOLJ']);
}

function flow_offert_mall_varma(): void
{
    if (!empty($GLOBALS['_FLOW_MALL_VARM'])) {
        return;
    }
    $GLOBALS['_FLOW_MALL_VARM'] = true;
    $GLOBALS['_FLOW_MALL_TEXT'] = [];
    $GLOBALS['_FLOW_MALL_FIL'] = [];
    $GLOBALS['_FLOW_MALL_DOLJ'] = [];
    $repo = flow_offert_mall_repo();
    if (!$repo instanceof FlowNotisRepository) {
        return;
    }
    try {
        foreach ($repo->mallLatestText() as $row) {
            $GLOBALS['_FLOW_MALL_TEXT'][(string) $row['mall_id']] = $row;
        }
        foreach ($repo->mallFiles() as $row) {
            $mid = (string) $row['mall_id'];
            $GLOBALS['_FLOW_MALL_FIL'][$mid][] = $row;
        }
        foreach ($repo->mallHidden() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $mid = (string) $row['mall_id'];
            $GLOBALS['_FLOW_MALL_DOLJ'][$mid][(string) $row['fil_key']] = $row;
        }
    } catch (Throwable $e) {
        error_log('offert mall: ' . $e->getMessage());
    }
}

/** @return array{id:int,kind:string,subject:string,body:string,actor:string,created_at:string}|null */
function flow_offert_mall_text_aktiv(string $id): ?array
{
    if (flow_offert_mall_post($id) === null) {
        return null;
    }
    flow_offert_mall_varma();
    $row = $GLOBALS['_FLOW_MALL_TEXT'][$id] ?? null;
    if (!is_array($row) || (string) ($row['kind'] ?? '') !== 'spara') {
        return null;
    }
    if (trim((string) ($row['subject'] ?? '')) === '' || trim((string) ($row['body'] ?? '')) === '') {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'kind' => 'spara',
        'subject' => (string) $row['subject'],
        'body' => (string) $row['body'],
        'actor' => (string) $row['actor'],
        'created_at' => (string) $row['created_at'],
    ];
}

/** Senaste raden, även när den är en återställning till standard. */
function flow_offert_mall_aterstalld(string $id): bool
{
    if (flow_offert_mall_post($id) === null) {
        return false;
    }
    flow_offert_mall_varma();
    $row = $GLOBALS['_FLOW_MALL_TEXT'][$id] ?? null;

    return is_array($row) && (string) ($row['kind'] ?? '') === 'standard';
}

function flow_offert_mall_amne(string $id, string $fallback, string $hello, string $namn): string
{
    $over = flow_offert_mall_text_aktiv($id);
    if ($over === null) {
        return $fallback;
    }
    $subject = str_replace(['{{HELLO}}', '{{NAMN}}'], [$hello, $namn], $over['subject']);

    return $subject !== '' ? $subject : $fallback;
}

/**
 * Ämne och mallbilagor som både förhandsvisning och utskick använder (fynd 29, Jonathan 29/11).
 * Styr bara ämne och bilagor, aldrig brödtexten: utskicket bygger den själv.
 * bilagor är exakt de aktiva mallbilagorna (standardfilerna med sina lagrade namn eller uppladdningarna), var och en
 * med en byggbar köreferens (offert_mall_fil). Null bara när mallen saknas eller inte har någon PDF och inga egna filer.
 *
 * filer är alltid de synliga filnamnen utskicket bifogar (även med standardbilagor), så att förhandsvisning,
 * testtabell, testkopia och utskick visar samma namn.
 *
 * @return array{subject:string,amne_anpassat:bool,bilagor:?list<array<string,mixed>>,pdf:bool,filer:list<string>}
 */
function flow_offert_mall_amne_bilagor(string $id, string $fallback, string $hello, string $namn): array
{
    $amne = flow_offert_mall_amne($id, $fallback, $hello, $namn);
    $subject = trim((string) preg_replace('/\s+/u', ' ', $amne));
    if ($subject === '') {
        $subject = $fallback;
    }
    $bilagor = null;
    $pdf = false;
    $filer = [];
    if (flow_offert_mall_post($id) !== null) {
        // En källa för allt som går ut (Utskick 29c): även standardbilagorna kommer härifrån, med de lagrade namnen.
        $lista = [];
        foreach (flow_offert_mall_bilagor_bytes($id) as $att) {
            $att['ref'] = ['kind' => 'offert_mall_fil', 'mall' => $id, 'name' => (string) $att['filename'], 'sha256' => hash('sha256', (string) $att['content'])];
            $lista[] = $att;
        }
        $harPdf = flow_offert_mall_atts_har_pdf($lista);
        $filer = array_map(static fn (array $a): string => (string) $a['filename'], $lista);
        // Ingen standard-PDF hittas och inget är anpassat: lämna anroparens egen väg (notis, hållning med felorsak).
        if ($harPdf || flow_offert_mall_filer_anpassade($id)) {
            $bilagor = $lista;
            $pdf = $harPdf;
        }
    }

    return [
        'subject' => $subject,
        'amne_anpassat' => $subject !== $fallback,
        'bilagor' => $bilagor,
        'pdf' => $pdf,
        'filer' => $filer,
    ];
}

/** Bytes för en köreferens av typen offert_mall_fil. '' när filen ändrats eller inte finns (då skickas inget). @param array<string,mixed> $ref */
function flow_offert_mall_fil_ref_bytes(array $ref): string
{
    $id = (string) ($ref['mall'] ?? '');
    $want = (string) ($ref['sha256'] ?? '');
    $name = (string) ($ref['name'] ?? '');
    if ($want === '' || flow_offert_mall_post($id) === null) {
        return '';
    }
    foreach (flow_offert_mall_bilagor_bytes($id) as $att) {
        $bytes = (string) ($att['content'] ?? '');
        if ($bytes !== '' && ($name === '' || (string) ($att['filename'] ?? '') === flow_filnamn_utf8($name)) && hash_equals($want, hash('sha256', $bytes))) {
            return $bytes;
        }
    }

    return '';
}

/** En rad per bilaga: namn, storlek, sha256. Förhandsvisningen visar det utskicket bifogar. @param list<array<string,mixed>> $atts */
function flow_offert_mall_bilagor_rad(array $atts): string
{
    $rader = [];
    foreach ($atts as $att) {
        $bytes = (string) ($att['content'] ?? '');
        $rader[] = (string) ($att['filename'] ?? '') . ' · ' . strlen($bytes) . ' byte · ' . hash('sha256', $bytes);
    }

    return implode('; ', $rader);
}

/** @return list<array{id:int,kind:string,subject:string,actor:string,created_at:string}> */
function flow_offert_mall_historik(string $id): array
{
    if (flow_offert_mall_post($id) === null) {
        return [];
    }
    $repo = flow_offert_mall_repo();
    if (!$repo instanceof FlowNotisRepository) {
        return [];
    }
    $out = [];
    foreach ($repo->mallHistory($id) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $out[] = [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'subject' => (string) $row['subject'],
            'actor' => (string) $row['actor'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    return $out;
}

function flow_offert_mall_notis_id(array $item): string
{
    if (!function_exists('flow_notiser_quote_notice_id')) {
        return '';
    }
    $variant = (string) ($item['variant'] ?? '');

    return flow_notiser_quote_notice_id(
        (string) ($item['offer'] ?? ''),
        (string) ($item['company'] ?? ''),
        $variant,
        $variant === 'kopt' || $variant === 'eget'
    );
}

function flow_offert_mall_till_text(string $html): string
{
    $html = (string) preg_replace('/<img\b[^>]*\bsrc="([^"]+)"[^>]*>/iu', "\n$1\n", $html);
    $html = (string) preg_replace('/<br\s*\/?>/iu', "\n", $html);
    $html = (string) preg_replace('/<\/div>/iu', "\n", $html);
    $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
    $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

    return trim($text);
}

function flow_auto_quote_hello(string $name): string
{
    $name = trim($name);

    return $name !== '' ? 'Hej ' . $name . ',' : 'Hej,';
}

function flow_auto_quote_tokens(string $text, string $hello, string $name): string
{
    $name = trim($name);
    $text = str_replace(['{{HELLO}}', '{{NAMN}}'], [$hello, $name], $text);
    if ($name === '') {
        $text = str_replace('Hej ,', 'Hej,', $text);
    }
    $text = str_replace(['{{HELLO}}', '{{NAMN}}'], '', $text);

    return $text;
}

function flow_offert_mall_hello_rad(string $text): string
{
    $text = str_replace("\r\n", "\n", trim($text));
    if ($text === '' || str_starts_with($text, '{{HELLO}}')) {
        return $text;
    }

    return (string) preg_replace('/^Hej[^\n]*/u', '{{HELLO}}', $text, 1);
}

/**
 * Det som redigeras och skickas. Sparad rad vinner. Efter återställning
 * är det standardtexten, inte en äldre Notis-kopia. Utan någon rad
 * läses en äldre Notis-text fortfarande.
 *
 * @return array{subject:string,body:string,source:string}
 */
function flow_offert_mall_innehall(string $id): array
{
    $item = flow_offert_mall_post($id);
    if ($item === null) {
        return ['subject' => '', 'body' => '', 'source' => ''];
    }
    $aktiv = flow_offert_mall_text_aktiv($id);
    if ($aktiv !== null) {
        return [
            'subject' => (string) $aktiv['subject'],
            'body' => (string) $aktiv['body'],
            'source' => 'offert_mall_text',
        ];
    }
    if (flow_offert_mall_aterstalld($id)) {
        $standard = flow_offert_mall_standard($item);

        return [
            'subject' => (string) $standard['subject'],
            'body' => (string) $standard['body'],
            'source' => 'standard',
        ];
    }
    $nid = flow_offert_mall_notis_id($item);
    $legacy = $nid !== '' && function_exists('flow_notiser_active_body') ? flow_notiser_active_body($nid) : '';
    if ($legacy !== '') {
        return [
            'subject' => (string) ($item['subject'] ?? ''),
            'body' => flow_offert_mall_hello_rad($legacy),
            'source' => 'notiser/mallar.json',
        ];
    }
    $standard = flow_offert_mall_standard($item);

    return [
        'subject' => (string) $standard['subject'],
        'body' => (string) $standard['body'],
        'source' => 'standard',
    ];
}

function flow_offert_mall_standard_body(array $item): string
{
    $id = (string) ($item['id'] ?? '');
    if ($id !== '' && flow_offert_mall_aterstalld($id)) {
        return flow_offert_mall_kod_body($item);
    }
    $nid = flow_offert_mall_notis_id($item);
    $custom = $nid !== '' && function_exists('flow_notiser_lagrad_body')
        ? flow_notiser_lagrad_body($nid)
        : ($nid !== '' && function_exists('flow_notiser_active_body') ? flow_notiser_active_body($nid) : '');
    if ($custom !== '') {
        return flow_offert_mall_hello_rad($custom);
    }

    return flow_offert_mall_kod_body($item);
}

function flow_offert_mall_kod_body(array $item): string
{
    $key = (string) ($item['key'] ?? '');
    $offer = (string) ($item['offer'] ?? '');
    $company = (string) ($item['company'] ?? '');
    $variant = (string) ($item['variant'] ?? '');
    if ($offer === 'sol' && in_array($company, ['hq', 'branch'], true) && function_exists('flow_offert_mall_body')) {
        return flow_offert_mall_hello_rad(flow_offert_mall_till_text(flow_offert_mall_body($variant === 'kopt' ? 'kopt' : 'eget', '{{HELLO}}', $company)));
    }
    if ($company === 'branch' && function_exists('flow_auto_branch_template')) {
        $branch = trim(flow_auto_branch_template($key));
        if ($branch !== '') {
            return flow_offert_mall_hello_rad($branch);
        }
    }
    $seed = function_exists('flow_auto_quote_seed') ? flow_auto_quote_seed() : [];
    $raw = trim((string) ($seed[$key] ?? ''));
    if ($raw !== '' && !(function_exists('flow_auto_sol_hq_placeholder') && flow_auto_sol_hq_placeholder($raw))) {
        return flow_offert_mall_hello_rad($raw);
    }

    return '';
}

/** @return array{subject:string,body:string} */
function flow_offert_mall_standard(array $item): array
{
    return [
        'subject' => (string) ($item['subject'] ?? ''),
        'body' => flow_offert_mall_standard_body($item),
    ];
}

/** @return list<string> */
function flow_offert_mall_platshallare(string $text): array
{
    if (preg_match_all('/\{\{[A-Za-z0-9_]+\}\}/', $text, $m) < 1) {
        return [];
    }
    $out = [];
    foreach ($m[0] as $token) {
        if (!in_array($token, $out, true)) {
            $out[] = $token;
        }
    }

    return $out;
}

/** @return list<string> */
function flow_offert_mall_krav(array $item): array
{
    $body = flow_offert_mall_standard_body($item);
    $krav = flow_offert_mall_platshallare($body);
    if (str_starts_with($body, '{{HELLO}}') && !in_array('{{HELLO}}', $krav, true)) {
        $krav[] = '{{HELLO}}';
    }

    return $krav;
}

function flow_offert_mall_text_ok(array $item): bool
{
    if (flow_offert_mall_text_aktiv((string) ($item['id'] ?? '')) !== null) {
        return true;
    }
    $offer = (string) ($item['offer'] ?? '');
    if (in_array($offer, ['sol', 'batteri'], true)) {
        $nid = flow_offert_mall_notis_id($item);

        return $nid !== '' && function_exists('flow_notiser_active_body') && flow_notiser_active_body($nid) !== '';
    }
    $key = (string) ($item['key'] ?? '');
    $seed = function_exists('flow_auto_quote_seed') ? flow_auto_quote_seed() : [];
    $raw = trim((string) ($seed[$key] ?? ''));
    if ($raw !== '' && !(function_exists('flow_auto_sol_hq_placeholder') && flow_auto_sol_hq_placeholder($raw))) {
        return true;
    }
    if ((string) ($item['company'] ?? '') === 'branch') {
        $src = $key === 'laddbox_branch' ? 'laddbox_hq' : ($key === 'batteri_branch' ? 'batteri_hq' : '');

        return $src !== '' && trim((string) ($seed[$src] ?? '')) !== '';
    }

    return false;
}

function flow_offert_mall_etikett(array $item): string
{
    return match ((string) ($item['offer'] ?? '')) {
        'laddbox' => 'Elbilsladdare',
        'batteri' => 'Batteri',
        'sol' => 'Solceller med batteri',
        default => (string) ($item['name'] ?? ''),
    };
}

function flow_offert_mall_standard_pdf_finns(string $key): bool
{
    if ($key === 'sol_hq' && function_exists('flow_notiser_sol_hq_repo_pdf') && flow_notiser_sol_hq_repo_pdf()) {
        $path = '';
        if (function_exists('flow_auto_quote_pdf_file')) {
            $path = flow_auto_quote_pdf_file($key);
        } elseif (function_exists('flow_notiser_disk_path')) {
            $path = flow_notiser_disk_path($key);
        }

        return $path !== '' && is_file($path) && (int) filesize($path) > 0;
    }
    if (function_exists('flow_notiser_store_read')) {
        $pdf = flow_notiser_store_read()['pdf'][$key] ?? null;
        if (is_array($pdf) && trim((string) ($pdf['bytes_b64'] ?? '')) !== '') {
            return true;
        }
    }
    if (!function_exists('flow_auto_pdf_path')) {
        return false;
    }
    $path = flow_auto_pdf_path($key);

    return $path !== '' && is_file($path) && (int) filesize($path) > 0;
}

/**
 * Namnet på teambilden i mejlet och i alla vyer: det lagrade filnamnet (team-hq.jpg), batteri har sitt eget.
 * cid:team (content_id) är oförändrat för allt utom batteri_hq.
 */
function flow_offert_mall_team_namn(string $key, string $company = 'hq'): string
{
    if ($key === 'batteri_hq') {
        return 'team-hq-energi.jpg';
    }
    $path = function_exists('flow_auto_team_image_path') ? basename(flow_auto_team_image_path($company)) : '';

    return $path !== '' ? $path : 'team.jpg';
}

function flow_offert_mall_standard_pdf_namn(string $key): string
{
    if ($key === 'sol_hq' && function_exists('flow_notiser_quote_pdf_load') && function_exists('flow_notiser_sol_hq_repo_pdf') && flow_notiser_sol_hq_repo_pdf()) {
        $name = flow_filnamn_utf8((string) (flow_notiser_quote_pdf_load($key)['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
    }
    if (function_exists('flow_notiser_quote_pdf_load')) {
        // Samma ordning som utskicket (flow_notiser_pdf_filename): sparat namn, sedan PDF-titeln.
        $name = flow_filnamn_utf8((string) (flow_notiser_quote_pdf_load($key)['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
    }
    if (function_exists('flow_notiser_store_read') && function_exists('flow_notiser_safe_pdf_name')) {
        $pdf = flow_notiser_store_read()['pdf'][$key] ?? null;
        if (is_array($pdf)) {
            $stored = flow_notiser_safe_pdf_name((string) ($pdf['name'] ?? ''));
            if ($stored !== '') {
                return $stored;
            }
        }
    }

    return function_exists('flow_auto_pdf_name') ? flow_auto_pdf_name($key) : 'offert.pdf';
}

/** @return array{bytes:string,name:string} */
function flow_offert_mall_standard_pdf_bytes(string $key): array
{
    if (function_exists('flow_notiser_quote_pdf_load')) {
        $load = flow_notiser_quote_pdf_load($key);
        if ((string) ($load['bytes'] ?? '') !== '') {
            $name = flow_filnamn_utf8((string) ($load['name'] ?? ''));

            return ['bytes' => (string) $load['bytes'], 'name' => $name !== '' ? $name : flow_offert_mall_standard_pdf_namn($key)];
        }
    }
    $path = function_exists('flow_auto_pdf_path') ? flow_auto_pdf_path($key) : '';
    if ($path !== '' && is_file($path)) {
        $raw = file_get_contents($path);
        if (is_string($raw) && str_starts_with($raw, '%PDF')) {
            return ['bytes' => $raw, 'name' => flow_offert_mall_standard_pdf_namn($key)];
        }
    }

    return ['bytes' => '', 'name' => ''];
}

/** @return array{namn:string,path:string,mime:string,content_id:string}|null */
function flow_offert_mall_team(array $item): ?array
{
    if ((string) ($item['company'] ?? '') === 'branch' || (string) ($item['offer'] ?? '') === 'sol') {
        return null;
    }
    if (!function_exists('flow_auto_team_image_ok') || !flow_auto_team_image_ok((string) $item['company'])) {
        return null;
    }
    $namn = flow_offert_mall_team_namn((string) ($item['key'] ?? ''), (string) $item['company']);
    $path = function_exists('flow_auto_team_image_path') ? flow_auto_team_image_path((string) $item['company']) : '';
    if ($path === '' || !is_file($path)) {
        return null;
    }

    return [
        'namn' => $namn,
        'path' => $path,
        'mime' => 'image/jpeg',
        'content_id' => (string) ($item['key'] ?? '') === 'batteri_hq' ? $namn : 'team',
    ];
}

function flow_offert_mall_filer_anpassade(string $id): bool
{
    if (flow_offert_mall_post($id) === null) {
        return false;
    }
    flow_offert_mall_varma();

    return ($GLOBALS['_FLOW_MALL_FIL'][$id] ?? []) !== [] || ($GLOBALS['_FLOW_MALL_DOLJ'][$id] ?? []) !== [];
}

function flow_offert_mall_ar_dold(string $id, string $nyckel): bool
{
    flow_offert_mall_varma();
    $row = $GLOBALS['_FLOW_MALL_DOLJ'][$id][$nyckel] ?? null;

    return is_array($row) && (int) ($row['doljd'] ?? 0) === 1;
}

/**
 * Aktiva bilagor, plus vilande uppladdningar.
 *
 * @return array{aktiva:list<array<string,mixed>>,vilande:list<array<string,mixed>>,dolda:list<string>}
 */
function flow_offert_mall_effektiva(string $id): array
{
    $item = flow_offert_mall_post($id);
    $tom = ['aktiva' => [], 'vilande' => [], 'dolda' => []];
    if ($item === null) {
        return $tom;
    }
    flow_offert_mall_varma();
    $dolda = [];
    foreach (['std:pdf', 'std:team'] as $nyckel) {
        if (flow_offert_mall_ar_dold($id, $nyckel)) {
            $dolda[] = $nyckel;
        }
    }
    $aktiva = [];
    $key = (string) $item['key'];
    if (!in_array('std:pdf', $dolda, true) && flow_offert_mall_standard_pdf_finns($key)) {
        $aktiva[] = [
            'token' => 's-' . $id . '-pdf',
            'namn' => flow_offert_mall_standard_pdf_namn($key),
            'mime' => 'application/pdf',
            'roll' => 'bilaga',
            'kalla' => 'standard',
            'fil_key' => 'std:pdf',
            'id' => 0,
            'content_id' => '',
        ];
    }
    $team = flow_offert_mall_team($item);
    if ($team !== null && !in_array('std:team', $dolda, true)) {
        $aktiva[] = [
            'token' => 's-' . $id . '-team',
            'namn' => $team['namn'],
            'mime' => $team['mime'],
            'roll' => 'team',
            'kalla' => 'standard',
            'fil_key' => 'std:team',
            'id' => 0,
            'content_id' => $team['content_id'],
        ];
    }
    $vilande = [];
    foreach ($GLOBALS['_FLOW_MALL_FIL'][$id] ?? [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $en = [
            'token' => 'u-' . (int) $row['id'],
            'namn' => flow_filnamn_utf8((string) $row['filename']),
            'mime' => (string) $row['mime'],
            'roll' => (string) ($row['roll'] ?? 'bilaga'),
            'kalla' => 'sparad',
            'fil_key' => 'up:' . (int) $row['id'],
            'id' => (int) $row['id'],
            'content_id' => (string) ($row['roll'] ?? '') === 'team' ? (string) ($team['content_id'] ?? 'team') : '',
            'actor' => (string) ($row['actor'] ?? ''),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'bort_actor' => (string) ($row['bort_actor'] ?? ''),
            'bort_at' => (string) ($row['bort_at'] ?? ''),
        ];
        if ((int) ($row['active'] ?? 0) === 1) {
            $aktiva[] = $en;
        } else {
            $vilande[] = $en;
        }
    }

    return ['aktiva' => $aktiva, 'vilande' => array_reverse($vilande), 'dolda' => $dolda];
}

/** @param list<array<string,mixed>> $atts */
function flow_offert_mall_atts_har_pdf(array $atts): bool
{
    foreach ($atts as $att) {
        if (!is_array($att)) {
            continue;
        }
        $mime = (string) ($att['content_type'] ?? '');
        $name = strtolower((string) ($att['filename'] ?? ''));
        if ($mime === 'application/pdf' || str_ends_with($name, '.pdf')) {
            return true;
        }
    }

    return false;
}

/** @return list<array{filename:string,content_type:string,content:string,content_id?:string}> */
function flow_offert_mall_bilagor_bytes(string $id): array
{
    $item = flow_offert_mall_post($id);
    if ($item === null) {
        return [];
    }
    $eff = flow_offert_mall_effektiva($id);
    $out = [];
    foreach ($eff['aktiva'] as $fil) {
        $bytes = '';
        $namn = (string) ($fil['namn'] ?? '');
        if ((string) ($fil['kalla'] ?? '') === 'standard' && (string) ($fil['fil_key'] ?? '') === 'std:pdf') {
            $pdf = flow_offert_mall_standard_pdf_bytes((string) $item['key']);
            $bytes = $pdf['bytes'];
            if ($pdf['name'] !== '') {
                $namn = $pdf['name'];
            }
        } elseif ((string) ($fil['kalla'] ?? '') === 'standard' && (string) ($fil['fil_key'] ?? '') === 'std:team') {
            $team = flow_offert_mall_team($item);
            if ($team !== null && is_file($team['path'])) {
                $raw = file_get_contents($team['path']);
                $bytes = is_string($raw) ? $raw : '';
            }
        } else {
            $bytes = flow_offert_mall_fil_bytes((int) ($fil['id'] ?? 0), $id);
        }
        if ($bytes === '' || $namn === '') {
            continue;
        }
        if ((string) $item['key'] === 'sol_hq'
            && function_exists('flow_notiser_sol_hq_repo_pdf')
            && flow_notiser_sol_hq_repo_pdf()
            && (string) ($fil['kalla'] ?? '') === 'sparad'
            && flow_offert_mall_gammal_sol((string) ($fil['roll'] ?? ''), $namn, $bytes)) {
            continue;
        }
        $att = [
            'filename' => $namn,
            'content_type' => (string) ($fil['mime'] ?? 'application/octet-stream'),
            'content' => $bytes,
        ];
        $cid = trim((string) ($fil['content_id'] ?? ''));
        if ($cid !== '') {
            $att['content_id'] = $cid;
        }
        $out[] = $att;
    }
    $key = (string) $item['key'];
    if ($key === 'sol_hq' && function_exists('flow_notiser_sol_hq_repo_pdf') && flow_notiser_sol_hq_repo_pdf()) {
        $pin = function_exists('flow_auto_sol_hq_pdf_sha256') ? flow_auto_sol_hq_pdf_sha256() : '';
        $have = false;
        foreach ($out as $att) {
            $content = (string) ($att['content'] ?? '');
            if ($pin !== '' && $content !== '' && hash('sha256', $content) === $pin) {
                $have = true;
                break;
            }
        }
        if (!$have) {
            $pdf = flow_offert_mall_standard_pdf_bytes($key);
            if ($pdf['bytes'] !== '' && ($pin === '' || hash('sha256', $pdf['bytes']) === $pin)) {
                array_unshift($out, [
                    'filename' => $pdf['name'] !== '' ? $pdf['name'] : 'Huvudbolaget – Solceller.pdf',
                    'content_type' => 'application/pdf',
                    'content' => $pdf['bytes'],
                ]);
            }
        }
    }

    return $out;
}

/** Utbytt standardoffert eller känd gammal sol-PDF. Andra bilagor lämnas. */
function flow_offert_mall_gammal_sol(string $roll, string $name, string $bytes): bool
{
    if ($roll === 'std') {
        return true;
    }
    if (function_exists('flow_auto_pdf_name') && $name === flow_auto_pdf_name('sol_hq')) {
        return true;
    }
    if (function_exists('flow_notiser_store_read')) {
        $meta = flow_notiser_store_read()['pdf']['sol_hq'] ?? null;
        if (is_array($meta)) {
            $stored = function_exists('flow_notiser_safe_pdf_name') ? flow_notiser_safe_pdf_name((string) ($meta['name'] ?? '')) : '';
            if ($stored !== '' && $name === $stored) {
                return true;
            }
            $raw = base64_decode((string) ($meta['bytes_b64'] ?? ''), true);
            if (is_string($raw) && $raw !== '' && $raw === $bytes) {
                return true;
            }
        }
    }
    if (function_exists('flow_auto_pdf_path')) {
        $path = flow_auto_pdf_path('sol_hq');
        if ($path !== '' && is_file($path)) {
            $disk = (string) file_get_contents($path);
            if ($disk !== '' && $disk === $bytes) {
                return true;
            }
        }
    }
    if (function_exists('flow_auto_sol_hq_pdf_retired') && in_array(hash('sha256', $bytes), flow_auto_sol_hq_pdf_retired(), true)) {
        return true;
    }

    return false;
}

/**
 * @param array{template:int,pdf:int,files:list<string>,body:string,why:string,atts:list<array<string,mixed>>} $pack
 * @return array{template:int,pdf:int,files:list<string>,body:string,why:string,atts:list<array<string,mixed>>}
 */
function flow_offert_mall_pack_justera(string $id, array $pack): array
{
    $item = flow_offert_mall_post($id);
    if ($item === null) {
        return $pack;
    }
    $text = flow_offert_mall_text_aktiv($id);
    $anpassad = flow_offert_mall_filer_anpassade($id);
    if ($text === null && !$anpassad) {
        return $pack;
    }
    if ($text !== null) {
        $html = flow_offert_mall_render($text['body'], 'Hej,', 'Anna', (string) $item['company'], (string) $item['key']);
        $pack['body'] = $html;
        $pack['template'] = trim(strip_tags($html)) !== '' ? 1 : 0;
    }
    if ($anpassad || ($text !== null && (int) ($pack['pdf'] ?? 0) === 0)) {
        $atts = flow_offert_mall_bilagor_bytes($id);
        $names = [];
        foreach ($atts as $att) {
            $names[] = (string) ($att['filename'] ?? '');
        }
        $pack['atts'] = $atts;
        $pack['files'] = $names;
        $pack['pdf'] = flow_offert_mall_atts_har_pdf($atts) ? 1 : 0;
    }
    $label = flow_offert_mall_etikett($item);
    if ((int) ($pack['template'] ?? 0) !== 1) {
        if (trim((string) ($pack['why'] ?? '')) === '') {
            $pack['why'] = 'ingen offertmall för ' . $label;
        }
    } elseif ((int) ($pack['pdf'] ?? 0) !== 1) {
        $pack['why'] = 'offert-PDF saknas för ' . $label;
    } else {
        $pack['why'] = '';
    }

    return $pack;
}

/** @return array{files:list<string>,missing:string,template:int,pdf:int} */
function flow_offert_mall_status(string $id): array
{
    $item = flow_offert_mall_post($id);
    if ($item === null) {
        return ['files' => [], 'missing' => 'okänd mall', 'template' => 0, 'pdf' => 0];
    }
    $eff = flow_offert_mall_effektiva($id);
    $files = [];
    $pdf = false;
    foreach ($eff['aktiva'] as $fil) {
        $files[] = (string) ($fil['namn'] ?? '');
        if ((string) ($fil['mime'] ?? '') === 'application/pdf' || str_ends_with(strtolower((string) ($fil['namn'] ?? '')), '.pdf')) {
            $pdf = true;
        }
    }
    $textOk = flow_offert_mall_text_ok($item);
    $missing = '';
    if (!$textOk) {
        $nid = flow_offert_mall_notis_id($item);
        $missing = in_array((string) $item['offer'], ['sol', 'batteri'], true)
            ? 'notis-text saknas för ' . $nid
            : 'ingen offertmall för ' . flow_offert_mall_etikett($item);
    } elseif (!$pdf) {
        $missing = 'offert-PDF saknas för ' . flow_offert_mall_etikett($item);
    }

    return [
        'files' => $files,
        'missing' => $missing,
        'template' => $textOk ? 1 : 0,
        'pdf' => $pdf ? 1 : 0,
    ];
}

function flow_offert_mall_render(string $body, string $hello, string $namn, string $company, string $key): string
{
    $hello = trim($hello) !== '' ? $hello : 'Hej,';
    $text = str_replace(['{{HELLO}}', '{{NAMN}}'], [$hello, $namn], str_replace("\r\n", "\n", $body));
    $rest = (string) preg_replace('/^(\{\{HELLO\}\}|Hej[^\n]*)\n+/u', '', $text, 1);
    $text = $hello . "\n\n" . ltrim($rest);
    if (!function_exists('flow_auto_quote_html')) {
        return nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
    }

    $html = flow_auto_quote_html($text, $company === 'branch' ? 'branch' : 'hq', [], false, ['hs_batteri' => $key === 'batteri_hq']);
    if (($key === 'sol_hq' || $key === 'sol_branch') && function_exists('flow_auto_sol_photos')) {
        [$html] = flow_auto_sol_photos($html, [], $company === 'branch' ? 'branch' : 'hq');
    }

    return $html;
}

/** Samma brev som utskicket, med cid-bilderna synliga i sidan. */
function flow_offert_mall_render_visning(string $body, string $hello, string $namn, string $company, string $key): string
{
    $html = flow_offert_mall_render($body, $hello, $namn, $company, $key);
    if (($key === 'sol_hq' || $key === 'sol_branch') && function_exists('flow_auto_sol_photos') && function_exists('flow_notiser_cid_till_data')) {
        [, $atts] = flow_auto_sol_photos($html, [], $company === 'branch' ? 'branch' : 'hq');
        $html = flow_notiser_cid_till_data($html, $atts);
    }
    $offer = str_starts_with($key, 'batteri') ? 'batteri' : (str_starts_with($key, 'laddbox') ? 'laddbox' : 'sol');

    return flow_offert_mall_exempel_html($html, $company, $offer, $key);
}

/** Exempelpersonen i förhandsvisningen. Samma person för alla mallar. */
function flow_offert_mall_exempel_person(string $company): array
{
    return [
        'first' => 'Anna',
        'hello' => 'Hej Anna,',
        'contact' => [
            'owners' => [[
                'name' => 'Anna Exempel',
                'email' => 'anna.exempel@example.test',
                'phone' => '070-1740605',
                'contact' => true,
            ]],
            'street' => 'Testgatan 1',
            'postal_code' => '12345',
            'city' => 'Exempelby',
        ],
    ];
}

/** Kontaktblocket som utskicket lägger sist, med exempelpersonen. */
function flow_offert_mall_exempel_html(string $html, string $company, string $offer, string $key): string
{
    if (!function_exists('flow_offer_customer_lines') || !function_exists('flow_offer_customer_html')) {
        return $html;
    }
    if (function_exists('flow_offer_customer_skipped') && flow_offer_customer_skipped($offer, $company, $key)) {
        return $html;
    }
    $lines = flow_offer_customer_lines(flow_offert_mall_exempel_person($company)['contact']);
    if ($lines === []) {
        return $html;
    }
    $suffix = flow_offer_customer_html($lines);
    if (!str_ends_with($html, $suffix)) {
        $html .= $suffix;
    }

    return $html;
}

/** Låst exempel under textrutan. Ingår inte i fältet som sparas. */
function flow_offert_mall_kundblock(string $company, string $offer, string $key): string
{
    if (!function_exists('flow_offer_customer_lines') || !function_exists('flow_offer_customer_html')) {
        return '';
    }
    if (function_exists('flow_offer_customer_skipped') && flow_offer_customer_skipped($offer, $company, $key)) {
        return '';
    }
    $lines = flow_offer_customer_lines(flow_offert_mall_exempel_person($company)['contact']);
    if ($lines === []) {
        return '';
    }

    return '<div class="mall-kund" aria-readonly="true"><p class="mall-kund-rubrik">Kunduppgifter (läggs till automatiskt)</p>'
        . flow_offer_customer_html($lines) . '</div>';
}

/** Förklaring bredvid mallen. Inga extra tecken i själva texten. */
function flow_offert_mall_forklaring(string $company, string $offer): string
{
    $bild = 'Teamfotot infogas från samma fil som utskicket.';
    if ($offer === 'sol' && $company === 'hq') {
        $bild = 'Medaljen och teamfotot infogas från samma filer som utskicket, inte som länkar.';
    } elseif ($offer === 'sol' && $company === 'branch') {
        $bild = 'Gruppbilden infogas från samma fil som utskicket, inte som en länk.';
    } elseif ($company === 'branch') {
        $bild = 'Filial har inget teamfoto.';
    }
    $html = '<p class="notis-audit">Förnamn: raden som börjar med Hej, eller tecknet {{HELLO}}, blir kundens förnamn. {{NAMN}} är förnamnet inne i texten. Saknas förnamn står det Hej, och tecknet skickas inte.</p>';
    $html .= '<p class="notis-audit">Kundens kontaktuppgifter läggs till sist från kontakten i ärendet: namn, adress, telefon och e-post. De skrivs inte in i mallen.</p>';
    $html .= '<p class="notis-audit">Mejlet börjar med hälsningen och sedan den här texten. Inget skrivs ovanför hälsningen, varken ett AI-svar eller en reservrad.</p>';
    $html .= '<p class="notis-audit">' . $bild . ' Ämnet och bilagorna under Offertmallar är det som går ut till kunden, och förhandsvisningen visar samma sak. Utan egna bilagor bifogas standard-PDF:en.</p>';
    $html .= '<p class="notis-audit">Förhandsvisningen är exempelpersonen Anna Exempel. Ett riktigt utskick använder kunden i ärendet.</p>';

    return $html;
}

/** @return array{namn:string,epost:string} */
function flow_offert_mall_avsandare(array $item): array
{
    $offer = (string) ($item['offer'] ?? '');
    $company = (string) ($item['company'] ?? '');
    $namn = function_exists('flow_auto_from_name') ? flow_auto_from_name($offer, $company) : '';
    if ($company === 'branch' && in_array($offer, ['batteri', 'laddbox'], true)) {
        $branchNamn = function_exists('flow_gp_catalog_sender_name') ? flow_gp_catalog_sender_name('branch') : flow_company_name('branch');

        return ['namn' => $namn !== '' ? $namn : $branchNamn, 'epost' => flow_company_sender_email('branch')];
    }
    // Samma brevlåda som utskicket. Bolagsinställningen visas bara när ansvarstabellen inte ger någon.
    $epost = function_exists('flow_quote_sender_for') ? flow_quote_sender_for($offer, $company !== '' ? $company : 'hq')['mailbox'] : '';
    if ($epost === '') {
        $epost = flow_company_quote_sender($offer);
    }

    return ['namn' => $namn, 'epost' => $epost];
}

function flow_offert_mall_skriv_text(string $id, string $kind, string $subject, string $body, string $actor): void
{
    $repo = flow_offert_mall_repo();
    if (!$repo instanceof FlowNotisRepository) {
        throw new RuntimeException('Kunde inte spara mallen.');
    }
    $repo->mallInsertText($id, $kind, $subject, $body, mb_substr($actor, 0, 191), date('Y-m-d H:i:s'));
    flow_offert_mall_glom();
}

/**
 * @return array{ok:bool,error:string,varning:bool}
 */
function flow_offert_mall_spara_text(string $id, string $subject, string $body, string $actor, bool $tvinga): array
{
    $item = flow_offert_mall_post($id);
    if ($item === null) {
        return ['ok' => false, 'error' => 'Okänd mall.', 'varning' => false];
    }
    $subject = trim(str_replace(["\r", "\n", "\0"], '', $subject));
    $body = trim(str_replace("\0", '', str_replace("\r\n", "\n", $body)));
    if ($subject === '') {
        return ['ok' => false, 'error' => 'Ämnet är tomt.', 'varning' => false];
    }
    if (mb_strlen($subject) > 180) {
        return ['ok' => false, 'error' => 'Ämnet är för långt.', 'varning' => false];
    }
    if ($body === '') {
        return ['ok' => false, 'error' => 'Texten är tom.', 'varning' => false];
    }
    if (strlen($body) > 50000) {
        return ['ok' => false, 'error' => 'Texten är för lång.', 'varning' => false];
    }
    $saknade = [];
    foreach (flow_offert_mall_krav($item) as $token) {
        if (!str_contains($subject . "\n" . $body, $token)) {
            $saknade[] = $token;
        }
    }
    if ($saknade !== [] && !$tvinga) {
        return [
            'ok' => false,
            'error' => 'Platshållaren ' . implode(', ', $saknade) . ' finns i standardtexten och saknas nu. Kryssa i rutan för att spara ändå.',
            'varning' => true,
        ];
    }
    try {
        flow_offert_mall_skriv_text($id, 'spara', $subject, $body, $actor);
    } catch (Throwable $e) {
        error_log('offert mall: ' . $e->getMessage());

        return ['ok' => false, 'error' => 'Kunde inte spara mallen.', 'varning' => false];
    }

    return ['ok' => true, 'error' => '', 'varning' => false];
}

/** @return array{ok:bool,error:string} */
function flow_offert_mall_aterstall(string $id, string $actor): array
{
    if (flow_offert_mall_post($id) === null) {
        return ['ok' => false, 'error' => 'Okänd mall.'];
    }
    if (flow_offert_mall_text_aktiv($id) === null) {
        return ['ok' => false, 'error' => 'Mallen är redan standard.'];
    }
    try {
        flow_offert_mall_skriv_text($id, 'standard', '', '', $actor);
        $post = flow_offert_mall_post($id);
        $nid = is_array($post) ? flow_offert_mall_notis_id($post) : '';
        if ($nid !== '' && function_exists('flow_notiser_glom_body')) {
            flow_notiser_glom_body($nid);
        }
    } catch (Throwable $e) {
        error_log('offert mall: ' . $e->getMessage());

        return ['ok' => false, 'error' => 'Kunde inte återställa mallen.'];
    }

    return ['ok' => true, 'error' => ''];
}

/** @return array{ok:bool,error:string} */
function flow_offert_mall_ater_version(string $id, int $rev, string $actor): array
{
    if (flow_offert_mall_post($id) === null || $rev <= 0) {
        return ['ok' => false, 'error' => 'Den versionen finns inte.'];
    }
    $repo = flow_offert_mall_repo();
    if (!$repo instanceof FlowNotisRepository) {
        return ['ok' => false, 'error' => 'Kunde inte återställa versionen.'];
    }
    $row = $repo->mallSavedText($rev, $id);
    if (!is_array($row) || (string) ($row['kind'] ?? '') !== 'spara') {
        return ['ok' => false, 'error' => 'Den versionen finns inte.'];
    }
    try {
        flow_offert_mall_skriv_text($id, 'spara', (string) $row['subject'], (string) $row['body'], $actor);
    } catch (Throwable $e) {
        error_log('offert mall: ' . $e->getMessage());

        return ['ok' => false, 'error' => 'Kunde inte återställa versionen.'];
    }

    return ['ok' => true, 'error' => ''];
}

function flow_offert_mall_typ(string $bytes): string
{
    if (str_starts_with($bytes, '%PDF-')) {
        return 'pdf';
    }
    if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
        return 'jpg';
    }
    if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
        return 'png';
    }

    return '';
}

function flow_offert_mall_visningsnamn(string $name, string $ext): string
{
    $name = basename(str_replace(["\0", '\\', '/'], '', flow_filnamn_utf8($name)));
    $name = (string) preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $name);
    $name = (string) preg_replace('/[^A-Za-z0-9ÅÄÖåäö ._()\-]+/u', '', $name);
    $name = trim($name, " .");
    if ($name === '') {
        $name = 'bilaga';
    }
    if (strlen($name) > 160) {
        $name = substr($name, 0, 160);
    }
    $suffix = match ($ext) {
        'jpg' => '.jpg',
        'png' => '.png',
        default => '.pdf',
    };

    return $name . $suffix;
}

/**
 * @return array{bytes:string,name:string,mime:string,ext:string}
 */
function flow_offert_mall_kolla_bytes(string $bytes, string $name): array
{
    if ($bytes === '') {
        throw new InvalidArgumentException('Filen är tom.');
    }
    if (strlen($bytes) > flow_offert_mall_max()) {
        throw new InvalidArgumentException('Filen är större än 8 MB.');
    }
    $ext = flow_offert_mall_typ($bytes);
    if ($ext === '') {
        throw new InvalidArgumentException('Bara PDF, JPG och PNG.');
    }
    $given = strtolower(pathinfo(basename(str_replace(["\0", '\\', '/'], '', $name)), PATHINFO_EXTENSION));
    if ($given === 'jpeg') {
        $given = 'jpg';
    }
    if ($given !== '' && $given !== $ext) {
        throw new InvalidArgumentException('Filtypen stämmer inte med innehållet.');
    }
    $mime = match ($ext) {
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        default => 'application/pdf',
    };

    return [
        'bytes' => $bytes,
        'name' => flow_offert_mall_visningsnamn($name, $ext),
        'mime' => $mime,
        'ext' => $ext,
    ];
}

/**
 * @param array<string,mixed> $file
 * @return array{bytes:string,name:string,mime:string,ext:string}
 */
function flow_offert_mall_las_bilaga(array $file): array
{
    if (in_array(PHP_SAPI, ['cli', 'phpdbg'], true) && isset($GLOBALS['_FLOW_MALL_UPLOAD']) && is_array($GLOBALS['_FLOW_MALL_UPLOAD'])) {
        $hook = $GLOBALS['_FLOW_MALL_UPLOAD'];
        unset($GLOBALS['_FLOW_MALL_UPLOAD']);

        return flow_offert_mall_kolla_bytes((string) ($hook['bytes'] ?? ''), (string) ($hook['name'] ?? ''));
    }
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        throw new InvalidArgumentException('Välj en fil.');
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('Filen är större än 8 MB.');
    }
    if ($err !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Filen kunde inte läsas.');
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size > flow_offert_mall_max()) {
        throw new InvalidArgumentException('Filen är större än 8 MB.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Filen kunde inte läsas.');
    }

    return flow_offert_mall_kolla_bytes((string) file_get_contents($tmp), (string) ($file['name'] ?? ''));
}

function flow_offert_mall_fil_bytes(int $filId, string $mallId): string
{
    if ($filId <= 0) {
        return '';
    }
    flow_offert_mall_varma();
    $row = null;
    foreach ($GLOBALS['_FLOW_MALL_FIL'][$mallId] ?? [] as $one) {
        if (is_array($one) && (int) ($one['id'] ?? 0) === $filId) {
            $row = $one;
            break;
        }
    }
    if ($row === null) {
        return '';
    }
    $repo = flow_offert_mall_repo();
    if (!$repo instanceof FlowNotisRepository) {
        return '';
    }

    return $repo->mallFileBytes($filId, $mallId);
}

/**
 * Diagnosrad i felloggen när en mallfil inte kan sparas. Aldrig filinnehåll, aldrig värden från SQL.
 *
 * @param array{bytes:string,name:string,mime:string,ext:string} $ok
 */
function flow_offert_mall_logg_filfel(string $gren, string $id, array $ok, string $roll, string $byt, ?Throwable $e = null): void
{
    try {
        if (!function_exists('flow_log_app_error')) {
            return;
        }
        $bytKey = $byt === 'std:pdf' ? 'std:pdf' : (preg_match('/\Aup:\d+\z/', $byt) === 1 ? $byt : '');
        $msg = 'offert_mall fil: ' . $gren
            . ' mall=' . $id
            . ' roll=' . $roll
            . ' byt=' . $bytKey
            . ' bytes=' . strlen($ok['bytes'])
            . ' mime=' . preg_replace('/[^A-Za-z0-9.+\/-]/', '', (string) $ok['mime'])
            . ' ext=' . preg_replace('/[^A-Za-z0-9]/', '', (string) $ok['ext']);
        if ($e !== null) {
            $msg .= ' klass=' . get_class($e);
            if ($e instanceof PDOException) {
                $info = is_array($e->errorInfo ?? null) ? $e->errorInfo : [];
                $msg .= ' sqlstate=' . (string) ($info[0] ?? $e->getCode()) . ' kod=' . (string) ($info[1] ?? '');
            }
            $text = (string) $e->getMessage();
            $text = (string) preg_replace('/\s+/', ' ', $text);
            // Texten före eventuella värden (MySQL-fel har normalt inga).
            $msg .= ' fel=' . mb_substr($text, 0, 300);
        }
        flow_log_app_error('offert_mall', $msg);
    } catch (Throwable $ignored) {
    }
}

/**
 * @param array{bytes:string,name:string,mime:string,ext:string} $ok
 * @return array{ok:bool,error:string}
 */
function flow_offert_mall_lagg_till(string $id, array $ok, string $actor, string $roll, string $byt): array
{
    $item = flow_offert_mall_post($id);
    if ($item === null) {
        return ['ok' => false, 'error' => 'Okänd mall.'];
    }
    $roll = $roll === 'team' ? 'team' : 'bilaga';
    if ($roll === 'team' && $ok['ext'] === 'pdf') {
        $roll = 'bilaga';
    }
    $eff = flow_offert_mall_effektiva($id);
    if ($ok['ext'] === 'pdf' && $byt === 'std:pdf') {
        $roll = 'std';
    } elseif ($ok['ext'] === 'pdf' && str_starts_with($byt, 'up:')) {
        $prevId = (int) substr($byt, 3);
        foreach ($eff['aktiva'] as $prev) {
            if ((int) ($prev['id'] ?? 0) === $prevId && (string) ($prev['roll'] ?? '') === 'std') {
                $roll = 'std';
            }
        }
        if ($roll !== 'std') {
            foreach ($eff['vilande'] as $prev) {
                if ((int) ($prev['id'] ?? 0) === $prevId && (string) ($prev['roll'] ?? '') === 'std') {
                    $roll = 'std';
                }
            }
        }
    }
    if ($byt === '' && count($eff['aktiva']) >= 8) {
        return ['ok' => false, 'error' => 'Högst 8 filer per mall.'];
    }
    $repo = flow_offert_mall_repo();
    if (!$repo instanceof FlowNotisRepository) {
        flow_offert_mall_logg_filfel('repo saknas', $id, $ok, $roll, $byt);

        return ['ok' => false, 'error' => 'Kunde inte spara filen.'];
    }
    try {
        $repo->mallInsertFile(
            $id,
            $ok['name'],
            $ok['mime'],
            strlen($ok['bytes']),
            '',
            $ok['bytes'],
            $roll,
            mb_substr($actor, 0, 191),
            date('Y-m-d H:i:s')
        );
        if (str_starts_with($byt, 'std:')) {
            flow_offert_mall_dolj($id, $byt, $actor);
        } elseif (str_starts_with($byt, 'up:')) {
            flow_offert_mall_stang_fil($id, (int) substr($byt, 3), $actor);
        }
    } catch (Throwable $e) {
        error_log('offert mall: ' . $e->getMessage());
        flow_offert_mall_logg_filfel('undantag', $id, $ok, $roll, $byt, $e);

        return ['ok' => false, 'error' => 'Kunde inte spara filen.'];
    }
    flow_offert_mall_glom();

    return ['ok' => true, 'error' => ''];
}

/** @return array{ok:bool,error:string} */
function flow_offert_mall_dolj(string $id, string $nyckel, string $actor): array
{
    if (flow_offert_mall_post($id) === null || !in_array($nyckel, ['std:pdf', 'std:team'], true)) {
        return ['ok' => false, 'error' => 'Den filen kan inte tas bort.'];
    }
    $repo = flow_offert_mall_repo();
    if (!$repo instanceof FlowNotisRepository) {
        return ['ok' => false, 'error' => 'Kunde inte spara ändringen.'];
    }
    $repo->mallInsertHide($id, $nyckel, 1, mb_substr($actor, 0, 191), date('Y-m-d H:i:s'));
    flow_offert_mall_glom();

    return ['ok' => true, 'error' => ''];
}

/** @return array{ok:bool,error:string} */
function flow_offert_mall_visa_standard(string $id, string $nyckel, string $actor): array
{
    if (flow_offert_mall_post($id) === null || !in_array($nyckel, ['std:pdf', 'std:team'], true)) {
        return ['ok' => false, 'error' => 'Den filen finns inte.'];
    }
    $repo = flow_offert_mall_repo();
    if (!$repo instanceof FlowNotisRepository) {
        return ['ok' => false, 'error' => 'Kunde inte spara ändringen.'];
    }
    $repo->mallInsertHide($id, $nyckel, 0, mb_substr($actor, 0, 191), date('Y-m-d H:i:s'));
    flow_offert_mall_glom();

    return ['ok' => true, 'error' => ''];
}

/** @return array{ok:bool,error:string} */
function flow_offert_mall_stang_fil(string $id, int $filId, string $actor): array
{
    if (flow_offert_mall_post($id) === null || $filId <= 0) {
        return ['ok' => false, 'error' => 'Den filen finns inte.'];
    }
    $repo = flow_offert_mall_repo();
    if (!$repo instanceof FlowNotisRepository) {
        return ['ok' => false, 'error' => 'Kunde inte spara ändringen.'];
    }
    $changed = $repo->mallDeactivateFile($id, $filId, mb_substr($actor, 0, 191), date('Y-m-d H:i:s'));
    flow_offert_mall_glom();
    if ($changed < 1) {
        return ['ok' => false, 'error' => 'Den filen finns inte.'];
    }

    return ['ok' => true, 'error' => ''];
}

/** @return array{ok:bool,error:string} */
function flow_offert_mall_oppna_fil(string $id, int $filId, string $actor): array
{
    unset($actor);
    if (flow_offert_mall_post($id) === null || $filId <= 0) {
        return ['ok' => false, 'error' => 'Den filen finns inte.'];
    }
    $eff = flow_offert_mall_effektiva($id);
    if (count($eff['aktiva']) >= 8) {
        return ['ok' => false, 'error' => 'Högst 8 filer per mall.'];
    }
    $repo = flow_offert_mall_repo();
    if (!$repo instanceof FlowNotisRepository) {
        return ['ok' => false, 'error' => 'Kunde inte spara ändringen.'];
    }
    $changed = $repo->mallReactivateFile($id, $filId);
    flow_offert_mall_glom();
    if ($changed < 1) {
        return ['ok' => false, 'error' => 'Den filen finns inte.'];
    }

    return ['ok' => true, 'error' => ''];
}

function flow_offert_mall_skicka_fil(string $token): never
{
    if (!function_exists('flow_offert_utskick_allowed') || !flow_offert_utskick_allowed()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        echo 'Bara admin.';
        exit;
    }
    $bytes = '';
    $name = '';
    $mime = '';
    if (preg_match('/^s-([a-z_]+)-(pdf|team)$/', $token, $m) === 1) {
        $item = flow_offert_mall_post($m[1]);
        if ($item !== null && $m[2] === 'pdf') {
            $pdf = flow_offert_mall_standard_pdf_bytes((string) $item['key']);
            $bytes = $pdf['bytes'];
            $name = $pdf['name'];
            $mime = 'application/pdf';
        } elseif ($item !== null) {
            $team = flow_offert_mall_team($item);
            if ($team !== null && is_file($team['path'])) {
                $raw = file_get_contents($team['path']);
                $bytes = is_string($raw) ? $raw : '';
                $name = $team['namn'];
                $mime = 'image/jpeg';
            }
        }
    } elseif (preg_match('/^u-([0-9]+)$/', $token, $m) === 1) {
        $filId = (int) $m[1];
        flow_offert_mall_varma();
        foreach ($GLOBALS['_FLOW_MALL_FIL'] ?? [] as $mallId => $rows) {
            if (!is_string($mallId) || flow_offert_mall_post($mallId) === null) {
                continue;
            }
            foreach ($rows as $row) {
                if (!is_array($row) || (int) ($row['id'] ?? 0) !== $filId) {
                    continue;
                }
                $bytes = flow_offert_mall_fil_bytes($filId, $mallId);
                $name = flow_filnamn_utf8((string) ($row['filename'] ?? ''));
                $mime = (string) ($row['mime'] ?? '');
                break 2;
            }
        }
    }
    if ($bytes === '' || $name === '' || !in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo 'Filen finns inte.';
        exit;
    }
    $ascii = (string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
    if ($ascii === '' || $ascii === '_') {
        $ascii = 'bilaga';
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) strlen($bytes));
    header('Content-Disposition: inline; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex');
    echo $bytes;
    exit;
}
