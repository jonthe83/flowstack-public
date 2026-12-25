<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

require_once __DIR__ . '/ContactsDomain.php';
require_once __DIR__ . '/ContactNotes.php';

/**
 * Kontakternas skriv-API. Inloggningen är samma som resten av appen.
 * CLI-tester går förbi kakan tills de uttryckligen ber om kontrollen.
 */
function flow_contacts_api_authorize(): void
{
    if (PHP_SAPI === 'cli' && empty($GLOBALS['_FLOW_CONTACTS_API_CHECK_AUTH'])) {
        return;
    }
    if (function_exists('flow_auth_ok') && !flow_auth_ok()) {
        throw new RuntimeException('Inte inloggad.');
    }
}

/** @param array<string, mixed> $post @return array<string, mixed> */
function flow_contacts_api_save(array $post): array
{
    flow_contacts_api_authorize();
    $row = flow_kontakt_save_input($post);

    return is_array($row) ? $row : [];
}

/** Daterad anteckning på en kontakt. Bara id och body läses ur POST; tenant och författare kommer från servern och inloggningen. @param array<string, mixed> $post @return array<string, mixed> */
function flow_contacts_api_note_add(array $post): array
{
    flow_contacts_api_authorize();
    $pdo = flow_contact_store_pdo();
    if (!$pdo instanceof PDO) {
        throw new InvalidArgumentException('Kunde inte spara anteckningen.');
    }
    $id = trim((string) ($post['id'] ?? ''));
    $name = function_exists('flow_chrome_user_name') ? flow_chrome_user_name() : '';
    $email = (string) (function_exists('flow_auth_user_email') ? flow_auth_user_email() : '');
    flow_kontakt_note_add($pdo, $id, (string) ($post['body'] ?? ''), $name !== '' ? $name : $email, $email);

    return ['id' => $id];
}

function flow_contacts_api_delete(string $id): void
{
    flow_contacts_api_authorize();
    flow_kontakt_delete($id);
}

/** Återställ en mjukt raderad kontakt (hela raden, personnummer och adresser). Samma behörighet som borttagning. */
function flow_contacts_api_restore(string $id): void
{
    flow_contacts_api_authorize();
    $id = trim($id);
    $arch = $id === '' ? null : flow_kontakter_deleted_row($id);
    $row = is_array($arch) ? json_decode((string) ($arch['row_json'] ?? ''), true) : null;
    if (!is_array($arch) || (function_exists('flow_record_company_allowed') && !flow_record_company_allowed(is_array($row) ? ($row['company'] ?? null) : null))) {
        throw new InvalidArgumentException('Kontakten finns inte bland de raderade.');
    }
    if (!flow_kontakter_restore_deleted($id)) {
        throw new RuntimeException('Kontakten kunde inte återställas.');
    }
}

function flow_contacts_api_reveal_pnr(string $id, string $slot): string
{
    flow_contacts_api_authorize();

    return flow_kontakt_reveal_personnummer($id, $slot);
}
