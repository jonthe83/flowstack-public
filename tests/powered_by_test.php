<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Verifies the optional "Drivs av Flowstack" link: on by default, hidden by environment or config.

$tmp = sys_get_temp_dir() . '/flow-powered-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp): void {
    @unlink($tmp . '/config.php');
    @rmdir($tmp);
});
define('FLOW_ROOT', $tmp);
require_once dirname(__DIR__) . '/src/powered_by.php';

$check = static function (string $case, string $want): void {
    $got = flow_powered_by_footer_html();
    if ($got !== $want) {
        fwrite(STDERR, "{$case}: unexpected output: {$got}\n");
        exit(1);
    }
};
$link = '<footer class="flow-powered"><a href="https://flowstack.se" target="_blank" rel="noopener noreferrer">Drivs av Flowstack</a></footer>';

putenv('FLOWSTACK_HIDE_POWERED_BY');
$check('default without config', $link);
putenv('FLOWSTACK_HIDE_POWERED_BY=1');
$check('env 1', '');
putenv('FLOWSTACK_HIDE_POWERED_BY=0');
$check('env 0', $link);

file_put_contents($tmp . '/config.php', "<?php return ['powered_by' => false];\n");
flow_config_first(true, true);
$check('config false wins over env 0', '');
putenv('FLOWSTACK_HIDE_POWERED_BY');
$check('config false', '');
