<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Engångsflytt från kodinloggning till e-postkonton (Jonathan 5/12 2026: identiteten är e-postadressen).
 * Körs av tick-steget «kodflytt» och är idempotent. Skickar inga mejl. Skriver aldrig ut kod, hash eller adress: bara antal och personnamn loggas.
 *
 * Kodens hash är password_hash() av den råa koden och verifieras som den är (password_verify utan trim eller gemener), precis som
 * e-postinloggningen verifierar password_hash. Hashen flyttas därför oförändrad till auth_users.password_hash på SAMMA rad. Raden (och
 * fingeravtrycket i kakan) ändras inte, så pågående sessioner fortsätter ge samma person. Har personens adress redan ett konto i samma tenant mappas kodradens fp till kontot (auth_fp_alias, läses av flow_auth_fingerprint_from_value), så sessionen fortsätter som kontot; kontots lösenord rörs aldrig. Radens e-post fylls i med personens adress när den är tom; en annan adress skrivs aldrig över (raden flyttas inte).
 * Den delade agentkoden (radens egen adress står i shared_login_emails och ingen person hör till den) flyttas till ett eget e-postkonto med samma adress och roll.
 * Kodens egen koppling (code_people, config login_people) läses här en sista gång och används inte någon annanstans.
 * shortcut: tas bort när migreringen har körts i live (nästa spår).
 */

/** Sparade kod→person-kopplingar (SQL-dokumentet code_people). Tom lista när det saknas. @return array<string,mixed> */
function flow_auth_kodflytt_stored(): array
{
    if (!function_exists('flow_biz_doc_store_pdo')) {
        require_once __DIR__ . '/biz_doc_store.php';
    }
    try {
        $pdo = flow_biz_doc_store_pdo();
        if (!$pdo instanceof PDO) {
            return [];
        }
        $doc = flow_biz_doc_repository_get($pdo, flow_biz_doc_sql_key('code_people'));
    } catch (Throwable) {
        return [];
    }

    return is_array($doc) ? $doc : [];
}

/**
 * @param list<array<string,mixed>> $people
 * @return array<string,mixed>|null
 */
function flow_auth_kodflytt_person_by_id(array $people, string $id): ?array
{
    $id = trim($id);
    foreach ($id === '' ? [] : $people as $p) {
        if (is_array($p) && strcasecmp((string) ($p['id'] ?? ''), $id) === 0) {
            return $p;
        }
    }

    return null;
}

/**
 * Personen bakom en kodrad: manuell/sparad koppling, config login_people (fp:… eller adress), annars radens egen adress i registret.
 * Konflikt och tvetydig koppling ger ingen person (hoppas över).
 *
 * @param array<string,mixed> $row auth_users-raden (fp, email)
 * @param array<string,mixed> $stored
 * @param list<array<string,mixed>> $people
 * @param array<string,mixed> $loginPeople
 * @return array<string,mixed>|null
 */
function flow_auth_kodflytt_person(array $row, array $stored, array $people, array $loginPeople): ?array
{
    $fp = strtolower((string) ($row['fp'] ?? ''));
    $own = is_array($stored['fp:' . $fp] ?? null) ? $stored['fp:' . $fp] : null;
    if (is_array($own)) {
        $via = (string) ($own['via'] ?? '');
        if (in_array($via, ['conflict', 'ambiguous'], true)) {
            return null;
        }
        $hit = flow_auth_kodflytt_person_by_id($people, (string) ($own['person'] ?? ''));
        if ($hit !== null) {
            return $hit;
        }
    }
    foreach ($loginPeople as $key => $personId) {
        if (strcasecmp(trim((string) $key), 'fp:' . $fp) === 0 && is_string($personId)) {
            $hit = flow_auth_kodflytt_person_by_id($people, $personId);
            if ($hit !== null) {
                return $hit;
            }
        }
    }
    $email = flow_normalize_person_email((string) ($row['email'] ?? ''));
    if ($email === null) {
        return null;
    }
    foreach ($people as $p) {
        if (is_array($p) && flow_normalize_person_email((string) ($p['email'] ?? '')) === $email) {
            return $p;
        }
    }
    $mapped = $loginPeople[$email] ?? null;

    return is_string($mapped) ? flow_auth_kodflytt_person_by_id($people, $mapped) : null;
}

/**
 * Flyttar personliga kodposter i tenanten till e-postkonton. Rör aldrig ett konto som redan har lösenord eller ett inloggningsmejl.
 *
 * @param list<array<string,mixed>>|null $people null = flow_people()
 * @param array<string,mixed>|null $stored null = SQL-dokumentet code_people
 * @param array<string,mixed>|null $loginPeople null = config login_people (bara tenant 1)
 * $dry = true: samma klassning och beslut men inga skrivningar (ingen setPassword, UPDATE, INSERT, flow_auth_data eller error_log). Används av flow_auth_kodflytt_status.
 *
 * @return array{moved:int,kept:int,names:list<string>,skipped:list<string>,reasons:list<array{name:string,reason:string}>,aliased?:int}
 */
