<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/shield.php';
flow_deny_if_direct(__FILE__);

define('FULLMAKT_ROOT', dirname(__DIR__));

function fullmakt_data_dir(): string
{
    $env = getenv('FULLMAKT_DATA');
    if (is_string($env) && $env !== '') {
        return rtrim(str_replace('\\', '/', $env), '/');
    }
    $cfg = flow_config_path('fullmakt_dir');
    if ($cfg !== '') {
        return str_replace('\\', '/', $cfg);
    }
    $webRoot = dirname(FULLMAKT_ROOT);
    $outsideParent = flow_privat_dir_or($webRoot);
    $outside = $outsideParent . '/fullmakt';
    if (is_dir($outside) || (is_dir($outsideParent) && is_writable($outsideParent))) {
        return str_replace('\\', '/', $outside);
    }
    return str_replace('\\', '/', $webRoot . '/data/.private/fullmakt');
}

define('FULLMAKT_DATA', fullmakt_data_dir());
define('FULLMAKT_PENDING', FULLMAKT_DATA . '/pending');
define('FULLMAKT_SIGNED', FULLMAKT_DATA . '/signed');
define('FULLMAKT_TMP', FULLMAKT_DATA . '/tmp');
define('FULLMAKT_ORIGINALS', FULLMAKT_DATA . '/originals');

/**
 * Neutralt installatörsblock: kundens egna värden kommer ur bolagskatalogen (config/SQL `companies`) och, för en kund med
 * kundkod, ur kroken esign → fullmakt_brand (`installer`, `installer_legacy`). Flows värden ligger i kunder/flow/esign_hooks.php.
 */
const FULLMAKT_INSTALLER = [
    'foretag' => '',
    'orgnr' => '',
    'namn' => '',
    'telefon' => '',
    'adress' => '',
    'epost' => '',
    'postnummer' => '',
    'ort' => '',
];

const FULLMAKT_TYPER = [
    'privatperson' => 'Privatperson',
    'enskild' => 'Enskild firma',
    'foretag' => 'Företag med organisationsnummer',
];

const FULLMAKT_DOC_TYPES = ['ellevio', 'overlay', 'foranmalan', 'branch_alp', 'seom'];


const FULLMAKT_COPY = [
    'ellevio' => [
        'title' => 'Fullmakt till Ellevio',
        'lead' => 'Du ger {foretag} rätt att anmäla din produktionsanläggning till Ellevio. Kontrollera uppgifterna och signera.',
        'button' => 'Signera fullmakt',
        'invite_subject' => 'Fullmakt till Ellevio — signera',
        'invite_body' => "Hej {namn}, för att vi ska kunna anmäla solcellerna till Ellevio behöver du signera fullmakten.\n\nDu måste fylla i anläggnings-id. Det står på elmätaren och på elfakturan.\nDen som signerar måste vara samma person som står på elfakturan.\nI dokumentet kan du välja vem som signerar.\nLänk: {url}\n",
        'tack_lead' => 'Dokumentet är signerat. Vi anmäler produktionsanläggningen till Ellevio.',
    ],
    'overlay' => [
        'title' => 'Signera dokument',
        'lead' => 'Kontrollera dokumentet och signera på den prickade linjen.',
        'button' => 'Signera',
        'invite_subject' => 'Dokument att signera',
        'invite_body' => "Hej {namn}, kan du signera dokumentet? Länk: {url}\n",
        'tack_lead' => 'Dokumentet är signerat. Du kan stänga den här sidan.',
    ],
    'branch_alp' => [
        'title' => 'Signera ALP-blankett',
        'lead' => 'Kontrollera uppgifterna, fyll i det som saknas och signera. Din underskrift hamnar som innehavarens namnteckning i anmälan.',
        'button' => 'Signera ALP',
        'invite_subject' => 'ALP-blankett att signera',
        'invite_body' => "Hej {namn}, för anslutning av din solcellsanläggning behöver du signera ALP-blanketten.\n\nDu fyller i mätarsäkring, paneleffekt och var elkopplaren sitter innan du signerar.\nLänk: {url}\n",
        'tack_lead' => 'Blanketten är signerad. Tack!',
    ],
    'seom' => [
        'title' => 'Signera föranmälan till Sollentuna Elnät',
        'lead' => 'Kontrollera blanketten och signera. Din underskrift hamnar i rutan Kundens underskrift på föranmälan och installationsmedgivandet.',
        'button' => 'Signera',
        'invite_subject' => 'Föranmälan till Sollentuna Elnät att signera',
        'invite_body' => "Hej {namn}, för anslutning av din anläggning behöver du signera föranmälan till Sollentuna Elnät.\n\nKontrollera uppgifterna i blanketten innan du signerar.\nLänk: {url}\n",
        'tack_lead' => 'Blanketten är signerad. Tack!',
    ],
    'foranmalan' => [
        'title' => 'Signera föranmälan',
        'lead' => 'Läs hela föranmälan, inklusive bilagan. Installatörens signatur ligger redan i vänster Namnteckning. Din signatur hamnar i höger Namnteckning, och en signeringssida läggs sist.',
        'button' => 'Signera föranmälan',
        'invite_subject' => 'Föranmälan att signera',
        'invite_body' => "Hej {namn}, föranmälan behöver din signatur. Länk: {url}\n",
        'tack_lead' => 'Föranmälan är signerad. Du kan stänga den här sidan.',
    ],
];

