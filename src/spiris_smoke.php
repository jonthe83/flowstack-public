<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/tenant.php';
require_once __DIR__ . '/spiris_kund_generell.php';

/**
 * Status och rökprov för Spiris-kopplingen, delat av hooken (secrets.migrate extra step=spiris_status|spiris_smoke) och
 * tools/spiris_sandbox_smoke.php. Funktionerna skriver ingenting ut och returnerar bara int, bool, null och korta a-z_-ord:
 * aldrig token, hash, connection_id, client_id, secret, e-post, bolagsnamn, id:n, ErrorId, meddelanden eller svarskroppar.
 * Status läser bara (inga HTTP-anrop, ingen skrivning, ingen refresh). Smoke skriver bara mot Spiris SANDBOX.
 */

/** Stegens fasta namn i den ordning de körs. data_omslag.py har samma lista. */
const FLOW_SPIRIS_SMOKE_STEPS = [
    'refresh', 'company_settings', 'terms_of_payment', 'terms_id_pick', 'customer_create', 'customer_readback', 'customer_dedupe',
    'filter_dash', 'filter_digits', 'invoice_draft_create', 'invoice_draft_readback', 'invoice_draft_delete',
    'neg_bad_guid', 'neg_unknown_customer', 'orders_probe', 'invoice_drafts_list_probe',
];
const FLOW_SPIRIS_SMOKE_MAX_TENANTS = 3;