function flow_auth_kodflytt(PDO $pdo, int $tenant, ?array $people = null, ?array $stored = null, ?array $loginPeople = null, ?string $now = null, bool $dry = false): array
{
    $out = ['moved' => 0, 'kept' => 0, 'names' => [], 'skipped' => [], 'reasons' => []];
    require_once __DIR__ . '/users/PasswordLoginRepository.php';
    $repo = new FlowPasswordLoginRepository($pdo);
    if (!$repo->ready()) {
        return $out;
    }
    $people ??= function_exists('flow_people') ? flow_people() : [];
    $stored ??= flow_auth_kodflytt_stored();
    $loginPeople ??= $tenant === 1 && function_exists('flow_config') && is_array(flow_config()['login_people'] ?? null) ? flow_config()['login_people'] : [];
    $now ??= function_exists('flow_auth_stamp') ? flow_auth_stamp() : date('Y-m-d H:i:s');
    $shared = function_exists('flow_shared_login_emails') ? flow_shared_login_emails() : [];
    $stmt = $pdo->prepare(
        'SELECT u.id, u.fp, u.hash, u.email FROM auth_users u WHERE u.tenant_id = ? AND (u.password_hash IS NULL OR u.password_hash = ?)'
        . ' AND NOT EXISTS (SELECT 1 FROM auth_login_emails e WHERE e.auth_user_id = u.id AND e.tenant_id = u.tenant_id) ORDER BY u.id'
    );
    $stmt->execute([$tenant, '']);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $hash = (string) $row['hash'];
        $person = flow_auth_kodflytt_person($row, $stored, $people, $loginPeople);
        $email = is_array($person) ? flow_normalize_person_email((string) ($person['email'] ?? '')) : null;
        $name = is_array($person) ? (string) ($person['name'] ?? $person['id'] ?? '') : '';
        $own = flow_normalize_person_email((string) $row['email']);
        $service = $person === null && $own !== null && in_array($own, $shared, true); // delad agentkod (t.ex. agenter@): eget e-postkonto med samma roll
        if ($service) {
            $email = $own;
            $name = explode('@', $own)[0];
        }
        if ($email === null || (!$service && in_array($email, $shared, true)) || (password_get_info($hash)['algo'] ?? null) === null) {
            $out['kept']++; // delad kod, ingen person eller person utan e-post: kakan lever ut, kontot skapas inte
            if ($name !== '') {
                $out['skipped'][] = $name;
            }
            $out['reasons'][] = ['name' => $name, 'reason' => match (true) {
                $email === null && $person === null => 'ingen person hittades (konflikt/tvetydig eller saknas i registret)',
                $email === null => 'personen saknar e-post',
                !$service && in_array($email, $shared, true) => 'delad adress, inget konto skapas',
                default => 'kodens hash är inte en password_hash',
            }];
            continue;
        }
        $rowEmail = flow_normalize_person_email((string) $row['email']);
        if ($rowEmail !== null && $rowEmail !== $email) {
            $out['kept']++; // radens egen adress är en annan än personens: en adress skrivs aldrig över, admin avgör
            $out['skipped'][] = $name;
            $out['reasons'][] = ['name' => $name, 'reason' => 'radens egen adress skiljer sig från personens'];
            continue;
        }
        $held = $pdo->prepare('SELECT auth_user_id, tenant_id FROM auth_login_emails WHERE email_normalized = ?');
        $held->execute([$email]);
        $acct = $held->fetch(PDO::FETCH_ASSOC);
        $held->closeCursor();
        if (is_array($acct)) {
            $out['kept']++; // adressen har redan ett konto: dess lösenord rörs aldrig
            if ((int) $acct['tenant_id'] === $tenant) { // pågående kodsession fortsätter som kontot (auth_fp_alias, bara samma tenant)
                try {
                    $fpl = strtolower((string) $row['fp']);
                    $have = $pdo->prepare('SELECT auth_user_id FROM auth_fp_alias WHERE tenant_id = ? AND fp = ?');
                    $have->execute([$tenant, $fpl]);
                    $was = $have->fetchColumn();
                    $have->closeCursor();
                    if ($was === false) { // idempotent: finns kopplingen görs ingenting
                        if (!$dry) {
                            $pdo->prepare('INSERT INTO auth_fp_alias (tenant_id, fp, auth_user_id, created_at) VALUES (?, ?, ?, ?)')
                                ->execute([$tenant, $fpl, (int) $acct['auth_user_id'], $now]);
                        }
                        $out['aliased'] = ($out['aliased'] ?? 0) + 1;
                    }
                    $out['reasons'][] = ['name' => $name, 'reason' => 'adressen har redan konto (lösenord rörs inte), kopplad via alias'];
                } catch (Throwable) {
                    $out['skipped'][] = $name; // tabellen saknas: sessionen blir delad kod, admin ser namnet
                    $out['reasons'][] = ['name' => $name, 'reason' => 'kunde inte skrivas'];
                }
            } else {
                $out['skipped'][] = $name;
                $out['reasons'][] = ['name' => $name, 'reason' => 'adressen har konto i annan tenant'];
            }
            continue;
        }
        try {
            $state = $dry ? 'ok' : $repo->setPassword($tenant, (int) $row['id'], $email, $hash, $now);
        } catch (Throwable) {
            $state = 'error';
        }
        if ($state !== 'ok') {
            $out['kept']++;
            $out['skipped'][] = $name;
            $out['reasons'][] = ['name' => $name, 'reason' => 'kunde inte skrivas'];
            continue;
        }
        if (!$dry) {
            $pdo->prepare('UPDATE auth_users SET email = ? WHERE id = ? AND tenant_id = ? AND email = ?')->execute([$email, (int) $row['id'], $tenant, '']); // bara tom adress fylls i
        }
        if ($service && !$dry) {
            try {
                if (function_exists('flow_ensure_auth_totp')) {
                    flow_ensure_auth_totp($pdo, $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
                }
                $pdo->prepare('UPDATE auth_users SET service_account = 1 WHERE id = ? AND tenant_id = ?')->execute([(int) $row['id'], $tenant]); // enda stället som sätter flaggan
            } catch (Throwable) {
                $out['skipped'][] = $name; // kolumnen saknas: kontot får MFA-kravet som andra, admin ser namnet
            }
        }
        $out['moved']++;
        $out['names'][] = $name;
    }
    if (!$dry && ($out['moved'] > 0 || ($out['aliased'] ?? 0) > 0)) { // loggar bara första körningen som flyttade något
        if (function_exists('flow_auth_data')) {
            flow_auth_data(true); // radens e-post har ändrats: glöm minnet
        }
        error_log('auth: kodflytt tenant=' . $tenant . ' flyttade=' . $out['moved'] . ' kopplade=' . ($out['aliased'] ?? 0) . ' kvar=' . $out['kept']
            . ($out['names'] !== [] ? ' personer=' . implode(',', $out['names']) : '')
            . ($out['skipped'] !== [] ? ' hoppade=' . implode(',', array_unique($out['skipped'])) : ''));
    }

    return $out;
}

