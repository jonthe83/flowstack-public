<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, offertens tillgångar: PDF:er, teambilder och mallens text/HTML.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_auto_pdf_path(string $key): string
{
    return flow_inkorg_dir() . '/offert/' . preg_replace('/[^a-z_]/', '', $key) . '.pdf';
}

/**
 * Offert-PDF i repot. Batteri: SigenStor NEO. Huvudkontor-sol: solofferten.pdf.
 * Uppladdningar under data/inkorg/offert används inte för de här nycklarna.
 */
function flow_auto_bundled_pdf(string $key): string
{
    unset($key);
    // No bundled customer PDFs in open-source edition; upload your own attachments via settings.
    return '';
}

/** Filen ett offertutskick bifogar. Batteri är NEO-PDF:en. Huvudkontor-sol är solofferten.pdf när avsändaren är Jonathan L. */
function flow_auto_quote_pdf_file(string $key): string
{
    if ($key === 'batteri_hq' || $key === 'batteri_branch') {
        return flow_auto_bundled_pdf($key);
    }
    if ($key === 'sol_hq' && flow_auto_sol_hq_repo_pdf()) {
        return flow_auto_bundled_pdf($key);
    }
    return flow_auto_pdf_path($key);
}

/** Hook: laddar upp en offert-PDF för en mall (base64). */
function flow_auto_team_image_path(string $company): string
{
    return flow_inkorg_dir() . '/offert/team-' . ($company === 'branch' ? 'branch' : 'hq') . '.jpg';
}

/** Filial har ingen teambild. En saknad eller tom fil ska inte bli en trasig img. */
function flow_auto_team_image_ok(string $company): bool
{
    if ($company === 'branch') {
        return false;
    }
    $path = flow_auto_team_image_path($company);
    if ($path === '' || !is_file($path)) {
        return false;
    }
    $size = filesize($path);
    return $size !== false && $size > 0;
}

/**
 * Samma JPEG som batteri och elbilsladdare: flow_auto_team_image_path('hq').
 * 400 px och cid:team. Läggs sist i Huvudkontor-sol. Saknas filen, eller är den inte en JPEG, ritas ingen bild.
 */
function flow_auto_sol_hq_team_tag(): string
{
    return '<img src="cid:team" alt="Teamet på ' . flow_company_name('hq') . '" width="400" style="width:400px;max-width:100%;height:auto;border:0;">';
}

function flow_auto_sol_hq_team_bytes(): string
{
    if (!flow_auto_team_image_ok('hq')) {
        return '';
    }
    $bytes = (string) file_get_contents(flow_auto_team_image_path('hq'));
    if (!str_starts_with($bytes, "\xFF\xD8\xFF")) {
        return '';
    }

    return $bytes;
}

function flow_auto_sol_hq_has_team_cid(string $html): bool
{
    return preg_match('/src="cid:team"(?![A-Za-z0-9._-])/u', $html) === 1;
}

function flow_auto_sol_hq_team_html(string $html): string
{
    if ($html === '' || flow_auto_sol_hq_has_team_cid($html) || flow_auto_sol_hq_team_bytes() === '') {
        return $html;
    }
    $open = '<div style="font-family:inherit; font-size:inherit; color:inherit">';

    return $html . $open . '<br></div>' . $open . flow_auto_sol_hq_team_tag() . '</div>';
}

/**
 * @param list<array<string, mixed>> $atts
 * @return list<array<string, mixed>>
 */
function flow_auto_sol_hq_team_atts(array $atts): array
{
    foreach ($atts as $att) {
        if (!is_array($att)) {
            continue;
        }
        if ((string) ($att['content_id'] ?? '') === 'team' || (string) ($att['filename'] ?? '') === 'team.jpg') {
            return $atts;
        }
    }
    $bytes = flow_auto_sol_hq_team_bytes();
    if ($bytes === '') {
        return $atts;
    }
    $atts[] = [
        'filename' => 'team.jpg',
        'content_type' => 'image/jpeg',
        'content' => $bytes,
        'content_id' => 'team',
        'ref' => ['kind' => 'sol_hq_team'],
    ];

    return $atts;
}

/** @param list<array<string, mixed>> $atts @return array{0:string,1:list<array<string, mixed>>} */
function flow_auto_sol_hq_photos(string $html, array $atts): array
{
    return flow_auto_sol_photos($html, $atts, 'hq');
}

function flow_auto_sol_team_bytes(string $company): string
{
    if ($company === 'hq') {
        return flow_auto_sol_hq_team_bytes();
    }
    if ($company !== 'branch') {
        return '';
    }
    $paths = [];
    if (function_exists('flow_auto_team_image_path')) {
        $paths[] = flow_auto_team_image_path('branch');
    }
    if (defined('FLOW_ROOT')) {
        $paths[] = FLOW_ROOT . '/assets/offert/team-branch.jpg';
    }
    foreach ($paths as $path) {
        if ($path === '' || !is_file($path) || (int) filesize($path) <= 0) {
            continue;
        }
        $bytes = (string) file_get_contents($path);
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return $bytes;
        }
    }

    return '';
}

