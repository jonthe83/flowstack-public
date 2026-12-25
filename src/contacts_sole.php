<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/contacts_strict.php';
require_once __DIR__ . '/contacts_copies.php';
require_once __DIR__ . '/contacts_sole_audit.php';
require_once __DIR__ . '/snapshots.php';

/**
 * Spår D. CONTACTS_SOLE är på som kodstandard och gör kontakten till enda läskälla
 * för kundfält på påminnelser, ordrar, bokningar, kalender och inkorgens kundpanel.
 * $GLOBALS, env 1/true eller 0/false, privat/flags.json och en contacts_sole-rad
 * 0 eller 1 vinner över kodstandarden, i den ordningen. Filen 0 är rollback.
 * Saknas raden gäller kodstandarden.
 * Migreringen fyller bara tom contact_id. En befintlig länk skrivs aldrig över.
 * Avvikelser listas. Skrivningen rör bara contact_id, inte updated_at.
 * Före-bilden, länkarna, skapade kontakter och fastighetsändringar ligger i contacts_sole_undo.
 * Tabellen finns i MySQL och sqlite. dry=1 räknar planen även utan flaggan.
 * dry=0 för migreringen kräver CONTACTS_SOLE=1 och MySQL.
 * sole_fill_empty, sole_resnapshot och pnr_ambiguous_resolve kräver inte flaggan.
 * Deras dry=0 stoppas av flow_contacts_sole_write_error. Inget personnummer lämnar svaret.
 * sole_undo_rows, link_compare, pnr_ambiguous_list och contacts.sole_audit läser bara.
 * pnr_ambiguous_list använder samma villkor som pnr_name_ambiguous.
 * Varje rad säger varför ordern är kvar, per ägarplats, utan personnummer.
 * Den skriver inget. Inget personnummer lämnar svaret, inte maskat och inte i logg.
 * pnr_fix skriver bara ett kontrollerat nummer från Fortnox till ägarplats 1 eller 2
 * när ordern är tvetydig, kontakten stämmer och kundnumret redan ligger på ordern
 * eller kontakten. Skrivningen går genom flow_kontakt_save_input.
 * dry=1 skriver inte. Svaret är ok eller ett fel utan numret.
 * Ångerloggen har vem, tid, order, kontakt, plats och resultat, och den tomma före-bilden.
 * kontakter.owner_pnr_fill fyller tomt ägarnummer och tom fastighetsbeteckning från order och fullmakt.
 * Den skriver inte över ifyllda värden. pnr_name_ambiguous hoppas över och listas som id.
 * En ägare med giltigt personnummer är inte tvetydig när för- och efternamn stämmer
 * (mellannamn räknas inte) eller när platsen sparats i Kontakter efter ordern.
 * Svaret har bara antal och id. Ångerloggen får HMAC, inte numret.
 * sole_undo_rows och link_compare skriver inte värden, bara id och ja/nej.
 * sole_paint_resolve skriver orderns kopia till kontakten bara när ordern är nyare.
 * order_ts är orderns updated_at, annars created_at. contact_ts är senaste riktiga
 * ändringen. sole_undo och sole_resnapshot räknas inte: ångrade rader och
 * snapshot-rader bidrar inte, och sole_undo skriver tillbaka det gamla updated_at.
 * Saknas det i före-bilden ignoreras en klocka som bara är nyare än den ångrade batchen.
 * Adress jämförs del för del mot visningen. Delar ordern saknar rörs inte.
 * JSON-läget kan bara köras torrt.
 * Med flaggan på lagras personnummer som 12 siffror. Utan flaggan gäller dagens format.
 * Ångerloggen får HMAC i stället för numret. Saknas nyckel utelämnas fältet.
 * Inga personnummer lämnar den här filen.
 */

const FLOW_CONTACTS_SOLE_KEY = 'contacts_sole';
require_once __DIR__ . '/contacts_sole/flagga_installning.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/vy_cache.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/id_urval.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/obunden_vy.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/namn_klass.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/visningsnamn.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/order_strip.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/bokning_syskon.php'; // uppdelning

/**
 * @return list<array{id:int,names:list<string>,emails:list<string>}>
 */
function flow_contacts_sole_booking_reminder_rows(int $bookingId): array
{
    if ($bookingId <= 0) {
        return [];
    }
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
        if (!$store instanceof FlowPdoStore) {
            return [];
        }
        $pdo = $store->pdo();
        $copy = flow_copy_select($pdo, 'reminders', ['customer_name', 'email']);
        $stmt = $pdo->prepare('SELECT id, ' . $copy . flow_reminder_sql('r238845f838'));
        $stmt->execute([flow_tenant_param(), $bookingId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $names = [];
            $name = flow_contacts_sole_linked_text($row['customer_name'] ?? null);
            if ($name !== '') {
                $names[] = $name;
            }
            $mail = [];
            $email = flow_contacts_sole_linked_text($row['email'] ?? null);
            if ($email !== '') {
                $mail[] = $email;
            }
            $out[] = ['id' => $id, 'names' => $names, 'emails' => $mail];
        }

        return $out;
    } catch (Throwable) {
        return [];
    }
}

require_once __DIR__ . '/contacts_sole/malning_bokning.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/mottagare_kopia.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/pnr_hjalp.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/mottagare_person.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/mottagare_apply.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/inkorg_vy.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/rakna_verifiera.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/pnr_tvetydig_lista.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/pnr_fix.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/plan_migrera.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/fyll_tomma.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/pnr_upplos.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/undo_lank.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/malning.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/dispatch.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/agar_pnr_fyll.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/lank_post.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/undo_batch.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/undo_snapshot.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/undo_kor.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/inflode_pnr.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/inflode_fastighet.php'; // uppdelning
require_once __DIR__ . '/contacts_sole/spegla_inkorg.php'; // uppdelning