/**
 * Kundens varumärkeskrok (kroken `esign`, delen `fullmakt_brand`), eller null: kicker_companies (bolags-id i rubriken),
 * installer_company (bolaget som är fullmaktshavare och avsändare), text_names ({platshållare} => bolags-id i texten),
 * demo_names (id => namn när appen inte går att ladda), installer och installer_legacy (fält => värde).
 * Kund utan krok är neutral: kundens egna bolag, aldrig någon annans.
 *
 * @return array<string, mixed>|null
 */
function fullmakt_brand_ext(bool $boot = true): ?array
{
    if ($boot && (!function_exists('flow_ext') || !function_exists('flow_company_name'))) {
        // index.php/tack.php laddar bara den här filen; mailer.php äger fullmakt_mail_boot().
        require_once __DIR__ . '/mailer.php';
        fullmakt_mail_boot();
    }
    $hooks = function_exists('flow_ext') && function_exists('flow_company_name') ? flow_ext('esign') : null;
    $fn = is_array($hooks) ? ($hooks['fullmakt_brand'] ?? null) : null;
    $brand = is_callable($fn) ? $fn() : null;

    return is_array($brand) ? $brand : null;
}

/**
 * Bolagsuppgift ur kundens `companies` (src/people.php). Utan bolag gäller fullmaktshavarens bolag (kundens första bolag
 * om kroken inte pekar ut ett). Går appen inte att ladda gäller kundkrokens reservnamn, annars tomt.
 *
 * @param 'name'|'email' $what
 */
function fullmakt_company_value(string $what, ?string $company = null): string
{
    $ext = fullmakt_brand_ext();
    $company ??= is_string($ext['installer_company'] ?? null) ? $ext['installer_company'] : null;
    if (function_exists('flow_company_name')) {
        $value = $what === 'email' ? flow_company_contact_email($company) : flow_company_name($company);
        if ($value === '' && $what === 'name' && function_exists('flow_brand_for_tenant') && function_exists('flow_tenant_id')) {
            // Kund utan bolag: märkets namn (tenant_settings.brand, kundens brand.php), aldrig någon annans bolag. Per kund, inte
            // per inloggning: signeringssidan nås utan inloggning.
            $value = (string) (flow_brand_for_tenant(flow_tenant_id())['name'] ?? '');
        }
        return $value;
    }
    $demo = is_array($ext['demo_names'] ?? null) ? $ext['demo_names'] : [];
    $inst = is_array($ext['installer'] ?? null) ? $ext['installer'] : [];
    if ($what === 'email') {
        return (string) ($inst['epost'] ?? '');
    }

    return (string) (($company !== null ? ($demo[$company] ?? null) : null) ?? $inst['foretag'] ?? '');
}

/**
 * Installatörsblocket: kundens bolag `legal_name`, `org_nr`, `address`, `postal_code`, `city`, `phone`, `signer_name`
 * skriver över kundens reservvärden (kroken `installer`, annars tomt) fält för fält.
 */
