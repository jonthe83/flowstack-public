<?php

declare(strict_types=1);

/** Schema registration for inkorg_thread_presence. Called from src/schema_registry.php. */
function flow_ensure_inkorg_thread_presence(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    require_once dirname(__DIR__) . '/src/Inbox/Repository/InboxPresenceRepository.php';
    (new FlowInboxPresenceRepository($pdo))->ensure();
}
