<?php

declare(strict_types=1);

$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_UTSKICK_PUBLIC'] = true;
require dirname(__DIR__) . '/src/bootstrap.php';
$raw = (string) file_get_contents('php://input');
flow_utskick_public_emit(flow_utskick_public_unsub(
    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_GET['t'] ?? ''),
    $_POST,
    $raw
));
