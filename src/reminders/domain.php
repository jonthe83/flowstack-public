<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Påminnelsernas regler: ägare, flagga, klar, länk till kontakt och tråd,
 * och att en skapad påminnelse stänger öppna inkorgsärenden precis som tidigare.
 */

function flow_reminder_domain_set_owner(FlowStore $store, array $input): array
{
    $id = (int) ($input['id'] ?? 0);
    $name = trim((string) ($input['assignee'] ?? $input['who'] ?? ''));
    if ($name === '') {
        throw new InvalidArgumentException('Välj ansvarig.');
    }
    $existing = $id > 0 ? flow_get_reminder($store, $id) : null;
    $company = flow_normalize_company($input['company'] ?? $input['co'] ?? null)
        ?? (is_array($existing) ? flow_reminder_company($existing) : flow_selected_company());

    return flow_update_reminder($store, $id, [
        'assignee' => $name,
        'who' => $name,
        'company' => $company,
    ]);
}

function flow_reminder_domain_toggle_flag(FlowStore $store, int $id): array
{
    return flow_toggle_flag($store, $id);
}

function flow_reminder_domain_complete(FlowStore $store, int $id, ?bool $done = null): array
{
    return flow_toggle_reminder($store, $id, $done);
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $hint
 * @return array<string, mixed>
 */
function flow_reminder_domain_link_contact(FlowStore $store, array $row, array $hint = []): array
{
    return flow_reminder_bind_contact($store, $row, $hint);
}

/**
 * Samma stängning som när en påminnelse skapas eller återanvänds.
 * Inget kundutskick. Kroken som saknas hoppas över.
 *
 * @param array<string, mixed> $row
 */
function flow_reminder_domain_close_inbox_case(array $row): void
{
    $tid = trim((string) ($row['thread_id'] ?? ''));
    // Tråd-id, annars mejl/kontakt via listindex. Ingen genomläsning av alla meddelanden.
    $close = static function () use ($row, $tid): void {
        $GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT'] = true;
        try {
            if (function_exists('flow_inkorg_close_reminder_indexed')) {
                flow_inkorg_close_reminder_indexed($row, $tid, true);
            } elseif ($tid !== '' && function_exists('flow_inkorg_close_reminder_thread')) {
                flow_inkorg_close_reminder_thread($row, $tid, true);
            }
        } catch (Throwable $e) {
            unset($e);
        } finally {
            unset($GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT']);
        }
    };
    // Lätt läge sätter inte stämpeln per tråd; var listan färsk före ska den vara det efter (annars bygger nästa tick om).
    if (function_exists('flow_inkorg_list_stamp_sync')) {
        flow_inkorg_list_stamp_sync($close);
    } else {
        $close();
    }
}

/** @param array<string, mixed> $post */
function flow_reminder_domain_create(FlowStore $store, array $post): string
{
    $row = flow_reminder_create_action($store, $post);
    $GLOBALS['_FLOW_LAST_ROW'] = $row;

    return function_exists('flow_reminder_create_flash')
        ? flow_reminder_create_flash($row)
        : (!empty($row['reused']) ? 'Befintlig påminnelse.' : 'Sparad.');
}

/** @param array<string, mixed> $fields */
function flow_reminder_domain_due(FlowStore $store, int $id, array $fields): array
{
    return flow_update_reminder($store, $id, $fields);
}

/** @param array<string, mixed> $post */
function flow_reminder_domain_update(FlowStore $store, array $post): string
{
    $fields = [];
    foreach (['title', 'customer', 'address', 'email', 'phone'] as $key) {
        if (array_key_exists($key, $post)) {
            $fields[$key] = (string) $post[$key];
        }
    }
    if (array_key_exists('notes', $post) || array_key_exists('note', $post)) {
        $fields['note'] = (string) ($post['notes'] ?? $post['note'] ?? '');
    }
    if (array_key_exists('flagged', $post)) {
        $fields['flagged'] = !empty($post['flagged']);
    }
    if (array_key_exists('tags', $post)) {
        $fields['tags'] = $post['tags'];
    }
    if (array_key_exists('due_at', $post)) {
        $dueExisting = flow_get_reminder($store, (int) ($post['id'] ?? 0));
        $fields['due_at'] = flow_reminder_due_from_post(
            flow_parse_reminder_due((string) $post['due_at']),
            is_array($dueExisting) ? (string) ($dueExisting['due_at'] ?? '') : null,
            $post
        );
    }
    $row = flow_update_reminder($store, (int) ($post['id'] ?? 0), $fields, true);
    $GLOBALS['_FLOW_LAST_ROW'] = $row;
    $id = (int) ($row['id'] ?? $post['id'] ?? 0);
    if ($id > 0 && array_key_exists('kind', $post) && function_exists('flow_purchase_get')) {
        $kind = flow_purchase_normalize_kind($post['kind'] ?? '');
        $purchase = flow_purchase_get($id);
        if (is_array($purchase) && $kind !== null) {
            $purchase['kind'] = $kind;
            $purchase['updated_at'] = flow_now();
            flow_purchase_put($purchase);
        }
    }

    return 'Sparad.';
}

function flow_reminder_domain_tap(FlowStore $store, int $id, string $field): string
{
    $GLOBALS['_FLOW_LAST_ROW'] = flow_tap_reminder($store, $id, $field);

    return 'Sparad.';
}

/** @param array<string, mixed> $post */
function flow_reminder_domain_tag(FlowStore $store, array $post): string
{
    $tag = flow_normalize_tag((string) ($post['tag'] ?? ''));
    $id = (int) ($post['id'] ?? 0);
    $before = $id > 0 ? flow_get_reminder($store, $id) : null;
    $hadVunnen = is_array($before) && in_array('vunnen', flow_parse_tags($before['tags'] ?? []), true);
    if ($tag === 'vunnen' && !$hadVunnen && is_array($before) && !function_exists('flow_purchase_get')) { // ingen tyst lucka: taggen sparas inte utan adress och kontakt
        flow_reminder_vunnen_af_precheck($before);
    }
    $row = flow_toggle_reminder_tag($store, $id, (string) ($post['tag'] ?? ''));
    $GLOBALS['_FLOW_LAST_ROW'] = $row;
    $on = $tag !== null && in_array($tag, $row['tags'] ?? [], true);
    if ($tag === 'vunnen' && $hadVunnen && !$on) {
        if ((string) ($post['drop_related'] ?? '') === '1') {
            $dropped = flow_reminder_vunnen_drop_related($store, $row);
            $fresh = $id > 0 ? flow_get_reminder($store, $id) : null;
            if (is_array($fresh)) {
                $row = $fresh;
                $GLOBALS['_FLOW_LAST_ROW'] = $row;
            }
            $notice = flow_reminder_vunnen_drop_message($dropped);
            $GLOBALS['_FLOW_VUNNEN_NOTICE'] = $notice;

            return $notice;
        }
        $notice = flow_reminder_vunnen_untag_notice($store, $row);
        if ($notice !== '') {
            $GLOBALS['_FLOW_VUNNEN_NOTICE'] = $notice;

            return $notice;
        }
    }
    if ($tag === 'vunnen' && $on && !$hadVunnen && function_exists('flow_purchase_get')) { // utan Inköp (kund 2) sparas bara taggen
        $rid = (int) ($row['id'] ?? $id);
        $source = flow_ordrar_vunnen_source($row);
        if (flow_ordrar_vunnen_gaps($source, $row) === []) {
            flow_ordrar_backfill_vunnen($store, flow_reminder_company($row), false, $rid);
        }
        $purchase = flow_ordrar_vunnen_from_tag($store, $row);
        $GLOBALS['_FLOW_LAST_PURCHASE'] = $purchase;
        $GLOBALS['_FLOW_OPEN_ORDRAR'] = true;
        // Påminnelsen klarmarkerades efter att ordern skapats. Svara med den färska raden.
        $closed = flow_get_reminder($store, $rid);
        if (is_array($closed)) {
            $row = $closed;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
        }

        return !empty($row['completed_at']) ? 'Vunnen: order skapad och påminnelsen klarmarkerad.' : 'Tagg sparad.';
    }
    if ($tag === 'vunnen' && $on && !$hadVunnen && is_array($row) && !function_exists('flow_purchase_get')) { // tenant utan Flows ordrar-hook: kärnans Administrativt flöde
        $rid = (int) ($row['id'] ?? $id);
        $purchase = flow_reminder_vunnen_af_create($store, $row, $rid);
        $GLOBALS['_FLOW_LAST_PURCHASE'] = $purchase;
        $GLOBALS['_FLOW_OPEN_ORDRAR'] = true;
        $fresh = flow_get_reminder($store, $rid);
        if (is_array($fresh)) {
            $row = $fresh;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
        }

        return !empty($row['completed_at']) ? 'Vunnen: order skapad och påminnelsen klarmarkerad.' : 'Tagg sparad.';
    }

    return $on ? 'Tagg sparad.' : 'Tagg borttagen.';
}

/**
 * Vunnen för tenanter utan Flows ordrar-hook: kärnans kopia (src/adminflode, af_*) skapar ordern i tenantens egen databas.
 * Saknas adress eller kontakt kastas felet innan taggen sparas, med samma text som Ordrar visar.
 *
 * @param array<string, mixed> $row
 */
function flow_reminder_vunnen_af_precheck(array $row): void
{
    require_once __DIR__ . '/../adminflode/AdminFlodePage.php';
    if (is_array(af_purchase_get((int) ($row['id'] ?? 0)))) {
        return; // ordern finns redan: adress och kontakt krävs bara när den ska skapas
    }
    $gaps = af_ordrar_vunnen_gaps(af_ordrar_vunnen_source($row), $row);
    if ($gaps !== []) {
        throw new InvalidArgumentException(af_ordrar_vunnen_gap_message($gaps));
    }
}

/**
 * Skapar ordern för en nyss vunnen-taggad påminnelse via kärnans af_ordrar_vunnen_from_tag: ordern först, sedan klarmarkeras påminnelsen.
 * Misslyckas något ångras taggen så att tillståndet blir som före, och felet kastas vidare med en tydlig text.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_reminder_vunnen_af_create(FlowStore $store, array $row, int $rid): array
{
    require_once __DIR__ . '/../adminflode/AdminFlodePage.php';
    try {
        return af_ordrar_vunnen_from_tag($store, $row);
    } catch (Throwable $e) {
        $live = $rid > 0 ? flow_get_reminder($store, $rid) : null;
        if (is_array($live) && in_array('vunnen', flow_parse_tags($live['tags'] ?? []), true)) {
            flow_toggle_reminder_tag($store, $rid, 'vunnen'); // ångra taggen (from_tag ångrar själv bara vid vissa fel)
        }
        $msg = $e->getMessage();
        if (!($e instanceof InvalidArgumentException) && function_exists('flow_log_uncaught')) {
            flow_log_uncaught('reminder.tag.vunnen', $e); // orsaken ska nå felloggen, användaren får en tydlig text
        }
        if ($e instanceof InvalidArgumentException && $msg !== '') {
            throw new InvalidArgumentException(str_starts_with($msg, 'Ordern skapades inte') ? $msg : 'Ordern skapades inte. ' . $msg, 0, $e);
        }
        throw new InvalidArgumentException('Ordern skapades inte. Ordern kunde inte sparas.', 0, $e);
    }
}

function flow_reminder_domain_snooze(FlowStore $store, int $id, string $by): string
{
    $GLOBALS['_FLOW_LAST_ROW'] = flow_snooze_reminder($store, $id, $by);

    return 'Knuffad.';
}

/** @return array<string, mixed> */
function flow_reminder_domain_trash(FlowStore $store, int $id, bool $confirm): array
{
    return flow_reminder_trash($store, $id, $confirm);
}

/** @return array<string, mixed> */
function flow_reminder_domain_restore(FlowStore $store, int $id): array
{
    return flow_reminder_restore($store, $id);
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_reminder_domain_set_contact(FlowStore $store, array $input): array
{
    return flow_reminder_set_contact($store, $input);
}
