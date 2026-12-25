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

/**
 * Regler för installationsguiden. Ingen SQL, inget nät och inga filer.
 * Sidan anropar de här funktionerna och gör själv session, HTML och filskrivning.
 */

if (!defined('FS_MIN_PHP')) {
    define('FS_MIN_PHP', '8.0.0');
}

function fs_requirements(): array
{
    $r = [];
    $r[] = ['PHP ' . PHP_VERSION . ' (kräver 8.0 eller senare)', version_compare(PHP_VERSION, FS_MIN_PHP, '>='), true];
    foreach (['mbstring', 'curl', 'intl', 'gd', 'zip', 'pdo', 'json', 'openssl'] as $ext) {
        $r[] = ['Tillägget ' . $ext, extension_loaded($ext), in_array($ext, ['mbstring', 'pdo', 'json'], true)];
    }
    $hasMysql = extension_loaded('pdo_mysql');
    $hasSqlite = extension_loaded('pdo_sqlite');
    $r[] = ['Databasdrivrutin: pdo_mysql (MySQL/MariaDB) eller pdo_sqlite (SQLite)', $hasMysql || $hasSqlite, true];
    $r[] = ['pdo_mysql (MySQL/MariaDB — rekommenderas för produktion)', $hasMysql, false];
    $r[] = ['pdo_sqlite (SQLite — enkel lokal fil utan databasserver)', $hasSqlite, false];
    return $r;
}

/** @param list<array{0:string,1:bool,2:bool}> $requirements */
function fs_install_domain_assert_requirements(array $requirements): void
{
    $ok = true;
    foreach ($requirements as [, $pass, $must]) {
        if ($must && !$pass) {
            $ok = false;
        }
    }
    if (!$ok) {
        throw new RuntimeException('Något obligatoriskt saknas. Be webbhotellet slå på det och ladda om.');
    }
}

/**
 * @param array<string, mixed> $post
 * @return array{host:string,name:string,user:string,pass:string}
 */
function fs_install_domain_mysql_config(array $post, bool $pdoMysqlLoaded): array
{
    $m = [
        'host' => trim((string) ($post['host'] ?? 'localhost')) ?: 'localhost',
        'name' => trim((string) ($post['name'] ?? '')),
        'user' => trim((string) ($post['user'] ?? '')),
        'pass' => (string) ($post['pass'] ?? ''),
    ];
    if ($m['name'] === '' || $m['user'] === '') {
        throw new RuntimeException('Fyll i databasnamn och användare.');
    }
    if (!preg_match('/^[A-Za-z0-9._\-:\[\]]+$/', $m['host']) || !preg_match('/^[A-Za-z0-9_\-$]+$/', $m['name'])) {
        throw new RuntimeException('Värd eller databasnamn har ogiltiga tecken.');
    }
    if (!$pdoMysqlLoaded) {
        throw new RuntimeException('pdo_mysql saknas på servern.');
    }

    return $m;
}

/**
 * @param array<string, mixed> $post
 * @return array{code:string,email:string}
 */
function fs_install_domain_admin(array $post): array
{
    $password = (string) ($post['password'] ?? '');
    $password2 = (string) ($post['password2'] ?? '');
    $email = strtolower(trim((string) ($post['email'] ?? '')));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('E-postadressen saknas eller ser fel ut.');
    }
    if (mb_strlen($password) < 12) {
        throw new RuntimeException('Lösenordet måste vara minst 12 tecken.');
    }
    if (!hash_equals($password, $password2)) {
        throw new RuntimeException('Lösenorden är inte lika.');
    }

    return ['password' => $password, 'email' => $email];
}

function fs_install_domain_assert_web_protection(?bool $protected, bool $ignore): void
{
    if ($protected === false && !$ignore) {
        throw new RuntimeException('Mappen data/ går att nå från webben! Servern läser inte .htaccess (vanligt på nginx). Be webbhotellet spärra /data, eller kryssa i rutan om du redan har gjort det på annat sätt.');
    }
}

function fs_install_domain_public_error(Throwable $e): string
{
    return $e instanceof RuntimeException ? $e->getMessage() : 'Ett oväntat fel uppstod (' . get_class($e) . ').';
}

function fs_install_domain_seed_result(int $code, string $out): string
{
    $fails = substr_count($out, 'FAIL');

    return $code === 0 ? 'Exempeldata inläst' . ($fails ? " ($fails steg misslyckades)" : '') . '.' : 'Exempeldata misslyckades (kod ' . $code . ').';
}

function fs_config_php(array $db, string $tz): string
{
    if (($db['driver'] ?? 'mysql') === 'sqlite') {
        return "<?php

declare(strict_types=1);

"
            . "if (PHP_SAPI !== 'cli' && realpath((string) (\$_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

"
            . "// Skapad av install.php " . date('Y-m-d H:i') . "
return [
"
            . "    'timezone' => " . var_export($tz, true) . ",
"
            . "    'db' => [
"
            . "        'driver' => 'sqlite',
"
            . "        'sqlite_path' => __DIR__ . '/flowstack.sqlite',
"
            . "        'json_path' => __DIR__ . '/store.json',
"
            . "    ],
];
";
    }
    $mysql = $db['mysql'] ?? ['host' => 'localhost', 'name' => '', 'user' => '', 'pass' => ''];
    $out = "<?php\n\ndeclare(strict_types=1);\n\n"
        . "if (PHP_SAPI !== 'cli' && realpath((string) (\$_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {\n    http_response_code(403);\n    exit;\n}\n\n"
        . "// Skapad av install.php " . date('Y-m-d H:i') . "\nreturn [\n"
        . "    'timezone' => " . var_export($tz, true) . ",\n"
        . "    'db' => [\n"
        . "        'driver' => " . var_export($db['driver'], true) . ",\n"
        . "        'json_path' => __DIR__ . '/store.json',\n"
        . "        'mysql' => [\n"
        . "            'host' => " . var_export((string) $mysql['host'], true) . ",\n"
        . "            'name' => " . var_export((string) $mysql['name'], true) . ",\n"
        . "            'user' => " . var_export((string) $mysql['user'], true) . ",\n"
        . "            'pass' => " . var_export((string) $mysql['pass'], true) . ",\n"
        . "            'charset' => 'utf8mb4',\n"
        . "        ],\n    ],\n];\n";
    return $out;
}
