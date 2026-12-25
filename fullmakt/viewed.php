<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/viewed.php';
require_once __DIR__ . '/lib/parties.php';

fullmakt_boot();
fullmakt_load_flow();
fullmakt_security_headers();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false}';
    exit;
}

$token = (string) ($_POST['token'] ?? '');
$viewDoc = function_exists('fullmakt_load_doc') ? fullmakt_load_doc($token) : null;
$viewSignerEmail = null;
if (!is_array($viewDoc)) {
    $esignLookup = dirname(__DIR__) . '/src/esign_sign.php';
    if (is_file($esignLookup)) {
        require_once $esignLookup;
    }
    if (function_exists('flow_esign_signer_by_token')) {
        $viewSigner = flow_esign_signer_by_token($token);
        if (is_array($viewSigner)) {
            $viewSignerEmail = (string) ($viewSigner['email'] ?? '');
            if (function_exists('fullmakt_load_doc')) {
                $loaded = fullmakt_load_doc((string) ($viewSigner['doc_token'] ?? ''));
                if (is_array($loaded)) {
                    $viewDoc = $loaded;
                }
            }
        }
    }
}
if (fullmakt_is_staff_viewer(is_array($viewDoc) ? $viewDoc : null, $viewSignerEmail)) {
    // Inloggad personal förhandsvisar: ingen läst-markering, inga bevishändelser.
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":true}';
    exit;
}
$ok = fullmakt_mark_viewed($token);
if ($ok) {
    // «Läst» i beviset: dokumentsidan har varit synlig i minst 5 sekunder (app.js skickar signalen).
    fullmakt_evidence_event($token, 'viewed', true, ['actor' => 'signer']);
}
$esignBeacon = dirname(__DIR__) . '/src/esign_sign.php';
if (is_file($esignBeacon)) {
    require_once $esignBeacon;
    if (function_exists('flow_esign_beacon') && flow_esign_beacon($token, (string) ($_POST['ev'] ?? ''))) {
        $ok = true;
    }
}
header('Content-Type: application/json; charset=utf-8');
echo $ok ? '{"ok":true}' : '{"ok":false}';
