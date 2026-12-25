<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Filförvaring bakom ett litet gränssnitt. Först lokal disk (LocalFileStorage), senare S3 som en ny
 * implementation plus flyttskriptet scripts/flytta-filer.php. Raderna i SQL har bara en storage_key
 * och aldrig bytes, så ett byte av implementation ändrar ingen rad.
 *
 * Nycklar byggs av servern (aldrig av användaren): segment av A-Z a-z 0-9 _ - skilda med /, högst en
 * filändelse sist. Allt annat (.., absolut sökväg, backslash, NUL, tomma segment) nekas av flow_flow_storage_key_ok().
 */
interface FlowFileStorage
{
    public function put(string $key, string $bytes): void;

    public function get(string $key): ?string;

    public function delete(string $key): void;

    public function exists(string $key): bool;

    /**
     * Adress som webbläsaren får använda. Aldrig en direkt fil-URL: lokal lagring ger den skyddade
     * serveringsvägen ($servePath, t.ex. en URL med bild-id), S3 kan ge en signerad adress.
     */
    public function url(string $key, string $servePath = ''): string;

    /** Namn för konfiguration och flyttskript ('local', 's3'). */
    public function name(): string;
}

/** Giltig nyckel: ingen path traversal, inga användarstyrda sökvägar. */
function flow_flow_storage_key_ok(string $key): bool
{
    if ($key === '' || strlen($key) > 200) {
        return false;
    }

    return preg_match('#^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*(?:\.[A-Za-z0-9]{1,8})?$#', $key) === 1;
}

final class LocalFileStorage implements FlowFileStorage
{
    private string $root;

    public function __construct(string $root)
    {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        if ($this->root === '') {
            throw new InvalidArgumentException('Lagringskatalog saknas.');
        }
    }

    public function name(): string
    {
        return 'local';
    }

    public function root(): string
    {
        return $this->root;
    }

    private function path(string $key): string
    {
        if (!flow_flow_storage_key_ok($key)) {
            throw new InvalidArgumentException('Ogiltig lagringsnyckel.');
        }

        return $this->root . '/' . $key;
    }

    public function put(string $key, string $bytes): void
    {
        $path = $this->path($key);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Kunde inte skapa lagringskatalog.');
        }
        $this->protectRoot();
        $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $bytes, LOCK_EX) === false) {
            @unlink($tmp);
            throw new RuntimeException('Kunde inte skriva filen.');
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Kunde inte spara filen.');
        }
    }

    public function get(string $key): ?string
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path);

        return is_string($bytes) ? $bytes : null;
    }

    public function delete(string $key): void
    {
        $path = $this->path($key);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function exists(string $key): bool
    {
        return is_file($this->path($key));
    }

    public function url(string $key, string $servePath = ''): string
    {
        $this->path($key); // kastar vid ogiltig nyckel
        if ($servePath === '') {
            throw new InvalidArgumentException('Lokal lagring har ingen direkt adress, ange serveringsvägen.');
        }

        return $servePath;
    }

    /** Ligger katalogen under webbroten (reservvägen data/.private) skyddas den med .htaccess även här. */
    private function protectRoot(): void
    {
        $htaccess = $this->root . '/.htaccess';
        if (is_file($htaccess)) {
            return;
        }
        $web = function_exists('flow_resolved_web_root') ? str_replace('\\', '/', flow_resolved_web_root()) : '';
        if ($web !== '' && str_starts_with($this->root, rtrim($web, '/') . '/')) {
            @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
        }
    }
}

/**
 * Lokal lagringskatalog. Utanför webbroten om möjligt (samma mönster som signerade fullmakter):
 * 1) $GLOBALS['_FLOW_FILE_STORAGE_DIR'] (tester), env FLOW_FILE_STORAGE_DIR eller config file_storage_dir,
 * 2) ../privat/filer när den finns eller föräldern går att skriva, 3) data/.private/filer.
 */
function flow_flow_storage_local_root(): string
{
    $set = $GLOBALS['_FLOW_FILE_STORAGE_DIR'] ?? null;
    if (is_string($set) && $set !== '') {
        return rtrim(str_replace('\\', '/', $set), '/');
    }
    $env = getenv('FLOW_FILE_STORAGE_DIR');
    if (is_string($env) && trim($env) !== '') {
        return rtrim(str_replace('\\', '/', trim($env)), '/');
    }
    $cfg = function_exists('flow_config_path') ? flow_config_path('file_storage_dir') : '';
    if ($cfg !== '') {
        return str_replace('\\', '/', $cfg);
    }
    $web = function_exists('flow_resolved_web_root') ? str_replace('\\', '/', flow_resolved_web_root()) : str_replace('\\', '/', dirname(__DIR__, 2));
    $parent = function_exists('flow_privat_dir_or') ? flow_privat_dir_or($web) : dirname($web) . '/privat';
    $outside = str_replace('\\', '/', $parent) . '/filer';
    if (is_dir($outside) || (is_dir($parent) && is_writable($parent))) {
        return $outside;
    }

    return rtrim(str_replace('\\', '/', flow_data_dir()), '/') . '/.private/filer';
}

/**
 * Vald implementation efter konfiguration (env FLOW_FILE_STORAGE eller config file_storage, standard 'local').
 * S3 läggs till här som en ny gren när den finns. Okänt värde ger lokal lagring.
 */
function flow_file_storage(?string $driver = null): FlowFileStorage
{
    static $cache = [];
    if ($driver === null) {
        $env = getenv('FLOW_FILE_STORAGE');
        $cfg = function_exists('flow_config') ? (flow_config()['file_storage'] ?? '') : '';
        $driver = strtolower(trim(is_string($env) && $env !== '' ? $env : (is_string($cfg) ? $cfg : '')));
    }
    $driver = $driver === '' ? 'local' : strtolower($driver);
    $root = flow_flow_storage_local_root();
    $id = $driver . '|' . $root;
    if (!isset($cache[$id])) {
        // Här läggs 's3' till: return new S3FileStorage(...). Flyttskriptet scripts/flytta-filer.php kopierar sedan.
        $cache[$id] = new LocalFileStorage($root);
    }

    return $cache[$id];
}
