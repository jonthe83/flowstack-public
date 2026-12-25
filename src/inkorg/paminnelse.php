<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Inkorg: «Påminn mig om inget svar». Efter ett skickat svar kan användaren välja 2 dagar, 3 dagar, 1 vecka eller eget
 * datum. När datumet kommit och kunden inte svarat öppnas ärendet igen (Behöver svar och Att göra). Svarar kunden
 * före datumet avbryts påminnelsen. Koden här ÄNDRAR BARA intern status och påminnelseraden: den skickar aldrig
 * mejl, SMS eller webhook och anropar ingen sändväg (spärrat av tests/inkorg_paminnelse_test.php). Ingen SQL här:
 * den ligger i FlowInkorgPaminRepository.
 *
 * shortcut: förfallna påminnelser upptäcks när Inkorgen, Att göra eller Översikten laddas (flow_inkorg_pamin_sweep),
 * inte av ett tickjobb. Datumet är ett dygn, så det räcker; sidomenyns räknare är rätt först efter första sidladdningen
 * på dagen. Uppgradera till tickjobb (budget i perf_gate_test) bara om någon vill ha räknaren utan sidladdning.
 */

require_once __DIR__ . '/PaminnelseRepository.php';

function flow_inkorg_pamin_repo(): FlowInkorgPaminRepository
{
    return new FlowInkorgPaminRepository(flow_store()->pdo());
}

function flow_inkorg_pamin_zone(): DateTimeZone
{
    return new DateTimeZone('Europe/Stockholm');
}

/** Idag som Y-m-d i Europe/Stockholm. $now = unix-tid (tester). */
function flow_inkorg_pamin_today(?int $now = null): string
{
    return (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(flow_inkorg_pamin_zone())->format('Y-m-d');
}

/** Nu som «Y-m-d H:i:s» i Europe/Stockholm (kolumnformatet). */
function flow_inkorg_pamin_stamp(?int $now = null): string
{
    return (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(flow_inkorg_pamin_zone())->format('Y-m-d H:i:s');
}

/**
 * Valet i svarsrutan till ett datum (Y-m-d). '' eller 'none' = ingen påminnelse (standard) och ger ''.
 * '2d', '3d', '1w' räknas från idag; 'custom' tar $custom (Y-m-d), som måste vara efter idag och högst ett år fram.
 * Kastar InvalidArgumentException med svensk text. Körs FÖRE sändningen så att ett felaktigt val aldrig ger ett halvt jobb.
 */
function flow_inkorg_pamin_due(string $choice, string $custom = '', ?int $now = null): string
{
    $choice = trim($choice);
    if ($choice === '' || $choice === 'none') {
        return '';
    }
    $today = new DateTimeImmutable(flow_inkorg_pamin_today($now), flow_inkorg_pamin_zone());
    $days = ['2d' => 2, '3d' => 3, '1w' => 7][$choice] ?? null;
    if ($days !== null) {
        return $today->modify('+' . $days . ' days')->format('Y-m-d');
    }
    if ($choice !== 'custom') {
        throw new InvalidArgumentException('Välj 2 dagar, 3 dagar, 1 vecka eller ett eget datum.');
    }
    $custom = trim($custom);
    $dt = preg_match('/^\d{4}-\d{2}-\d{2}$/', $custom) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $custom, flow_inkorg_pamin_zone()) : false;
    $errors = DateTimeImmutable::getLastErrors();
    $bad = is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);
    if (!$dt instanceof DateTimeImmutable || $bad || $dt->format('Y-m-d') !== $custom) {
        throw new InvalidArgumentException('Ange datum för påminnelsen som ÅÅÅÅ-MM-DD.');
    }
    if ($dt <= $today) {
        throw new InvalidArgumentException('Välj ett datum längre fram än idag.');
    }
    if ($dt > $today->modify('+1 year')) {
        throw new InvalidArgumentException('Påminnelsen kan ligga högst ett år fram.');
    }

    return $custom;
}

/** «sön 20 dec» (utan veckodag: «20 dec»). */
function flow_inkorg_pamin_date_label(string $ymd, bool $weekday = true): string
{
    return function_exists('flow_calendar_sv_date') ? flow_calendar_sv_date($ymd, $weekday) : $ymd;
}

/**
 * Efter att svaret är skickat (aldrig före): rensar «Inget svar sedan»-märket från tidigare påminnelse och sparar den nya.
 * Fel fångas: ett påminnelsefel får aldrig påverka ett redan skickat svar. Returnerar '' eller en mening för flashen.
 * Medvetet beteende: skickas ett nytt svar UTAN påminnelse ligger en tidigare väntande påminnelse kvar (bara utlösta
 * rensas). Den gäller fortfarande tråden och kan ändras eller tas bort på märket; kundens svar avbryter den.
 *
 * @param array<string, mixed> $sent raden från flow_inkorg_send_in_thread (id, sent_at, already_sent)
 */