/**
 * Läsande status för kodflytten (index.php?p=api&r=kodflytt_status, src/fellogg_api.php). Skriver ingenting: inga ensure, UPDATE, INSERT eller tick.
 * Svaret är siffror, personnamn, den delade adressens lokala del och orsaker. Aldrig hashar, adresser, kakor eller fingeravtryck.
 * Saknas en tabell eller kolumn blir just den delen «saknas». Hoppade är en torrkörning (dry) av samma klassning som den skarpa flytten.
 *
 * @return array<string, mixed>
 */
function flow_auth_kodflytt_status(PDO $pdo, int $tenant): array
{
    require_once __DIR__ . '/users/PasswordLoginRepository.php';
    require_once __DIR__ . '/login_settings.php';
    require_once __DIR__ . '/password_login.php';
    $sum = static function (string $sql, array $args) use ($pdo): int|string {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($args);

            return (int) $stmt->fetchColumn();
        } catch (Throwable) {
            return 'saknas';
        }
    };
    $loggad = 'EXISTS (SELECT 1 FROM auth_login_emails e WHERE e.auth_user_id = u.id AND e.tenant_id = u.tenant_id)';
    $harLosen = "u.password_hash IS NOT NULL AND u.password_hash <> ''";
    $out = [
        'konton_totalt' => $sum('SELECT COUNT(*) FROM auth_users u WHERE u.tenant_id = ?', [$tenant]),
        'konton_med_losenord' => $sum("SELECT COUNT(*) FROM auth_users u WHERE u.tenant_id = ? AND $harLosen", [$tenant]),
        'konton_med_inloggningsmejl' => $sum("SELECT COUNT(*) FROM auth_users u WHERE u.tenant_id = ? AND $loggad", [$tenant]),
        'flyttade_koder' => $sum("SELECT COUNT(*) FROM auth_users u WHERE u.tenant_id = ? AND $harLosen AND $loggad", [$tenant]),
        'kvarvarande_kodrader' => $sum("SELECT COUNT(*) FROM auth_users u WHERE u.tenant_id = ? AND (u.password_hash IS NULL OR u.password_hash = ?) AND NOT $loggad", [$tenant, '']),
        'alias_rader' => $sum('SELECT COUNT(*) FROM auth_fp_alias WHERE tenant_id = ?', [$tenant]),
    ];
    try {
        $torr = flow_auth_kodflytt($pdo, $tenant, null, null, null, null, true);
        $out['hoppade'] = array_map(static fn (array $r): array => [
            'namn' => $r['name'] !== '' ? $r['name'] : '(ingen person)',
            'orsak' => $r['reason'],
        ], $torr['reasons']);
    } catch (Throwable) {
        $out['hoppade'] = 'saknas';
    }
    $tjanst = [];
    foreach (function_exists('flow_shared_login_emails') ? flow_shared_login_emails() : [] as $adress) {
        $adress = strtolower(trim((string) $adress));
        $lokal = explode('@', $adress)[0];
        try {
            $s = $pdo->prepare('SELECT u.service_account FROM auth_login_emails e INNER JOIN auth_users u ON u.id = e.auth_user_id AND u.tenant_id = e.tenant_id WHERE e.email_normalized = ? AND e.tenant_id = ?');
            $s->execute([$adress, $tenant]);
            $val = $s->fetchColumn();
            $s->closeCursor();
            $tjanst[] = ['lokal_del' => $lokal, 'finns' => $val !== false, 'service_account' => $val !== false && (int) $val === 1];
        } catch (Throwable) {
            $tjanst[] = ['lokal_del' => $lokal, 'finns' => 'saknas', 'service_account' => 'saknas'];
        }
    }
    $out['tjanstekonton'] = $tjanst;
    $utanKonto = [];
    $utanLosen = [];
    try {
        $s = $pdo->prepare('SELECT e.email_normalized, u.password_hash FROM auth_login_emails e INNER JOIN auth_users u ON u.id = e.auth_user_id AND u.tenant_id = e.tenant_id WHERE e.tenant_id = ?');
        $s->execute([$tenant]);
        $harKonto = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $harKonto[(string) $r['email_normalized']] = trim((string) ($r['password_hash'] ?? '')) !== '';
        }
        foreach (function_exists('flow_people') ? flow_people() : [] as $p) {
            $mail = flow_normalize_person_email((string) ($p['email'] ?? ''));
            if ($mail === null) {
                continue;
            }
            $namn = (string) ($p['name'] ?? $p['id'] ?? '');
            if (!array_key_exists($mail, $harKonto)) {
                $utanKonto[] = $namn;
            } elseif (!$harKonto[$mail]) {
                $utanLosen[] = $namn;
            }
        }
    } catch (Throwable) {
        $utanKonto = 'saknas';
        $utanLosen = 'saknas';
    }
    $out['personer_utan_konto'] = $utanKonto;
    $out['personer_utan_losenord'] = $utanLosen;
    // Policyn läses här utan flow_mfa_policy(): den kan göra ensure (DDL) när tabellen saknas. Samma krav som flow_mfa_required.
    $policy = 'saknas';
    try {
        $repo = flow_login_settings_config_repo();
        $v = $repo === null ? 'all' : $repo->settingValue($tenant, 'mfa_policy');
        $policy = in_array($v, ['admin', 'all'], true) ? (string) $v : 'off';
    } catch (Throwable) {
        $policy = 'saknas';
    }
    try {
        $s = $pdo->prepare('SELECT u.id, u.tenant_id, u.email, u.service_account, u.totp_confirmed_at, (SELECT e.email_normalized FROM auth_login_emails e WHERE e.auth_user_id = u.id AND e.tenant_id = u.tenant_id LIMIT 1) AS login_email FROM auth_users u WHERE u.tenant_id = ?');
        $s->execute([$tenant]);
        $utanTotp = 0;
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $acct) {
            $krav = empty($acct['service_account']) && ($policy === 'all' || ($policy === 'admin' && flow_mfa_account_is_admin($acct)));
            if ($krav && trim((string) ($acct['totp_confirmed_at'] ?? '')) === '') {
                $utanTotp++;
            }
        }
        $out['mfa'] = ['policy' => $policy, 'kraver_men_saknar_totp' => $policy === 'saknas' ? 'saknas' : $utanTotp];
    } catch (Throwable) {
        $out['mfa'] = ['policy' => $policy, 'kraver_men_saknar_totp' => 'saknas'];
    }
    $out['inloggningsmetod'] = flow_host_login_method(null, $pdo);
    $out['losenordsinloggning_redo'] = (new FlowPasswordLoginRepository($pdo))->ready();

    return $out;
}
