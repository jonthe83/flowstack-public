<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Mejlkön: en SQL-kö för utgående mejl (H1).
 * Sida, domän, repository och port ligger i src/mail_queue/.
 * send_guard.php rörs inte. Tabellerna skapas lat i repositoryt.
 */

require_once __DIR__ . '/mail_queue/MailQueueApi.php';
require_once __DIR__ . '/mail_queue/QueueSizeStatus.php';
require_once __DIR__ . '/mail_queue/QueuePurgeDoneJobs.php';
