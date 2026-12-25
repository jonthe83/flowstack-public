<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Att göra: POST-åtgärder attgora.* (add, done, snooze, star, my_day, late_today, esign_remind, assign, kal_done, kal_add, kal_hide, in_done, inkorg_done, inkorg_snooze, undo). Anropas bara av dashboard_route
 * (efter inloggning och flow_gate), bara när flow_dashboard_att_gora_on() (kärnkund, inte begränsad roll), med flow_require_csrf().
 * Tenant och användare ur inloggningen. Egna uppgifter: id måste finnas i den egna listan. Inkorg: tråden måste finnas hos kunden
 * och höra till valt bolag. Inkorg skrivs med flow_inkorg_thread_face_save (Klart = closed, skjut upp = parkerad med datum, Ångra = open).
 * Inga utskick utom esign_remind (kräver confirm=1): den går till E-signeringens egen «Påmin nu» via dashboard_attgora_esign_remind(), som gör alla kontroller.
 * Svar: 303 till p=attgora med vyns f och grupp kvar (klart=<egen|inkorg|kal|in|tilld>:<id> ger Ångra-rutan).
 * Fält: add tar valfritt assignee (person-id, bara en kollega i tenantens flow_people(); annars nekas allt utan skrivning) och rep_freq/rep_every/
 * rep_unit/rep_wd/rep_dom/rep_end/rep_end_n/rep_end_until (återkommande och tilldelad ihop nekas). assign: id (egen uppgift), person (kollega; tomt = ta bort).
 * kal_done/kal_add/kal_hide: id = bokningsid, godkänns bara om bokningen är min rad/mitt förslag just nu (dashboard_attgora_kalender_*). in_done: id = «<by>|<id>».
 * undo: id med prefix egen: (även återkommande), tilld: (tar bort tilldelningen), kal:, in:, inkorg:. Okänt id eller fel prefix ger «Namnet saknas.» utan skrivning.
 */

/** Skjutdatum ur POST: «by» (2h, 1d, 1w) eller «due» (Y-m-d, inte före idag). Ger [datum Y-m-d, klockslag «Y-m-d H:i»]. Kastar InvalidArgumentException. @return array{0:string,1:string} */
function dashboard_attgora_post_when(array $post, ?DateTimeImmutable $now = null): array
{
    $now ??= new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get()));
    $by = (string) ($post['by'] ?? '');
    $mod = ['2h' => '+2 hours', '1d' => '+1 day', '1w' => '+1 week', 'nw' => 'next monday'][$by] ?? null;
    if ($mod !== null) {
        $at = $now->modify($mod);

        return [$at->format('Y-m-d'), $by === '2h' ? $at->format('Y-m-d H:i') : $at->format('Y-m-d')];
    }
    $due = trim((string) ($post['due'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) !== 1 || dashboard_attgora_egna_due_ok($due) === '' || $due < $now->format('Y-m-d')) {
        throw new InvalidArgumentException('Tiden är ogiltig.');
    }

    return [$due, $due];
}

