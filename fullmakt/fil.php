<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/status.php';
require_once __DIR__ . '/lib/parties.php';

fullmakt_boot();
fullmakt_load_flow();
fullmakt_security_headers();
// Samma ursprung som sign.php får visa PDF:en i en iframe. Andra sajter får inte.
header('X-Frame-Options: SAMEORIGIN');
if (function_exists('flow_csp_value')) {
    header('Content-Security-Policy: ' . flow_csp_value('self'));
}

$token = fullmakt_request_token();
$doc = $token !== '' ? fullmakt_load_doc($token) : null;
$esignFile = dirname(__DIR__) . '/src/esign_sign.php';
if (!is_array($doc) && is_file($esignFile)) {
    require_once $esignFile;
    if (function_exists('flow_esign_serve_original_for_signer') && flow_esign_serve_original_for_signer($token)) {
        exit;
    }
}
if (is_array($doc) && !empty($doc['esign_v2']) && ($doc['type'] ?? '') !== 'ellevio') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Dokumentet finns inte\n";
    exit;
}
if (!is_array($doc) || fullmakt_customer_block($doc) !== '' || ($doc['status'] ?? '') === 'signed') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Dokumentet finns inte\n";
    exit;
}

$path = fullmakt_original_pdf_path($token);
$root = realpath(FULLMAKT_ORIGINALS);
$file = $path !== '' ? realpath($path) : false;
if (!is_string($root) || !is_string($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_readable($file)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Dokumentet finns inte\n";
    exit;
}

$size = filesize($file);
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="dokument.pdf"');
header('X-Robots-Tag: noindex');
if (is_int($size) && $size >= 0) {
    header('Content-Length: ' . (string) $size);
}
readfile($file);
