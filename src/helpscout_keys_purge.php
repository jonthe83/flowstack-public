<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Engångsstädning (KOM-139): abonnemanget är uppsagt, så Help Scout-nycklarna tas bort helt.
 * Raderar ENBART nyckeln «helpscout»: kundens fil tenants/{id}/helpscout/helpscout.json (och tom katalog),
 * för kund 1 även de äldre filerna helpscout.json, och kundens rad i tenant_secrets med name = 'helpscout'.
 * Inga andra nycklar (graph, fortnox, sms, ...) rörs. Loggar bara antal, aldrig värden eller sökvägar.
 */

/** @return list<string> filer som är Help Scout-nyckel för kunden */
function flow_helpscout_keys_purge_files(int $tenant): array
{
    $files = [flow_tenant_private_dir($tenant) . '/helpscout/helpscout.json'];
    if ($tenant === 1) {
        // Äldre, delade platser (bara kund 1 hade dem).
        $files[] = flow_data_dir() . '/helpscout.json';
        $files[] = flow_data_dir() . '/secrets/helpscout.json';
        $files[] = flow_public_data_dir() . '/helpscout.json';
    }

    return array_values(array_unique($files));
}

/**
 * Idempotent: ett andra anrop hittar inget och raderar inget.
 *
 * @return array{files: int, rows: int, complete: bool}
 */
function flow_helpscout_keys_purge(?int $tenant = null): array
{
    $tenant = max(1, $tenant ?? flow_tenant_private_id());
    $files = 0;
    foreach (flow_helpscout_keys_purge_files($tenant) as $path) {
        if (basename($path) !== 'helpscout.json' || !is_file($path) || is_link($path)) {
            continue;
        }
        if (@unlink($path)) {
            $files++;
        }
        $dir = dirname($path);
        if (basename($dir) === 'helpscout' && is_dir($dir) && !is_link($dir) && (@scandir($dir) ?: []) === ['.', '..']) {
            @rmdir($dir);
        }
    }
    $rows = 0;
    if (function_exists('flow_secret_repo')) {
        try {
            $repo = flow_secret_repo(false);
            if ($repo !== null && $repo->tableExists() && $repo->find($tenant, 'helpscout') !== null) {
                $repo->delete($tenant, 'helpscout');
                $rows = $repo->find($tenant, 'helpscout') === null ? 1 : 0;
            }
        } catch (Throwable) {
            // SQL saknas eller går inte att nå: filerna är redan borta, raden tas vid nästa körning (flaggan sätts inte).
            $rows = -1;
        }
    }
    if (function_exists('flow_secret_cache_reset')) {
        flow_secret_cache_reset('helpscout');
    }

    return ['files' => $files, 'rows' => max(0, $rows), 'complete' => $rows >= 0];
}

/** Flaggan i settings (per kund) som gör att städningen bara körs en gång. */
const FLOW_HELPSCOUT_PURGE_KEY = 'helpscout_keys_purged';

/**
 * Körs från ticken. Högst en gång per kund: flaggan sätts först när städningen gick igenom. Loggar bara antal.
 *
 * @return array{ran: bool, files: int, rows: int}
 */
function flow_helpscout_keys_purge_once(PDO $pdo, string $driver): array
{
    $done = function_exists('flow_settings_value') ? flow_settings_value($pdo, $driver, FLOW_HELPSCOUT_PURGE_KEY) : null;
    if ($done === '1') {
        return ['ran' => false, 'files' => 0, 'rows' => 0];
    }
    $res = flow_helpscout_keys_purge();
    if (!empty($res['complete']) && function_exists('flow_settings_put')) {
        flow_settings_put($pdo, $driver, FLOW_HELPSCOUT_PURGE_KEY, '1');
    }
    if ($res['files'] > 0 || $res['rows'] > 0) {
        error_log('helpscout_keys_purge: filer=' . $res['files'] . ' rader=' . $res['rows']);
    }

    return ['ran' => true, 'files' => $res['files'], 'rows' => $res['rows']];
}
