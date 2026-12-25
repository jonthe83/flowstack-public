<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/contract.php';
require_once __DIR__ . '/GraphMailProvider.php';
require_once __DIR__ . '/OffMailProvider.php';

/**
 * Provider för ett bolag. Vilande: ingen befintlig anropare använder den än.
 * Testkrok: $GLOBALS['_FLOW_MAIL_PROVIDER'] (en FlowMailProvider) vinner, som _FLOW_CALENDAR_GRAPH.
 */
function flow_mail_provider_for(string $company): FlowMailProvider
{
    $injected = $GLOBALS['_FLOW_MAIL_PROVIDER'] ?? null;
    if ($injected instanceof FlowMailProvider) {
        return $injected;
    }
    // Tenant 1 (och tenantläget av): Graph direkt, före resolverns egna SQL- eller config-uppslag (flow_tenant_id() i tenantläget är befintligt). Flow ändras aldrig.
    if (flow_graph_tenant() === 1) {
        return new FlowGraphMailProvider();
    }
    // Tenant > 1: Google bara när grinden är öppen (google-dwd.json giltig) OCH tenanten har ett synligt mail_accounts-konto (provider google, status ok)
    // för bolaget. Annars Graph som idag. Inget fel (inte bara PDOException) här får ändra vägen för en kund utan Google-konto. Billigt först: filen finns inte
    // → Graph utan SQL; kontoraden hämtas före den dyra config-tolkningen (openssl), som bara körs för en kund som faktiskt har ett Google-konto för bolaget.
    try {
        require_once dirname(__DIR__) . '/mail_google/dwd_config.php';
        if (flow_google_dwd_file_present() && function_exists('flow_tenant_config_pdo') && flow_tenant_config_pdo() instanceof PDO) {
            require_once dirname(__DIR__) . '/mail_accounts/MailAccountsRepository.php';
            foreach ((new FlowMailAccountsRepository(flow_tenant_config_pdo()))->listForTenant(flow_graph_tenant()) as $a) {
                if ($a['provider'] === 'google' && $a['company_id'] === $company && $a['status'] === 'ok' && !empty($a['feat_mail']) && flow_google_dwd_enabled()) {
                    require_once __DIR__ . '/GoogleMailProvider.php';

                    return new FlowGoogleMailProvider();
                }
            }
        }
    } catch (Throwable) {
        // tabellen saknas än, eller annat fel: Graph som idag
    }

    return new FlowGraphMailProvider();
}
