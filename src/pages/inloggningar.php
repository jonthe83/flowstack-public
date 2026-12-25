<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

$back = flow_url('index.php?p=links');
// Samma sektion för alla kunder. Kunden från inloggningen.
$inviteTenant = function_exists('flow_tenant_mode') && flow_tenant_mode() ? flow_auth_tenant_id() : 1;
$inviteResult = is_array($GLOBALS['_FLOW_ACCOUNT_INVITE_RESULT'] ?? null) ? $GLOBALS['_FLOW_ACCOUNT_INVITE_RESULT'] : null;
require_once dirname(__DIR__) . '/account_invite_add.php';

ob_start();
?>
<div class="links-page">
    <p class="apple-eyebrow">Övrigt</p>
    <h1>Användare</h1>
    <?= function_exists('flow_users_responsibility_intro_html') ? flow_users_responsibility_intro_html() : '' ?>
    <p><a href="<?= e($back) ?>">Tillbaka till Övrigt</a></p>
    <?= $inviteResult !== null ? flow_account_invite_flash_html($inviteResult) : '' ?>
    <?= function_exists('flow_users_responsibility_html') ? flow_users_responsibility_html() : '' ?>
    <?php require_once dirname(__DIR__) . '/users/PersonsCard.php'; ?>
    <?= flow_users_personer_html($inviteTenant) ?>
</div>
<?php
return ob_get_clean();
