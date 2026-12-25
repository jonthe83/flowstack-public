<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/shield.php';
flow_deny_if_direct(__FILE__);

/** Länken gäller så här många dagar från skapande, eller från senaste utskick. */
const FULLMAKT_LINK_DAYS = 30;

function fullmakt_status_now(): DateTimeImmutable
{
    if (function_exists('fullmakt_now')) {
        return fullmakt_now();
    }

    return new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm'));
}

function fullmakt_parse_time(string $raw): ?DateTimeImmutable
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    try {
        return new DateTimeImmutable($raw);
    } catch (Exception) {
        return null;
    }
}

/**
 * Utgångstid. Saknas expires_at används created_at + 30 dagar,
 * så äldre rader utan den nya nyckeln fortfarande kan gå ut.
 */
function fullmakt_expires_at(array $doc): ?DateTimeImmutable
{
    $set = fullmakt_parse_time((string) ($doc['expires_at'] ?? ''));
    if ($set instanceof DateTimeImmutable) {
        return $set;
    }
    $created = fullmakt_parse_time((string) ($doc['created_at'] ?? ''));
    if (!$created instanceof DateTimeImmutable) {
        return null;
    }

    return $created->modify('+' . FULLMAKT_LINK_DAYS . ' days');
}

function fullmakt_fresh_expiry(?DateTimeImmutable $now = null): string
{
    $now = $now ?? fullmakt_status_now();

    return $now->modify('+' . FULLMAKT_LINK_DAYS . ' days')->format(DateTimeInterface::ATOM);
}

function fullmakt_is_expired(array $doc, ?DateTimeImmutable $now = null): bool
{
    if (strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed') {
        return false;
    }
    $exp = fullmakt_expires_at($doc);
    if (!$exp instanceof DateTimeImmutable) {
        return false;
    }
    $now = $now ?? fullmakt_status_now();

    return $now > $exp;
}

function fullmakt_board_column(array $doc, ?DateTimeImmutable $now = null): string
{
    $status = strtolower(trim((string) ($doc['status'] ?? '')));
    if ($status === 'signed') {
        return 'signerat';
    }
    if ($status === 'revoked' || $status === 'expired' || fullmakt_is_expired($doc, $now)) {
        return 'utganget';
    }
    if ($status === 'draft') {
        return 'utkast';
    }

    return 'skickat';
}

function fullmakt_board_badge(array $doc, ?DateTimeImmutable $now = null): string
{
    $status = strtolower(trim((string) ($doc['status'] ?? '')));
    $column = fullmakt_board_column($doc, $now);
    if ($column === 'signerat') {
        return 'Signerat';
    }
    if ($status === 'revoked') {
        return 'Återkallad';
    }
    if ($column === 'utganget') {
        return 'Utgånget';
    }
    if ($column === 'utkast') {
        return 'Utkast';
    }
    if ($status === 'opened' || trim((string) ($doc['viewed_at'] ?? '')) !== '') {
        return 'Öppnat';
    }

    return 'Skickat';
}

function fullmakt_customer_block(array $doc, ?DateTimeImmutable $now = null): string
{
    $status = strtolower(trim((string) ($doc['status'] ?? '')));
    if ($status === 'signed') {
        return '';
    }
    if ($status === 'revoked') {
        return 'Länken är återkallad. Be oss skicka en ny om du behöver signera.';
    }
    if ($status === 'expired' || fullmakt_is_expired($doc, $now)) {
        return 'Länken har gått ut. Be oss skicka en ny.';
    }
    if ($status === 'draft') {
        return 'Dokumentet är inte skickat ännu.';
    }

    return '';
}

/** Förvalt läge på kundsidan. Rita, inte Skriv. */
function fullmakt_sign_mode_default(): string
{
    return 'rita';
}