/** @return list<int> alla kunder (id >= 1). Utan tenants-tabell (före tenant-migreringen) en kund, som matning_kalender_rapport. */
function flow_spiris_smoke_tenant_ids(): array
{
    $store = flow_store();
    if (!$store instanceof FlowPdoStore) {
        return [1];
    }
    try {
        $ids = $store->pdo()->query('SELECT id FROM tenants WHERE id >= 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException) {
        return [1];
    }

    return array_values(array_map('intval', $ids));
}

/** Skyddsnät sist: allt utom int, bool, null och a-z0-9_ (högst 40 tecken) blir 'ogiltigt'. @return mixed */
function flow_spiris_smoke_clean(mixed $v): mixed
{
    if (is_array($v)) {
        $out = [];
        foreach ($v as $k => $x) {
            $out[$k] = flow_spiris_smoke_clean($x);
        }

        return $out;
    }
    if ($v === null || is_int($v) || is_bool($v)) {
        return $v;
    }

    return is_string($v) && preg_match('/\A[a-z0-9_]{1,40}\z/', $v) === 1 ? $v : 'ogiltigt';
}

/** Sekunder från nu till en unix-tid i raden (kan vara negativt), eller null när värdet saknas. */
function flow_spiris_smoke_secs(mixed $at, bool $until): ?int
{
    $t = is_int($at) || (is_string($at) && ctype_digit($at)) ? (int) $at : 0;

    return $t > 0 ? ($until ? $t - time() : time() - $t) : null;
}

/**
 * BARA LÄSNING. @return array{ok:bool,step:string,configured:bool,environment:string,tenants_checked:int,tenants:list<array<string,mixed>>}
 */
function flow_spiris_status(): array
{
    $ids = flow_spiris_smoke_tenant_ids();
    $tenants = [];
    foreach ($ids as $id) {
        $t = flow_tenant_enter($id, static function () use ($id): ?array {
            $state = flow_spiris_app_tokens_state();
            $row = $state['row'];
            if ($state['status'] !== 'ok' || $row === []) {
                return null;
            }
            $scopes = array_values(array_filter(explode(' ', flow_spiris_app_str($row['scope'] ?? null))));
            $known = ['ea:api', 'offline_access', 'ea:sales'];

            return [
                'id' => $id,
                'connected' => flow_spiris_app_tokens_present(),
                'token_present' => flow_spiris_app_str($row['refresh_token'] ?? null) !== '',
                'access_present' => flow_spiris_app_str($row['access_token'] ?? null) !== '',
                'needs_reconnect' => flow_spiris_app_needs_reconnect(),
                'expires_in' => flow_spiris_smoke_secs($row['expires_at'] ?? null, true),
                'connected_age' => flow_spiris_smoke_secs($row['connected_at'] ?? null, false),
                'scope_ea_api' => in_array('ea:api', $scopes, true),
                'scope_offline_access' => in_array('offline_access', $scopes, true),
                'scope_ea_sales' => in_array('ea:sales', $scopes, true),
                'scope_other' => count(array_diff($scopes, $known)),
            ];
        });
        if (is_array($t)) {
            $tenants[] = $t;
        }
    }

    return flow_spiris_smoke_clean([
        'ok' => true, 'step' => 'spiris_status', 'configured' => flow_spiris_app_configured(), 'environment' => flow_spiris_app_environment(),
        'tenants_checked' => count($ids), 'tenants' => $tenants,
    ]);
}

/** Kort ord för ett FlowSpirisContactException (fasta texter), annars 'other'. */
function flow_spiris_smoke_contact_word(Throwable $e): string
{
    $map = [
        FLOW_SPIRIS_INVOICE_NEED_CUSTOMER => 'need_customer', FLOW_SPIRIS_INVOICE_ERR_GONE => 'customer_gone',
        FLOW_SPIRIS_INVOICE_ERR_NO_INVOICING => 'no_invoicing', FLOW_SPIRIS_INVOICE_ERR_REJECTED => 'rejected',
        FLOW_SPIRIS_INVOICE_ERR_UNKNOWN => 'unknown_outcome', FLOW_SPIRIS_ERR_NO_TERMS => 'no_terms',
    ];

    return $map[$e->getMessage()] ?? 'other';
}

/** @return array{id:int,steps:list<array<string,mixed>>,facts:array<string,mixed>} körs inne i flow_tenant_enter */
function flow_spiris_smoke_tenant(int $id): array
{
    // Tyst transportlogg: förväntade fel (403, 404) i röken ska inte väcka akut-webhooken. Återställs alltid.
    $GLOBALS['_FLOW_SPIRIS_QUIET'] = true;
    try {
        return flow_spiris_smoke_steps($id);
    } finally {
        unset($GLOBALS['_FLOW_SPIRIS_QUIET']);
    }
}

/** @return array{id:int,steps:list<array<string,mixed>>,facts:array<string,mixed>} */
function flow_spiris_smoke_steps(int $id): array
{
    $steps = [];
    $facts = [];
    // $nominal: HTTP-status som visas för ett lyckat steg (api-klienten ger bara kropp); fel visar den verkliga statusen.
    $step = static function (string $name, callable $fn, int $nominal = 200) use (&$steps, &$facts): mixed {
        $r = ['name' => $name, 'ok' => false, 'http' => 0, 'error_code' => 0, 'error_id_present' => false];
        $val = null;
        try {
            $val = $fn();
            $r['ok'] = true;
            $r['http'] = $nominal;
        } catch (SpirisApiException $e) {
            $r['http'] = $e->httpStatus;
            $r['error_code'] = $e->errorCode;
            $r['error_id_present'] = $e->errorId !== ''; // ErrorId skrivs aldrig ut
        } catch (FlowSpirisContactException $e) {
            $facts[$name . '_denied'] = flow_spiris_smoke_contact_word($e);
        } catch (Throwable) {
            // ok=false, http=0
        }
        $steps[] = $r;

        return $val;
    };
    $list = static fn (array $r): array => is_array($r['Data'] ?? null) ? $r['Data'] : [];
    $api = new SpirisAPI();
    $hash = static fn (string $k): string => hash('sha256', flow_spiris_app_str(flow_spiris_app_tokens_load(true)[$k] ?? null));
    $empty = hash('sha256', '');

    $refreshed = $step('refresh', static function () use ($api, $hash, $empty, &$facts): bool {
        [$rb, $ab] = [$hash('refresh_token'), $hash('access_token')];
        // Tvingat utbyte (samma väg som efter ett 401): annars växlas inget när access gäller > 90 s och rotationsfrågan blir obesvarad.
        $cur = flow_spiris_app_str(flow_spiris_app_tokens_load(true)['access_token'] ?? null);
        $ok = flow_spiris_app_force_refresh($cur, static fn (string $r): array => flow_spiris_app_exchange_refresh($r)) !== '';
        [$ra, $aa] = [$hash('refresh_token'), $hash('access_token')];
        $exchanged = $ab !== $aa; // utan utbyte (access giltigt > 90 s) roteras inget och frågan är obesvarad
        $facts['refresh_exchanged'] = $exchanged;
        $facts['refresh_rotated'] = $exchanged && $rb !== $empty && $ra !== $empty ? $rb !== $ra : null;

        return $ok ?: throw new Exception('tomt');
    });
    if ($refreshed !== true) {
        // Ett lyckat tvingat utbyte bevisar att kopplingen hör till den konfigurerade klienten; annars inga fler anrop.
        $facts['aborted_after_refresh'] = true;

        return ['id' => $id, 'steps' => $steps, 'facts' => $facts];
    }
    $cs = $step('company_settings', static fn () => $api->companySettings());
    if (is_array($cs)) {
        $facts['currency_sek'] = ($cs['CurrencyCode'] ?? null) === 'SEK';
        $facts['product_variant'] = (int) ($cs['ProductVariant'] ?? -1);
        $facts['module_count'] = is_array($cs['ActivatedModules'] ?? null) ? count($cs['ActivatedModules']) : 0;
    }
    $terms = $step('terms_of_payment', static fn () => $api->get('/termsofpayments'));
    if (is_array($terms)) {
        $facts['terms_count'] = count(is_array($terms['Data'] ?? null) ? $terms['Data'] : $terms);
    }
    $step('terms_id_pick', static fn () => flow_spiris_id_ok($api->termsOfPaymentId()) ?: throw new Exception('inget id'));

    $payload = [
        'name' => 'Flowstack Testkund ' . date('Y-m-d H:i:s'), 'company' => true, 'idnr' => '5566778899',
        'email' => 'smoke+' . bin2hex(random_bytes(3)) . '@example.invalid', 'phone' => '',
        'address' => ['gata' => 'Testgatan 1', 'postnr' => '11122', 'ort' => 'Teststad'],
    ];
    $made = $step('customer_create', static fn () => $api->upsertCustomerFromContact($payload), 201);
    if (is_array($made)) {
        $facts['created'] = $made['created'];
        $back = $step('customer_readback', static fn () => $api->get('/customers/' . $made['id']));
        if (is_array($back)) {
            $org = is_string($back['CorporateIdentityNumber'] ?? null) ? $back['CorporateIdentityNumber'] : '';
            $facts['is_active'] = ($back['IsActive'] ?? null) === true;
            $facts['stored_orgnr_has_dash'] = str_contains($org, '-');
            $facts['stored_orgnr_digits'] = strlen(preg_replace('/\D+/', '', $org) ?? '');
        }
        $again = $step('customer_dedupe', static fn () => $api->upsertCustomerFromContact($payload));
        if (is_array($again)) {
            $facts['same'] = $again['id'] === $made['id'] && !$again['created'];
        }
    }
    foreach (['filter_dash' => '556677-8899', 'filter_digits' => '5566778899'] as $name => $value) {
        $r = $step($name, static fn () => $api->get(SpirisAPI::listPath('/customers', 'CorporateIdentityNumber eq ' . SpirisAPI::odataStr($value))));
        if (is_array($r)) {
            $facts['hits_' . substr($name, 7)] = count($list($r));
        }
    }
    if (is_array($made)) {
        $draft = $step('invoice_draft_create', static fn () => $api->createInvoiceDraft($made['id']), 201);
        $facts['empty_draft_accepted'] = is_array($draft);
        if (is_array($draft)) {
            $back = $step('invoice_draft_readback', static fn () => $api->get('/customerinvoicedrafts/' . $draft['id']));
            if (is_array($back)) {
                $facts['customer_matches'] = ($back['CustomerId'] ?? '') === $made['id'];
                $facts['rows'] = is_array($back['Rows'] ?? null) ? count($back['Rows']) : 0;
                $facts['is_credit'] = ($back['IsCreditInvoice'] ?? null) === true;
            }
            // DELETE finns medvetet inte i produktionskoden: den privata request() anropas via reflektion, bara mot utkastet vi skapade.
            $step('invoice_draft_delete', static function () use ($api, $draft): bool {
                (new ReflectionMethod($api, 'request'))->invoke($api, 'DELETE', '/customerinvoicedrafts/' . $draft['id']);

                return true;
            });
        }
        $denied = static function (callable $fn): bool {
            try {
                $fn();
            } catch (FlowSpirisContactException) {
                return true;
            }
            throw new Exception('skapades utan kund');
        };
        $step('neg_bad_guid', static fn () => $denied(static fn () => $api->createInvoiceDraft('inte-ett-guid')), 0);
        $step('neg_unknown_customer', static fn () => $denied(static fn () => $api->createInvoiceDraft(sprintf(
            '%s-%s-4%s-8%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), substr(bin2hex(random_bytes(2)), 1), substr(bin2hex(random_bytes(2)), 1), bin2hex(random_bytes(6))
        ))), 400); // bara GET /customers/<slump>: Spiris svarar 400/3000, koden nekar utan POST
    }
    $step('orders_probe', static fn () => $api->get(SpirisAPI::listPath('/orders', null, 1, 1)));
    $step('invoice_drafts_list_probe', static fn () => $api->get(SpirisAPI::listPath('/customerinvoicedrafts', null, 1, 1)));

    return ['id' => $id, 'steps' => $steps, 'facts' => $facts];
}

/** Verktygets variant: en vald kund. null när kunden inte är ansluten. Samma stegkod som flow_spiris_smoke(). */
function flow_spiris_smoke_tenant_only(int $id): ?array
{
    $t = flow_tenant_enter($id, static fn (): ?array => flow_spiris_app_tokens_present() ? flow_spiris_smoke_tenant($id) : null);

    return is_array($t) ? flow_spiris_smoke_clean($t) : null;
}

/**
 * Rökprov mot Spiris SANDBOX för högst tre anslutna kunder. Nekas utan HTTP när appen inte är konfigurerad, inte är sandbox
 * eller isolationsläge gäller. @return array<string, mixed> (status = HTTP-kod för hooken)
 */
function flow_spiris_smoke(): array
{
    $head = ['ok' => false, 'step' => 'spiris_smoke', 'configured' => flow_spiris_app_configured(), 'environment' => flow_spiris_app_environment()];
    $refuse = static fn (string $code): array => flow_spiris_smoke_clean($head + ['reason_code' => $code, 'tenants' => [], 'status' => 409]);
    if (!$head['configured']) {
        return $refuse('not_configured');
    }
    if ($head['environment'] !== 'sandbox') {
        return $refuse('not_sandbox');
    }
    if (flow_isolation_active()) {
        return $refuse('isolation');
    }
    $tenants = [];
    foreach (flow_spiris_smoke_tenant_ids() as $id) {
        if (count($tenants) >= FLOW_SPIRIS_SMOKE_MAX_TENANTS) {
            break;
        }
        $t = flow_tenant_enter($id, static fn (): ?array => flow_spiris_app_tokens_present() ? flow_spiris_smoke_tenant($id) : null);
        if (is_array($t)) {
            $tenants[] = $t;
        }
    }
    if ($tenants === []) {
        return $refuse('no_connected_tenant');
    }

    return flow_spiris_smoke_clean(['ok' => true] + $head + ['tenants' => $tenants]);
}

/**
 * Hooken (flow_secrets_migrate_dispatch) för input.step som börjar med spiris_. spiris_status: mode dry|check. spiris_smoke: bara write.
 *
 * @return array<string, mixed>
 */
function flow_spiris_hook_dispatch(string $step, string $mode): array
{
    if ($step === 'spiris_status') {
        return $mode === 'write' ? ['ok' => false, 'error' => 'spiris_status är bara läsning: mode ska vara dry eller check.', 'status' => 400] : flow_spiris_status();
    }
    if ($step === 'spiris_smoke') {
        return $mode !== 'write' ? ['ok' => false, 'error' => 'spiris_smoke kräver mode=write.', 'status' => 400] : flow_spiris_smoke();
    }

    return ['ok' => false, 'error' => 'Okänt step.', 'status' => 400];
}