function fullmakt_installer_defaults(bool $boot = true): array
{
    $inst = FULLMAKT_INSTALLER;
    $ext = fullmakt_brand_ext($boot);
    foreach (is_array($ext['installer'] ?? null) ? $ext['installer'] : [] as $key => $value) {
        if (array_key_exists($key, $inst) && is_string($value)) {
            $inst[$key] = $value;
        }
    }
    if ($boot && !function_exists('flow_company_value')) {
        require_once __DIR__ . '/mailer.php';
        fullmakt_mail_boot();
    }
    if (function_exists('flow_company_value')) {
        $company = is_string($ext['installer_company'] ?? null) ? $ext['installer_company'] : null;
        foreach (['foretag' => 'legal_name', 'orgnr' => 'org_nr', 'adress' => 'address', 'postnummer' => 'postal_code', 'ort' => 'city', 'telefon' => 'phone', 'namn' => 'signer_name'] as $key => $field) {
            $inst[$key] = flow_company_value($company, $field, $inst[$key]);
        }
    }
    return $inst;
}

/** Rubriken överst: kundens bolagsnamn (kund med kundkod: de bolag kroken pekar ut), annars märkets namn. */
function fullmakt_brand_kicker(): string
{
    $ext = fullmakt_brand_ext();
    if (is_array($ext['kicker_companies'] ?? null)) {
        return implode(' & ', array_map(static fn ($id): string => fullmakt_company_value('name', (string) $id), $ext['kicker_companies']));
    }
    $names = [];
    if (function_exists('flow_company_catalog')) {
        foreach (array_keys(flow_company_catalog()) as $id) {
            $names[fullmakt_company_value('name', (string) $id)] = true;
        }
    }
    unset($names['']);

    return $names !== [] ? implode(' & ', array_keys($names)) : fullmakt_company_value('name');
}

/** Platshållaren {foretag} (och kundkrokens text_names) byts mot bolagsnamnet i text som visas. */
function fullmakt_brand_text(string $text): string
{
    $ext = fullmakt_brand_ext();
    $map = ['{foretag}' => fullmakt_company_value('name')];
    foreach (is_array($ext['text_names'] ?? null) ? $ext['text_names'] : [] as $needle => $id) {
        $map[(string) $needle] = fullmakt_company_value('name', (string) $id);
    }

    return strtr($text, $map);
}

/** @return list<string> */
function fullmakt_legacy_dirs(): array
{
    $canonical = rtrim(str_replace('\\', '/', FULLMAKT_DATA), '/');
    $web = rtrim(str_replace('\\', '/', dirname(FULLMAKT_ROOT)), '/');
    $candidates = [
        rtrim(str_replace('\\', '/', FULLMAKT_ROOT . '/data'), '/'),
        $web . '/data/.private/fullmakt',
    ];
    $out = [];
    foreach ($candidates as $dir) {
        if ($dir === $canonical || in_array($dir, $out, true)) {
            continue;
        }
        $out[] = $dir;
    }
    return $out;
}

function fullmakt_tighten_tree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    @chmod($dir, 0700);
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir . '/' . $name;
        if (is_dir($path) && !is_link($path)) {
            fullmakt_tighten_tree($path);
            continue;
        }
        if (is_file($path)) {
            @chmod($path, $name === 'secret.php' ? 0600 : 0640);
        }
    }
}

function fullmakt_migrate_legacy(): bool
{
    if (!is_dir(FULLMAKT_DATA) && !@mkdir(FULLMAKT_DATA, 0700, true) && !is_dir(FULLMAKT_DATA)) {
        return false;
    }
    $moved = false;
    foreach (fullmakt_legacy_dirs() as $legacy) {
        if (!is_dir($legacy)) {
            continue;
        }
        $before = is_dir($legacy);
        if (flow_adopt_private_tree($legacy, FULLMAKT_DATA)) {
            $moved = $moved || ($before && !is_dir($legacy));
        } else {
            $moved = true;
        }
    }
    return $moved;
}

function fullmakt_slot(string $relative): string
{
    $relative = ltrim(str_replace('\\', '/', $relative), '/');
    $canonical = FULLMAKT_DATA . '/' . $relative;
    if ($relative === '' || str_contains($relative, '..') || str_contains($relative, "\0")) {
        return $canonical;
    }
    $dir = dirname($canonical);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if (is_file($canonical)) {
        return $canonical;
    }
    foreach (fullmakt_legacy_dirs() as $root) {
        $legacy = $root . '/' . $relative;
        if (!is_file($legacy)) {
            continue;
        }
        if (is_dir($dir) && function_exists('flow_data_try_move') && flow_data_try_move($legacy, $canonical)) {
            @chmod($canonical, str_ends_with($relative, 'secret.php') ? 0600 : 0640);
            return $canonical;
        }
        return $legacy;
    }
    return $canonical;
}

