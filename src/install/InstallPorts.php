<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

require_once __DIR__ . '/InstallDomain.php';

/**
 * Utbytbara anrop från installationsguiden: MySQL-anslutning, HTTP-prob och exempeldata.
 * Live är samma anrop som tidigare. Off öppnar ingen socket och startar ingen process.
 * Under FLOW_ISOLATION väljs off, och live vägrar också innan anslutningen.
 * Under demon väljs av för HTTP, så proben inte öppnar en socket. MySQL och exempeldata är oförändrade.
 * Tester sätter $GLOBALS['_FS_INSTALL_MYSQL'], _FS_INSTALL_HTTP eller _FS_INSTALL_SEED.
 */

interface FsInstallMysqlClient
{
    /** @param array{host?:string,name?:string,user?:string,pass?:string,port?:int} $mysql */
    public function connect(array $mysql): PDO;
}

interface FsInstallHttpClient
{
    /** @return array{body:?string,responded:bool} */
    public function get(string $url): array;
}

interface FsInstallSeeder
{
    public function run(string $root): string;
}

final class FsInstallLiveMysql implements FsInstallMysqlClient
{
    public function connect(array $mysql): PDO
    {
        fs_isolation_refuse_network('MySQL');
        $dsn = 'mysql:host=' . $mysql['host'] . ';dbname=' . $mysql['name'] . ';charset=utf8mb4';
        $port = (int) ($mysql['port'] ?? 0);
        if ($port > 0) {
            $dsn .= ';port=' . $port;
        }

        return new PDO($dsn, $mysql['user'], $mysql['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    }
}

final class FsInstallOffMysql implements FsInstallMysqlClient
{
    public function connect(array $mysql): PDO
    {
        unset($mysql);
        fs_isolation_refuse_network('MySQL');
        throw new RuntimeException('BLOCKER: install.php refuses MySQL while isolation is on.');
    }
}

final class FsInstallLiveHttp implements FsInstallHttpClient
{
    public function get(string $url): array
    {
        fs_isolation_refuse_network('HTTP');
        if (!function_exists('flow_isolation_http_get')) {
            require_once dirname(__DIR__) . '/isolation.php';
        }
        $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true], 'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $sawHeaders = false;
        $body = flow_isolation_http_get($url, false, $ctx, 'http', $sawHeaders);

        return [
            'body' => is_string($body) ? $body : null,
            'responded' => is_string($body) || $sawHeaders,
        ];
    }
}

final class FsInstallOffHttp implements FsInstallHttpClient
{
    public function get(string $url): array
    {
        unset($url);
        fs_isolation_refuse_network('HTTP');

        return ['body' => null, 'responded' => false];
    }
}

final class FsInstallLiveSeeder implements FsInstallSeeder
{
    public function run(string $root): string
    {
        $seed = $root . '/tools/demo_seed.php';
        if (!is_file($seed)) {
            return 'Exempeldata finns inte i den här versionen (tools/demo_seed.php saknas).';
        }
        $bin = PHP_BINARY;
        if (!function_exists('proc_open') || $bin === '' || stripos(basename($bin), 'fpm') !== false || stripos(basename($bin), 'cgi') !== false) {
            return 'Exempeldata kunde inte läsas in automatiskt. Kör <code>php tools/demo_seed.php</code> via SSH om du vill ha den.';
        }
        $p = proc_open([$bin, $seed], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, []);
        if (!is_resource($p)) {
            return 'Exempeldata kunde inte startas.';
        }
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $code = proc_close($p);

        return fs_install_domain_seed_result($code, $out);
    }
}

final class FsInstallOffSeeder implements FsInstallSeeder
{
    public function run(string $root): string
    {
        unset($root);
        fs_isolation_refuse_network('to seed');

        return 'Exempeldata är av.';
    }
}

function fs_install_mysql_client(): FsInstallMysqlClient
{
    $injected = $GLOBALS['_FS_INSTALL_MYSQL'] ?? null;
    if ($injected instanceof FsInstallMysqlClient) {
        return $injected;
    }
    if (fs_isolation_refuses_network()) {
        return new FsInstallOffMysql();
    }

    return new FsInstallLiveMysql();
}

function fs_install_http_client(): FsInstallHttpClient
{
    $injected = $GLOBALS['_FS_INSTALL_HTTP'] ?? null;
    if ($injected instanceof FsInstallHttpClient && !$injected instanceof FsInstallLiveHttp) {
        return $injected;
    }
    if (fs_isolation_refuses_network()) {
        return new FsInstallOffHttp();
    }
    if ($injected instanceof FsInstallHttpClient) {
        return $injected;
    }

    return new FsInstallLiveHttp();
}

function fs_install_seeder(): FsInstallSeeder
{
    $injected = $GLOBALS['_FS_INSTALL_SEED'] ?? null;
    if ($injected instanceof FsInstallSeeder) {
        return $injected;
    }
    if (fs_isolation_refuses_network()) {
        return new FsInstallOffSeeder();
    }

    return new FsInstallLiveSeeder();
}

/** @param array{host?:string,name?:string,user?:string,pass?:string,port?:int} $m */
function fs_mysql_pdo(array $m): PDO
{
    return fs_install_mysql_client()->connect($m);
}

/** Testar via HTTP att data/ inte går att nå. null = kunde inte testas. */
function fs_probe_protected(string $dataDir): ?bool
{
    fs_isolation_refuse_network('HTTP');
    $name = '.probe-' . bin2hex(random_bytes(6)) . '.txt';
    if (@file_put_contents($dataDir . '/' . $name, 'probe') === false) {
        return null;
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    $result = null;
    if ($host !== '' && preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) {
        $url = ($https ? 'https' : 'http') . '://' . $host . $base . '/data/' . $name;
        $fetched = fs_install_http_client()->get($url);
        if ($fetched['responded']) {
            $result = ($fetched['body'] !== 'probe');
        }
    }
    @unlink($dataDir . '/' . $name);

    return $result;
}

/** Exempeldata: kör tools/demo_seed.php med PHP-CLI om det går. */
function fs_seed(string $root): string
{
    return fs_install_seeder()->run($root);
}
