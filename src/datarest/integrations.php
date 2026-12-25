<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Port för offertens omsändning och för mysqldump vid cutover.
 * off och test skickar inget och startar ingen dump.
 * Testskript, demo, FLOW_ISOLATION, FLOW_TEST_TEMP_SQLITE och FLOW_TEST*
 * är av före varje override. En injicerad live-port tas inte när läget är av eller test.
 * Live kontrollerar låset igen.
 * Omsändningen anropar inte send_guard_check själv. flow_outbound_graph_send
 * kör flow_send_guard_gate före HTTP. Ett andra anrop
 * skulle ta kön två gånger. send_guard.php rörs inte.
 */

interface FlowDataRestMail
{
    public function mode(): string;

    /**
     * @param list<array<string, mixed>> $attachments
     * @param list<mixed> $cc
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    public function send(
        string $company,
        string $to,
        string $subject,
        string $body,
        bool $html,
        array $attachments,
        array $cc,
        array $opts
    ): array;
}

final class FlowDataRestMailOff implements FlowDataRestMail
{
    public function mode(): string
    {
        return 'off';
    }

    public function send(
        string $company,
        string $to,
        string $subject,
        string $body,
        bool $html,
        array $attachments,
        array $cc,
        array $opts
    ): array {
        unset($company, $to, $subject, $body, $html, $attachments, $cc, $opts);

        return flow_datarest_mail_halted();
    }
}

final class FlowDataRestMailTest implements FlowDataRestMail
{
    public function mode(): string
    {
        return 'test';
    }

    public function send(
        string $company,
        string $to,
        string $subject,
        string $body,
        bool $html,
        array $attachments,
        array $cc,
        array $opts
    ): array {
        $log = $GLOBALS['_FLOW_DATAREST_MAIL_LOG'] ?? [];
        if (!is_array($log)) {
            $log = [];
        }
        $log[] = ['company' => $company, 'to' => $to, 'subject' => $subject];
        $GLOBALS['_FLOW_DATAREST_MAIL_LOG'] = $log;
        unset($body, $html, $attachments, $cc, $opts);

        return flow_datarest_mail_halted();
    }
}

final class FlowDataRestMailLive implements FlowDataRestMail
{
    public function mode(): string
    {
        return 'real';
    }

    public function send(
        string $company,
        string $to,
        string $subject,
        string $body,
        bool $html,
        array $attachments,
        array $cc,
        array $opts
    ): array {
        if (flow_datarest_port_locked()) {
            return flow_datarest_mail_halted();
        }
        if (!function_exists('flow_outbound_graph_send')) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        return flow_outbound_graph_send($company, $to, $subject, $body, $html, $attachments, $cc, $opts);
    }
}

interface FlowDataRestDump
{
    public function mode(): string;

    /** @param list<mixed> $tables */
    public function dump(PDO $pdo, array $tables, string $dest): bool;
}

final class FlowDataRestDumpOff implements FlowDataRestDump
{
    public function mode(): string
    {
        return 'off';
    }

    public function dump(PDO $pdo, array $tables, string $dest): bool
    {
        unset($pdo, $tables, $dest);

        return false;
    }
}

final class FlowDataRestDumpTest implements FlowDataRestDump
{
    public function mode(): string
    {
        return 'test';
    }

    public function dump(PDO $pdo, array $tables, string $dest): bool
    {
        $log = $GLOBALS['_FLOW_DATAREST_DUMP_LOG'] ?? [];
        if (!is_array($log)) {
            $log = [];
        }
        $log[] = $dest;
        $GLOBALS['_FLOW_DATAREST_DUMP_LOG'] = $log;
        unset($pdo, $tables);

        return false;
    }
}

final class FlowDataRestDumpLive implements FlowDataRestDump
{
    public function mode(): string
    {
        return 'real';
    }

    public function dump(PDO $pdo, array $tables, string $dest): bool
    {
        if (flow_datarest_port_locked()) {
            return false;
        }
        try {
            if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return false;
            }
        } catch (Throwable) {
            return false;
        }
        $which = @shell_exec('command -v mysqldump 2>/dev/null');
        $bin = is_string($which) ? trim($which) : '';
        if ($bin === '' || !function_exists('flow_config')) {
            return false;
        }
        $mysql = flow_config()['db']['mysql'] ?? null;
        if (!is_array($mysql) || (string) ($mysql['name'] ?? '') === '') {
            return false;
        }
        $names = [];
        foreach ($tables as $table) {
            $table = (string) $table;
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $table) === 1) {
                $names[] = $table;
            }
        }
        if ($names === []) {
            return false;
        }
        $cnf = $dest . '.cnf';
        $pass = str_replace(["\r", "\n"], '', (string) ($mysql['pass'] ?? ''));
        $user = str_replace(["\r", "\n"], '', (string) ($mysql['user'] ?? ''));
        $host = str_replace(["\r", "\n"], '', (string) ($mysql['host'] ?? 'localhost'));
        $written = file_put_contents($cnf, "[client]\nuser=" . $user . "\npassword=" . $pass . "\nhost=" . $host . "\n");
        @chmod($cnf, 0600);
        if ($written === false) {
            return false;
        }
        $cmd = escapeshellarg($bin)
            . ' --defaults-extra-file=' . escapeshellarg($cnf)
            . ' --single-transaction --skip-lock-tables '
            . escapeshellarg((string) $mysql['name']) . ' '
            . implode(' ', array_map('escapeshellarg', $names))
            . ' > ' . escapeshellarg($dest) . ' 2>/dev/null';
        $code = 1;
        @exec($cmd, $unused, $code);
        @unlink($cnf);

        return $code === 0 && is_file($dest) && (int) filesize($dest) > 0;
    }
}

