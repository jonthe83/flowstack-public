<?php
/**
 * Flowstack-kärnan - installationsguide.
 * Licens: AGPL-3.0-or-later. Inga externa beroenden.
 * Lägg filen i appens rot (bredvid index.php och src/) och öppna den i webbläsaren.
 * Sidan, sessionen och filerna ligger här. Regler, SQL och utbytbara anrop ligger i src/install.
 */
declare(strict_types=1);

function fs_isolation_refuses_network(): bool
{
    if (getenv('FLOW_ISOLATION') === '1') {
        return true;
    }

    return function_exists('flow_isolation_active') && flow_isolation_active();
}

function fs_install_refuses(string $configFile, bool $installing = false, ?string $lockFile = null, ?string $nonceFile = null, string $sessionNonce = ''): bool
{
    if ($lockFile !== null && is_file($lockFile)) {
        return true;
    }
    if (!is_file($configFile)) {
        return false;
    }
    if ($installing && $nonceFile !== null && is_file($nonceFile) && $sessionNonce !== '') {
        $disk = trim((string) @file_get_contents($nonceFile));
        if ($disk !== '' && hash_equals($disk, $sessionNonce)) {
            return false;
        }
    }
    return true;
}

function fs_install_forbid(): void
{
    http_response_code(403);
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
    }
    echo "403\n";
    exit;
}

function fs_isolation_refuse_network(string $what): void
{
    if (!fs_isolation_refuses_network()) {
        return;
    }
    $line = 'BLOCKER: install.php refuses ' . $what . ' while isolation is on.';
    fwrite(STDERR, $line . "\n");
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo $line . "\n";
    exit(1);
}

if (!defined('FS_INSTALL_LIBRARY') && getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_require_startup();
    fs_isolation_refuse_network('to run');
}

const FS_MIN_PHP = '8.0.0';
require_once __DIR__ . '/src/install/InstallDomain.php';
require_once __DIR__ . '/src/install/InstallPorts.php';
require_once __DIR__ . '/src/install/InstallRepository.php';

/** Migreringen laddar appen här, efter att configfilen skrivits. Samma ordning som tidigare. */
function fs_install_require_bootstrap(string $root): void
{
    $GLOBALS['_FLOW_SAPI'] = 'cli';
    $GLOBALS['_FLOW_SCHEMA_DDL'] = true;
    if (!is_file($root . '/src/bootstrap.php')) {
        throw new RuntimeException('Hittar inte src/bootstrap.php. Ligger install.php i appens rot?');
    }
    require_once $root . '/src/bootstrap.php';
}

$root = __DIR__;
$dataDir = $root . '/data';
$privDir = $dataDir . '/.private';
$lockFile = $dataDir . '/.installed';

