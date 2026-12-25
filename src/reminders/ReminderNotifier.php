<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Utskick från påminnelser. Standard är avstängt.
 * Systemmejlet kopplas in bara när FLOW_REMINDER_NOTIFY=live, eller när
 * flow_system_mail_send redan finns och ingen avstängning är satt: det är
 * samma väg som hämtningsmejlet använder idag.
 */
interface ReminderNotifier
{
    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    public function send(array $message): array;
}

final class ReminderNotifierOff implements ReminderNotifier
{
    public function send(array $message): array
    {
        unset($message);

        return [
            'ok' => true,
            'sent' => 0,
            'dry' => 1,
            'error' => null,
            'path' => 'off',
        ];
    }
}

final class ReminderNotifierSystemMail implements ReminderNotifier
{
    public function send(array $message): array
    {
        if (!function_exists('flow_system_mail_send')) {
            return (new ReminderNotifierOff())->send($message);
        }
        $sent = flow_system_mail_send($message);

        return is_array($sent) ? $sent : ['ok' => false, 'sent' => 0, 'error' => null, 'path' => 'system_mail'];
    }
}

function flow_reminder_notifier(): ReminderNotifier
{
    $injected = $GLOBALS['_FLOW_REMINDER_NOTIFIER'] ?? null;
    if ($injected instanceof ReminderNotifier) {
        return $injected;
    }
    $mode = getenv('FLOW_REMINDER_NOTIFY');
    if ($mode === 'off' || $mode === false || $mode === '') {
        if ($mode === 'off' || !function_exists('flow_system_mail_send')) {
            return new ReminderNotifierOff();
        }
    }
    if (function_exists('flow_system_mail_send')) {
        return new ReminderNotifierSystemMail();
    }

    return new ReminderNotifierOff();
}
