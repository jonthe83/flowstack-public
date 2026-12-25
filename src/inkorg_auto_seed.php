<?php

declare(strict_types=1);

require_once __DIR__ . "/shield.php";
flow_deny_if_direct(__FILE__);

/**
 * Startmallar för automatiska offerter, [mallnyckel => text]. Kärnan har inga egna: kundens sådd kommer ur kroken templates
 * (nyckel inkorg_quote_seed). En kund utan krok får inga startmallar och ingen automatisk offert förrän mallar lagts in.
 */
function flow_auto_quote_seed(): array
{
    $custom = flow_ext_template('inkorg_quote_seed');

    return is_callable($custom) ? (array) $custom() : [];
}