function fullmakt_sign_chooser_html(string $button, string $fontBase): string
{
    $button = trim($button) !== '' ? $button : 'Signera dokumentet';
    $font = rtrim($fontBase, '/') . '/assets/fonts/GreatVibes-Regular.woff2';
    $mode = fullmakt_sign_mode_default();
    ob_start();
    ?>
    <h2>Underskrift</h2>
    <p class="help" id="sign-valj">Välj ett sätt</p>
    <style>
    @font-face {
        font-family: "Great Vibes";
        src: url("<?= e($font) ?>") format("woff2");
        font-weight: 400;
        font-style: normal;
        font-display: swap;
    }
    </style>
    <div class="sign-modes" role="group" aria-label="Välj ett sätt" data-default-mode="<?= e($mode) ?>">
        <button type="button" id="mode-rita" class="sign-mode<?= $mode === 'rita' ? ' is-on' : '' ?>" aria-pressed="<?= $mode === 'rita' ? 'true' : 'false' ?>">Rita</button>
        <button type="button" id="mode-skriv" class="sign-mode<?= $mode === 'skriv' ? ' is-on' : '' ?>" aria-pressed="<?= $mode === 'skriv' ? 'true' : 'false' ?>">Skriv</button>
    </div>
    <div id="yta-rita" class="sign-yta"<?= $mode === 'rita' ? '' : ' hidden' ?>>
        <div class="pad-wrap">
            <canvas id="pad" width="640" height="220" aria-label="Signatur"></canvas>
            <div class="sign-line" aria-hidden="true"></div>
        </div>
        <div class="sign-rita-tools">
            <p class="sign-hint">Signera ovanför linjen</p>
            <button type="button" class="ghost" id="rensa">Rensa</button>
        </div>
    </div>
    <div id="yta-skriv" class="sign-yta"<?= $mode === 'skriv' ? '' : ' hidden' ?>>
        <label class="skriv" for="skriv-namn">Skriv namn
            <input id="skriv-namn" type="text" maxlength="80" autocomplete="name" placeholder="För- och efternamn" enterkeyhint="done">
        </label>
        <p class="sign-preview" id="sign-preview" aria-live="polite"></p>
        <p class="sign-hint">Namnet visas i skrivstil. Ritningen används inte.</p>
    </div>
    <input type="hidden" name="underskrift" id="underskrift" value="">
    <input type="hidden" name="sign_mode" id="sign-mode" value="<?= e($mode) ?>">
    <input type="hidden" name="dev_tz" id="dev-tz" value="">
    <input type="hidden" name="dev_lang" id="dev-lang" value="">
    <input type="hidden" name="dev_scr" id="dev-scr" value="">
    <button type="submit" class="primary" id="skicka" disabled><?= e($button) ?></button>
    <?php
    return (string) ob_get_clean();
}

function fullmakt_mark_opened(string $token): bool
{
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', $token) ?? '';
    if ($token === '' || !function_exists('fullmakt_load_doc') || !function_exists('fullmakt_save_pending')) {
        return false;
    }
    $doc = fullmakt_load_doc($token);
    if (!is_array($doc)) {
        return false;
    }
    $status = strtolower(trim((string) ($doc['status'] ?? '')));
    if (in_array($status, ['signed', 'draft', 'revoked', 'expired'], true) || fullmakt_is_expired($doc)) {
        return false;
    }
    $changed = false;
    if (trim((string) ($doc['viewed_at'] ?? '')) === '') {
        $doc['viewed_at'] = fullmakt_status_now()->format(DateTimeInterface::ATOM);
        $changed = true;
    }
    if ($status === 'pending' || $status === '') {
        $doc['status'] = 'opened';
        $changed = true;
    }
    if (!$changed) {
        return true;
    }
    $doc['token'] = $token;
    try {
        fullmakt_save_pending($doc);
    } catch (Throwable) {
        return false;
    }

    return true;
}

function fullmakt_persist_expired(string $token): void
{
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', $token) ?? '';
    if ($token === '' || !function_exists('fullmakt_load_doc') || !function_exists('fullmakt_save_pending')) {
        return;
    }
    $doc = fullmakt_load_doc($token);
    if (!is_array($doc)) {
        return;
    }
    $status = strtolower(trim((string) ($doc['status'] ?? '')));
    if (in_array($status, ['signed', 'revoked', 'expired'], true) || !fullmakt_is_expired($doc)) {
        return;
    }
    $doc['token'] = $token;
    $doc['status'] = 'expired';
    if (trim((string) ($doc['expired_at'] ?? '')) === '') {
        $doc['expired_at'] = fullmakt_status_now()->format(DateTimeInterface::ATOM);
    }
    try {
        fullmakt_save_pending($doc);
    } catch (Throwable) {
    }
}
