<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Diskutrymme för system.disk (hook.php) och hs_import_store::usage. */

/** @return array{bytes: int, files: int} */
function flow_dir_usage(string $dir): array
{
    $bytes = 0;
    $files = 0;
    if ($dir === '' || !is_dir($dir)) {
        return ['bytes' => 0, 'files' => 0];
    }
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $files++;
            $size = $file->getSize();
            if ($size !== false) {
                $bytes += (int) $size;
            }
        }
    } catch (Throwable $e) {
        unset($e);
    }
    return ['bytes' => $bytes, 'files' => $files];
}

/** @return array{ok: bool, disk_free_bytes: int|null, disk_total_bytes: int|null, disk_free_ratio: float|null, data: array{bytes: int, files: int}, inkorg: array{bytes: int, files: int}} */
function flow_system_disk(): array
{
    $data = function_exists('flow_public_data_dir') ? flow_public_data_dir() : (defined('FLOW_ROOT') ? FLOW_ROOT . '/data' : '');
    $probe = function_exists('flow_data_dir') ? flow_data_dir() : $data;
    if ($probe === '' || !is_dir($probe)) {
        $probe = $probe !== '' ? dirname($probe) : $data;
    }
    $free = ($probe !== '' && is_dir($probe)) ? @disk_free_space($probe) : false;
    $total = ($probe !== '' && is_dir($probe)) ? @disk_total_space($probe) : false;
    $freeN = $free === false ? null : (int) $free;
    $totalN = $total === false ? null : (int) $total;
    $ratio = ($freeN !== null && $totalN !== null && $totalN > 0) ? round($freeN / $totalN, 4) : null;
    return [
        'ok' => true,
        'disk_free_bytes' => $freeN,
        'disk_total_bytes' => $totalN,
        'disk_free_ratio' => $ratio,
        'data' => flow_dir_usage($data),
        'inkorg' => flow_dir_usage(flow_data_dir() . '/inkorg'),
    ];
}
