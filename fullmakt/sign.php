<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';
fullmakt_boot();
require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/status.php';
require_once __DIR__ . '/lib/view.php';
require_once __DIR__ . '/lib/pdf.php';
require_once __DIR__ . '/lib/mailer.php';
require_once __DIR__ . '/lib/parties.php';
fullmakt_load_flow();

$token = fullmakt_request_token();
$doc = $token !== '' ? fullmakt_load_doc($token) : null;

$esignPublic = dirname(__DIR__) . '/src/esign_sign.php';
if (is_file($esignPublic)) {
    require_once $esignPublic;
    if (function_exists('flow_esign_public_dispatch')) {
        flow_esign_public_dispatch($token, is_array($doc) ? $doc : null);
    }
}

if ($doc === null) {
    http_response_code(404);
    fullmakt_layout_start('Länken gäller inte');
    echo '<header class="brand"><p class="brand-kicker">' . e(fullmakt_brand_kicker()) . '</p><h1>Länken gäller inte</h1></header>';
    echo '<section class="card"><p class="lead">Dokumentet hittades inte. Be oss skicka en ny länk om du behöver signera igen.</p></section>';
    fullmakt_layout_end();
    exit;
}

if (($doc['status'] ?? '') === 'signed') {
    // Signerad länk: visa den signerade PDF:en själv (ingen token, sökväg eller signeringslänk i svaret).
    // Samma tokenuppslag som signeringen. Saknas PDF:en (äldre signering) visas bara ett kort besked, inte signeringsvyn.
    if (fullmakt_serve_signed_pdf($token)) {
        exit;
    }
    header('X-Robots-Tag: noindex');
    fullmakt_layout_start('Dokumentet är signerat');
    echo '<header class="brand"><p class="brand-kicker">' . e(fullmakt_brand_kicker()) . '</p><h1>Dokumentet är signerat</h1></header>';
    echo '<section class="card"><p class="lead">Dokumentet är signerat. Be oss skicka filen om du behöver en kopia.</p></section>';
    fullmakt_layout_end();
    exit;
}

$isAlp = fullmakt_doc_type($doc) === 'branch_alp';
$isSeom = fullmakt_doc_type($doc) === 'seom';
// Väntande Ellevio-fullmakt följer orderns nuvarande sökande vid visning, byte och signering.
$prepared = ($isAlp || $isSeom) ? $doc : fullmakt_backfill_anlaggnings_id(fullmakt_ensure_parties(fullmakt_refresh_pending_parties($doc)));
if ($prepared !== $doc) {
    try {
        fullmakt_save_pending($prepared);
        $doc = $prepared;
    } catch (Throwable $e) {
        $doc = $prepared;
        fullmakt_log('error.log', 'partier ' . $e->getMessage());
    }
}

$blockTitle = fullmakt_copy($doc, 'title');
$customerBlock = fullmakt_customer_block($doc);
if ($customerBlock !== '') {
    if (fullmakt_is_expired($doc)) {
        fullmakt_persist_expired($token);
    }
    $blockTitle = $blockTitle !== '' ? $blockTitle : 'Dokument';
    fullmakt_layout_start($blockTitle);
    echo '<header class="brand"><p class="brand-kicker">' . e(fullmakt_brand_kicker()) . '</p><h1>' . e($blockTitle) . '</h1></header>';
    echo '<section class="card"><p class="lead">' . e($customerBlock) . '</p></section>';
    fullmakt_layout_end();
    exit;
}

// Personal som förhandsvisar kundens länk räknas inte som att kunden öppnat dokumentet.
$staffPreview = fullmakt_seom_staff_preview($doc);
if (!$staffPreview && !fullmakt_is_staff_viewer($doc) && fullmakt_mark_opened($token)) {
    // Bevislogg: första öppningen med IP och webbläsare ur requesten.
    fullmakt_evidence_event($token, 'opened', true, ['actor' => 'signer']);
    $opened = fullmakt_load_doc($token);
    if (is_array($opened)) {
        $doc = $opened;
    }
}

if ($isAlp) {
    // Filialbolaget ALP: egen kundsida i kunder/flow/branch_alp_page.php (laddas bara för kunder som har filen).
    if (function_exists('flow_ext_require')) {
        flow_ext_require('branch_alp_page.php');
    }
    if (function_exists('flow_branch_alp_sign_page')) {
        flow_branch_alp_sign_page($doc, $token);
    }
    http_response_code(404);
    exit;
}