function dashboard_attgora_post(): never
{
    flow_require_csrf();
    $vy = flow_dashboard_att_gora_vy(); // filter och gruppering ur formulärets adress
    $to = static fn (string $flash, string $klart = ''): never => flow_redirect(flow_url('index.php?' . http_build_query(array_filter(['p' => 'attgora'] + $vy + ['flash' => $flash, 'klart' => $klart], static fn (string $v): bool => $v !== ''))), 303);
    $action = (string) ($_POST['action'] ?? '');
    $id = trim((string) ($_POST['id'] ?? ''));
    try {
        switch ($action) {
            case 'attgora.add':
                $when = (string) ($_POST['when'] ?? '');
                $today = new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get()));
                $due = $when === 'imorgon' ? $today->modify('+1 day')->format('Y-m-d') : ($when === 'datum' ? trim((string) ($_POST['due'] ?? '')) : $today->format('Y-m-d'));
                $repOn = !in_array((string) ($_POST['rep_freq'] ?? ''), ['', 'none'], true);
                $rep = $repOn ? dashboard_attgora_egna_rep_from_post($_POST, $due) : null;
                if ($repOn && $rep === null) {
                    $to('Upprepningen är ogiltig.');
                }
                $person = trim((string) ($_POST['assignee'] ?? ''));
                if ($person !== '' && $rep !== null) {
                    $to('Återkommande uppgifter kan inte tilldelas.');
                }
                // Kollegan kontrolleras före skrivningen så att en nekad tilldelning inte lämnar en otilldelad uppgift efter sig.
                if ($person !== '' && $person !== (dashboard_attgora_tilldela_me()['id'] ?? '') && !in_array($person, array_column(dashboard_attgora_tilldela_colleagues(), 'id'), true)) {
                    $to('Namnet saknas.');
                }
                $new = dashboard_attgora_egna_add((string) ($_POST['title'] ?? ''), $due, null, $rep);
                $name = $person !== '' ? dashboard_attgora_tilldela_assign($new, $person) : '';
                $to($name !== null && $name !== '' ? 'Tilldelad.' : ($name === null ? 'Sparad, men inte tilldelad.' : 'Sparad.'), $name !== null && $name !== '' ? 'tilld:' . $new : '');
                // no break (to() lämnar aldrig)
            case 'attgora.assign':
                $name = dashboard_attgora_tilldela_assign($id, (string) ($_POST['person'] ?? ''));
                $to($name === null ? 'Namnet saknas.' : ($name === '' ? 'Tilldelningen är borttagen.' : 'Tilldelad.'), $name !== null && $name !== '' ? 'tilld:' . $id : '');
            case 'attgora.kal_done':
                $hit = dashboard_attgora_kalender_done($id);
                $to($hit ? 'Klar.' : 'Namnet saknas.', $hit ? 'kal:' . $id : '');
            case 'attgora.kal_add':
                $to(dashboard_attgora_kalender_add($id) !== null ? 'Sparad.' : 'Namnet saknas.');
            case 'attgora.kal_hide':
                $to(dashboard_attgora_kalender_hide($id) ? 'Dold.' : 'Namnet saknas.');
            case 'attgora.in_done':
                $hit = dashboard_attgora_tilldela_incoming_done($id);
                $to($hit ? 'Klar.' : 'Namnet saknas.', $hit ? 'in:' . $id : '');
            case 'attgora.done':
                $hit = dashboard_attgora_egna_done($id);
                $to($hit ? 'Klar.' : 'Namnet saknas.', $hit ? 'egen:' . $id : '');
            case 'attgora.snooze':
                $hit = dashboard_attgora_egna_snooze($id, dashboard_attgora_post_when($_POST)[1]);
                $to($hit ? 'Tid sparad.' : 'Namnet saknas.');
            case 'attgora.star':
                $to(dashboard_attgora_egna_star($id, (string) ($_POST['on'] ?? '') === '1') ? '' : 'Namnet saknas.');
            case 'attgora.my_day':
                $to(dashboard_attgora_egna_my_day($id, (string) ($_POST['on'] ?? '') === '1') ? '' : 'Namnet saknas.');
            case 'attgora.late_today':
                $to(dashboard_attgora_egna_late_today() > 0 ? 'Tid sparad.' : '');
            case 'attgora.esign_remind':
                $to((string) ($_POST['confirm'] ?? '') === '1' ? dashboard_attgora_esign_remind($id) : 'Bekräfta att påminnelsen ska skickas.');
            case 'attgora.inkorg_done':
            case 'attgora.inkorg_snooze':
            case 'attgora.undo':
                if (str_starts_with($id, 'egen:')) { // Ångra av egen uppgift (återkommande: tillbaka till förra tillfället)
                    $hit = $action === 'attgora.undo' && dashboard_attgora_egna_done(substr($id, 5), false);
                    $to($hit ? 'Öppen igen.' : 'Namnet saknas.');
                }
                if (str_starts_with($id, 'tilld:')) { // Ångra tilldelning: tilldelningen tas bort
                    $hit = $action === 'attgora.undo' && dashboard_attgora_tilldela_assign(substr($id, 6), '') !== null;
                    $to($hit ? 'Tilldelningen är borttagen.' : 'Namnet saknas.');
                }
                if (str_starts_with($id, 'kal:')) {
                    $hit = $action === 'attgora.undo' && dashboard_attgora_kalender_done(substr($id, 4), false);
                    $to($hit ? 'Öppen igen.' : 'Namnet saknas.');
                }
                if (str_starts_with($id, 'in:')) {
                    $hit = $action === 'attgora.undo' && dashboard_attgora_tilldela_incoming_done(substr($id, 3), false);
                    $to($hit ? 'Öppen igen.' : 'Namnet saknas.');
                }
                $tid = str_starts_with($id, 'inkorg:') ? substr($id, 7) : $id;
                $thread = dashboard_attgora_post_thread($tid);
                if ($thread === null) {
                    $to('Namnet saknas.');
                }
                $status = (string) (flow_inkorg_thread_meta($tid)['status'] ?? 'open');
                if ($action === 'attgora.inkorg_done') {
                    flow_inkorg_thread_face_save($tid, 'closed', '', null, true);
                    $to('Klar.', 'inkorg:' . $tid);
                }
                if ($action === 'attgora.undo') {
                    if ($status === 'closed') { // bara en stängd tråd öppnas igen
                        flow_inkorg_thread_face_save($tid, 'open', '', null);
                    }
                    $to('Öppen igen.');
                }
                if ($status === 'closed') {
                    $to('Namnet saknas.');
                }
                flow_inkorg_thread_face_save($tid, 'parked', dashboard_attgora_post_when($_POST)[0], null);
                $to('Tid sparad.');
        }
    } catch (InvalidArgumentException $e) { // ogiltig text/tid; FlowInkorgWriteException ärver hit
        $m = $e->getMessage();
        $to(in_array($m, ['Namnet saknas.', 'Texten är för lång.', 'Tiden är ogiltig.', 'Upprepningen är ogiltig.', 'Återkommande uppgifter kan inte tilldelas.'], true) ? $m : ''); // andra fel («För många uppgifter.», «Ingen användare.») har ingen flashtext: ingen flash
    }
    $to('Namnet saknas.'); // okänd attgora.*-åtgärd: ingenting skrivs
}
