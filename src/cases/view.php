<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Delade vyfunktioner för Ärenden: URL-byggare.
 * Flikremsan (flow_salj_tabs_html_v2) ligger i src/deals/view.php — en definition för alla tre flikar.
 */

function flow_cases_page_url(array $q): string
{
    return flow_url('index.php?' . http_build_query(['p' => 'arenden'] + array_filter($q, static fn ($v): bool => $v !== null && $v !== '')));
}
