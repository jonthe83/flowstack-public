<?php

declare(strict_types=1);

$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_UTSKICK_PUBLIC'] = true;
require dirname(__DIR__) . '/src/bootstrap.php';
flow_utskick_public_emit(flow_utskick_public_click((string) ($_GET['t'] ?? '')));
