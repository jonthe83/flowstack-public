<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

// Flow (egen menykrok): Övrigt som förut. Övriga kunder: Alla appar (meny v1).
return flow_ext_has('menu_items') ? flow_ovrigt_layout_html(flow_public_links()) : flow_alla_appar_html();