function flow_inkorg_pamin_after_send(string $tid, array $sent, string $due, string $author): string
{
    if ($tid === '' || !empty($sent['already_sent']) || (string) ($sent['id'] ?? '') === '') {
        return '';
    }
    try {
        $repo = flow_inkorg_pamin_repo();
        $at = strtotime((string) ($sent['sent_at'] ?? '')) ?: time();
        $now = flow_inkorg_pamin_stamp($at);
        if ($due === '') {
            $repo->clearFired($tid, $now);

            return '';
        }
        $repo->replaceWith($tid, (string) $sent['id'], $due, $author, $now);

        return '';
    } catch (Throwable $e) {
        error_log('inkorg_paminnelse: ' . substr($e->getMessage(), 0, 200)); // aldrig meddelandetext
    }

    return $due !== '' ? ' Påminnelsen kunde inte sparas.' : '';
}

/** Behörighet som övriga trådåtgärder: tråden ska finnas hos aktuell tenant och användarens bolag. */
function flow_inkorg_pamin_require_thread(string $tid): void
{
    $tid = trim($tid);
    if ($tid === '' || flow_inkorg_thread_one($tid) === null) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }
    flow_inkorg_require_thread_company($tid);
}

/** Ändrar datumet på ärendets väntande påminnelse (valet som i svarsrutan). Returnerar flash. */
function flow_inkorg_pamin_change(string $tid, string $choice, string $custom): string
{
    flow_inkorg_pamin_require_thread($tid);
    $due = flow_inkorg_pamin_due($choice, $custom);
    if ($due === '') {
        throw new InvalidArgumentException('Välj ett nytt datum.');
    }
    if (!flow_inkorg_pamin_repo()->changeDue($tid, $due)) {
        throw new InvalidArgumentException('Påminnelsen finns inte längre.');
    }

    return 'Påminnelsen ändrad till ' . flow_inkorg_pamin_date_label($due) . '.';
}

/** Tar bort ärendets väntande påminnelse (raden finns kvar som cancelled/removed). Returnerar flash. */
function flow_inkorg_pamin_delete(string $tid): string
{
    flow_inkorg_pamin_require_thread($tid);
    if (!flow_inkorg_pamin_repo()->cancelPending($tid, 'removed', flow_inkorg_pamin_stamp())) {
        throw new InvalidArgumentException('Påminnelsen finns inte längre.');
    }

    return 'Påminnelsen borttagen.';
}

/**
 * Märket under det skickade svaret: «Påminnelse sön 20 dec om inget svar», eller null. Med $thread (redan inläst, ingen
 * extra fråga) visas inget märke när kunden skrivit efter att påminnelsen sattes (sopningen avbryter den vid nästa läsning).
 *
 * @param array<string, mixed>|null $thread
 * @return array{due:string,label:string}|null
 */
function flow_inkorg_pamin_badge(string $tid, ?array $thread = null): ?array
{
    $row = flow_inkorg_pamin_repo()->pendingFor($tid);
    if ($row === null) {
        return null;
    }
    if ($thread !== null) {
        $setTs = (new DateTimeImmutable((string) $row['set_at'], flow_inkorg_pamin_zone()))->getTimestamp();
        if (flow_inkorg_pamin_customer_replied($thread, $setTs)) {
            return null;
        }
    }
    $due = (string) $row['due_date'];

    return ['due' => $due, 'message_id' => (string) $row['message_id'], 'label' => 'Påminnelse ' . flow_inkorg_pamin_date_label($due) . ' om inget svar'];
}

/**
 * Utlösta påminnelser för tråd-id (ett svep, bara läsning) till Att göra: tråd-id => «Inget svar sedan 17 dec».
 *
 * Bara påminnelser som löst ut de senaste 30 dagarna (räknat från $now, annars nu).
 *
 * @param list<string> $tids
 * @return array<string, string>
 */