function flow_auto_sol_team_tag(string $company): string
{
    if ($company === 'hq') {
        return flow_auto_sol_hq_team_tag();
    }
    $alt = function_exists('flow_company_name') ? flow_company_name($company) : 'Filialbolaget';

    return '<img src="cid:team" alt="Teamet på ' . htmlspecialchars($alt, ENT_QUOTES, 'UTF-8') . '" width="400" style="width:400px;max-width:100%;height:auto;border:0;">';
}

function flow_auto_sol_team_html(string $html, string $company): string
{
    if ($company === 'hq') {
        return flow_auto_sol_hq_team_html($html);
    }
    if ($html === '' || flow_auto_sol_hq_has_team_cid($html) || flow_auto_sol_team_bytes($company) === '') {
        return $html;
    }
    $open = '<div style="font-family:inherit; font-size:inherit; color:inherit">';

    return $html . $open . '<br></div>' . $open . flow_auto_sol_team_tag($company) . '</div>';
}

function flow_auto_sol_team_atts(array $atts, string $company): array
{
    if ($company === 'hq') {
        return flow_auto_sol_hq_team_atts($atts);
    }
    foreach ($atts as $att) {
        if (!is_array($att)) {
            continue;
        }
        if ((string) ($att['content_id'] ?? '') === 'team' || (string) ($att['filename'] ?? '') === 'team.jpg') {
            return $atts;
        }
    }
    $bytes = flow_auto_sol_team_bytes($company);
    if ($bytes === '') {
        return $atts;
    }
    $atts[] = [
        'filename' => 'team.jpg',
        'content_type' => 'image/jpeg',
        'content' => $bytes,
        'content_id' => 'team',
        'ref' => ['kind' => 'sol_branch_team'],
    ];

    return $atts;
}

/** Samma gruppbild i förhandsvisning och utskick, per bolag. */
function flow_auto_sol_photos(string $html, array $atts, string $company = 'hq'): array
{
    $company = $company === 'branch' ? 'branch' : 'hq';

    return [flow_auto_sol_team_html($html, $company), flow_auto_sol_team_atts($atts, $company)];
}

/** «laddbox» heter Elbilsladdare, modellen heter Charge Up (Sam/Einstein 2026-10-15). */
function flow_auto_text_fix(string $t): string
{
    // Kundens textfix (krok templates, till exempel Elbilsladdare/Easee Charge Up). Utan krok lämnas texten orörd.
    $fix = flow_ext_template('auto_text_fix');

    return is_callable($fix) ? (string) $fix($t) : $t;
}

/**
 * Avsändarnamn: person + bolag («Elin, Demo Energi Huvudkontor», «Kim, Demo Energi Filial»). Filial läser matrisen.
 * Huvudkontor: samma person som brevlådan (flow_quote_sender_for). Signaturens namn bara när produkten saknar avsändare.
 */
function flow_auto_from_name(string $offer, string $company): string
{
    if ($company === 'branch' && function_exists('flow_auto_branch_signer')) {
        $who = flow_auto_branch_signer($offer);

        return $who === '' ? '' : $who . ', ' . flow_company_name('branch');
    }
    $who = function_exists('flow_quote_sender_for') ? flow_quote_sender_for($offer, 'hq')['name'] : '';
    if ($who === '') {
        return '';
    }

    return $who . ', ' . flow_company_name('hq');
}

/**
 * Offerttext → HTML som de tidigare utskicken: luft mellan stycken, enkel radbrytning i signaturen,
 * teambild (cid) under bolagsnamnet. Kundens namn och e-post läggs inte efter signaturen.
 * hs_batteri (bara batteri_hq): samma brödtext, men teambilden är 280 px med cid team-hq-energi.jpg,
 * och styckena från «Vi är bästa installatören…» till och med «Batterier >20 kWh…» är grå kursiv (#808080).
 */