if (!defined('FS_INSTALL_LIBRARY')) {
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function page(string $title, string $body): void
{
    echo '<!doctype html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . h($title) . ' - Flowstack</title><style>'
        . 'body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f4f6f8;color:#1d2733;margin:0}'
        . '.w{max-width:680px;margin:40px auto;background:#fff;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,.07);padding:28px 32px}'
        . 'h1{font-size:1.4rem;margin:0 0 4px}.sub{color:#66717d;margin:0 0 20px}'
        . 'table{width:100%;border-collapse:collapse;margin:12px 0}td{padding:6px 4px;border-bottom:1px solid #eef0f2}'
        . '.ok{color:#137333;font-weight:600}.bad{color:#b3261e;font-weight:600}.warn{color:#8a5a00;font-weight:600}'
        . 'label{display:block;margin:12px 0 4px;font-weight:600}input[type=text],input[type=password]{width:100%;box-sizing:border-box;padding:9px;border:1px solid #c9d0d6;border-radius:8px;font-size:1rem}'
        . 'button{margin-top:18px;background:#1a73e8;color:#fff;border:0;border-radius:8px;padding:10px 18px;font-size:1rem;cursor:pointer}'
        . '.box{padding:12px 14px;border-radius:8px;margin:12px 0}.e{background:#fdecea;color:#7a1712}.i{background:#e8f0fe;color:#123a7a}.s{background:#e6f4ea;color:#0d4d22}'
        . 'code{background:#f1f3f4;padding:1px 5px;border-radius:4px}.steps{color:#66717d;font-size:.9rem}'
        . '</style></head><body><div class="w">' . $body . '</div></body></html>';
    exit;
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('fs_install');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
    session_start();
}
$installing = !empty($_SESSION['fs_install_active']);
$nonceFile = $privDir . '/.installing';
$sessionNonce = is_string($_SESSION['fs_install_nonce'] ?? null) ? $_SESSION['fs_install_nonce'] : '';
$justFinished = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && !empty($_SESSION['fs_install_just_finished'])
    && (($_SESSION['step'] ?? '') === 'klar');
if (!$justFinished && fs_install_refuses($privDir . '/config.php', $installing, $lockFile, $nonceFile, $sessionNonce)) {
    fs_install_forbid();
}
if ($justFinished) {
    unset($_SESSION['fs_install_just_finished']);
} elseif (!$installing) {
    $_SESSION['fs_install_active'] = 1;
}
/* ---------- (g) Låst efter lyckad installation ---------- */
if (is_file($lockFile) && (($_SESSION['step'] ?? '') !== 'klar')) {
    http_response_code(403);
    page('Redan installerad', '<h1>Flowstack är redan installerat</h1>'
        . '<p>Installationsguiden är låst för att ingen ska kunna köra om den och skriva över dina inställningar.</p>'
        . '<div class="box i"><b>Så låser du upp (bara om du verkligen vill installera om):</b><ol>'
        . '<li>Logga in på webbhotellets filhanterare eller FTP.</li>'
        . '<li>Ta bort filen <code>data/.installed</code>.</li>'
        . '<li>Ladda om den här sidan.</li></ol>'
        . 'Befintlig <code>data/.private/config.php</code> och databas skrivs då över. Ta en säkerhetskopia först.</div>'
        . '<p>Rekommendation: ta bort <code>install.php</code> från servern när allt fungerar.</p>');
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['csrf'];
$csrfField = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
}

/* ---------- Filer som sidan själv skriver ---------- */
function fs_ensure_dirs(string $dataDir, string $privDir): ?string
{
    foreach ([$dataDir, $privDir] as $d) {
        if (!is_dir($d) && !@mkdir($d, 0750, true) && !is_dir($d)) {
            return 'Kan inte skapa mappen ' . basename($d) . '. Ge webbservern skrivrätt till appens mapp.';
        }
        if (!is_writable($d)) {
            return 'Mappen ' . basename($d) . ' går inte att skriva till.';
        }
    }
    return null;
}

function fs_write_htaccess(string $dataDir): bool
{
    $want = "# Skapad av Flowstack install.php\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";
    $f = $dataDir . '/.htaccess';
    if (is_file($f) && stripos((string) file_get_contents($f), 'deny') !== false) {
        return true;
    }
    return @file_put_contents($f, $want, FILE_APPEND) !== false;
}

function fs_write_private(string $file, string $content): bool
{
    $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $content, LOCK_EX) === false) { return false; }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    @chmod($file, 0600);
    return true;
}

