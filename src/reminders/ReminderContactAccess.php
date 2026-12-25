<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Läsning av kontakter från påminnelser.
 * ContactRepository kan senare implementera samma gränssnitt.
 */
interface ReminderContactRead
{
    public function get(string $id): ?array;

    /**
     * @param list<string> $ids
     * @return array<string, mixed>
     */
    public function loadIds(array $ids): array;

    /**
     * @param list<string> $ids
     * @return array<string, mixed>
     */
    public function many(array $ids): array;
}

final class ReminderContactAccess implements ReminderContactRead
{
    public function get(string $id): ?array
    {
        $id = trim($id);
        if ($id === '' || !function_exists('flow_kontakt_get')) {
            return null;
        }
        $found = flow_kontakt_get($id);

        return is_array($found) ? $found : null;
    }

    /**
     * @param list<string> $ids
     * @return array<string, mixed>
     */
    public function loadIds(array $ids): array
    {
        if ($ids === [] || !function_exists('flow_contacts_sole_load_ids')) {
            return [];
        }
        $loaded = flow_contacts_sole_load_ids($ids);

        return is_array($loaded) ? $loaded : [];
    }

    /**
     * @param list<string> $ids
     * @return array<string, mixed>
     */
    public function many(array $ids): array
    {
        $store = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
        if (!is_object($store) || !method_exists($store, 'getMany')) {
            return [];
        }
        $found = $store->getMany($ids);

        return is_array($found) ? $found : [];
    }
}

function flow_reminder_contacts(): ReminderContactRead
{
    $injected = $GLOBALS['_FLOW_REMINDER_CONTACTS'] ?? null;
    if ($injected instanceof ReminderContactRead) {
        return $injected;
    }
    static $access;
    if (!$access instanceof ReminderContactAccess) {
        $access = new ReminderContactAccess();
    }

    return $access;
}
