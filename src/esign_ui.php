<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/esign_store.php';
require_once __DIR__ . '/esign_events.php';

function flow_esign_place_html(string $publicId): string
{
    $found = function_exists('flow_esign_find') ? flow_esign_find($publicId) : null;
    if ($found === null) {
        return '<div class="esign"><p class="esign-notice">Dokumentet hittades inte.</p></div>';
    }
    [$token, $doc] = $found;
    if (!function_exists('flow_esign_staff_may_download') || !flow_esign_staff_may_download($doc)) {
        return '<div class="esign"><p class="esign-notice">Du har inte behörighet att se det här dokumentet.</p></div>';
    }
    $signers = flow_esign_signers($token);
    $contactOf = flow_esign_signer_contacts($token);
    $fields = flow_esign_fields($token);
    $action = function_exists('flow_esign_action') ? flow_esign_action() : 'index.php?p=fullmakter';
    $csrf = function_exists('flow_csrf_field') ? flow_csrf_field() : '';
    $id = function_exists('flow_esign_public_id') ? flow_esign_public_id($doc) : $publicId;
    $notice = function_exists('flow_esign_notice') ? flow_esign_notice(trim((string) ($_GET['m'] ?? ''))) : '';
    $vis = $action . (str_contains($action, '?') ? '&' : '?') . 'vis=' . rawurlencode($id) . '&raw=1';
    $asset = function_exists('flow_asset_url') ? flow_asset_url('assets/vendor/pdfjs/pdf.min.js') : 'assets/vendor/pdfjs/pdf.min.js';
    $worker = function_exists('flow_asset_url') ? flow_asset_url('assets/vendor/pdfjs/pdf.worker.min.js') : 'assets/vendor/pdfjs/pdf.worker.min.js';
    $placeJs = function_exists('flow_asset_url') ? flow_asset_url('assets/js/esign_place.js') : 'assets/js/esign_place.js';
    $boardJs = function_exists('flow_asset_url') ? flow_asset_url('assets/js/esign.js') : 'assets/js/esign.js';
    $back = function_exists('flow_esign_query') ? flow_esign_query() : $action;
    $safeSigners = [];
    foreach ($signers as $row) {
        $safeSigners[] = [
            'id' => (int) ($row['id'] ?? 0),
            'name' => (string) ($row['name'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'phone' => (string) ($row['phone'] ?? ''),
            'order_no' => (int) ($row['order_no'] ?? 1),
            'role' => (string) ($row['role'] ?? 'signer'),
            'require_otp' => !empty($row['require_otp']) ? 1 : 0,
        ];
    }
    $safeFields = [];
    foreach ($fields as $row) {
        $safeFields[] = [
            'id' => (int) ($row['id'] ?? 0),
            'signer_id' => (int) ($row['signer_id'] ?? 0),
            'page' => (int) ($row['page'] ?? 1),
            'x' => (float) ($row['x'] ?? 0),
            'y' => (float) ($row['y'] ?? 0),
            'w' => (float) ($row['w'] ?? 0),
            'h' => (float) ($row['h'] ?? 0),
            'unit' => ((string) ($row['unit'] ?? 'pct')) === 'pt' ? 'pt' : 'pct',
            'type' => (string) ($row['type'] ?? 'signature'),
            'required' => (int) ($row['required'] ?? 1),
            'label' => (string) ($row['label'] ?? ''),
            'value' => (string) ($row['value'] ?? ''),
        ];
    }
    $payload = json_encode([
        'pdf' => $vis,
        'worker' => $worker,
        'signers' => $safeSigners,
        'fields' => $safeFields,
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $signed = strtolower((string) ($doc['status'] ?? '')) === 'signed';
    ob_start();
    ?>
<div class="esign esign-place">
    <h1>Placera fält</h1>
    <p class="ordrar-help"><a href="<?= e($back) ?>">Tillbaka till E-signering</a></p>
    <?php if ($notice !== ''): ?><p class="esign-notice" role="status"><?= e($notice) ?></p><?php endif; ?>
    <p class="esign-doc"><?= e(function_exists('flow_esign_card_title') ? flow_esign_card_title($doc) : (string) ($doc['title'] ?? '')) ?></p>
    <div class="esign-place-grid">
        <div>
            <form method="post" action="<?= e($action) ?>" id="esign-fields-form">
                <?= $csrf ?>
                <input type="hidden" name="esign_once" value="<?= e(bin2hex(random_bytes(16))) ?>">
                <input type="hidden" name="id" value="<?= e($id) ?>">
                <input type="hidden" name="fields_json" id="esign-fields-json" value="">
                <h2>Fält</h2>
                <div class="esign-palette" role="group" aria-label="Fälttyp">
                    <button type="button" data-tool="signature">Signatur</button>
                    <button type="button" data-tool="name">Namn</button>
                    <button type="button" data-tool="date">Datum</button>
                    <button type="button" data-tool="text">Text</button>
                    <button type="button" data-tool="checkbox">Kryssruta</button>
                </div>
                <div class="esign-signer-pick" role="radiogroup" aria-label="Nya fält tillhör">
                    <span class="esign-pick-title">Nya fält tillhör</span>
                    <?php $pickFirst = true; ?>
                    <?php foreach ($safeSigners as $i => $row): ?>
                        <?php if ((int) $row['id'] < 1 || (string) ($row['role'] ?? 'signer') === 'viewer') { continue; } ?>
                        <button type="button" role="radio" aria-checked="<?= $pickFirst ? 'true' : 'false' ?>" class="esign-signer-btn esign-sig-c<?= (int) ($i % 6) ?><?= $pickFirst ? ' is-on' : '' ?>" data-signer="<?= (int) $row['id'] ?>" data-color="<?= (int) ($i % 6) ?>"><?= e($row['name'] !== '' ? $row['name'] : $row['email']) ?></button>
                        <?php $pickFirst = false; ?>
                    <?php endforeach; ?>
                    <?php if ($pickFirst): ?><span class="esign-file-help" id="esign-no-signers">Spara minst en signatär som signerar innan du placerar fält.</span><?php endif; ?>
                </div>
                <p class="esign-file-help">Dra en fälttyp till en sida, eller tryck på den för att lägga fältet mitt på sidan som syns. Dra fältet för att flytta det och dra i hörnen för att ändra storleken. Med fokus på fältet flyttar pilarna det (Skift för större steg) och Delete tar bort det. Lämnas sidan tom hamnar signatur, namn och datum längst ner på sista sidan.</p>
                <div class="esign-props" role="group" aria-label="Fältets egenskaper">
                    <span class="esign-pick-title">Egenskaper</span>
                    <p class="esign-file-help" id="esign-props-hint">Markera ett fält för att ändra det.</p>
                    <label>Fältet tillhör
                        <select id="esign-prop-signer" disabled>
                            <option value="">Välj signatär</option>
                            <?php foreach ($safeSigners as $row): ?>
                                <?php if ((int) $row['id'] < 1 || (string) ($row['role'] ?? 'signer') === 'viewer') { continue; } ?>
                                <option value="<?= (int) $row['id'] ?>"><?= e($row['name'] !== '' ? $row['name'] : $row['email']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Etikett<input id="esign-prop-label" type="text" maxlength="80" autocomplete="off" disabled></label>
                    <label class="esign-prop-required" hidden><input id="esign-prop-required" type="checkbox"> Obligatoriskt</label>
                    <label class="esign-prop-value" hidden>Förifyllt värde<input id="esign-prop-value" type="text" maxlength="500" autocomplete="off"></label>
                    <div class="esign-prop-actions">
                        <button type="button" class="esign-ghost" id="esign-prop-dup" disabled>Duplicera</button>
                        <button type="button" class="esign-ghost" id="esign-prop-all" disabled>Kopiera till alla sidor</button>
                    </div>
                    <p class="esign-file-help" id="esign-place-status" role="status" aria-live="polite"></p>
                </div>
                <?php if (!$signed): ?>
                    <label for="esign-place-giltighet">Giltighet, dagar<input id="esign-place-giltighet" name="giltighet" type="number" min="1" max="365" value="30"></label>
                    <button type="submit" class="esign-ghost" name="action" value="esign.fields">Spara fält</button>
                    <button type="submit" class="esign-send" name="action" value="esign.place_send">Skicka</button>
                <?php endif; ?>
            </form>
            <form method="post" action="<?= e($action) ?>" class="esign-signer-form">
                <?= $csrf ?>
                <input type="hidden" name="id" value="<?= e($id) ?>">
                <input type="hidden" name="action" value="esign.signers">
                <h2>Signatärer</h2>
                <p class="esign-file-help">Samma ordningsnummer signerar parallellt. Nästa nummer bjuds in när steget är klart.</p>
                <div id="esign-signer-rows">
                    <?php if ($safeSigners === []): ?>
                        <?php $safeSigners = [['id' => 0, 'name' => (string) ($doc['namn'] ?? ''), 'email' => (string) ($doc['epost'] ?? ''), 'phone' => '', 'order_no' => 1, 'role' => 'signer', 'require_otp' => 0]]; ?>
                    <?php endif; ?>
                    <?php foreach ($safeSigners as $i => $row): ?>
                        <div class="esign-signer-row" data-esign-pick-scope>
                            <?= flow_esign_contact_pick_html('signer_contact[]', $contactOf[(int) $row['id']] ?? '') ?>
                            <label>Namn<input name="signer_name[]" type="text" maxlength="160" data-esign-fill="name" value="<?= e($row['name']) ?>"></label>
                            <label>E-post<input name="signer_email[]" type="email" maxlength="160" required data-esign-fill="email" value="<?= e($row['email']) ?>"></label>
                            <label>Telefon<input name="signer_phone[]" type="text" maxlength="40" data-esign-fill="phone" value="<?= e((string) ($row['phone'] ?? '')) ?>"></label>
                            <label>Ordning<input name="signer_order[]" type="number" min="1" max="50" value="<?= (int) $row['order_no'] ?>"></label>
                            <label>Roll
                                <select name="signer_role[]">
                                    <option value="signer"<?= $row['role'] === 'signer' ? ' selected' : '' ?>>Signerar</option>
                                    <option value="viewer"<?= $row['role'] === 'viewer' ? ' selected' : '' ?>>Läser</option>
                                </select>
                            </label>
                            <input type="hidden" data-otp name="signer_otp[<?= (int) $i ?>]" value="0">
                            <label class="esign-otp-flag">Kräv SMS-kod
                                <input data-otp name="signer_otp[<?= (int) $i ?>]" type="checkbox" value="1"<?= !empty($row['require_otp']) ? ' checked' : '' ?>>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p><button type="button" class="esign-ghost" id="esign-add-signer">Lägg till signatär</button></p>
                <?php if (!$signed): ?>
                    <button type="submit" class="esign-send">Spara signatärer</button>
                <?php endif; ?>
            </form>
        </div>
        <div>
            <div class="esign-pagebar" id="esign-pagebar" hidden>
                <div class="esign-pagelist" id="esign-pagelist" role="group" aria-label="Sidor"></div>
                <div class="esign-zoom" role="group" aria-label="Zoom">
                    <button type="button" id="esign-zoom-out" aria-label="Zooma ut">−</button>
                    <output id="esign-zoom-level" aria-live="polite">100 %</output>
                    <button type="button" id="esign-zoom-in" aria-label="Zooma in">+</button>
                </div>
            </div>
            <div id="esign-pages" class="esign-pages"></div>
            <iframe class="esign-pdf-frame" title="Dokument" src="<?= e($vis) ?>" hidden></iframe>
        </div>
    </div>
</div>
<script type="application/json" id="esign-place-data"><?= $payload ?></script>
<script src="<?= e($asset) ?>"></script>
<script src="<?= e($placeJs) ?>"></script>
<script src="<?= e($boardJs) ?>" defer></script>
    <?php
    return (string) ob_get_clean();
}

function flow_esign_detail_html(string $publicId): string
{
    $found = function_exists('flow_esign_find') ? flow_esign_find($publicId) : null;
    if ($found === null) {
        return '<div class="esign"><p class="esign-notice">Dokumentet hittades inte.</p></div>';
    }
    [$token, $doc] = $found;
    if (!function_exists('flow_esign_staff_may_download') || !flow_esign_staff_may_download($doc)) {
        return '<div class="esign"><p class="esign-notice">Du har inte behörighet att se det här dokumentet.</p></div>';
    }
    $action = function_exists('flow_esign_action') ? flow_esign_action() : 'index.php?p=fullmakter';
    $join = str_contains($action, '?') ? '&' : '?';
    $id = function_exists('flow_esign_public_id') ? flow_esign_public_id($doc) : $publicId;
    $vis = $action . $join . 'vis=' . rawurlencode($id);
    $hamta = $action . $join . 'hamta=' . rawurlencode($id);
    $back = function_exists('flow_esign_query') ? flow_esign_query() : $action;
    $place = function_exists('flow_esign_query') ? flow_esign_query(['placera' => $id]) : $action;
    $meta = flow_esign_meta_get($token);
    $upload = trim((string) ($doc['upload_sha256'] ?? $meta['upload_sha256'] ?? ''));
    $norm = trim((string) ($doc['normalized_sha256'] ?? $meta['normalized_sha256'] ?? ''));
    $signedHash = trim((string) ($doc['signed_sha256'] ?? $meta['signed_sha256'] ?? ''));
    $signers = flow_esign_signers($token);
    $events = flow_esign_events($token);
    $signed = strtolower((string) ($doc['status'] ?? '')) === 'signed';
    $revoked = strtolower((string) ($doc['status'] ?? '')) === 'revoked';
    $closed = in_array(strtolower((string) ($doc['status'] ?? '')), ['signed', 'revoked', 'expired', 'declined', 'draft'], true);
    $csrf = function_exists('flow_csrf_field') ? flow_csrf_field() : '';
    $notice = function_exists('flow_esign_notice') ? flow_esign_notice(trim((string) ($_GET['m'] ?? ''))) : '';
    $badge = function_exists('flow_esign_list_label') && function_exists('flow_esign_list_status')
        ? flow_esign_list_label(flow_esign_list_status($doc))
        : (function_exists('fullmakt_board_badge') ? fullmakt_board_badge($doc) : (string) ($doc['status'] ?? ''));
    if (strtolower((string) ($doc['status'] ?? '')) === 'partial') {
        $badge = 'Delvis signerat';
    }
    flow_esign_signers_warm([$token]);
    $contactLinks = flow_esign_signer_contact_links($token);
    ob_start();
    ?>
<div class="esign esign-detail">
    <h1><?= e(function_exists('flow_esign_card_title') ? flow_esign_card_title($doc) : 'Dokument') ?></h1>
    <p class="ordrar-help"><a href="<?= e($back) ?>">Tillbaka till E-signering</a></p>
    <?php if ($notice !== ''): ?><p class="esign-notice" role="status"><?= e($notice) ?></p><?php endif; ?>
    <p class="esign-meta"><span class="esign-badge"><?= e($badge) ?></span><?php if (function_exists('flow_esign_doc_is_test') && flow_esign_doc_is_test($doc)): ?> <span class="esign-badge esign-badge-test">Test</span><?php endif; ?><?= flow_esign_links_on() ? ' ' . flow_esign_wait_html($doc) : '' ?></p>
    <p>
        <a href="<?= e($vis) ?>" target="_blank" rel="noopener noreferrer">Visa PDF</a>
        <a href="<?= e($hamta) ?>">Ladda ner</a>
        <?php if ($signed): ?><a href="<?= e($hamta) ?>">Ladda ner intyg</a><?php endif; ?>
        <?php if (!$signed): ?><a href="<?= e($place) ?>">Placera fält</a><?php endif; ?>
    </p>
    <?= flow_esign_related_html($doc) ?>
    <h2>Signatärer</h2>
    <?php if ($signers === []): ?>
        <p><?= e(trim((string) ($doc['namn'] ?? ''))) ?> <?= e(trim((string) ($doc['epost'] ?? ''))) ?></p>
        <p class="esign-file-help">Äldre dokument signeras på sidan 1, fast placering.</p>
    <?php else: ?>
        <ul class="esign-people">
            <?php foreach ($signers as $row): ?>
                <li>
                    <?= e((string) ($row['name'] ?? '')) ?>
                    · <?= e((string) ($row['email'] ?? '')) ?>
                    · ordning <?= (int) ($row['order_no'] ?? 1) ?>
                    · <?= e((string) ($row['role'] ?? 'signer') === 'viewer' ? 'läser' : 'signerar') ?>
                    · <?= e(flow_esign_signer_status_label((string) ($row['status'] ?? ''))) ?>
                    <?php if (!empty($row['require_otp'])): ?> · SMS-kod<?php endif; ?>
                    <?= $contactLinks[(int) ($row['id'] ?? 0)] ?? '' ?>
                    <?php
                    $canRemind = !$closed
                        && (string) ($row['role'] ?? 'signer') !== 'viewer'
                        && !in_array(strtolower((string) ($row['status'] ?? '')), ['signed', 'declined'], true)
                        && (int) ($row['id'] ?? 0) > 0;
                    ?>
                    <?php if ($canRemind): ?>
                        <form method="post" action="<?= e($action) ?>" class="esign-inline">
                            <?= $csrf ?>
                            <input type="hidden" name="id" value="<?= e($id) ?>">
                            <input type="hidden" name="signer_id" value="<?= (int) ($row['id'] ?? 0) ?>">
                            <button type="submit" class="esign-ghost" name="action" value="esign.remind">Påmin nu</button>
                        </form>
                    <?php endif; ?>
                    <?php if (trim((string) ($row['token'] ?? '')) !== '' && function_exists('fullmakt_sign_url')): ?>
                        <br><span class="esign-link"><?= e(fullmakt_sign_url((string) $row['token'])) ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if (!$signed && !$revoked): ?>
        <form method="post" action="<?= e($action) ?>" class="esign-inline">
            <?= $csrf ?>
            <input type="hidden" name="id" value="<?= e($id) ?>">
            <button type="submit" class="esign-danger" name="action" value="esign.revoke">Återkalla</button>
        </form>
    <?php endif; ?>
    <form method="post" action="<?= e($action) ?>" class="esign-inline">
        <?= $csrf ?>
        <input type="hidden" name="id" value="<?= e($id) ?>">
        <label>Mallnamn<input name="mallnamn" type="text" maxlength="160" value="<?= e(function_exists('flow_esign_card_title') ? flow_esign_card_title($doc) : '') ?>"></label>
        <button type="submit" class="esign-ghost" name="action" value="esign.template_save">Spara som mall</button>
    </form>
    <h2>Kontrollsummor</h2>
    <dl class="esign-hash">
        <dt>Uppladdad fil</dt><dd><?= e($upload !== '' ? $upload : '—') ?></dd>
        <dt>Fil som signeras</dt><dd><?= e($norm !== '' ? $norm : '—') ?></dd>
        <dt>Signerad fil</dt><dd><?= e($signedHash !== '' ? $signedHash : '—') ?></dd>
    </dl>
    <p class="esign-file-help">SHA-256 av den färdiga filen visas här. Intyget i PDF:en kan inte innehålla sin egen kontrollsumma.</p>
    <h2>Händelser</h2>
    <?php if ($events === []): ?>
        <p class="esign-empty">Inga händelser ännu</p>
    <?php else: ?>
        <ol class="esign-log">
            <?php foreach ($events as $event): ?>
                <li>
                    <time><?= e(flow_esign_time_stockholm((string) ($event['at'] ?? ''))) ?></time>
                    <?= e(flow_esign_event_label((string) ($event['event'] ?? ''))) ?>
                    · <?= e((string) ($event['actor'] ?? '')) ?>
                    <?php if (trim((string) ($event['ip'] ?? '')) !== ''): ?>· <?= e((string) $event['ip']) ?><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
</div>
    <?php
    return (string) ob_get_clean();
}

function flow_esign_signer_status_label(string $status): string
{
    return match (strtolower($status)) {
        'signed' => 'signerat',
        'declined' => 'avböjt',
        'pending' => 'inbjuden',
        'opened' => 'öppnat',
        default => $status !== '' ? $status : 'utkast',
    };
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $in
 */
function flow_esign_save_signers(array $doc, array $in): string
{
    $oldContacts = flow_esign_signer_contacts((string) ($doc['token'] ?? ''));
    $contactOfEmail = [];
    if (flow_esign_v2_refused($doc)) {
        return 'annat_flode';
    }
    if (strtolower((string) ($doc['status'] ?? '')) === 'signed') {
        return 'signerad';
    }
    $token = (string) ($doc['token'] ?? '');
    foreach (flow_esign_signers($token) as $row) {
        if (strtolower((string) ($row['status'] ?? '')) === 'signed') {
            return 'signering';
        }
        $contactOfEmail[strtolower(trim((string) $row['email']))] = $oldContacts[(int) $row['id']] ?? '';
    }
    $names = is_array($in['signer_name'] ?? null) ? $in['signer_name'] : [];
    $emails = is_array($in['signer_email'] ?? null) ? $in['signer_email'] : [];
    $phones = is_array($in['signer_phone'] ?? null) ? $in['signer_phone'] : [];
    $orders = is_array($in['signer_order'] ?? null) ? $in['signer_order'] : [];
    $roles = is_array($in['signer_role'] ?? null) ? $in['signer_role'] : [];
    $otps = is_array($in['signer_otp'] ?? null) ? $in['signer_otp'] : [];
    $picked = is_array($in['signer_contact'] ?? null) ? $in['signer_contact'] : null;
    $rows = [];
    $contacts = [];
    $count = max(count($names), count($emails));
    for ($i = 0; $i < $count; $i++) {
        $email = trim((string) ($emails[$i] ?? ''));
        if ($email === '') {
            continue;
        }
        if (function_exists('flow_esign_validate_email') && flow_esign_validate_email($email) !== '') {
            return 'epost';
        }
        $otp = !empty($otps[$i]) && (string) $otps[$i] !== '0';
        $phone = trim((string) ($phones[$i] ?? ''));
        if ($otp && $phone === '') {
            return 'telefon';
        }
        // Sidan utan kontaktfält (äldre flik) behåller kopplingen på adressen.
        $contacts[] = is_scalar($picked[$i] ?? null) ? trim((string) $picked[$i]) : ($picked === null ? $contactOfEmail[strtolower($email)] ?? '' : '');
        $rows[] = [
            'doc_token' => $token,
            'name' => (string) ($names[$i] ?? ''),
            'email' => $email,
            'phone' => $phone,
            'order_no' => (int) ($orders[$i] ?? 1),
            'role' => (string) ($roles[$i] ?? 'signer') === 'viewer' ? 'viewer' : 'signer',
            'require_otp' => $otp ? 1 : 0,
            'status' => 'draft',
        ];
    }
    if ($rows === []) {
        return 'epost';
    }
    flow_esign_store_ensure();
    flow_esign_fields_replace($token, []);
    flow_esign_signers_delete_doc($token);
    $links = [];
    foreach ($rows as $n => $row) {
        $links[(int) (flow_esign_signer_insert($row)['id'] ?? 0)] = $contacts[$n];
        // Ändrade uppgifter till kontaktkortet med samma e-post i kunden. Skapar aldrig kontakt.
        if (function_exists('flow_contacts_sole_tillbaka_by_email')) {
            flow_contacts_sole_tillbaka_by_email(['name' => $row['name'], 'email' => $row['email'], 'phone' => $row['phone']]);
        }
    }
    flow_esign_signer_contacts_save($token, array_filter($links));
    $first = $rows[0];
    $doc['namn'] = $first['name'];
    $doc['invite_namn'] = $first['name'];
    $doc['epost'] = $first['email'];
    $doc['invite_epost'] = $first['email'];
    $doc['esign_v2'] = 1;
    if (function_exists('fullmakt_save_pending')) {
        try {
            fullmakt_save_pending($doc);
        } catch (Throwable) {
        }
    }

    return 'sparat';
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $in
 */
function flow_esign_save_fields(array $doc, array $in): string
{
    if (flow_esign_v2_refused($doc)) {
        return 'annat_flode';
    }
    if (strtolower((string) ($doc['status'] ?? '')) === 'signed') {
        return 'signerad';
    }
    // Fältplaceringar är utkastdata: när dokumentet är skickat ändras de inte längre.
    if (strtolower(trim((string) ($doc['status'] ?? ''))) !== 'draft') {
        return 'skickat';
    }
    $token = (string) ($doc['token'] ?? '');
    foreach (flow_esign_signers($token) as $row) {
        if (strtolower((string) ($row['status'] ?? '')) === 'signed') {
            return 'signering';
        }
    }
    $raw = (string) ($in['fields_json'] ?? '');
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return 'fel';
    }
    // Varje fält ska höra till en signerande signatär (inte läsare) på just det här dokumentet och i den här
    // kunden (flow_esign_signers är tenant- och dokumentavgränsad). Annars sparas ingenting.
    if (count($decoded) > 300) {
        return 'fel';
    }
    $signers = [];
    $all = flow_esign_signers($token);
    usort($all, static fn (array $a, array $b): int => [(int) ($a['order_no'] ?? 0), (int) ($a['id'] ?? 0)] <=> [(int) ($b['order_no'] ?? 0), (int) ($b['id'] ?? 0)]);
    // Signatärsnyckel för hashen: (order_no, position i listan sorterad på order_no och id). Inga personuppgifter.
    $orderOf = [];
    foreach ($all as $pos => $row) {
        $orderOf[(int) ($row['id'] ?? 0)] = [(int) ($row['order_no'] ?? 0), $pos];
        if ((string) ($row['role'] ?? 'signer') !== 'viewer') {
            $signers[(int) ($row['id'] ?? 0)] = true;
        }
    }
    // Sidantalet: dokumentets egna, annars metan. Okänt (0) ger bara taket 200.
    $pageCount = (int) ($doc['page_count'] ?? 0);
    if ($pageCount < 1) {
        $meta = flow_esign_meta_get($token);
        $pageCount = (int) ($meta['page_count'] ?? 0);
    }
    $fields = [];
    foreach ($decoded as $field) {
        if (!is_array($field)) {
            continue;
        }
        $sid = (int) ($field['signer_id'] ?? 0);
        if ($sid < 1 || !isset($signers[$sid])) {
            return 'signatar';
        }
        $norm = flow_esign_normalize_field($field, $pageCount);
        if (is_string($norm)) {
            return $norm;
        }
        $norm['signer_id'] = $sid;
        $fields[] = $norm;
    }
    // Statusen kontrolleras igen i skrivningens egen transaktion: skickas dokumentet medan någon sparar ändras inga fält.
    // Läsfel eller skrivfel rullar tillbaka i replace (gamla fält kvar) och ger «fel».
    try {
        if (!flow_esign_fields_replace($token, $fields, 'draft')) {
            return 'skickat';
        }
    } catch (Throwable) {
        return 'fel';
    }
    flow_esign_log_fields_saved($token, $orderOf);

    return 'falt';
}

/**
 * Serverkoll av ett fält. Returnerar det normaliserade fältet eller en felkod ('fel', 'sida').
 * Procentfält klampas in på sidan; pt-fält (äldre dokument) lämnas orörda utom ändlighet och icke-negativa värden.
 *
 * @param array<string, mixed> $field
 * @return array<string, mixed>|string
 */
function flow_esign_normalize_field(array $field, int $pageCount): array|string
{
    $type = strtolower(trim((string) ($field['type'] ?? 'signature')));
    if (!in_array($type, ['signature', 'name', 'date', 'text', 'checkbox'], true)) {
        return 'fel';
    }
    $num = [];
    foreach (['x', 'y', 'w', 'h'] as $key) {
        if (!array_key_exists($key, $field) || $field[$key] === null) {
            return 'fel';
        }
        $v = $field[$key];
        if (is_string($v)) {
            $v = trim($v);
            if ($v === '' || !is_numeric($v)) {
                return 'fel';
            }
        } elseif (!is_int($v) && !is_float($v)) {
            return 'fel';
        }
        $v = (float) $v;
        if (!is_finite($v)) {
            return 'fel';
        }
        $num[$key] = $v;
    }
    $rawPage = $field['page'] ?? 1;
    if (is_string($rawPage) && preg_match('/^\s*\d{1,4}\s*$/', $rawPage) === 1) {
        $rawPage = (int) trim($rawPage);
    }
    if (!is_int($rawPage)) {
        return 'fel';
    }
    $page = $rawPage;
    if ($page < 1 || $page > 200 || ($pageCount > 0 && $page > $pageCount)) {
        return 'sida';
    }
    $unit = strtolower(trim((string) ($field['unit'] ?? 'pct')));
    if ($unit === '') {
        $unit = 'pct';
    }
    if ($unit !== 'pct' && $unit !== 'pt') {
        return 'fel';
    }
    if ($unit === 'pt') {
        foreach ($num as $key => $v) {
            if ($v < 0) {
                return 'fel';
            }
        }
    } else {
        $minW = $type === 'signature' ? 8.0 : 3.0;
        $minH = $type === 'signature' ? 3.0 : 2.0;
        $num['w'] = min(100.0, max($minW, $num['w']));
        $num['h'] = min(100.0, max($minH, $num['h']));
        $num['x'] = min(100.0 - $num['w'], max(0.0, $num['x']));
        $num['y'] = min(100.0 - $num['h'], max(0.0, $num['y']));
    }
    $keepValue = $type === 'text' || $type === 'checkbox';

    return [
        'page' => $page,
        'x' => $num['x'],
        'y' => $num['y'],
        'w' => $num['w'],
        'h' => $num['h'],
        'unit' => $unit,
        'type' => $type,
        'required' => ($keepValue && !flow_esign_truthy($field['required'] ?? 0)) ? 0 : 1,
        'value' => $keepValue ? (string) ($field['value'] ?? '') : '',
        'label' => (string) ($field['label'] ?? ''),
    ];
}

/** Strikt: true, 1, "1", "true", "on", "yes" är sant; false, 0, "0", "false", "" och null är falskt. */
function flow_esign_truthy(mixed $v): bool
{
    if (is_bool($v)) {
        return $v;
    }
    if (is_int($v) || is_float($v)) {
        return $v != 0;
    }
    if (is_string($v)) {
        return in_array(strtolower(trim($v)), ['1', 'true', 'on', 'yes'], true);
    }

    return false;
}

/**
 * Hash över en kanonisk form av de lagrade fälten (id-oberoende). Raderna sorteras på sin egen JSON, så att
 * uppsättningen ger samma hash oavsett ordning. Signatären är (order_no, position), aldrig namn eller id.
 *
 * @param list<array<string, mixed>> $fields
 * @param array<int, array{0: int, 1: int}> $signerKey signer_id => [order_no, position]
 */
function flow_esign_fields_hash(array $fields, array $signerKey): string
{
    $rows = [];
    foreach ($fields as $f) {
        $key = $signerKey[(int) ($f['signer_id'] ?? 0)] ?? [0, -1];
        $rows[] = json_encode([
            'page' => (int) $f['page'],
            'x' => round((float) $f['x'], 3),
            'y' => round((float) $f['y'], 3),
            'w' => round((float) $f['w'], 3),
            'h' => round((float) $f['h'], 3),
            'unit' => (string) $f['unit'],
            'type' => (string) $f['type'],
            'required' => (int) $f['required'],
            'label' => flow_esign_clip((string) ($f['label'] ?? ''), 80),
            'signer_order' => $key[0],
            'signer_pos' => $key[1],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    sort($rows, SORT_STRING);

    return hash('sha256', '[' . implode(',', $rows) . ']');
}

/**
 * Bevisloggen: en rad fields_saved över det som faktiskt lagrades (antal och hash, ingen kunddata). Ingen rad
 * om hashen är lika med den senaste (högst id) för dokumentet. Ett loggfel avbryter aldrig sparandet.
 *
 * Signatärsnyckeln är [order_no, position] över alla signatärer; ändras signatärlistan loggas en ny rad även om fälten är lika (avsiktligt, ofarligt).
 *
 * @param array<int, array{0: int, 1: int}> $signerKey
 */
function flow_esign_log_fields_saved(string $token, array $signerKey): void
{
    try {
        $stored = flow_esign_fields($token);
        $hash = flow_esign_fields_hash($stored, $signerKey);
        $lastId = -1;
        $last = '';
        foreach (flow_esign_events($token) as $ev) {
            if ((string) ($ev['event'] ?? '') === 'fields_saved' && (int) ($ev['id'] ?? 0) >= $lastId) {
                $lastId = (int) $ev['id'];
                $last = (string) ($ev['detail'] ?? '');
            }
        }
        if ($last !== '' && str_ends_with($last, 'sha256=' . $hash)) {
            return;
        }
        flow_esign_event($token, null, 'fields_saved', ['detail' => 'antal=' . count($stored) . '; sha256=' . $hash, 'method' => 'placerare']);
        // flow_esign_event sväljer fel: läs tillbaka och logga en kort rad om raden inte kom med.
        $newest = '';
        $newestId = -1;
        foreach (flow_esign_events($token) as $ev) {
            if ((string) ($ev['event'] ?? '') === 'fields_saved' && (int) ($ev['id'] ?? 0) >= $newestId) {
                $newestId = (int) $ev['id'];
                $newest = (string) ($ev['detail'] ?? '');
            }
        }
        if (!str_ends_with($newest, 'sha256=' . $hash)) {
            error_log('esign fields_saved misslyckades');
        }
    } catch (Throwable) {
        error_log('esign fields_saved misslyckades');
    }
}
