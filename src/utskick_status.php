<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/notiser/NotisRepository.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/mail_transport/ses.php'; // flow_ses_campaign_topic_arn() (samma nyckel som webhookens kontroll)

/**
 * Två läsande kontroller för hook.php (samma token som queue.job_size_status). Inget skrivs, inget skickas.
 * Båda gäller bara den anropande kunden (flow_tenant_param()). Svaren har bara siffror, datum, 0/1 och
 * personalens visningsnamn, aldrig adresser, mottagare, texter eller konfigvärden.
 *
 * - utskick.sns_status: tar kampanjwebhooken (utskick/webhook.php) emot SES/SNS-händelser, och är TopicArn inställd?
 * - notiser.nonadmin_saves_status: har personal utan admin sparat offerttexter, svarsregler eller offert-PDF:er via Notiser?
 */

/**
 * mail_events har ingen leverantörskolumn. Webhookens händelser räknas därför för alla leverantörer:
 * levererad, studs och klagomål, plus öppning, klick och avregistrering med leverantörens meddelande-id (appens egna har
 * tomt id). Talet är en övre gräns för SES.
 *
 * @return array<string,mixed>
 */
function flow_utskick_sns_status(): array
{
    $out = ['ok' => true, 'read_only' => true, 'sns_events_30d' => 0, 'sns_last_at' => '', 'topic_arn_set' => flow_ses_campaign_topic_arn() !== '' ? 1 : 0];
    try {
        $pdo = flow_store()->pdo();
        $st = $pdo->prepare(
            "SELECT COUNT(*), MAX(happened_at) FROM mail_events WHERE tenant_id = ? AND (event_type IN ('delivered','bounce_hard','bounce_soft','complaint') OR (event_type IN ('open','click','unsubscribe') AND provider_message_id <> '')) AND happened_at >= ?"
        );
        $st->execute([flow_tenant_param(), date('Y-m-d H:i:s', time() - 30 * 86400)]);
        $r = $st->fetch(PDO::FETCH_NUM);
        if (is_array($r)) {
            $out['sns_events_30d'] = (int) $r[0];
            $out['sns_last_at'] = (int) $r[0] > 0 ? substr((string) $r[1], 0, 10) : '';
        }
    } catch (Throwable) {
        $out['sns_events_30d'] = -1; // tabellen saknas eller kunde inte läsas
    }

    return $out;
}

/** Visningsnamn om adressen tillhör personal utan admin, annars null (admin). Samma regler som flow_is_admin(), men för en adress. */
function flow_notiser_nonadmin_name(string $email): ?string
{
    $norm = flow_normalize_person_email($email);
    if ($norm !== null && in_array($norm, flow_admin_login_emails(), true)) {
        return null;
    }
    $person = $norm !== null ? flow_person_by_email($norm) : null;
    $name = trim((string) ($person['name'] ?? ''));

    return $name !== '' ? $name : 'okänd användare';
}

/**
 * Notiser-lagret sparar bara senaste sparningen per mall: för svarsregler och PDF:er är count en nedre gräns.
 *
 * @return array<string,mixed>
 */
function flow_notiser_nonadmin_saves_status(): array
{
    if (!function_exists('flow_notiser_store_read')) {
        require_once __DIR__ . '/notiser.php';
    }
    $days = 60;
    $cut = time() - $days * 86400;
    /** @var array<string,string> $saves nyckel actor|minut => actor, så att samma sparning i två källor räknas en gång */
    $saves = [];
    $read = 0;
    $add = static function (string $actor, string $at) use (&$saves, $cut): void {
        $ts = strtotime($at);
        if ($ts === false || $ts < $cut) {
            return;
        }
        $saves[strtolower($actor) . '|' . date('Y-m-d H:i', $ts)] = $actor;
    };
    try {
        $store = flow_notiser_store_read();
        foreach ((array) ($store['items'] ?? []) as $id => $item) {
            if ((str_starts_with((string) $id, 'offert-') || (string) $id === 'svarsregler') && is_array($item)) {
                $add((string) ($item['updated_by'] ?? ''), (string) ($item['updated_at'] ?? ''));
            }
        }
        foreach ((array) ($store['pdf'] ?? []) as $item) {
            if (is_array($item)) {
                $add((string) ($item['updated_by'] ?? ''), (string) ($item['updated_at'] ?? ''));
            }
        }
        $read++;
    } catch (Throwable) {
    }
    try {
        foreach (flow_notis_repo(flow_store()->pdo())->mallActorsSince(date('Y-m-d H:i:s', $cut)) as $r) {
            $add((string) $r[0], (string) $r[1]);
        }
        $read++;
    } catch (Throwable) {
    }
    if ($read === 0) {
        return ['ok' => true, 'read_only' => true, 'days' => $days, 'count' => -1, 'users' => [], 'reason' => 'Varken Notiser-lagret eller offert_mall_text gick att läsa.'];
    }
    $count = 0;
    $users = [];
    foreach ($saves as $actor) {
        $name = flow_notiser_nonadmin_name($actor);
        if ($name !== null) {
            $count++;
            $users[$name] = true;
        }
    }
    $users = array_keys($users);
    sort($users);

    return ['ok' => true, 'read_only' => true, 'days' => $days, 'count' => $count, 'users' => $users, 'lower_bound' => ['svarsregler', 'pdf']];
}

/** @param array<string,mixed> $input @return array<string,mixed> */
function flow_utskick_status_dispatch(string $action, array $input): array
{
    unset($input);
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = $action === 'utskick.sns_status' ? flow_utskick_sns_status() : flow_notiser_nonadmin_saves_status();
    $result['status'] = 200;

    return $result;
}