/** (e) Kakhemligheten i data/.private/passwords.json (bara «secret», inga koder). Finns den redan rörs den inte. */
function fs_save_secret(string $privDir): bool
{
    $file = $privDir . '/passwords.json';
    $data = ['secret' => '', 'hashes' => []];
    if (is_file($file)) {
        $old = json_decode((string) file_get_contents($file), true);
        if (is_array($old)) { $data = array_merge($data, $old); }
    }
    if (is_string($data['secret']) && trim($data['secret']) !== '') {
        return true;
    }
    $data['secret'] = bin2hex(random_bytes(32));
    $data['hashes'] = is_array($data['hashes']) ? $data['hashes'] : [];
    return fs_write_private($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
}

/* ---------- Flöde ---------- */
if (!defined('FS_INSTALL_LIBRARY')) {
$step = (string) ($_SESSION['step'] ?? 'krav');
$err = '';
$note = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        page('Fel', '<h1>Sessionen har gått ut</h1><p>Ladda om sidan och försök igen.</p>');
    }
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'krav') {
            fs_install_domain_assert_requirements(fs_requirements());
            if ($e = fs_ensure_dirs($dataDir, $privDir)) { throw new RuntimeException($e); }
            if (!fs_write_htaccess($dataDir)) { throw new RuntimeException('Kunde inte skriva data/.htaccess.'); }
            $_SESSION['step'] = 'mysql';
        } elseif ($action === 'mysql') {
            $chosen = strtolower(trim((string) ($_POST['driver'] ?? 'mysql')));
            if ($chosen === 'sqlite') {
                if (!extension_loaded('pdo_sqlite')) {
                    throw new RuntimeException('pdo_sqlite saknas på servern.');
                }
                $sqlitePath = $privDir . '/flowstack.sqlite';
                try { fs_install_repository_ping(fs_sqlite_pdo($sqlitePath)); }
                catch (Throwable $e) { throw new RuntimeException('Kunde inte öppna eller skriva SQLite-filen i data/.private/. Kontrollera skrivrättigheter.'); }
                $_SESSION['db'] = ['driver' => 'sqlite', 'sqlite_path' => $sqlitePath];
            } else {
                $m = fs_install_domain_mysql_config($_POST, extension_loaded('pdo_mysql'));
                try { fs_install_repository_ping(fs_mysql_pdo($m)); }
                catch (Throwable $e) { throw new RuntimeException('Kunde inte ansluta till databasen. Kontrollera värd, namn, användare och lösenord.'); }
                $_SESSION['db'] = ['driver' => 'mysql', 'mysql' => $m];
            }
            $_SESSION['seed'] = is_file($root . '/tools/demo_seed.php') && !empty($_POST['seed']);
            $_SESSION['step'] = 'skapa';
        } elseif ($action === 'skapa') {
            $db = $_SESSION['db'] ?? null;
            if (!is_array($db)) { $_SESSION['step'] = 'krav'; throw new RuntimeException('Börja om från första steget.'); }
            $nonce = bin2hex(random_bytes(16));
            fs_write_private($privDir . '/.installing', $nonce . "\n");
            $_SESSION['fs_install_nonce'] = $nonce;
            if (!fs_write_private($privDir . '/config.php', fs_config_php($db, 'Europe/Stockholm'))) {
                throw new RuntimeException('Kunde inte skriva data/.private/config.php.');
            }
            fs_migrate($root, $db);
            $_SESSION['seedmsg'] = !empty($_SESSION['seed']) ? fs_seed($root) : '';
            $_SESSION['step'] = 'admin';
        } elseif ($action === 'admin') {
            $admin = fs_install_domain_admin($_POST);
            $db = $_SESSION['db'] ?? null;
            if (!is_array($db)) { $_SESSION['step'] = 'krav'; throw new RuntimeException('Börja om från första steget.'); }
            if (!fs_save_secret($privDir)) { throw new RuntimeException('Kunde inte spara kakhemligheten.'); }
            fs_install_require_bootstrap($root);
            $adminPdo = (($db['driver'] ?? 'mysql') === 'sqlite')
                ? fs_sqlite_pdo((string) ($db['sqlite_path'] ?? ($privDir . '/flowstack.sqlite')))
                : fs_mysql_pdo($db['mysql']);
            fs_install_repository_admin($adminPdo, $admin['email'], $admin['password']);
            $_SESSION['step'] = 'skydd';
        } elseif ($action === 'skydd') {
            fs_write_htaccess($dataDir);
            $prot = fs_probe_protected($dataDir);
            fs_install_domain_assert_web_protection($prot, !empty($_POST['ignore']));
            @unlink($privDir . '/.installing');
            unset($_SESSION['fs_install_nonce'], $_SESSION['fs_install_active']);
            if (@file_put_contents($lockFile, 'Installerad ' . date('c') . "\n") === false) {
                throw new RuntimeException('Kunde inte skapa data/.installed.');
            }
            $_SESSION['prot'] = $prot;
            $_SESSION['fs_install_just_finished'] = 1;
            $_SESSION['step'] = 'klar';
        } elseif ($action === 'omstart') {
            $_SESSION['step'] = 'krav';
        }
    } catch (Throwable $e) {
        $err = fs_install_domain_public_error($e);
    }
    if ($err === '') {
        header('Location: ' . strtok((string) ($_SERVER['REQUEST_URI'] ?? 'install.php'), '?'), true, 303);
        exit;
    }
    $step = (string) ($_SESSION['step'] ?? 'krav');
}