$error = '';
$docType = fullmakt_doc_type($doc);
$title = fullmakt_copy($doc, 'title');
$lead = fullmakt_copy($doc, 'lead');
$kicker = fullmakt_copy($doc, 'kicker');
$button = fullmakt_copy($doc, 'button');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $staffPreview) {
    $error = 'Personal kan inte signera åt kunden.';
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'byt-part') {
    $which = (string) ($_POST['part'] ?? '');
    $index = (int) ($_POST['med_index'] ?? 0);
    if ($index < 0) {
        $index = 0;
    }
    $next = fullmakt_apply_party($doc, $which === 'medsokande' ? 'medsokande' : 'huvudsokande', $index);
    try {
        fullmakt_save_pending($next);
    } catch (Throwable $e) {
        fullmakt_log('error.log', 'byt-part ' . $e->getMessage());
    }
    header('Location: ' . fullmakt_web_base() . '/s/' . rawurlencode($token), true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $error === '') {
    $sig = fullmakt_decode_signature_png((string) ($_POST['underskrift'] ?? ''));
    $postedAid = array_key_exists('anlaggnings_id', $_POST)
        ? (string) $_POST['anlaggnings_id']
        : (string) ($doc['anlaggnings_id'] ?? '');
    $aid = fullmakt_anlaggnings_id_digits($postedAid);
    $needsAid = fullmakt_anlaggnings_id_required($doc);

    if ($needsAid && $error === '') {
        $error = fullmakt_anlaggnings_id_error($aid);
    }
    if ($error === '' && ($sig === null || !fullmakt_signature_has_ink($sig))) {
        $error = 'Välj ett sätt och signera innan du skickar.';
    }
    if ($error === '') {
        $pnrBlock = fullmakt_ellevio_sign_pnr_error($doc);
        if ($pnrBlock !== '') {
            $error = $pnrBlock;
        }
    }
    if ($error === '') {
        try {
            if ($needsAid) {
                $doc['anlaggnings_id'] = $aid;
            }
            if (fullmakt_doc_type($doc) === 'foranmalan') {
                $postedMode = (string) ($_POST['sign_mode'] ?? '');
                $doc['sign_mode'] = $postedMode === 'skriv' ? 'skriv' : 'rita';
                $doc['ip'] = fullmakt_client_ip();
                $ua = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
                $doc['ua'] = function_exists('mb_substr') ? mb_substr($ua, 0, 180) : substr($ua, 0, 180);
                $doc['signed_at'] = fullmakt_now()->format(DateTimeInterface::ATOM);
            }
            $srcPath = fullmakt_original_pdf_path($token);
            $srcHash = is_file($srcPath) ? hash_file('sha256', $srcPath) : false;
            [$pdf, $method] = fullmakt_build_pdf($doc, $sig);
            $extra = ['stamp_method' => $method];
            if (($method === 'fpdi' || $method === 'foranmalan' || $method === 'seom') && is_string($srcHash) && $srcHash !== '' && strncmp($pdf, '%PDF-', 5) === 0) {
                $extra['source_in_signed'] = $srcHash;
                $extra['signed_sha256'] = hash('sha256', $pdf);
            }
            if ($method === 'foranmalan') {
                $extra['sign_mode'] = (string) ($doc['sign_mode'] ?? 'rita');
                $extra['ua'] = (string) ($doc['ua'] ?? '');
            }
            if ($needsAid) {
                $extra['anlaggnings_id'] = $aid;
            }
            $signed = fullmakt_mark_signed($token, $doc, $pdf, $extra);
            $mailed = !empty($signed['signed_winner'])
                && !fullmakt_doc_is_test($signed)
                && $method !== 'foranmalan'
                && fullmakt_doc_type($signed) !== 'foranmalan'
                && fullmakt_signed_copy_allowed($signed)
                ? fullmakt_send_signed_pdf($signed)
                : false;
            fullmakt_log('mail.log', 'signed mailed=' . (int) $mailed . ' method=' . $method);
            header('Location: ' . fullmakt_web_base() . '/tack.php', true, 303);
            exit;
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $error = str_contains($message, 'anläggnings-id') || str_contains($message, 'Blanketten har ändrats sedan länken skapades')
                ? $message
                : 'Kunde inte spara dokumentet. Försök igen om en stund.';
            fullmakt_log('error.log', $message . ' @ ' . $e->getFile() . ':' . $e->getLine());
        }
    }
}

$pageClass = $docType === 'foranmalan' ? 'is-foranmalan' : ($docType === 'overlay' ? 'is-overlay' : '');
fullmakt_layout_start($title, $pageClass);
?>
<header class="brand">
    <p class="brand-kicker"><?= e($kicker) ?></p>
    <h1><?= e($title) ?></h1>
    <p class="lead"><?= e($lead) ?></p>
</header>

<?php if ($error !== ''): ?>
    <p class="banner" role="alert"><?= e($error) ?></p>
<?php endif; ?>
<?php if ($staffPreview && $error === ''): ?>
    <p class="banner" role="status">Förhandsgranskning. Personal kan inte signera åt kunden.</p>
<?php endif; ?>

<?= fullmakt_party_switch_html($doc) ?>

<?php
$showSource = $docType === 'overlay' || $docType === 'foranmalan' || $docType === 'seom';
$aidForDoc = '';
if (!$showSource) {
    $aidForDoc = fullmakt_prefill_anlaggnings_id($doc, $_POST);
    echo fullmakt_ellevio_document_html($doc, $aidForDoc);
}
?>
<?php if ($showSource): ?>
<?php
$previewPath = $docType === 'foranmalan' ? '' : fullmakt_preview_png_path($token);
$who = trim((string) ($doc['namn'] ?? ''));
if ($who === '') {
    $who = trim((string) ($doc['epost'] ?? ''));
}
$pages = (int) ($doc['page_count'] ?? 0);
$meta = $who !== '' ? 'Skickat till ' . $who : '';
if ($pages > 0) {
    $meta = trim($meta . ' · ' . $pages . ($pages === 1 ? ' sida' : ' sidor'));
}
?>
<section class="card">
    <h2>Dokument</h2>
    <?php if ($meta !== ''): ?><p class="help"><?= e($meta) ?></p><?php endif; ?>
    <?php if ($docType === 'foranmalan'): ?>
    <p><a class="foranmalan-open" href="<?= e(fullmakt_web_base() . '/fil.php?token=' . rawurlencode($token)) ?>">Öppna dokumentet (PDF)</a></p>
    <?php elseif (is_file($previewPath)): ?>
    <figure class="preview">
        <img src="<?= e(fullmakt_web_base() . '/preview.php?token=' . rawurlencode($token)) ?>" alt="Dokument att signera">
    </figure>
    <?php else: ?>
    <figure class="preview preview-pdf">
        <iframe title="Dokument att signera" src="<?= e(fullmakt_web_base() . '/fil.php?token=' . rawurlencode($token)) ?>"></iframe>
    </figure>
    <p class="help"><a href="<?= e(fullmakt_web_base() . '/fil.php?token=' . rawurlencode($token)) ?>">Läs hela dokumentet</a></p>
    <?php endif; ?>
</section>
<?php endif; ?>

<form class="card form" id="sign-form" method="post" action="" novalidate>
    <?php if (!$showSource): ?>
    <?php
    $aidShown = fullmakt_prefill_anlaggnings_id($doc, $_POST);
    $aidError = ($error !== '' && str_contains($error, 'anläggnings-id')) ? $error : '';
    ?>
    <h2>Anläggnings-id</h2>
    <p class="help">Obligatoriskt innan signering. 18 siffror, står vid elmätaren och på elfakturan. Förifyllt om ordern redan har id:t.</p>
    <p class="banner" id="aid-error" role="alert"<?= $aidError === '' ? ' hidden' : '' ?>><?= e($aidError) ?></p>
    <label class="sr-only" for="anlaggnings_id">Anläggnings-id, 18 siffror</label>
    <div class="aid-wrap<?= $aidError !== '' ? ' is-invalid' : '' ?>">
        <input
            id="anlaggnings_id"
            name="anlaggnings_id"
            class="aid-input"
            inputmode="numeric"
            autocomplete="off"
            spellcheck="false"
            maxlength="40"
            pattern="[0-9]{18}"
            required
            aria-invalid="<?= $aidError !== '' ? 'true' : 'false' ?>"
            aria-describedby="aid-error"
            value="<?= e($aidShown) ?>"
        >
        <div class="aid" id="aid-boxes" aria-hidden="true"></div>
    </div>
    <style>
    .aid-wrap.is-invalid .aid-box { border-color: #ff453a; }
    #aid-error { margin-bottom: 12px; }
    </style>
    <?php endif; ?>
    <?= fullmakt_sign_chooser_html($button, fullmakt_web_base()) ?>
</form>
<?php
fullmakt_layout_end('app.js');