function fullmakt_boot(): void
{
    $moved = fullmakt_migrate_legacy();
    foreach ([FULLMAKT_DATA, FULLMAKT_PENDING, FULLMAKT_SIGNED, FULLMAKT_TMP, FULLMAKT_ORIGINALS] as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            continue;
        }
        @chmod($dir, 0700);
    }
    $secret = FULLMAKT_DATA . '/secret.php';
    if (!is_file($secret)) {
        $secret = fullmakt_slot('secret.php');
    }
    if (is_file($secret)) {
        @chmod($secret, 0600);
    }
    if ($moved && is_dir(FULLMAKT_DATA)) {
        fullmakt_tighten_tree(FULLMAKT_DATA);
    }
}

function fullmakt_key_from_file(string $file): ?string
{
    if (!is_readable($file)) {
        return null;
    }
    $FULLMAKT_KEY = null;
    require $file;
    return is_string($FULLMAKT_KEY) && $FULLMAKT_KEY !== '' ? $FULLMAKT_KEY : null;
}

function fullmakt_key(): ?string
{
    $env = getenv('FULLMAKT_KEY');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    $canonical = FULLMAKT_DATA . '/secret.php';
    $file = is_file($canonical) ? $canonical : fullmakt_slot('secret.php');
    $key = fullmakt_key_from_file($file);
    if ($key !== null) {
        return $key;
    }
    foreach (fullmakt_legacy_dirs() as $dir) {
        $key = fullmakt_key_from_file($dir . '/secret.php');
        if ($key !== null) {
            return $key;
        }
    }
    return null;
}

if (!function_exists('e')) {
    function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

function fullmakt_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm'));
}

function fullmakt_client_ip(): string
{
    $direct = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($direct !== '' && filter_var($direct, FILTER_VALIDATE_IP)) {
        return $direct;
    }
    return '';
}

function fullmakt_web_base(): string
{
    $doc = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string) $_SERVER['DOCUMENT_ROOT']) : false;
    $root = realpath(FULLMAKT_ROOT);
    if ($doc && $root && strncmp($root, $doc, strlen($doc)) === 0) {
        $rel = str_replace('\\', '/', substr($root, strlen($doc)));
        return $rel === '' || $rel === '/' ? '' : $rel;
    }
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (preg_match('#^(.*?)/fullmakt(?:/|$)#', $script, $m)) {
        return $m[1] . '/fullmakt';
    }
    $dir = str_replace('\\', '/', dirname($script));
    if (substr($dir, -4) === '/api') {
        $dir = dirname($dir);
    }
    if ($dir === '/' || $dir === '.' || $dir === '\\') {
        return '';
    }
    return $dir;
}

function fullmakt_public_base(): string
{
    $env = getenv('FULLMAKT_PUBLIC_URL');
    if (is_string($env) && trim($env) !== '') {
        return rtrim(trim($env), '/');
    }
    // Kund med egen webbvärd (serves_web=1): signeringslänken går till kundens värd. Tenant 1 och övriga: null, dagens väg nedan.
    // Avsiktligt före config 'fullmakt_public_url' men efter env FULLMAKT_PUBLIC_URL; hoppas över när FLOW_PUBLIC_BASE är satt (som flow_tenant_public_url).
    if (!function_exists('flow_tenant_web_base') && is_file(dirname(__DIR__, 2) . '/src/public_host.php')) {
        require_once dirname(__DIR__, 2) . '/src/public_host.php';
    }
    if (empty($GLOBALS['FLOW_PUBLIC_BASE']) && function_exists('flow_tenant_web_base') && function_exists('flow_tenant_param')) {
        $w = flow_tenant_web_base(flow_tenant_param());
        if ($w !== null) {
            return $w . '/fullmakt'; // kundvärdens webbrot är roten (shim), ingen base_path
        }
    }
    // Appen i en undermapp (app.example.com/flowstack): config 'fullmakt_public_url' = https://app.example.com/flowstack/fullmakt
    $cfg = function_exists('flow_config') ? trim((string) (flow_config()['fullmakt_public_url'] ?? '')) : '';
    if ($cfg !== '' && preg_match('#^https://[^\s<>"\']+$#i', $cfg) === 1) {
        if (!function_exists('flow_rebase_allowlisted_url')) {
            require_once dirname(__DIR__, 2) . '/src/public_host.php';
        }
        $public = function_exists('flow_config') ? trim((string) (flow_config()['public_base'] ?? flow_config()['public_base_url'] ?? '')) : '';

        return flow_rebase_allowlisted_url(rtrim($cfg, '/'), $public);
    }
    // Länken mejlas. Bara tillåtna värdnamn får byta basen. X-Forwarded-Proto styr den inte.
    return function_exists('flow_public_url') ? flow_public_url('fullmakt') : 'https://flowstack.example.test/fullmakt';
}

