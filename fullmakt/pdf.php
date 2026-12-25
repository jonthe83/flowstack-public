<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/parties.php';

fullmakt_boot();
fullmakt_load_flow();

$token = fullmakt_request_token();
$doc = $token !== '' ? fullmakt_load_doc($token) : null;
$esignFile = dirname(__DIR__) . '/src/esign_sign.php';
if (!is_array($doc) && is_file($esignFile)) {
    require_once $esignFile;
    if (function_exists('flow_esign_serve_signed_for_signer') && flow_esign_serve_signed_for_signer($token)) {
        exit;
    }
}
if (is_array($doc) && !empty($doc['esign_v2']) && ($doc['type'] ?? '') !== 'ellevio') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Dokumentet finns inte";
    exit;
}
// filename="fullmakt.pdf" sätts i fullmakt_serve_signed_pdf (generiskt, utan token).
if (!is_array($doc) || ($doc['status'] ?? '') !== 'signed' || !fullmakt_serve_signed_pdf($token)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Dokumentet finns inte';
    exit;
}
exit;