function flow_datarest_port_env_present(string $name): bool
{
    $value = getenv($name);

    return is_string($value) && trim($value) !== '';
}

function flow_datarest_port_test_marker(): bool
{
    if (flow_datarest_port_env_present('FLOW_TEST_TEMP_SQLITE')) {
        return true;
    }
    $env = getenv();
    if (is_array($env)) {
        foreach ($env as $name => $value) {
            if (!is_string($name) || preg_match('/^FLOW_TEST(?:_|$)/', $name) !== 1) {
                continue;
            }
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }
    }

    return flow_datarest_port_env_present('FLOW_TEST');
}

function flow_datarest_port_script_is_test(string $path): bool
{
    $path = str_replace('\\', '/', trim($path));
    if ($path === '') {
        return false;
    }
    if (!str_starts_with($path, '/') && !str_starts_with($path, '.')) {
        $cwd = str_replace('\\', '/', (string) getcwd());
        if ($cwd !== '') {
            $path = rtrim($cwd, '/') . '/' . $path;
        }
    }

    return preg_match('#(?:^|/)tests/[^/]+_test\.php$#', $path) === 1;
}

function flow_datarest_port_prepend_is_test(): bool
{
    $prepend = ini_get('auto_prepend_file');
    if (!is_string($prepend) || trim($prepend) === '') {
        return false;
    }
    $prepend = str_replace('\\', '/', $prepend);

    return preg_match('#(?:^|/)tests(?:/|$)#', $prepend) === 1;
}

function flow_datarest_port_locked(): bool
{
    $isolation = getenv('FLOW_ISOLATION');
    if (is_string($isolation) && trim($isolation) !== '') {
        return true;
    }
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return true;
    }
    if (function_exists('flow_integration_locked') && flow_integration_locked()) {
        return true;
    }
    if (flow_datarest_port_test_marker() || flow_datarest_port_prepend_is_test()) {
        return true;
    }
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if (flow_datarest_port_script_is_test($script)) {
        return true;
    }
    $argv = $_SERVER['argv'] ?? null;
    if (is_array($argv)) {
        foreach ($argv as $arg) {
            if (is_string($arg) && flow_datarest_port_script_is_test($arg)) {
                return true;
            }
        }
    }

    return false;
}

function flow_datarest_mail_mode(): string
{
    if (flow_datarest_port_locked()) {
        return 'off';
    }
    $forced = $GLOBALS['_FLOW_DATAREST_MAIL'] ?? null;
    if (is_string($forced)) {
        $forced = strtolower(trim($forced));
        if (in_array($forced, ['real', 'off', 'test'], true)) {
            return $forced;
        }
    }
    $env = getenv('FLOW_DATAREST_MAIL');
    if (is_string($env) && $env !== '') {
        $env = strtolower(trim($env));
        if (in_array($env, ['real', 'off', 'test'], true)) {
            return $env;
        }
    }

    return 'real';
}

function flow_datarest_mail(): FlowDataRestMail
{
    if (flow_datarest_port_locked()) {
        return new FlowDataRestMailOff();
    }
    $mode = flow_datarest_mail_mode();
    $set = $GLOBALS['_FLOW_DATAREST_MAIL_PORT'] ?? null;
    if ($set instanceof FlowDataRestMail && !($set->mode() === 'real' && ($mode === 'off' || $mode === 'test'))) {
        return $set;
    }
    if ($mode === 'test') {
        return new FlowDataRestMailTest();
    }
    if ($mode === 'off') {
        return new FlowDataRestMailOff();
    }

    return new FlowDataRestMailLive();
}

function flow_datarest_dump(): FlowDataRestDump
{
    if (flow_datarest_port_locked()) {
        return new FlowDataRestDumpOff();
    }
    $mode = flow_datarest_mail_mode();
    $set = $GLOBALS['_FLOW_DATAREST_DUMP_PORT'] ?? null;
    if ($set instanceof FlowDataRestDump && !($set->mode() === 'real' && ($mode === 'off' || $mode === 'test'))) {
        return $set;
    }
    if ($mode === 'test') {
        return new FlowDataRestDumpTest();
    }
    if ($mode === 'off') {
        return new FlowDataRestDumpOff();
    }

    return new FlowDataRestDumpLive();
}

/** @return array<string, mixed> */
function flow_datarest_mail_halted(): array
{
    return [
        'ok' => false,
        'sent' => 0,
        'error' => 'utskick är av',
        'skipped' => true,
        'would_send' => false,
    ];
}