function fullmakt_sign_url(string $token): string
{
    return fullmakt_public_base() . '/s/' . $token;
}

function fullmakt_request_token(): string
{
    $raw = (string) ($_GET['token'] ?? $_GET['t'] ?? '');
    if ($raw === '' && preg_match('#/s/([A-Za-z0-9_-]+)#', (string) ($_SERVER['REQUEST_URI'] ?? ''), $m)) {
        $raw = $m[1];
    }
    return preg_replace('/[^A-Za-z0-9_-]/', '', $raw) ?? '';
}

function fullmakt_doc_type(array $doc): string
{
    $type = strtolower(trim((string) ($doc['type'] ?? '')));
    $kind = strtolower(trim((string) ($doc['kind'] ?? '')));
    if ($type === 'foranmalan' || $kind === 'foranmalan') {
        return 'foranmalan';
    }
    if ($type === '') {
        $type = 'ellevio';
    }

    return in_array($type, FULLMAKT_DOC_TYPES, true) ? $type : 'ellevio';
}

/** Adress som nya fullmakter fryser. Bara gata, postnummer och ort. */
function fullmakt_installer_snapshot(): array
{
    return [
        'adress' => fullmakt_installer_defaults(false)['adress'],
        'postnummer' => fullmakt_installer_defaults(false)['postnummer'],
        'ort' => fullmakt_installer_defaults(false)['ort'],
    ];
}

function fullmakt_installer_is_frozen(array $doc): bool
{
    $raw = $doc['installer'] ?? null;

    return is_array($raw) && array_key_exists('adress', $raw);
}

/**
 * Fullmaktshavare för PDF och signeringssida.
 * Fryst installer vinner. Saknas fältet används alltid den gamla adressen.
 *
 * @return array{foretag:string,orgnr:string,namn:string,telefon:string,adress:string,epost:string,postnummer:string,ort:string}
 */
function fullmakt_installer_for(array $doc): array
{
    $inst = fullmakt_installer_defaults();
    $ext = fullmakt_brand_ext();
    $company = is_string($ext['installer_company'] ?? null) ? $ext['installer_company'] : null;
    $legal = function_exists('flow_company_field') ? flow_company_field($company, 'legal_name') : '';
    $inst['foretag'] = $legal !== '' ? $legal : fullmakt_company_value('name');
    $inst['epost'] = fullmakt_company_value('email');
    $raw = $doc['installer'] ?? null;
    if (is_array($raw) && array_key_exists('adress', $raw)) {
        foreach (['adress', 'postnummer', 'ort', 'foretag', 'orgnr', 'namn', 'telefon', 'epost'] as $key) {
            if (array_key_exists($key, $raw) && is_string($raw[$key])) {
                $inst[$key] = $raw[$key];
            }
        }

        return $inst;
    }
    foreach (is_array($ext['installer_legacy'] ?? null) ? $ext['installer_legacy'] : [] as $key => $value) {
        $inst[$key] = $value;
    }

    return $inst;
}

/** fryst när installer.adress finns, annars saknas_gammal. */
function fullmakt_installer_source(array $doc): string
{
    return fullmakt_installer_is_frozen($doc) ? 'fryst' : 'saknas_gammal';
}

function fullmakt_anlaggnings_id_required(array $doc): bool
{
    $type = fullmakt_doc_type($doc);

    return $type !== 'overlay' && $type !== 'foranmalan' && $type !== 'branch_alp' && $type !== 'seom';
}

function fullmakt_anlaggnings_id_digits(string $raw): string
{
    return preg_replace('/\D+/', '', $raw) ?? '';
}

function fullmakt_anlaggnings_id_error(string $raw): string
{
    $digits = fullmakt_anlaggnings_id_digits($raw);
    if ($digits === '') {
        return 'Fyll i anläggnings-id innan du signerar. 18 siffror, står vid elmätaren och på elfakturan.';
    }
    if (strlen($digits) !== 18) {
        return 'Ange anläggnings-id med exakt 18 siffror. Inga bokstäver.';
    }
    return '';
}

