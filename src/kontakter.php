<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/test_lead_address.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/idnr.php';
require_once __DIR__ . '/contact_secondary.php';
require_once __DIR__ . '/kontakt_modules.php';
require_once __DIR__ . '/contacts/PropertyLookup.php';
require_once __DIR__ . '/kontakt_ext.php';

/**
 * Kontakter (steg 1). En kontakt är en adress med en eller två ägare.
 * Andra poster lagrar contact_id. Med CONTACTS_SOLE=1 läses kundfälten därifrån.
 * Utan flaggan läses de egna kopiorna som förut.
 * Personnummer skrivs bara i den här filen på servern, aldrig i logg eller hooksvar.
 */
require_once __DIR__ . '/kontakter/lager.php'; // uppdelning
require_once __DIR__ . '/kontakter/ort_text.php'; // uppdelning
require_once __DIR__ . '/kontakter/namn_adress.php'; // uppdelning

/**
 * Den enda normaliseringen av e-post som kontaktnyckel. Trim, gemener, «Namn <a@example.com>» och
 * mailto: skalas av. Tomt eller ogiltigt (inget eller flera @, blanktecken, tom lokal del
 * eller domän) blir ''. Tom sträng är aldrig en nyckel. Kontakter utan mejl matchas vidare
 * på telefon och namn (flow_kontakt_find) och har ingen unik nyckel.
 */
function flow_kontakt_email(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (preg_match('/<([^<>]+)>\s*$/u', $raw, $m) === 1) {
        $raw = trim($m[1]);
    }
    if (stripos($raw, 'mailto:') === 0) {
        $raw = trim(substr($raw, 7));
    }
    $raw = flow_norm_email($raw);
    if (substr_count($raw, '@') !== 1 || preg_match('/\s/u', $raw) === 1) {
        return '';
    }
    [$local, $domain] = explode('@', $raw, 2);
    if ($local === '' || $domain === '') {
        return '';
    }
    return $raw;
}

require_once __DIR__ . '/kontakter/kanal_norm.php'; // uppdelning
require_once __DIR__ . '/kontakter/namn_skrap.php'; // uppdelning
require_once __DIR__ . '/kontakter/intern_testdata.php'; // uppdelning
require_once __DIR__ . '/kontakter/kallor_forbered.php'; // uppdelning
require_once __DIR__ . '/kontakter/sok_hitta.php'; // uppdelning
require_once __DIR__ . '/kontakter/rad_kanal.php'; // uppdelning
require_once __DIR__ . '/kontakter/fyll.php'; // uppdelning
require_once __DIR__ . '/kontakter/ateranvand.php'; // uppdelning
require_once __DIR__ . '/kontakter/hitta_eller_skapa.php'; // uppdelning
require_once __DIR__ . '/kontakter/stampla.php'; // uppdelning
require_once __DIR__ . '/kontakter/kalla_samla.php'; // uppdelning
require_once __DIR__ . '/kontakter/grupp_namn.php'; // uppdelning
require_once __DIR__ . '/kontakter/grupp_agare.php'; // uppdelning
require_once __DIR__ . '/kontakter/grupp_kallor.php'; // uppdelning
require_once __DIR__ . '/kontakter/dela_kanal.php'; // uppdelning
require_once __DIR__ . '/kontakter/korning_hjalp.php'; // uppdelning
require_once __DIR__ . '/kontakter/rapport.php'; // uppdelning
require_once __DIR__ . '/kontakter/lank.php'; // uppdelning
require_once __DIR__ . '/kontakter/lank_grupper.php'; // uppdelning
require_once __DIR__ . '/kontakter/icke_kund.php'; // uppdelning
require_once __DIR__ . '/kontakter/rensa.php'; // uppdelning
require_once __DIR__ . '/kontakter/hamta_lista.php'; // uppdelning

/** Avbryter en lång läsning på MySQL/MariaDB. SQLite ignorerar det. */
function flow_pdo_read_budget(PDO $pdo, int $ms): void
{
    if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        return;
    }
    $ms = max(50, $ms);
    try {
        $pdo->exec('SET SESSION MAX_EXECUTION_TIME=' . $ms);
    } catch (Throwable) {
    }
    try {
        $pdo->exec('SET SESSION max_statement_time=' . max(1, (int) ceil($ms / 1000)));
    } catch (Throwable) {
    }
}

require_once __DIR__ . '/kontakter/lista_sok.php'; // uppdelning
require_once __DIR__ . '/kontakter/lank_kort.php'; // uppdelning
require_once __DIR__ . '/kontakter/spara.php'; // uppdelning
require_once __DIR__ . '/kontakt_store.php';
require_once __DIR__ . '/kontakter_sql_migrate.php';
require_once __DIR__ . '/kontakter_dedupe.php';
require_once __DIR__ . '/kontakter_conflicts.php';
require_once __DIR__ . '/kontakter_export.php';
