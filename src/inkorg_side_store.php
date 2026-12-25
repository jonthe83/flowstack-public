<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Övriga inkorgsfiler. Fasaden laddar de fyra lagren.
 * SQL ligger i SideRepository. Domänen slår ihop och importerar.
 * API:t är namnen sidorna redan anropar. Filporten är den lokala reserven.
 * Nätporten är av och anropas inte härifrån.
 */

require_once __DIR__ . '/inkorg_side/SideRepository.php';
require_once __DIR__ . '/inkorg_side/integrations.php';
require_once __DIR__ . '/inkorg_side/SideDomain.php';
require_once __DIR__ . '/inkorg_side/SideApi.php';
