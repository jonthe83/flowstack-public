<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Vem som är ansvarig för ärendet bakom ett AI-utkast, och vem som därmed får godkänna eller avvisa det.
 * Ansvarig är fritext (namn, person-id eller e-post) på ärendet. Allt här är läsning: befintliga funktioner anropas och
 * läsningen går via ägarnas repositorier (inkorg, affärer, påminnelser, bokningar; för trådar ligger ansvarig i radens row_json), alla med tenant_id = flow_tenant_param(). Vid fel, okänd typ eller saknad funktion ger uppslaget
 * en tom lista, och då får bara admin avgöra (stängt som förval).
 */

/** Fritext (en eller flera, komma- eller JSON-separerade) till rena strängar, tomma bort. @return list<string> */
function flow_ai_assignee_list(mixed $raw): array
{
    $names = [];
    foreach ((is_array($raw) ? $raw : [$raw]) as $item) {
        if (is_array($item)) {
            $names = array_merge($names, flow_ai_assignee_list($item));
            continue;
        }
        $text = trim((string) $item);
        if ($text === '') {
            continue;
        }
        $decoded = $text[0] === '[' ? json_decode($text, true) : null;
        foreach (is_array($decoded) ? flow_ai_assignee_list($decoded) : (preg_split('/\s*,\s*/', $text) ?: []) as $name) {
            if ($name !== '') {
                $names[] = $name;
            }
        }
    }

    return array_values(array_unique($names));
}

/**
 * Ansvariga för ärendet som en referens pekar på. Vitlista över typer, id valideras. Tom lista = ingen känd ansvarig.
 *
 * @return list<string>
 */
function flow_ai_ref_assignees(string $refKind, string $refId): array
{
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $refId) !== 1) {
        return [];
    }
    try {
        $tenant = flow_tenant_param();
        $numeric = preg_match('/^\d{1,18}$/', $refId) === 1;
        switch ($refKind) {
            case 'thread': // sidan ai-medarbetare laddar bara kärnfilerna, så repositoriet laddas här (ren läsning, tenant_id i satsen)
                require_once dirname(__DIR__) . '/Inbox/Repository/ThreadRepository.php';
                $json = flow_inbox_threads(flow_store()->pdo())->threadRowJson($refId);
                $row = is_string($json) ? json_decode($json, true) : null;

                return is_array($row) ? flow_ai_assignee_list([$row['assignee'] ?? '']) : [];
            case 'deal': // FlowDealRepository::find filtrerar på tenant_id = ? och deleted_at IS NULL
                if (!$numeric) {
                    return [];
                }
                require_once dirname(__DIR__) . '/deals/repository.php';
                $row = flow_deal_repo(flow_store()->pdo())->find((int) $refId);

                return is_array($row) ? flow_ai_assignee_list([$row['assignee'] ?? '']) : [];
            case 'reminder': // enda stället med påminnelse-SQL är ReminderRepository: katalogsatsen filtrerar på tenant_id = ?
                if (!$numeric) {
                    return [];
                }
                require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';
                $st = ReminderRepository::prepare(flow_store()->pdo(), 'r1f89793f84');
                $st->execute([$tenant, $refId]);
                $row = $st->fetch(PDO::FETCH_ASSOC);

                return is_array($row) ? flow_ai_assignee_list([$row['assignees'] ?? '', $row['assignee'] ?? '']) : [];
            case 'booking': // FlowBookingRepository::oneSelected filtrerar på tenant_id = ?
                if (!$numeric) {
                    return [];
                }
                require_once dirname(__DIR__) . '/bookings/repository.php';
                $row = flow_booking_repository(flow_store()->pdo())->oneSelected('assignee, assignees', (int) $refId);

                return is_array($row) ? flow_ai_assignee_list([$row['assignees'] ?? '', $row['assignee'] ?? '']) : [];
            default:
                return [];
        }
    } catch (Throwable) {
        return [];
    }
}

/** Gemener för jämförelsen. */
function flow_ai_fold(string $s): string
{
    return mb_strtolower(trim($s), 'UTF-8');
}

/**
 * Strikt träff: hela person-id, hela namnet eller hela e-postadressen, skiftlägesokänsligt. Inga alias, inga förnamn och ingen
 * lokaldel (flow_person_alias_matches släpper in sådant, så två personer som heter «Anna» skulle båda räknas som ansvariga).
 *
 * @param array<string, mixed> $person
 * @param list<string> $assignees
 */
function flow_ai_person_is_assignee(array $person, array $assignees): bool
{
    $mine = [];
    foreach (['id', 'name', 'email'] as $k) {
        $v = flow_ai_fold((string) ($person[$k] ?? ''));
        if ($v !== '') {
            $mine[] = $v;
        }
    }
    foreach ($assignees as $a) {
        $a = flow_ai_fold($a);
        if ($a !== '' && in_array($a, $mine, true)) {
            return true;
        }
    }

    return false;
}

/**
 * Den enda behörighetsfunktionen för beslut: admin, eller den säkert identifierade person som är ansvarig för utkastets ärende.
 * Ansvarig slås upp färskt vid varje anrop (ingen snapshot), så en omtilldelning gäller direkt.
 *
 * @param array<string, mixed> $draft rad ur ai_drafts (ref_kind, ref_id)
 * @param array<string, mixed>|null $person flow_personal_login_person(), null = ingen säker identitet
 */
function flow_ai_may_decide(array $draft, bool $admin, ?array $person): bool
{
    if ($admin) {
        return true;
    }
    if ($person === null) {
        return false;
    }

    return flow_ai_person_is_assignee($person, flow_ai_ref_assignees((string) ($draft['ref_kind'] ?? ''), (string) ($draft['ref_id'] ?? '')));
}
