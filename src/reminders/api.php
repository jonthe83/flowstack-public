<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/domain.php';

/**
 * HTTP-gränsen för påminnelser: behörighet och inlästa fält.
 * Session, CSRF och svaret (JSON eller redirect) stannar i index.php.
 */
function flow_reminders_api_guard(): void
{
    if (function_exists('flow_restricted_is_limited') && flow_restricted_is_limited()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
}

/** @param array<string, mixed> $post */
function flow_reminders_api_set_owner(FlowStore $store, array $post): array
{
    flow_reminders_api_guard();

    return flow_reminder_domain_set_owner($store, $post);
}

function flow_reminders_api_toggle_flag(FlowStore $store, int $id): array
{
    flow_reminders_api_guard();

    return flow_reminder_domain_toggle_flag($store, $id);
}

function flow_reminders_api_complete(FlowStore $store, int $id, ?bool $done): array
{
    flow_reminders_api_guard();

    return flow_reminder_domain_complete($store, $id, $done);
}

/** @param array<string, mixed> $post */
function flow_reminders_api_create(FlowStore $store, array $post): string
{
    flow_reminders_api_guard();

    return flow_reminder_domain_create($store, $post);
}

/** @param array<string, mixed> $fields */
function flow_reminders_api_due(FlowStore $store, int $id, array $fields): array
{
    flow_reminders_api_guard();

    return flow_reminder_domain_due($store, $id, $fields);
}

/** @param array<string, mixed> $post */
function flow_reminders_api_update(FlowStore $store, array $post): string
{
    flow_reminders_api_guard();

    return flow_reminder_domain_update($store, $post);
}

function flow_reminders_api_tap(FlowStore $store, int $id, string $field): string
{
    flow_reminders_api_guard();

    return flow_reminder_domain_tap($store, $id, $field);
}

/** @param array<string, mixed> $post */
function flow_reminders_api_tag(FlowStore $store, array $post): string
{
    flow_reminders_api_guard();

    return flow_reminder_domain_tag($store, $post);
}

function flow_reminders_api_snooze(FlowStore $store, int $id, string $by): string
{
    flow_reminders_api_guard();

    return flow_reminder_domain_snooze($store, $id, $by);
}

/** @return array<string, mixed> */
function flow_reminders_api_trash(FlowStore $store, int $id, bool $confirm): array
{
    flow_reminders_api_guard();

    return flow_reminder_domain_trash($store, $id, $confirm);
}

/** @return array<string, mixed> */
function flow_reminders_api_restore(FlowStore $store, int $id): array
{
    flow_reminders_api_guard();

    return flow_reminder_domain_restore($store, $id);
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_reminders_api_set_contact(FlowStore $store, array $input): array
{
    flow_reminders_api_guard();

    return flow_reminder_domain_set_contact($store, $input);
}
