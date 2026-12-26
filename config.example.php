<?php

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    exit;
}

/**
 * Kopiera till data/config.php (rekommenderas — mappen är spärrad från webben)
 * eller till config.php i roten.
 *
 * Lämna tomt det du inte behöver. Appen fungerar utan den här filen.
 */
return [
    'timezone' => 'Europe/Stockholm',

    // Länken «Drivs av Flowstack» på publika kundsidor (e-signering, avregistrering, mejlval). Standard: visas.
    // Döljs av false här eller av miljövariabeln FLOWSTACK_HIDE_POWERED_BY=1.
    // 'powered_by' => false,

    // Bakgrundsarbete: tick.php, sms-cron.php, sms-tick.php (svarar 503), webhookarna hook.php,
    // graph-hook.php, webshop-hook.php (svarar 503), samt efter sidvisning: tömning av utskicksspärrens kö
    // (send_guard), mejlkön, offertutskick och ortuppslag för påminnelser.
    // false = inget av detta körs (parallell drift mot samma DB). Standard true.
    'background_jobs' => true,

    // Uppladdade original under originals/. Tidigast så här många dagar efter
    // signering, återkallelse eller utgång. Signerade PDF:er och JSON under signed/ ligger kvar.
    'esign_original_retention_days' => 365,

    // Zapier Catch Hook (utgående). Kan också sättas på sidan ?p=zapier
    'outgoing_webhook_url' => '',
    // Utgående anrop tvingas till IPv4 (Loopias IPv6-väg hänger). false: låt curl välja.
    'http_ipv4_only' => true,

    // Delad hemlighet för hook.php. Genereras automatiskt om tom.
    'incoming_webhook_token' => '',

    // Mejl in via Amazon SES (Irland) till adresser på app.example.com, ses-hook.php (docs/ses-inbound.md).
    // Föredra filen data/.private/secrets/ses-inbound.json med samma nycklar. Aldrig nycklar i git.
    // Tomma värden: ses-hook.php svarar 503 och gör inget. access_key_id/secret_access_key är en IAM-användare med enbart s3:GetObject på bucketens prefix.
    // Instack-utgående via SES när kunden saknar Graph. Nycklar i data/.private/secrets/ses-outbound.json (deploy), inte här.
    'ses_outbound' => [
        'region' => 'eu-north-1',
        'domain' => 'app.example.com',
        'access_key_id' => '',
        'secret_access_key' => '',
    ],
    'ses_inbound' => [
        'topic_arn' => '',
        'bucket' => '',
        'prefix' => 'flow/',
        'region' => 'eu-west-1',
        'domain' => 'app.example.com',
        'access_key_id' => '',
        'secret_access_key' => '',
    ],

    // Kampanjernas SES/SNS-händelser (utskick/webhook.php?provider=ses). Exakt TopicArn för kampanjens SNS-ämne.
    // Tomt: webhooken tar inte emot SES-händelser och gör inget. Hör till serverns config, inte git.
    'ses' => [
        'campaign_topic_arn' => '',
    ],

    // Hook mail.send_system (systemmejl via Graph, till exakt en mottagare). Egen nyckel, valfri.
    // Nyckeln kan också ligga i data/.private/secrets/mail-system-webhook.json ({"key":"…"})
    // eller återanvända AgentApis Ellevio-fullmaktsnyckel. Aldrig i git.
    'mail_system_token' => '',
    // Hastighetsgräns för mail.send_system (rullande 60 s och 3600 s).
    'mail_system_rate_limit_per_min' => 20,
    'mail_system_rate_limit_per_hour' => 200,

    // Föranmälan-PDF, utgående webhook och egen inkommande nyckel.
    // Ingen deploy. Filen ligger utanför git:
    // data/.private/secrets/agent_api-foranmalan-pdf-webhook.json
    // Formen är {"url":"https://…","key":"…"}. Tom url, icke-https och
    // spärrade värdar räknas som saknad nyckel, samma krav som övriga webhook-filer.
    // Valfri absolut sökväg utanför repot. Tomt använder filen ovan.
    // 'foranmalan_pdf_webhook_file' => '',
    // Saknas filen läses miljövariablerna FORANMALAN_PDF_WEBHOOK_URL och FORANMALAN_PDF_KEY.
    // Adress for egen inkorg och testleads (<lokal>+test-*@<doman>). Tom = inkorg@example.test.
    'test_lead_address' => '',

    // Webbhotellets cron (tick.php och sms-cron.php) tar fortfarande ?token= i URL:en.
    // tick.php läser privat/flow_tick_token. sms-cron.php läser suresms tick_token.
    // De är inte hookens token och inte webbshopens nyckel. POST fungerar också.
    // Tom lista och 0 betyder av, så en befintlig cron-URL behöver ingen ändring.
    // 'cron_allow_ips' => ['203.0.113.10'],
    // 'cron_rate_limit' => 30,

    // Lämna bort eller null = gissa från SCRIPT_NAME (/bokning eller /).
    // Tom sträng eller '/' = appen bor i webbroten (flowstack.example.test/).
    // 'base_path' => '',

    // Flowstack i undermapp på samma domän som ett annat system (app.example.com/flowstack).
    // Sätt base_path explicit (skript under utskick/ och fullmakt/ gissar annars fel mapp),
    // egna kaknamn och kaksökväg så inloggningen inte krockar med systemet i roten,
    // och publika länkar (avregistrering, e-signering) med prefixet.
    // Utan dessa rader: kakorna flow och flow_auth med path /, som förut.
    // 'base_path' => '/flowstack',
    // 'cookie_session_name' => 'flowstack',
    // 'cookie_auth_name' => 'flowstack_auth',
    // 'cookie_path' => '/flowstack',
    // 'public_base' => 'https://app.example.com/flowstack',   // avregistrering m.m. (utskick)
    // 'fullmakt_public_url' => 'https://app.example.com/flowstack/fullmakt', // e-signeringslänkar

    // Lösenordshashar. Samma fil som inloggningen: privat/passwords.json bredvid public_html
    // när den filen är inloggningsbutiken, annars data/.private/passwords.json.
    // 'passwords_file' => __DIR__ . '/data/.private/passwords.json',

    // Sökvägar. Loopia kan inte sätta miljövariabler, så config räcker.
    // Env-variabeln vinner om den är satt, sedan config, sedan standard.
    // privat_dir och fullmakt_dir läses från samma config som resten (data/config.php, config.php, <data_dir>/config.php)
    // och måste vara absoluta och utanför webbroten, annars ignoreras de och en rad loggas. Flytta filerna dit först.
    // data_dir läses bara från rotens data/config.php eller config.php (en config i data_dir kan inte styra data_dir) och måste vara absolut.
    // Datakatalog (env FLOW_DATA_DIR). Standard: <rot>/data/.private
    // 'data_dir' => '/home/konto/privat/data',
    // Syskonmappen privat/ utanför webbroten (env FLOW_PRIVAT_DIR). Standard: <ovanför webbroten>/privat
    // 'privat_dir' => '/home/konto/privat',
    // Huvudnyckel för krypterade hemligheter i SQL (tenant_secrets). Absolut och utanför webbroten, aldrig i databasen.
    // Standard: <privat>/secrets-master.key. Skapas automatiskt (0600) när schema_ddl är på och filen saknas.
    // Måste följa med vid flytt av servern, annars går hemligheterna inte att läsa.
    // 'secrets_master_key_file' => '/home/konto/privat/secrets-master.key',
    // Fullmakter: pending, signed, originals (env FULLMAKT_DATA). Standard: privat/fullmakt
    // 'fullmakt_dir' => '/home/konto/privat/fullmakt',
    // Lösenordsfilen ovan har env FLOW_PASSWORDS_FILE som override.

    'people' => [
        ['id' => 'Admin', 'email' => 'admin@company.example.com', 'name' => 'Anna Exempel', 'company' => 'hq', 'job' => 'batteri'],
        ['id' => 'User1', 'email' => 'erik@company.example.com', 'name' => 'Erik Exempel', 'company' => 'hq', 'job' => 'laddbox'],
        ['id' => 'User2', 'email' => 'sara@branch.example.com', 'name' => 'Sara Exempel', 'company' => 'branch', 'job' => 'sol'],
    ],

    // OBS prod: `people`, `companies`, `platform_domain` och `shared_login_emails` MÅSTE sättas i produktionens config.
    // Standardvärdena är platshållare (example.test). `people` ska innehålla dina egna användare
    // (nycklarna id, email, name, company, job), på samma form som listan ovan.
    // Gäller `people`, `companies`, `platform_domain`, `shared_login_emails` och `test_lead_address`: config är källan
    // och SQL (people, companies, tenant_settings) en spegel som skrivs om när config ändras (kräver schema_ddl på).
    // Ändra här, inte i SQL. SQL blir facit först när det finns en redigeringssida.
    // Plattformens egen domän (intern adress i spärren, inkorgen, klassningen och kontakterna). Standard flowstack.example.test.
    // 'platform_domain' => 'plattform.example.test',
    // Delad agentinloggning (etiketten i passwords.json). Admin och båda kontoren. Standard agenter@flowstack.example.test.
    // 'shared_login_emails' => ['agenter@plattform.example.test'],

    // Bolagen (id hq och branch). Utan nyckeln gäller demovärdena. Fält du lämnar bort behåller standard.
    // Testutskick och självtester går till den inloggades e-post, annars till companies.<bolag>.test_recipient. Saknas båda stoppas testet.
    // Namn, avsändare och domän i mejl, SMS, fullmakt och solkampanj läses härifrån.
    // 'companies' => [
    //     'hq' => ['mail_name' => 'Demo Energi Huvudkontor', 'domain' => 'company.example.com',
    //         'contact_email' => 'kontakt@company.example.com', 'web' => 'www.company.example.com',
    //         'calc_domain' => 'kalkyl.company.example.com',
    //         // Installatörsblocket i fullmakten (juridiskt dokument). Fiktiva värden här.
    //         'legal_name' => 'Exempel Energi AB', 'org_nr' => '556000-0000', 'address' => 'Exempelgatan 1',
    //         'postal_code' => '111 22', 'city' => 'Exempelstad', 'phone' => '08-123 45 67',
    //         // Säljarsignatur i offert, solkampanj och fullmakt.
    //         'signer_name' => 'Exempel Person', 'signer_phone' => '08-123 45 68', 'signer_email' => 'exempel.person@company.example.com',
    //         // Solkampanjens avsändare och offertavsändare per produkt.
    //         'campaign_sender' => 'kampanj@company.example.com',
    //         'quote_sender_sol' => 'sol@company.example.com', 'quote_sender_batteri' => 'batteri@company.example.com',
    //         'quote_sender_laddbox' => 'laddbox@company.example.com'],
    //     'branch' => ['mail_name' => 'Demo Energi Filial', 'domain' => 'branch.example.com',
    //         'sender_email' => 'saljare.syd@branch.example.com',
    //         // Organisationsuppgifter (fria texter). vat_nr är momsnumret, valfritt, t.ex. SE556000000001.
    //         'org_nr' => '556000-0000', 'vat_nr' => 'SE556000000001',
    //         // Massutskick: kommaseparerade avsändare som kan väljas per kampanj. Första (campaign_sender) är standard.
    //         // Saknas fältet får bolaget inga valbara avsändare i Utskick.
    //         'campaign_sender' => 'kontakt@branch.example.com',
    //         'campaign_senders' => 'kontakt@branch.example.com,saljare.syd@branch.example.com'],
    // ],

    // SEOM-blankettens installatörsadress och telefon. Skild från companies.hq (fullmakten). Saknas nyckeln eller ett fält gäller demovärdet.
    // 'seom_installer' => ['address' => 'Seomgatan 4', 'postal_code' => '999 99', 'city' => 'Seomstad', 'phone' => '08-333 33 33'],

    // Mottagare för container-/säckbeställning. Utan nyckeln gäller demoadressen.
    // 'sack_mail_to' => 'bestallning@leverantor.example.invalid',
    // Telefon i säckbeställningens sidfot. Utan nyckeln gäller demonumret.
    // 'sack_phone' => '08-444 44 44',

    // Kontakter. Utan de här nycklarna gäller standard:
    // egna testadresser (t.ex. Exempelgatan 1 i Exempelstad), spärrat testnummer +46700000003,
    // och bokningstyperna internt, filmning, lager, lagret.
    // 'kontakter' => [
    //     'internal_addresses' => ['Kontorsgatan 1, Filial'],
    //     'blocked_phones' => ['070-000 00 00'],
    //     'internal_job_types' => ['internbokning'],
    // ],

    'db' => [
        // Produktion kör bara MySQL/MariaDB. SQL Express/MS SQL stöds inte och får aldrig användas.
        // mysql = samma databas för påminnelser, bokningar, ordrar och veckologg.
        'driver' => 'mysql',
        'json_path' => __DIR__ . '/data/.private/store.json',
        'mysql' => [
            'host' => 'localhost',
            'name' => '',
            'user' => '',
            'pass' => '',
            'charset' => 'utf8mb4',
        ],
    ],
];
