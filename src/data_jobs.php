<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/datastore.php';
require_once __DIR__ . '/datajobs/DataJobDomain.php';

/**
 * Hook för data.migrate_all och kontakter.conflicts.
 * Behörigheten sitter kvar här. Domänen anropas. Repositoryt anropas inte härifrån.
 * Svaret släpps med fastcgi_finish_request eller ignore_user_abort, sedan körs jobbet.
 */

/**
 * Skickar svaret och låter skriptet fortsätta.
 * PHP-FPM: fastcgi_finish_request(). Annars ignore_user_abort och obegränsad tid.
 */
function flow_data_job_detach(string $body): void
{
    @ignore_user_abort(true);
    @set_time_limit(0);
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . strlen($body));
        header('Connection: close');
    }
    echo $body;
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
        return;
    }
    if (PHP_SAPI !== 'cli') {
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        @flush();
    }
}

/** @param array<string, mixed> $result */
function flow_data_job_respond(array $result): never
{
    $background = !empty($result['background']);
    $jobId = (string) ($result['job_id'] ?? '');
    unset($result['background']);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    $body = flow_data_job_json($result);
    if (!$background || $jobId === '') {
        echo $body;
        exit;
    }
    flow_data_job_detach($body);
    try {
        flow_data_job_run($jobId);
    } catch (Throwable) {
    }
    exit;
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_data_job_status_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }

    return flow_data_job_status($input);
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_data_job_cancel_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }

    return flow_data_job_cancel($input);
}