$labels = ['krav' => '1. Krav', 'mysql' => '2. Databas', 'skapa' => '3. Tabeller', 'admin' => '4. Admin', 'skydd' => '5. Skydd', 'klar' => '6. Klart'];
$head = '<h1>Installera Flowstack</h1><p class="sub">Steg ' . h($labels[$step] ?? '') . '</p>';
$errBox = $err !== '' ? '<div class="box e">' . h($err) . '</div>' : '';
$seedBox = is_file($root . '/tools/demo_seed.php') ? '<label style="font-weight:400"><input type="checkbox" name="seed" value="1"> Läs in exempeldata (påhittade kunder och bokningar)</label>' : '';

switch ($step) {
    case 'mysql':
        $hasMysql = extension_loaded('pdo_mysql');
        $hasSqlite = extension_loaded('pdo_sqlite');
        $defDriver = $hasSqlite && !$hasMysql ? 'sqlite' : 'mysql';
        page('Databas', $head . $errBox . '<div class="box i">Välj <b>SQLite</b> (enklast att komma igång — lokal fil i <code>data/.private/flowstack.sqlite</code>, ingen databasserver behövs) eller <b>MySQL / MariaDB</b> (rekommenderas för produktion och större team). Ange port som <code>värd:port</code> vid avvikande port.</div>'
            . '<form method="post" autocomplete="off">' . $csrfField . '<input type="hidden" name="action" value="mysql">'
            . '<div style="margin:12px 0">'
            . ($hasSqlite ? '<label style="font-weight:500;display:block;margin:6px 0"><input type="radio" name="driver" value="sqlite"' . ($defDriver === 'sqlite' ? ' checked' : '') . ' onclick="document.getElementById(\'fs-mysql-fields\').style.display=\'none\'"> SQLite (enkel lokal fil, ingen databasserver krävs)</label>' : '')
            . ($hasMysql ? '<label style="font-weight:500;display:block;margin:6px 0"><input type="radio" name="driver" value="mysql"' . ($defDriver === 'mysql' ? ' checked' : '') . ' onclick="document.getElementById(\'fs-mysql-fields\').style.display=\'block\'"> MySQL / MariaDB (rekommenderas för produktion)</label>' : '')
            . '</div>'
            . '<div id="fs-mysql-fields" style="display:' . ($defDriver === 'mysql' ? 'block' : 'none') . '">'
            . '<label>Värd (host, eller värd:port)</label><input type="text" name="host" value="' . h(getenv('FLOWSTACK_DB_HOST') ?: 'localhost') . '">'
            . '<label>Databasnamn</label><input type="text" name="name" value="' . h(getenv('FLOWSTACK_DB_NAME') ?: '') . '">'
            . '<label>Användare</label><input type="text" name="user" value="' . h(getenv('FLOWSTACK_DB_USER') ?: '') . '">'
            . '<label>Lösenord</label><input type="password" name="pass" autocomplete="new-password">'
            . '</div>'
            . $seedBox . '<button>Testa anslutningen och fortsätt</button></form>');
    case 'skapa':
        $d = $_SESSION['db']['driver'] ?? '?';
        page('Tabeller', $head . $errBox . '<p>Nu skrivs <code>data/.private/config.php</code> (driver: <b>' . h((string) $d) . '</b>, rättigheter 600) och tabellerna skapas med appens egen migrering.</p>'
            . '<form method="post">' . $csrfField . '<input type="hidden" name="action" value="skapa"><button>Skapa konfiguration och tabeller</button></form>');
    case 'admin':
        $msg = '<div class="box s">Databasen är klar (' . (int) ($_SESSION['tables'] ?? 0) . ' tabeller).' . (!empty($_SESSION['seedmsg']) ? ' ' . $_SESSION['seedmsg'] : '') . '</div>';
        page('Admin', $head . $errBox . $msg . '<p>Skapa det första kontot: e-postadress och lösenord. Lösenordet sparas bara som en hash i databasen. Skriv upp det på ett säkert ställe (t.ex. en lösenordshanterare).</p>'
            . '<form method="post" autocomplete="off">' . $csrfField . '<input type="hidden" name="action" value="admin">'
            . '<label>Din e-post</label><input type="text" name="email" autocomplete="username">'
            . '<label>Lösenord (minst 12 tecken)</label><input type="password" name="password" autocomplete="new-password">'
            . '<label>Upprepa lösenordet</label><input type="password" name="password2" autocomplete="new-password">'
            . '<button>Skapa kontot</button></form>');
    case 'skydd':
        page('Skydd', $head . $errBox . '<p>Sista steget: kontrollera att <code>data/</code> är spärrad från webben (<code>data/.htaccess</code> med <code>Require all denied</code>) och lås installationsguiden.</p>'
            . '<form method="post">' . $csrfField . '<input type="hidden" name="action" value="skydd">'
            . ($err !== '' ? '<label style="font-weight:400"><input type="checkbox" name="ignore" value="1"> Jag har spärrat /data på annat sätt</label>' : '')
            . '<button>Testa skyddet och avsluta</button></form>');
    case 'klar':
        $prot = $_SESSION['prot'] ?? null;
        $pmsg = $prot === true ? '<span class="ok">data/ är spärrad från webben.</span>' : '<span class="warn">Skyddet kunde inte testas automatiskt. Öppna <code>/data/.htaccess</code> i webbläsaren: du ska få 403 eller 404.</span>';
        unset($_SESSION['fs_install_active'], $_SESSION['fs_install_nonce'], $_SESSION['fs_install_just_finished']);
        session_destroy();
        page('Klart', '<h1>Flowstack är installerat</h1><div class="box s">Allt klart. Installationsguiden är nu låst (<code>data/.installed</code>).</div><p>' . $pmsg . '</p>'
            . '<p><a href="./">Gå till Flowstack och logga in med din e-postadress och ditt lösenord</a></p><p class="steps">Ta gärna bort <code>install.php</code> från servern. För att köra guiden igen: ta bort <code>data/.installed</code>.</p>');
    default:
        $rows = '';
        $allOk = true;
        foreach (fs_requirements() as [$l, $pass, $must]) {
            if ($must && !$pass) { $allOk = false; }
            $rows .= '<tr><td>' . h($l) . '</td><td>' . ($pass ? '<span class="ok">OK</span>' : ($must ? '<span class="bad">Saknas</span>' : '<span class="warn">Saknas (rekommenderas)</span>')) . '</td></tr>';
        }
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $rows .= '<tr><td>HTTPS</td><td>' . ($https ? '<span class="ok">OK</span>' : '<span class="warn">Nej - slå på SSL innan du använder appen på riktigt</span>') . '</td></tr>';
        page('Krav', $head . $errBox . '<p>Guiden kontrollerar servern, skapar databasen, det första kontot (e-post och lösenord) och skyddar datamappen. Inga konton behöver registreras.</p><table>' . $rows . '</table>'
            . '<form method="post">' . $csrfField . '<input type="hidden" name="action" value="krav"><button' . ($allOk ? '' : ' disabled') . '>' . ($allOk ? 'Fortsätt' : 'Ätgärda det som saknas och ladda om') . '</button></form>');
}
}
