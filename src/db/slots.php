<?php

declare(strict_types=1);

/**
 * Databasplatser och jobböverlapp.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_db_slot_dir(): string
{
    $base = function_exists('flow_data_dir') ? flow_data_dir() : sys_get_temp_dir();
    $dir = rtrim(str_replace('\\', '/', $base), '/') . '/.db-slots';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    return $dir;
}

/** @return resource|null  null = upptaget, eller låsfilen gick inte att skapa */
function flow_db_slot_acquire(int $max = 2)
{
    $max = max(1, $max);
    $dir = flow_db_slot_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return null;
    }
    for ($i = 0; $i < $max; $i++) {
        $fh = @fopen($dir . '/slot-' . $i . '.lock', 'c');
        if ($fh === false) {
            continue;
        }
        if (flock($fh, LOCK_EX | LOCK_NB)) {
            return $fh;
        }
        fclose($fh);
    }

    return null;
}

/** @param resource|null $fh */
function flow_db_slot_release($fh): void
{
    if (!is_resource($fh)) {
        return;
    }
    flock($fh, LOCK_UN);
    fclose($fh);
}

/**
 * tick.php (var 5:e minut) och sms-cron får inte hålla varsin MySQL samtidigt.
 * Samma process får nästla. En annan process får busy och öppnar ingen anslutning.
 */
function flow_job_overlap_acquire(int $waitMs = 0): bool
{
    $depth = (int) ($GLOBALS['_FLOW_JOB_OVERLAP_DEPTH'] ?? 0);
    if ($depth > 0) {
        $GLOBALS['_FLOW_JOB_OVERLAP_DEPTH'] = $depth + 1;

        return true;
    }
    $deadline = microtime(true) + max(0, $waitMs) / 1000;
    do {
        if (flow_job_overlap_try()) {
            return true;
        }
        if ($waitMs <= 0 || microtime(true) >= $deadline) {
            return false;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    return flow_job_overlap_try();
}

function flow_job_overlap_try(): bool
{
    $dir = flow_db_slot_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    $fh = @fopen($dir . '/job-overlap.lock', 'c');
    if ($fh === false) {
        return false;
    }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);

        return false;
    }
    $GLOBALS['_FLOW_JOB_OVERLAP'] = $fh;
    $GLOBALS['_FLOW_JOB_OVERLAP_DEPTH'] = 1;

    return true;
}

function flow_job_overlap_release(): void
{
    $depth = (int) ($GLOBALS['_FLOW_JOB_OVERLAP_DEPTH'] ?? 0);
    if ($depth > 1) {
        $GLOBALS['_FLOW_JOB_OVERLAP_DEPTH'] = $depth - 1;

        return;
    }
    $fh = $GLOBALS['_FLOW_JOB_OVERLAP'] ?? null;
    if (is_resource($fh)) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    unset($GLOBALS['_FLOW_JOB_OVERLAP']);
    $GLOBALS['_FLOW_JOB_OVERLAP_DEPTH'] = 0;
}