function flow_auto_quote_html(string $text, string $company, array $msg, bool $withImage, array $opts = []): string
{
    $hs = !empty($opts['hs_batteri']);
    if ($withImage && !flow_auto_team_image_ok($company)) {
        $withImage = false;
    }
    $esc = fn(string $x) => htmlspecialchars($x, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $link = fn(string $x) => (string) preg_replace('~(https?://[^\s<]+)~u', '<a href="$1">$1</a>', $esc($x));
    $div = function (string $inner, bool $muted = false): string {
        $style = $muted
            ? 'font-family:inherit; font-size:inherit; color:#808080; font-style:italic'
            : 'font-family:inherit; font-size:inherit; color:inherit';
        return '<div style="' . $style . '">' . $inner . '</div>';
    };
    $paras = preg_split("/\n{2,}/", trim(str_replace("\r\n", "\n", $text))) ?: [];
    [$muteFrom, $muteTo] = flow_auto_batteri_muted_range($hs ? $paras : []);
    $imgW = $hs ? 280 : 400;
    $cid = $hs ? 'team-hq-energi.jpg' : 'team';
    $place = $company === 'branch' ? 'Filial' : 'Huvudkontor';
    $img = '<img src="cid:' . $cid . '" alt="Teamet på ' . $place . ' Energi" width="' . $imgW . '" style="width:' . $imgW . 'px;max-width:100%;height:auto;border:0;">';
    $out = [];
    $imgDone = false;
    foreach ($paras as $i => $para) {
        $lines = explode("\n", $para);
        $muted = $muteFrom !== null && $i >= $muteFrom && $i <= $muteTo;
        $out[] = $div(implode('<br>', array_map($link, $lines)), $muted);
        foreach ($lines as $ln) {
            if (!$imgDone && $withImage && preg_match('/^(Huvudkontor|Filial) Energi( AB)?$/u', trim($ln))) {
                $out[] = $div($img);
                $imgDone = true;
            }
        }
        $out[] = $div('<br>');
    }
    if ($withImage && !$imgDone) {
        $fallbackAlt = $hs ? 'Teamet på ' . $place . ' Energi' : 'Teamet';
        $fallback = '<img src="cid:' . $cid . '" alt="' . $fallbackAlt . '" width="' . $imgW . '" style="width:' . $imgW . 'px;max-width:100%;height:auto;border:0;">';
        $out[] = $div($fallback);
        $out[] = $div('<br>');
    }
    return implode('', $out);
}

/**
 * Index för de fyra grå kursiva styckena i Huvudkontor-batteriofferten.
 * @param list<string> $paras
 * @return array{0: ?int, 1: ?int}
 */
function flow_auto_batteri_muted_range(array $paras): array
{
    $from = null;
    $to = null;
    foreach ($paras as $i => $para) {
        $t = ltrim((string) $para);
        if ($from === null && str_starts_with($t, 'Vi är bästa installatören')) {
            $from = $i;
        }
        if (preg_match('/^Batterier\s*>\s*20\s*kWh/u', $t) === 1) {
            $to = $i;
        }
    }
    if ($from === null || $to === null || $from > $to) {
        return [null, null];
    }
    return [$from, $to];
}

/** Namn, adress, telefon och e-post ur ett batterilead. Läggs inte i offertmejlet. */
function flow_auto_batteri_customer_lines(array $msg): array
{
    if (function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_offert_kundblock') && trim((string) ($msg['contact_id'] ?? '')) !== '') {
        $block = flow_offert_kundblock($msg);
        $foot = [];
        foreach (['name', 'display', 'phone', 'email'] as $key) {
            $value = trim((string) ($block[$key] ?? ''));
            if ($key === 'display' && $value === '') {
                $value = trim((string) ($block['street'] ?? ''));
            }
            if ($value !== '') {
                $foot[] = $value;
            }
        }

        return $foot;
    }
    $party = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $foot = [];
    foreach (['name', 'address', 'phone', 'email'] as $k) {
        $v = trim((string) ($party[$k] ?? ''));
        if ($v !== '') {
            $foot[] = $v;
        }
    }
    return $foot;
}

function flow_auto_pdf_save(array $in): array
{
    $key = (string) ($in['key'] ?? '');
    if (in_array($key, ['team_hq', 'team_branch'], true)) {
        $bytes = base64_decode((string) ($in['data'] ?? ''), true);
        if ($bytes === false || !str_starts_with($bytes, "\xFF\xD8")) {
            return ['ok' => false, 'error' => 'inte en JPEG'];
        }
        $p = flow_auto_team_image_path(substr($key, 5));
        @mkdir(dirname($p), 0775, true);
        file_put_contents($p, $bytes, LOCK_EX);
        return ['ok' => true, 'key' => $key, 'bytes' => strlen($bytes)];
    }
    if (!array_key_exists($key, flow_auto_quote_seed())) {
        return ['ok' => false, 'error' => 'okänd mall'];
    }
    $bytes = base64_decode((string) ($in['data'] ?? ''), true);
    if ($bytes === false || !str_starts_with($bytes, '%PDF')) {
        return ['ok' => false, 'error' => 'inte en PDF'];
    }
    $p = flow_auto_pdf_path($key);
    @mkdir(dirname($p), 0775, true);
    file_put_contents($p, $bytes, LOCK_EX);
    return ['ok' => true, 'key' => $key, 'bytes' => strlen($bytes), 'name' => (string) ($in['name'] ?? '')];
}

function flow_auto_pdf_name(string $key): string
{
    $custom = flow_ext_template('offert_pdf_namn');
    if (is_array($custom) && isset($custom[$key]) && is_string($custom[$key])) {
        return $custom[$key];
    }
    return match ($key) {
        'batteri_hq' => 'Batteri-offert.pdf',
        'batteri_branch' => 'Filial-Batteri-offert.pdf',
        'sol_branch' => 'Filial-Solceller-offert.pdf',
        'sol_hq' => 'Offert-exempel.pdf',
        default => 'Solceller-offert.pdf',
    };
}

/** Kända serverfiler för offert-PDF och teambilder. Inga andra sökvägar. */
function flow_auto_asset_keys(): array
{
    return array_merge(array_keys(flow_auto_quote_seed()), ['team_hq', 'team_branch']);
}

function flow_auto_asset_file(string $key): string
{
    if ($key === 'team_hq' || $key === 'team_branch') {
        return flow_auto_team_image_path(substr($key, 5));
    }
    if ($key === 'sol_hq') {
        return flow_auto_quote_pdf_file($key);
    }
    return flow_auto_pdf_path($key);
}

/**
 * Hook inbox.asset_hash. Samma token som inbox.gp_probe. Bara läsning.
 * Returnerar sha256 och antal byte för offert-PDF:er och teambilder. Aldrig filinnehållet.
 */
function flow_auto_asset_hash(array $in): array
{
    $known = flow_auto_asset_keys();
    $want = $known;
    if (array_key_exists('keys', $in)) {
        if (!is_array($in['keys'])) {
            return ['ok' => false, 'error' => 'okänd tillgång'];
        }
        $want = [];
        foreach ($in['keys'] as $key) {
            if (!is_string($key) || !in_array($key, $known, true)) {
                return ['ok' => false, 'error' => 'okänd tillgång'];
            }
            $want[] = $key;
        }
    } elseif (array_key_exists('key', $in) && $in['key'] !== '' && $in['key'] !== null) {
        $key = $in['key'];
        if (!is_string($key) || !in_array($key, $known, true)) {
            return ['ok' => false, 'error' => 'okänd tillgång'];
        }
        $want = [$key];
    }
    $assets = [];
    foreach ($want as $key) {
        $path = flow_auto_asset_file($key);
        if (!is_file($path)) {
            $assets[$key] = ['sha256' => null, 'bytes' => 0];
            continue;
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            $assets[$key] = ['sha256' => null, 'bytes' => 0];
            continue;
        }
        $assets[$key] = ['sha256' => hash('sha256', $raw), 'bytes' => strlen($raw)];
    }
    return ['ok' => true, 'assets' => $assets];
}

/**
 * sha256 för assets/offert/solofferten.pdf.
 * Filen bifogas när Huvudkontor-sol skickas från Jonathan L.
 * En annan avsändare lämnar data- och Notis-PDF:en orörd.
 * Ny exakt PDF: byt bara den filen och den här retursträngen. Ingen annan sökväg.
 * Den föregående filen ligger i flow_auto_sol_hq_pdf_retired() och ska inte bifogas.
 */
function flow_auto_sol_hq_pdf_sha256(): string
{
    return '11a33172952d00a73c546fce8231136e11c8ad171aeab57606337c1f38c49d8e';
}

/** Tidigare solofferten.pdf. De byten är inte den gällande offerten. */
function flow_auto_sol_hq_pdf_retired(): array
{
    return [
        '92d9cef223239f529d70558b1ce234c4c0e38d66c73394dbb58c3b1be50edaff',
        '529780928edbf3ca6107c8b5cf00427a7731b9f86d1fa0d0d2c507fe6c948fd5',
        '8578059663169b41b57df926b99305a55ada192142fc704852ba6c071b72ed31',
    ];
}

/** Sant när Huvudkontor-sol skickas från Jonathan L. Annan ansvarig avsändare får inte repo-PDF:en. */
function flow_auto_sol_hq_repo_pdf(): bool
{
    if (function_exists('flow_notiser_sol_hq_repo_pdf')) {
        return flow_notiser_sol_hq_repo_pdf();
    }
    $email = function_exists('flow_gp_owner_email') ? flow_gp_owner_email('sol', 'hq') : '';
    if ($email === '' && function_exists('flow_quote_sender_email')) {
        $email = flow_quote_sender_email('sol', 'hq', '');
    }

    $senderId = (string) flow_inkorg_kundregler('sol_pdf_sender_id');
    $jonathan = $senderId !== '' && function_exists('flow_people') ? array_values(array_filter(flow_people(), static fn (array $p): bool => ($p['id'] ?? '') === $senderId))[0]['email'] ?? '' : '';

    return $jonathan !== '' && mb_strtolower(trim($email)) === mb_strtolower((string) $jonathan);
}
