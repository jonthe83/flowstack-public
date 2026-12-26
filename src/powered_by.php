<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Diskret länk på publika kundsidor. Döljs av FLOWSTACK_HIDE_POWERED_BY=1 eller config powered_by => false. */
function flow_powered_by_footer_html(): string
{
    if (getenv('FLOWSTACK_HIDE_POWERED_BY') === '1' || (flow_config_first()['powered_by'] ?? true) === false) {
        return '';
    }

    return '<footer class="flow-powered"><a href="https://flowstack.se" target="_blank" rel="noopener noreferrer">Drivs av Flowstack</a></footer>';
}
