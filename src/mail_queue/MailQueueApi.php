<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/MailQueueDomain.php';

/**
 * Hook och banner för mejlkön. Behörigheten sitter här.
 * Domänen anropas. Repositoryt anropas inte härifrån.
 */

/** Banner i Inkorg: kön stoppad (>10) eller äldsta väntat > 10 min. */
function flow_mail_queue_banner_html(): string
{
    try {
        if (!flow_mail_queue_enabled()) {
            return '';
        }
        $s = flow_mail_queue_status();
    } catch (Throwable) {
        return '';
    }
    if (empty($s['ok'])) {
        return '';
    }
    $msgs = [];
    if (!empty($s['stopped'])) {
        $msgs[] = 'Mejlkön är stoppad: ' . (int) $s['waiting'] . ' mejl väntar (max ' . FLOW_MAIL_QUEUE_MAX_WAITING . '). Inget skickas förrän kön är under gränsen.';
    }
    if (!empty($s['stale'])) {
        $msgs[] = 'Äldsta mejlet i kön har väntat ' . (int) floor(((int) $s['oldest_age_s']) / 60) . ' minuter.';
    }
    if (!empty($s['paused'])) {
        $msgs[] = 'Mejlkön är pausad (MAIL_QUEUE_PAUSED).';
    }
    if (!empty($s['sending_stale'])) {
        $msgs[] = 'Fastnade mejl: ' . (int) $s['sending_stale'] . ' mejl i sändning längre än 10 minuter. Bara de här mejlen skickas inte om automatiskt. Nya mejl skickas som vanligt.';
    }
    if (!empty($s['failed_24h'])) {
        $msgs[] = 'Misslyckade mejl: ' . (int) $s['failed_24h'] . ' mejl senaste dygnet. Bara de här mejlen skickas inte om automatiskt. Nya mejl skickas som vanligt.';
    }
    if ($msgs === []) {
        return '';
    }
    $h = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES, 'UTF-8');

    return '<div class="ix-banner is-warn" role="alert" data-mail-queue-banner>' . implode('<br>', array_map($h, $msgs)) . '</div>';
}

/**
 * mail_queue.list, mail_queue.pause, mail_queue.enable och mail_queue.release.
 * http är svarskoden. body är samma JSON som tidigare, med statusfältet kvar på listan.
 *
 * @param array<string, mixed> $input
 * @return array{http:int, body:array<string, mixed>}
 */
function flow_mail_queue_hook_dispatch(string $action, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['http' => 401, 'body' => ['ok' => false, 'error' => 'Fel token.']];
    }
    if ($action === 'mail_queue.list') {
        return ['http' => 200, 'body' => flow_mail_queue_list($input)];
    }
    if ($action === 'mail_queue.release') {
        return ['http' => 200, 'body' => flow_mail_queue_release((string) ($input['action'] ?? ''), (int) ($input['n'] ?? 1))];
    }
    if ($action === 'mail_queue.enable') {
        $raw = array_key_exists('enabled', $input) ? (string) $input['enabled'] : '';
        if (!in_array($raw, ['0', '1'], true)) {
            return ['http' => 200, 'body' => ['ok' => false, 'error' => 'enabled måste vara 0 eller 1']];
        }

        return ['http' => 200, 'body' => flow_mail_queue_set_enabled($raw === '1')];
    }

    return [
        'http' => 200,
        'body' => flow_mail_queue_set_paused(!empty($input['paused']) && (string) $input['paused'] !== '0'),
    ];
}