function flow_inkorg_pamin_fired_for(array $tids, ?int $now = null): array
{
    $out = [];
    $fired = flow_inkorg_pamin_repo()->firedFor($tids, $now);
    $since = [];
    foreach ($fired as $row) {
        $since[] = substr((string) $row['set_at'], 0, 10);
    }
    $msgs = [];
    if ($since !== []) {
        try { // ett svep: kunden som svarat efter att påminnelsen löst ut ska inte se «Inget svar sedan»
            $day = date('Y-m-d', strtotime(min($since) . ' -1 day') ?: 0);
            $msgs = flow_inbox_messages(flow_store()->pdo())->messagesSince(array_map('strval', array_keys($fired)), $day);
        } catch (Throwable) {
            $msgs = []; // shortcut: utan meddelandetabellen visas etiketten som förut
        }
    }
    foreach ($fired as $tid => $row) {
        $setTs = (new DateTimeImmutable((string) $row['set_at'], flow_inkorg_pamin_zone()))->getTimestamp();
        if (flow_inkorg_pamin_customer_replied(['messages' => $msgs[(string) $tid] ?? []], $setTs)) {
            continue;
        }
        $out[(string) $tid] = 'Inget svar sedan ' . flow_inkorg_pamin_date_label(substr((string) $row['set_at'], 0, 10), false);
    }

    return $out;
}

/** Har kunden skrivit i tråden efter $sinceTs? Egna mejl, utgående och brevlådor räknas inte. @param array<string, mixed> $thread */
function flow_inkorg_pamin_customer_replied(array $thread, int $sinceTs): bool
{
    foreach ((array) ($thread['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $source = (string) ($m['source'] ?? '');
        $from = (string) ($m['from'] ?? '');
        if (str_starts_with($source, 'outbound-') || $source === 'manual-case'
            || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from))
            || (function_exists('flow_inkorg_mailbox_address') && flow_inkorg_mailbox_address($from))) {
            continue;
        }
        $ts = strtotime((string) ($m['received_at'] ?? ''));
        if ($ts !== false && $ts > $sinceTs) {
            return true;
        }
    }

    return false;
}

/**
 * Anropas av sidorna (Inkorg, Att göra, Översikten): sopar bara när Inkorg-modulen är på. En indexerad förkoll först,
 * så att Att göra och Översikten inte laddar hela Inkorgen när inget är förfallet.
 */
function flow_inkorg_pamin_sweep_page(): void
{
    if (function_exists('flow_app_module_on') && !flow_app_module_on('inkorg')) {
        return;
    }
    try {
        if (flow_inkorg_pamin_repo()->due(flow_inkorg_pamin_today(), 1) === []) {
            return;
        }
        require_once dirname(__DIR__) . '/inkorg.php'; // trådfunktionerna laddas lat
    } catch (Throwable) {
        return;
    }
    flow_inkorg_pamin_sweep();
}

/**
 * Sopning vid läsning: förfallna väntande påminnelser (högst 10 per anrop, bara aktuell tenant).
 * Kunden har svarat => påminnelsen avbryts och ärendet lämnas ifred. Annars öppnas ärendet igen (status open, parkering
 * borttagen) och raden blir fired. Skickar ingenting. Fel i en rad loggas utan innehåll och stoppar inte sidan.
 * Högst en gång per begäran och tenant. Returnerar antal öppnade ärenden.
 */
function flow_inkorg_pamin_sweep(?int $now = null): int
{
    $key = flow_tenant_param() . '|' . flow_inkorg_pamin_today($now);
    if (($GLOBALS['_FLOW_PAMIN_SWEPT'] ?? '') === $key) {
        return 0;
    }
    $GLOBALS['_FLOW_PAMIN_SWEPT'] = $key;
    $opened = 0;
    try {
        $repo = flow_inkorg_pamin_repo();
        $stamp = flow_inkorg_pamin_stamp($now);
        foreach ($repo->due(flow_inkorg_pamin_today($now), 10) as $row) {
            try {
                $tid = (string) $row['thread_id'];
                $id = (int) $row['id'];
                $t = flow_inkorg_thread_one($tid);
                if ($t === null || !empty($t['deleted'])) {
                    $repo->finish($id, 'cancelled', 'removed', $stamp);
                    continue;
                }
                $since = (new DateTimeImmutable((string) $row['set_at'], flow_inkorg_pamin_zone()))->getTimestamp();
                if (flow_inkorg_pamin_customer_replied($t, $since)) {
                    $repo->finish($id, 'cancelled', 'customer_reply', $stamp);
                    continue;
                }
                if ((string) ($t['status'] ?? 'open') !== 'open') {
                    flow_inkorg_thread_write($tid, static function (array $x): array {
                        $x['status'] = 'open';
                        unset($x['park_until'], $x['waiting_until']);
                        $x['updated_at'] = date('c');

                        return $x;
                    });
                    $opened++;
                }
                $repo->finish($id, 'fired', '', $stamp);
            } catch (Throwable $e) {
                error_log('inkorg_paminnelse: sopning ' . substr($e->getMessage(), 0, 200));
            }
        }
    } catch (Throwable $e) {
        error_log('inkorg_paminnelse: sopning ' . substr($e->getMessage(), 0, 200));
    }

    return $opened;
}
