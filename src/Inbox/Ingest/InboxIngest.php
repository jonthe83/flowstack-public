<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Inkorgens webhook och cron-intag. Läser och sparar. Skickar inte.
 */
function flow_inbox_action_is_ingest(string $action): bool
{
    return in_array($action, [
        'inbox.ingest',
        'inkorg.ingest',
        'inbox.graph_catchup',
        'inkorg.graph_catchup',
        'inbox.graph_scan',
        'inkorg.graph_scan',
    ], true);
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_inbox_hook_dispatch(array $input): array
{
    $action = (string) ($input['action'] ?? '');
    $ingest = flow_inbox_action_is_ingest($action);
    if ($ingest) {
        $GLOBALS['_FLOW_INBOX_INGEST_ONLY'] = 1;
    }
    try {
        if (!function_exists('flow_inkorg_hook')) {
            return ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
        }
        $result = flow_inkorg_hook($input);
    } finally {
        if ($ingest) {
            unset($GLOBALS['_FLOW_INBOX_INGEST_ONLY']);
        }
    }
    if (!is_array($result)) {
        return ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
    }

    return $result;
}
