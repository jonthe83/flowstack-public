<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/flow_ext.php';

/**
 * Kundens delar av kontakterna (etapp 9): kärnan är neutral och frågar kroken `templates` och katalogen.
 * Flows värden ligger i kunder/flow/kontakt_hooks.php.
 */

/** Lantmäteriet/ROT-uppslag finns bara för kund med katalognyckeln `lantmateriet` (etapp 9, kunder/flow/lantmateriet/). */
function flow_kontakt_lm_enabled(): bool
{
    return flow_ext_catalog_has('lantmateriet');
}

/** Det importerade mejlarkivet (historik, `flow_hs_import_*`, bara läsning) kopplas till kontakter bara för kund med katalognyckeln `hs_historik`. */
function flow_kontakt_hs_enabled(): bool
{
    return flow_ext_catalog_has('hs_historik');
}

/** Kundens egna inköpsordrar (`flow_purchase_*`, Ordrar v3) kopplas till kontakter bara för kund med kroken `order_flow`. */
function flow_kontakt_orders_enabled(): bool
{
    return flow_ext_has('order_flow');
}

/**
 * Kundens värde ur kroken `templates` (callable anropas med $args), annars $default.
 *
 * @return mixed
 */
function flow_kontakt_ext(string $key, mixed $default = null, mixed ...$args): mixed
{
    $v = flow_ext_template($key);
    if ($v === null) {
        return $default;
    }

    return is_callable($v) ? $v(...$args) : $v;
}