/**
 * Ellevio-fullmakt får inte stämplas utan 18-siffrigt anläggnings-id.
 * Overlay-dokument (annan blankett) berörs inte.
 *
 * @return array samma dokument med normaliserat anlaggnings_id när det krävs
 */
function fullmakt_assert_ellevio_anlaggnings_id(array $doc): array
{
    if (!fullmakt_anlaggnings_id_required($doc)) {
        return $doc;
    }
    $digits = fullmakt_anlaggnings_id_digits((string) ($doc['anlaggnings_id'] ?? ''));
    $error = fullmakt_anlaggnings_id_error($digits);
    if ($error !== '') {
        throw new RuntimeException($error);
    }
    $doc['anlaggnings_id'] = $digits;
    return $doc;
}

/**
 * Värde att visa i fältet. Postat värde vinner (även tomt, så ett rensat fält
 * inte fylls tillbaka i smyg). Annars dokumentet, som kan vara förifyllt från ordern.
 */
function fullmakt_prefill_anlaggnings_id(array $doc, array $post): string
{
    if (array_key_exists('anlaggnings_id', $post)) {
        return fullmakt_anlaggnings_id_digits((string) $post['anlaggnings_id']);
    }
    return fullmakt_anlaggnings_id_digits((string) ($doc['anlaggnings_id'] ?? ''));
}

function fullmakt_copy(array $doc, string $key): string
{
    if ($key === 'kicker') {
        return fullmakt_brand_kicker();
    }
    $override = $doc[$key] ?? null;
    if (is_string($override) && $override !== '') {
        return $override;
    }
    $type = fullmakt_doc_type($doc);
    if (isset(FULLMAKT_COPY[$type][$key])) {
        return fullmakt_brand_text(FULLMAKT_COPY[$type][$key]);
    }
    return fullmakt_brand_text(FULLMAKT_COPY['ellevio'][$key] ?? '');
}

/** Filnamnet i Content-Disposition och mejlbilagan. ALP heter alp-blankett.pdf, resten fullmakt.pdf (inga token eller namn). */
function fullmakt_pdf_filename(?array $doc): string
{
    $type = is_array($doc) ? fullmakt_doc_type($doc) : '';
    if ($type === 'seom') {
        return 'seom-foranmalan.pdf';
    }
    return $type === 'branch_alp' ? 'alp-blankett.pdf' : 'fullmakt.pdf';
}

function fullmakt_viewer_email_key(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (function_exists('flow_normalize_person_email')) {
        $norm = flow_normalize_person_email($raw);

        return is_string($norm) && $norm !== '' ? $norm : strtolower($raw);
    }

    return strtolower($raw);
}

/**
 * Inloggad personal som förhandsvisar (t.ex. via «Visa PDF»). Om den inloggade är dokumentets mottagare
 * eller den aktuella signatären räknas besöket som kundens, så signeringsbeviset inte tappar öppnad/läst.
 * Bara en giltig personinloggning räknas, aldrig en parameter i länken.
 *
 * @param array<string, mixed>|null $doc
 */
function fullmakt_is_staff_viewer(?array $doc = null, ?string $signerEmail = null): bool
{
    if (!function_exists('flow_auth_user_email')) {
        return false;
    }
    try {
        $email = flow_auth_user_email();
    } catch (Throwable) {
        return false;
    }
    $staff = is_string($email) ? fullmakt_viewer_email_key($email) : '';
    if ($staff === '') {
        return false;
    }
    $recipients = [];
    if (is_string($signerEmail) && $signerEmail !== '') {
        $recipients[] = $signerEmail;
    }
    if (is_array($doc)) {
        foreach (['epost', 'invite_epost'] as $key) {
            $recipients[] = (string) ($doc[$key] ?? '');
        }
    }
    foreach ($recipients as $raw) {
        $key = fullmakt_viewer_email_key($raw);
        if ($key !== '' && $key === $staff) {
            return false;
        }
    }

    return true;
}

function fullmakt_json(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fullmakt_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    if (function_exists('flow_csp_value')) {
        header('Content-Security-Policy: ' . flow_csp_value('none'));
    }
}

function fullmakt_log(string $file, string $line): void
{
    @file_put_contents(
        FULLMAKT_TMP . '/' . $file,
        date('c') . ' ' . $line . "\n",
        FILE_APPEND | LOCK_EX
    );
}
