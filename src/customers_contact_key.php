<?php

declare(strict_types=1);

require_once __DIR__ . '/contacts_maint/MaintRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/contacts_copies.php';
require_once __DIR__ . '/customers/CustomerApi.php';
