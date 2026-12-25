<?php
declare(strict_types=1);

/**
 * Konfigurerbar adress for testleads och egen inkorg.
 * Lagras i tenant_settings (SQL), seedas från config-nyckeln 'test_lead_address'. Saknas båda: bolagets testmottagare
 * (flow_test_recipient_reserve). Kund utan egen reserv har ingen testleadsadress (tom, inga träffar).
 * Egen inkorg: <lokal>@<doman> och <lokal>+inkorg@<doman>.
 * Testlead: <lokal>+test-*@<doman> (eller underdoman).
 */
if (!function_exists('flow_test_lead_address')) {
    function flow_test_lead_address(): string
    {
        if (isset($GLOBALS['_FLOW_TEST_LEAD_ADDRESS']) && is_string($GLOBALS['_FLOW_TEST_LEAD_ADDRESS'])) {
            return flow_test_lead_address_clean($GLOBALS['_FLOW_TEST_LEAD_ADDRESS']);
        }
        // Minne per request och tenant (hett i inkorgsjobbets adressloopar, #1316). Töms av flow_tenant_config_reset().
        // Sparas bara när SQL-configen faktiskt lästes (inte busy, inte null), annars kan SQL öppnas senare.
        // Nycklas på tenant; töms av flow_tenant_config_reset (tenant-byte, sparning av inställningar).
        $tenant = function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : 1;
        $busy = function_exists('flow_tenant_config_busy') && flow_tenant_config_busy();
        if (!$busy && isset($GLOBALS['_FLOW_TEST_LEAD_ADDRESS_MEMO'][$tenant])) {
            return $GLOBALS['_FLOW_TEST_LEAD_ADDRESS_MEMO'][$tenant];
        }
        // SQL (tenant_settings) först. Config bara när SQL inte är tillgänglig.
        $cfg = function_exists('flow_tenant_config_load') ? flow_tenant_config_load() : null;
        $sql = $cfg['settings']['test_lead_address'] ?? null;

        $addr = flow_test_lead_address_clean($sql ?? flow_test_lead_address_from_config());
        $addr = $addr !== '' ? $addr : flow_test_recipient_reserve(null);
        if (is_array($cfg) && !$busy) {
            $GLOBALS['_FLOW_TEST_LEAD_ADDRESS_MEMO'][$tenant] = $addr;
        }

        return $addr;
    }

    function flow_test_lead_address_from_config(): string
    {
        if (!function_exists('flow_config')) {
            return '';
        }
        try {
            $addr = flow_config()['test_lead_address'] ?? null;

            return is_string($addr) ? $addr : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    function flow_test_lead_address_clean(string $addr): string
    {
        $addr = strtolower(trim($addr));
        return $addr === '' || substr_count($addr, '@') !== 1 ? '' : $addr;
    }

    function flow_test_lead_local(): string
    {
        return explode('@', flow_test_lead_address())[0];
    }

    function flow_test_lead_domain(): string
    {
        return explode('@', flow_test_lead_address())[1] ?? '';
    }

    function flow_test_lead_domain_match(string $domain): bool
    {
        $d = flow_test_lead_domain();
        $domain = strtolower($domain);
        return $d !== '' && ($domain === $d || str_ends_with($domain, '.' . $d));
    }

    /** @return list<string> egna inkorgsadresser */
    function flow_test_lead_own_addresses(): array
    {
        $l = flow_test_lead_local();
        $d = flow_test_lead_domain();
        if ($d === '') {
            return [];
        }
        return [$l . '@' . $d, $l . '+inkorg@' . $d];
    }

    function flow_test_lead_test_prefix(): string
    {
        return flow_test_lead_local() . '+test-';
    }

    /** Bolagets reservmottagare (companies.<bolag>.test_recipient). Kund utan egen reserv: tomt, aldrig en Flow-adress. */
    function flow_test_recipient_reserve(?string $company = null): string
    {
        if (!function_exists('flow_company_value')) {
            return '';
        }
        try {
            $addr = strtolower(trim(flow_company_value($company, 'test_recipient', '')));
            if ($addr === '') {
                // Kundens egen katalog (Flow: kunder/flow/bolag_personer.php), när config och SQL saknar fältet.
                $map = flow_customer_catalog('test_recipients');
                $id = flow_normalize_company($company) ?? (string) array_key_first(flow_company_catalog());
                $addr = is_array($map) ? strtolower(trim((string) ($map[$id] ?? ''))) : '';
            }
        } catch (\Throwable $e) {
            return '';
        }

        return filter_var($addr, FILTER_VALIDATE_EMAIL) !== false ? $addr : '';
    }

    /**
     * Dit testutskick och självtester går: den inloggade användarens e-post om den finns, är giltig och inte en delad inloggning,
     * annars bolagets reserv. Tom sträng = ingen testmottagare, och testutskicket ska stoppas.
     */
    function flow_test_recipient(?string $company = null): string
    {
        $mail = $GLOBALS['_FLOW_TEST_RECIPIENT_USER'] ?? null;
        if (!is_string($mail) && function_exists('flow_auth_user_email')) {
            try {
                $mail = flow_auth_user_email();
            } catch (\Throwable $e) {
                $mail = null;
            }
        }
        $mail = is_string($mail) ? strtolower(trim($mail)) : '';
        // En delad inloggning (shared_login_emails, t.ex. agenter@) är ingen persons brevlåda: då gäller reserven.
        $shared = $mail !== '' && function_exists('flow_is_shared_login_email') && flow_is_shared_login_email($mail);
        if ($mail !== '' && !$shared && filter_var($mail, FILTER_VALIDATE_EMAIL) !== false) {
            return $mail;
        }

        return flow_test_recipient_reserve($company);
    }

    /** Alla adresser ett testutskick får gå till (utan bolag: varje bolags mottagare). Aldrig kundadresser. @return list<string> */
    function flow_test_recipients(?string $company = null): array
    {
        $ids = [$company];
        if ($company === null && function_exists('flow_company_catalog')) {
            $ids = array_merge($ids, array_keys(flow_company_catalog()));
        }
        $out = [];
        foreach ($ids as $id) {
            $one = flow_test_recipient($id);
            if ($one !== '') {
                $out[$one] = $one;
            }
        }

        return array_values($out);
    }

    /** Godtar bara testmottagaren (skiftlägesokänsligt, hela adressen). */
    function flow_test_recipient_allowed(string $addr, ?string $company = null): bool
    {
        $addr = strtolower(trim($addr));

        return $addr !== '' && in_array($addr, flow_test_recipients($company), true);
    }
}
