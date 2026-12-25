<?php

declare(strict_types=1);

/**
 * Klienten mot Spiris Bokföring & Fakturering (eAccounting v2) för Flowstacks gemensamma app. Ett objekt per anrop, ingen
 * kontoparameter: kundens token hämtas ur den aktuella tenant-kontexten (src/spiris_app_tokens.php). Ingen Fortnox- eller flow-kod.
 * Metoderna ligger i traits i samma katalog.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/spiris_app_tokens.php';
require_once dirname(__DIR__) . '/spiris_rate_cap.php';
require_once __DIR__ . '/fel_undantag.php';
require_once __DIR__ . '/TransportToken.php';
require_once __DIR__ . '/KundGenerell.php';
require_once __DIR__ . '/FakturaGenerell.php';

class SpirisAPI
{
    use SpirisTransportToken;
    use SpirisKundGenerell;
    use SpirisFakturaGenerell;
}
