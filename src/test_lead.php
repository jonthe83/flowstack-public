<?php

declare(strict_types=1);

require_once __DIR__ . '/test_lead_address.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Hård spärr mot automatisk offert, kvitto och SMS till testleads.
 * Körs före Grok. Hela ordet «test», inte delsträngar som Testa.
 */

function flow_test_lead_selftest_active(): bool
{
    return !empty($GLOBALS['_FLOW_AUTO_SELFTEST'])
        || trim((string) ($GLOBALS['_FLOW_AUTO_DELIVER_TO'] ?? '')) !== '';
}

function flow_test_lead_word(string $value, string $word): bool
{
    $word = preg_quote($word, '/');

    return preg_match('/(?<![\p{L}\p{N}])' . $word . '(?![\p{L}\p{N}])/iu', $value) === 1;
}

function flow_test_lead_email_address(string $raw): string
{
    $raw = trim($raw);
    if (preg_match('/<([^>]+)>/', $raw, $m) === 1) {
        $raw = trim((string) $m[1]);
    }
    $raw = mb_strtolower(trim($raw, " \t<>\"'"));
    if ($raw === '' || !str_contains($raw, '@')) {
        return '';
    }
    $local = (string) strstr($raw, '@', true);
    $domain = (string) substr((string) strrchr($raw, '@'), 1);
    $domain = rtrim($domain, '.');
    if ($local === '' || $domain === '' || !str_contains($domain, '.')) {
        return '';
    }

    return $local . '@' . $domain;
}

function flow_test_lead_email_reason(string $email): string
{
    $email = flow_test_lead_email_address($email);
    if ($email === '') {
        return '';
    }
    $local = (string) strstr($email, '@', true);
    $domain = (string) substr((string) strrchr($email, '@'), 1);
    if (in_array($domain, ['example.org', 'example.com', 'example.net'], true)
        || (flow_test_lead_domain_match($domain) && str_starts_with($local, flow_test_lead_local() . '+'))
        || str_ends_with($domain, '.example.org')
        || str_ends_with($domain, '.example.com')
        || str_ends_with($domain, '.example.net')
        ) {
        return 'mejldomän';
    }
    $labels = array_values(array_filter(explode('.', $domain), static fn(string $label): bool => $label !== ''));
    $tld = (string) ($labels[count($labels) - 1] ?? '');
    if ($tld === 'test' || $tld === 'invalid') {
        return 'mejldomän';
    }
    if (in_array('test', $labels, true)) {
        return 'mejldomän';
    }
    if (flow_test_lead_word($local, 'test')) {
        return 'test i mejl';
    }

    return '';
}

function flow_test_lead_strict_email_reason(string $email): string
{
    $email = flow_test_lead_email_address($email);
    if ($email === '') {
        return '';
    }
    $local = (string) strstr($email, '@', true);
    $domain = (string) substr((string) strrchr($email, '@'), 1);
    $ownDomain = flow_test_lead_domain_match($domain);
    if ($ownDomain && str_starts_with($local, flow_test_lead_test_prefix())) {
        return 'testadress';
    }
    if (in_array($domain, ['example.com', 'example.org', 'example.net'], true)
        || str_ends_with($domain, '.example.com')
        || str_ends_with($domain, '.example.org')
        || str_ends_with($domain, '.example.net')) {
        return 'mejldomän';
    }

    return '';
}

function flow_test_lead_phone_digits(string $phone): string
{
    return preg_replace('/\D+/', '', $phone) ?? '';
}

function flow_test_lead_phone_reason(string $phone): string
{
    $digits = flow_test_lead_phone_digits($phone);
    if ($digits === '') {
        return '';
    }
    if (in_array($digits, ['0700000000', '46700000000', '1234567'], true)) {
        return 'testtelefon';
    }

    return '';
}

function flow_test_lead_name_reason(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return '';
    }
    if (flow_test_lead_word($name, 'test')) {
        return 'test i namn';
    }
    if (flow_test_lead_word($name, 'asdf')) {
        return 'namn asdf';
    }

    return '';
}

/** Namn som börjar med «Test » och sedan ett till ord. «Testa» räknas inte. */
function flow_test_lead_name_prefix(string $name): bool
{
    return preg_match('/^test\s+\S/iu', trim($name)) === 1;
}

/**
 * Känd testadress. Tom sträng när adressen inte är en av de här.
 * einstein och qpsmedia är test bara tillsammans med ett namn som börjar med «Test ».
 * +test, gmail plus-test och word_test känns också igen här.
 */
function flow_test_lead_known_address_reason(string $email): string
{
    $email = flow_test_lead_email_address($email);
    if ($email === '') {
        return '';
    }
    $local = (string) strstr($email, '@', true);
    $domain = (string) substr((string) strrchr($email, '@'), 1);
    $labels = array_values(array_filter(explode('.', $domain), static fn(string $label): bool => $label !== ''));
    $gmail = in_array($domain, ['gmail.com', 'googlemail.com'], true);
    if ($gmail && preg_match('/\+test(?![\p{L}\p{N}])/iu', $local) === 1) {
        return 'gmail plus-test';
    }
    if (preg_match('/\+test(?![\p{L}\p{N}])/iu', $local) === 1) {
        return '+test';
    }
    if ($local === 'einstein' || in_array('einstein', $labels, true)) {
        return 'einstein';
    }
    if ($local === 'qpsmedia' || in_array('qpsmedia', $labels, true) || str_contains($domain, 'qpsmedia')) {
        return 'qpsmedia';
    }
    if ($local === 'word_test' || flow_test_lead_word($local, 'test')) {
        return 'word_test';
    }

    return '';
}

/**
 * «Test Förnamn» tillsammans med +test, einstein, qpsmedia, word_test eller gmail plus-test.
 *
 * @param array<string, mixed> $lead
 */
function flow_test_lead_named_submission_reason(array $lead): string
{
    $prefix = false;
    foreach (flow_test_lead_list($lead, 'name', 'names') as $name) {
        if (flow_test_lead_name_prefix($name)) {
            $prefix = true;
            break;
        }
    }
    if (!$prefix) {
        return '';
    }
    foreach (flow_test_lead_list($lead, 'email', 'emails') as $email) {
        $reason = flow_test_lead_known_address_reason($email);
        if ($reason !== '') {
            return $reason;
        }
    }

    return '';
}

/** De här orsakerna ska inte skapa påminnelse eller offert. */
function flow_test_lead_blocks_reminder(string $reason): bool
{
    return in_array($reason, ['einstein', 'qpsmedia', 'word_test', 'gmail plus-test', '+test', 'testflagga', 'mark_test'], true);
}

/**
 * Uttrycklig testinlämning. Wix-raden «Test: ja», headern X-Flow-Test och fältet test/is_test.
 *
 * @param array<string, mixed> $src
 */
function flow_test_submission_marked(array $src): bool
{
    foreach (['test', 'is_test'] as $key) {
        if (!array_key_exists($key, $src)) {
            continue;
        }
        $value = $src[$key];
        if ($value === true || $value === 1) {
            return true;
        }
        if (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'ja', 'yes'], true)) {
            return true;
        }
    }
    $headers = $src['headers'] ?? null;
    if (is_array($headers)) {
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) !== 'x-flow-test') {
                continue;
            }
            if (in_array(strtolower(trim((string) $value)), ['1', 'true', 'ja', 'yes'], true)) {
                return true;
            }
        }
    }
    $blob = (string) ($src['subject'] ?? '') . "\n" . (string) ($src['body'] ?? '') . "\n" . (string) ($src['body_text'] ?? '');
    if (preg_match('/(?:^|\n)\s*test\s*:\s*(?:ja|yes|true|1)\s*(?:\n|$)/iu', $blob) === 1) {
        return true;
    }

    return false;
}

function flow_reminder_counts_as_production_lead(array $row): bool
{
    if (!empty($row['is_test'])) {
        return false;
    }
    $tags = function_exists('flow_parse_tags') ? flow_parse_tags($row['tags'] ?? []) : [];

    return !in_array('test', $tags, true);
}

/** @param array<string, mixed> $thread */
function flow_thread_counts_as_production_lead(array $thread, array $msg = []): bool
{
    if (!empty($thread['is_test']) || !empty($thread['test_lead'])) {
        return false;
    }
    foreach ((array) ($thread['tags'] ?? []) as $tag) {
        if ((string) $tag === 'test') {
            return false;
        }
    }
    if ($msg !== [] && (!empty($msg['test']) || !empty($msg['is_test']) || !empty($msg['labels']['is_test']))) {
        return false;
    }

    return true;
}

/**
 * @param array<string, mixed> $lead
 * @return list<string>
 */
function flow_test_lead_list(array $lead, string $one, string $many): array
{
    $out = [];
    if (isset($lead[$one]) && is_scalar($lead[$one])) {
        $out[] = trim((string) $lead[$one]);
    }
    foreach ((array) ($lead[$many] ?? []) as $item) {
        if (is_scalar($item)) {
            $out[] = trim((string) $item);
        }
    }

    return $out;
}

/**
 * @param array<string, mixed> $lead
 * @return array{0:string,1:string}
 */
function flow_test_lead_seen(array $lead): array
{
    $email = '';
    foreach (flow_test_lead_list($lead, 'email', 'emails') as $candidate) {
        $email = flow_test_lead_email_address($candidate);
        if ($email !== '') {
            break;
        }
    }
    $phone = '';
    foreach (flow_test_lead_list($lead, 'phone', 'phones') as $candidate) {
        if (flow_test_lead_phone_digits($candidate) !== '') {
            $phone = $candidate;
            break;
        }
    }

    return [$email, $phone];
}

/**
 * @param array<string, mixed> $lead
 * @return array{test:bool,reason:string,email:string,phone:string}
 */
function flow_test_lead_match(array $lead): array
{
    $empty = ['test' => false, 'reason' => '', 'email' => '', 'phone' => ''];
    [$seenEmail, $seenPhone] = flow_test_lead_seen($lead);
    foreach (flow_test_lead_list($lead, 'email', 'emails') as $email) {
        if (flow_test_lead_email_reason($email) === 'mejldomän') {
            return ['test' => true, 'reason' => 'mejldomän', 'email' => flow_test_lead_email_address($email), 'phone' => $seenPhone];
        }
    }
    $named = flow_test_lead_named_submission_reason($lead);
    if ($named !== '') {
        $hit = $seenEmail;
        foreach (flow_test_lead_list($lead, 'email', 'emails') as $email) {
            if (flow_test_lead_known_address_reason($email) === $named) {
                $hit = flow_test_lead_email_address($email);
                break;
            }
        }

        return ['test' => true, 'reason' => $named, 'email' => $hit, 'phone' => $seenPhone];
    }
    $emailHit = '';
    $emailReason = '';
    foreach (flow_test_lead_list($lead, 'email', 'emails') as $email) {
        $reason = flow_test_lead_email_reason($email);
        if ($reason !== '') {
            $emailHit = flow_test_lead_email_address($email);
            $emailReason = $reason;
            break;
        }
    }
    if ($emailReason !== '') {
        return ['test' => true, 'reason' => $emailReason, 'email' => $emailHit, 'phone' => $seenPhone];
    }
    foreach (flow_test_lead_list($lead, 'name', 'names') as $name) {
        $reason = flow_test_lead_name_reason($name);
        if ($reason !== '') {
            return ['test' => true, 'reason' => $reason, 'email' => $seenEmail, 'phone' => $seenPhone];
        }
    }
    foreach (flow_test_lead_list($lead, 'phone', 'phones') as $phone) {
        if (flow_test_lead_phone_reason($phone) !== '') {
            return ['test' => true, 'reason' => 'testtelefon', 'email' => $seenEmail, 'phone' => $phone];
        }
    }
    if (!empty($lead['is_test'])) {
        $reason = trim((string) ($lead['flag_reason'] ?? ''));
        if ($reason === '') {
            $reason = 'grok';
        }

        return ['test' => true, 'reason' => $reason, 'email' => $seenEmail, 'phone' => $seenPhone];
    }

    return $empty;
}

/** @param array<string, mixed> $lead */
function is_test_lead(array $lead): bool
{
    return flow_test_lead_match($lead)['test'];
}

/**
 * Spärr för Fortnox, SMS, Graph och mejlkopia. Mejldomän kräver att varje
 * icke-tom kundadress (email, customer_email, epost, emails) är <lokal>+test-*
 * på testleadsdomänen (eller underdomän) eller example.com/.org/.net.
 * En riktig adress räcker för att mejldomänen inte ska träffa. is_test gäller ändå.
 * Självtestets egna adresser räknas inte: de används som kundmejl på riktiga ärenden.
 *
 * @param array<string, mixed> $lead
 * @return array{test:bool,reason:string,email:string,phone:string}
 */
function flow_test_lead_strict(array $lead): array
{
    $empty = ['test' => false, 'reason' => '', 'email' => '', 'phone' => ''];
    [$seenEmail, $seenPhone] = flow_test_lead_seen($lead);
    $allTest = true;
    $seen = 0;
    $reason = '';
    $hit = '';
    foreach (flow_test_lead_customer_emails($lead) as $email) {
        $seen++;
        $one = flow_test_lead_strict_email_reason($email);
        if ($one === '') {
            $allTest = false;
            continue;
        }
        if ($reason === '') {
            $reason = $one;
            $hit = flow_test_lead_email_address($email);
        }
    }
    if ($seen > 0 && $allTest && $reason !== '') {
        return [
            'test' => true,
            'reason' => $reason,
            'email' => $hit,
            'phone' => $seenPhone,
        ];
    }
    if (!empty($lead['is_test'])) {
        $reason = trim((string) ($lead['flag_reason'] ?? ''));
        if ($reason === '') {
            $reason = 'is_test';
        }

        return ['test' => true, 'reason' => $reason, 'email' => $seenEmail, 'phone' => $seenPhone];
    }

    return $empty;
}

/**
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $thread
 * @return array{test:bool,reason:string,email:string,phone:string}
 */
function flow_test_lead_fields(array $msg, array $thread = []): array
{
    $cust = [];
    if (function_exists('flow_lead_customer')) {
        try {
            $parsed = flow_lead_customer($msg);
            if (is_array($parsed)) {
                $cust = $parsed;
            }
        } catch (Throwable) {
            $cust = [];
        }
    }
    $labels = (array) ($msg['labels'] ?? []);
    $isTest = !empty($labels['is_test']) || !empty($msg['is_test']) || !empty($msg['test']);
    $flag = (string) ($msg['flag_reason'] ?? $labels['test_reason'] ?? '');
    if (!$isTest && (!empty($thread['is_test']) || !empty($thread['test_lead']))) {
        $isTest = true;
        if (trim($flag) === '') {
            $flag = 'mark_test';
        }
    }
    if (!$isTest) {
        foreach ((array) ($thread['tags'] ?? []) as $tag) {
            if ((string) $tag === 'test') {
                $isTest = true;
                if (trim($flag) === '') {
                    $flag = 'mark_test';
                }
                break;
            }
        }
    }
    if (!$isTest && flow_test_submission_marked($msg)) {
        $isTest = true;
        if (trim($flag) === '') {
            $flag = 'testflagga';
        }
    }
    $blob = (string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? '');
    if (!$isTest && preg_match('/(?<![\p{L}\p{N}])test\s+inskick(?![\p{L}\p{N}])/iu', $blob) === 1) {
        $isTest = true;
        if (trim($flag) === '') {
            $flag = 'test inskick';
        }
    }

    return flow_test_lead_match([
        'emails' => [
            (string) ($cust['email'] ?? ''),
            (string) ($msg['from'] ?? ''),
            (string) ($msg['customer_email'] ?? ''),
            (string) ($thread['customer_email'] ?? ''),
        ],
        'names' => [
            (string) ($cust['name'] ?? ''),
            (string) ($msg['from_name'] ?? ''),
            (string) ($msg['customer_name'] ?? ''),
            (string) ($thread['customer_name'] ?? ''),
        ],
        'phones' => [
            (string) ($cust['phone'] ?? ''),
            (string) ($msg['phone'] ?? ''),
        ],
        'is_test' => $isTest,
        'flag_reason' => $flag,
    ]);
}

function flow_test_lead_mask_email(string $email): string
{
    $email = flow_test_lead_email_address($email);
    if ($email === '') {
        return '';
    }
    $local = (string) strstr($email, '@', true);
    $domain = (string) substr((string) strrchr($email, '@'), 1);
    $first = $local === '' ? '' : mb_substr($local, 0, 1);

    return $first . '***@' . $domain;
}

function flow_test_lead_mask_phone(string $phone): string
{
    $digits = flow_test_lead_phone_digits($phone);
    if ($digits === '') {
        return '';
    }
    if (strlen($digits) < 5) {
        return '***';
    }

    return substr($digits, 0, 3) . '***' . substr($digits, -2);
}

function flow_test_lead_log(string $flow, string $reason, string $email, string $phone, string $note = ''): void
{
    if (!empty($GLOBALS['_FLOW_INGEST_DRY'])) {
        return;
    }
    $flow = mb_substr(trim($flow), 0, 32);
    $reason = mb_substr(trim($reason), 0, 64);
    $note = mb_substr(trim($note), 0, 80);
    if ($flow === '' || $reason === '') {
        return;
    }
    $maskedEmail = flow_test_lead_mask_email($email);
    $maskedPhone = flow_test_lead_mask_phone($phone);
    $key = $flow . '|' . $reason . '|' . $maskedEmail . '|' . $maskedPhone . '|' . $note;
    if (!isset($GLOBALS['_FLOW_TEST_LEAD_LOGGED']) || !is_array($GLOBALS['_FLOW_TEST_LEAD_LOGGED'])) {
        $GLOBALS['_FLOW_TEST_LEAD_LOGGED'] = [];
    }
    if (isset($GLOBALS['_FLOW_TEST_LEAD_LOGGED'][$key])) {
        return;
    }
    $GLOBALS['_FLOW_TEST_LEAD_LOGGED'][$key] = true;
    if (!function_exists('flow_log_line_insert') || !function_exists('flow_log_ensure')) {
        return;
    }
    $pdo = function_exists('flow_log_pdo') ? flow_log_pdo() : null;
    if (!$pdo instanceof PDO && function_exists('flow_lead_sql')) {
        try {
            $pdo = flow_lead_sql();
        } catch (Throwable) {
            $pdo = null;
        }
        if ($pdo instanceof PDO) {
            try {
                flow_log_ensure($pdo);
            } catch (Throwable) {
                return;
            }
        }
    }
    if (!$pdo instanceof PDO) {
        return;
    }
    $payload = [
        'at' => date('c'),
        'flow' => $flow,
        'reason' => $reason,
        'email' => $maskedEmail,
        'phone' => $maskedPhone,
        'nonce' => bin2hex(random_bytes(4)),
    ];
    if ($note !== '') {
        $payload['note'] = $note;
    }
    $line = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($line)) {
        return;
    }
    try {
        flow_log_line_insert($pdo, 'test_lead', hash('sha256', $line), (string) $payload['at'], $line);
    } catch (Throwable) {
    }
}

function flow_test_lead_mark(string $tid): void
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    try {
        flow_inkorg_thread_write($tid, static function (array $t): array {
            $tags = array_map('strval', (array) ($t['tags'] ?? []));
            if (!in_array('test', $tags, true)) {
                $tags[] = 'test';
            }
            $t['tags'] = array_values($tags);
            $t['test_lead'] = true;

            return $t;
        });
    } catch (Throwable) {
    }
}

/**
 * @param array<string, mixed> $labels
 * @param array<string, mixed> $msg
 * @return array<string, mixed>
 */
function flow_test_lead_stamp_labels(array $labels, array $msg): array
{
    $match = flow_test_lead_fields($msg);
    if (!$match['test'] && empty($labels['is_test'])) {
        return $labels;
    }
    $labels['is_test'] = true;
    if ($match['test'] && (string) ($match['reason'] ?? '') !== '') {
        $labels['test_reason'] = (string) $match['reason'];
    } elseif (trim((string) ($labels['test_reason'] ?? '')) === '') {
        $labels['test_reason'] = 'grok';
    }
    $tags = array_map('strval', (array) ($labels['add_tags'] ?? []));
    if (!in_array('test', $tags, true)) {
        $tags[] = 'test';
    }
    $labels['add_tags'] = array_values($tags);

    return $labels;
}

/**
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @return array<string, mixed>|null
 */
function flow_test_lead_take(array $thread, array $msg, string $flow, bool $apply = true): ?array
{
    if (flow_test_lead_selftest_active()) {
        return null;
    }
    $match = flow_test_lead_fields($msg, $thread);
    if (!$match['test']) {
        return null;
    }
    if (!$apply) {
        return ['action' => 'hold', 'why' => 'testlead'];
    }
    flow_test_lead_log($flow, (string) $match['reason'], (string) $match['email'], (string) $match['phone']);
    $tid = trim((string) ($thread['id'] ?? $msg['thread_id'] ?? ''));
    flow_test_lead_mark($tid);
    if ($flow === 'offert') {
        // Känd produkt får samma påminnelse som ett riktigt lead. Offert, kvitto och SMS skickas inte.
        $offer = (string) (($msg['labels']['offer'] ?? '') ?: '');
        if (function_exists('flow_auto_offer_is') && !flow_auto_offer_is($offer) && function_exists('flow_lead_infer_offer')) {
            $offer = flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
        }
        // Formulärrubriken sätter inte produkt. Bara en redan satt offert, från Grok, ger påminnelse.
        if (function_exists('flow_auto_offer_is') && flow_auto_offer_is($offer) && function_exists('flow_lead_process')) {
            $work = $thread;
            if (is_array($work['first'] ?? null)) {
                $firstLabels = (array) ($work['first']['labels'] ?? []);
                if ((string) ($firstLabels['offer'] ?? '') === '' && $offer !== '') {
                    $firstLabels['offer'] = $offer;
                    $firstLabels['type'] = (string) ($firstLabels['type'] ?? '') !== '' ? (string) $firstLabels['type'] : 'Ny lead';
                    $firstLabels['intent'] = (string) ($firstLabels['intent'] ?? '') !== '' ? (string) $firstLabels['intent'] : 'kop';
                    $work['first']['labels'] = $firstLabels;
                }
            }
            try {
                flow_lead_process($work, true);
            } catch (Throwable) {
            }
        }
        if ($tid !== '' && function_exists('flow_inkorg_thread_write')) {
            try {
                flow_inkorg_thread_write($tid, static function (array $t): array {
                    $t['status'] = 'open';
                    unset($t['deleted_at'], $t['deleted_by'], $t['hook_closed']);
                    $t['updated_at'] = date('c');

                    return $t;
                });
            } catch (Throwable) {
            }
        }

        return ['action' => 'hold', 'why' => 'testlead', 'sent' => 0];
    }

    return ['action' => 'hold', 'why' => 'testlead', 'skipped' => true];
}

/**
 * Kundens egna adresser. Mottagare, avsändare, reply_to och kopia räknas inte.
 *
 * @param array<string, mixed> $src
 * @return list<string>
 */
function flow_test_lead_customer_emails(array $src): array
{
    $emails = [];
    foreach (['email', 'customer_email', 'epost'] as $key) {
        if (isset($src[$key]) && is_scalar($src[$key]) && trim((string) $src[$key]) !== '') {
            $emails[] = (string) $src[$key];
        }
    }
    foreach ((array) ($src['emails'] ?? []) as $email) {
        if (is_scalar($email) && trim((string) $email) !== '') {
            $emails[] = (string) $email;
        }
    }

    return $emails;
}

/**
 * Strikt koll bara på kundens eget mejl och is_test i lead, order, påminnelse eller bokning.
 *
 * @param array<string, mixed> $src
 * @return array{emails:list<string>,is_test:bool,flag_reason:string}
 */
function flow_test_lead_customer_probe(array $src): array
{
    $emails = flow_test_lead_customer_emails($src);
    $isTest = !empty($src['is_test']);
    $flag = trim((string) ($src['flag_reason'] ?? ''));
    foreach (['lead', 'order', 'reminder', 'booking'] as $key) {
        if (!isset($src[$key]) || !is_array($src[$key])) {
            continue;
        }
        foreach (flow_test_lead_customer_emails($src[$key]) as $email) {
            $emails[] = $email;
        }
        if (!empty($src[$key]['is_test'])) {
            $isTest = true;
            if ($flag === '') {
                $flag = trim((string) ($src[$key]['flag_reason'] ?? ''));
            }
        }
    }

    return ['emails' => $emails, 'is_test' => $isTest, 'flag_reason' => $flag];
}

/**
 * Lead från SMS-anropet: bara kundens mejl och is_test, aldrig mottagare eller avsändare.
 *
 * @param array<string, mixed> $opts
 * @return array{test:bool,reason:string,email:string,phone:string}
 */
function flow_test_lead_send_probe(string $channel, string $recipient, array $opts = []): array
{
    unset($channel, $recipient);
    $customer = flow_test_lead_customer_probe($opts);

    return flow_test_lead_strict([
        'emails' => $customer['emails'],
        'is_test' => $customer['is_test'],
        'flag_reason' => $customer['flag_reason'],
    ]);
}

/**
 * Testlead får mejl bara till sin egen testadress. Installatör och annan kopia tas bort.
 * block_to: mottagaren är inte kundens egen testadress, så utskicket ska inte gå dit.
 *
 * @param list<mixed> $cc
 * @param array<string, mixed> $lead
 * @return array{cc:list<string>,strip:bool,block_to:bool}
 */
function flow_test_lead_mail_cc(string $to, array $cc, array $lead = []): array
{
    $customer = flow_test_lead_customer_probe($lead);
    $probe = flow_test_lead_strict([
        'emails' => $customer['emails'],
        'is_test' => $customer['is_test'],
        'flag_reason' => $customer['flag_reason'],
    ]);
    $kept = [];
    foreach ($cc as $addr) {
        if (is_scalar($addr)) {
            $kept[] = (string) $addr;
        }
    }
    if (!$probe['test']) {
        return ['cc' => $kept, 'strip' => false, 'block_to' => false];
    }
    $own = '';
    foreach ($customer['emails'] as $email) {
        if (flow_test_lead_strict_email_reason($email) !== '') {
            $own = flow_test_lead_email_address($email);
            if ($own !== '') {
                break;
            }
        }
    }
    $toNorm = flow_test_lead_email_address($to);
    if ($own === '' || $toNorm !== $own) {
        if ($kept !== [] || $toNorm !== '') {
            flow_test_lead_log('kopia', (string) $probe['reason'], (string) $probe['email'], (string) $probe['phone']);
        }

        return ['cc' => [], 'strip' => true, 'block_to' => true];
    }
    $self = $own;
    $only = [];
    foreach ($kept as $addr) {
        $norm = flow_test_lead_email_address($addr);
        if ($self !== '' && $norm === $self) {
            $only[] = $addr;
        }
    }
    if ($kept !== $only) {
        flow_test_lead_log('kopia', (string) $probe['reason'], (string) $probe['email'], (string) $probe['phone']);
    }

    return ['cc' => $only, 'strip' => true, 'block_to' => false];
}

/**
 * @param list<mixed> $cc
 * @param array<string, mixed> $opts
 * @return array{cc:list<string>,opts:array<string,mixed>,block_to:bool}
 */
function flow_test_lead_take_mail(string $to, array $cc, array $opts = []): array
{
    $lead = [];
    if (isset($opts['lead']) && is_array($opts['lead'])) {
        $lead = $opts['lead'];
    }
    foreach (['email', 'name', 'phone', 'emails', 'names', 'phones', 'is_test', 'flag_reason'] as $key) {
        if (array_key_exists($key, $opts)) {
            $lead[$key] = $opts[$key];
        }
    }
    foreach (['order', 'reminder', 'booking'] as $key) {
        if (isset($opts[$key]) && is_array($opts[$key])) {
            $lead[$key] = $opts[$key];
        }
    }
    $gate = flow_test_lead_mail_cc($to, $cc, $lead);
    if (!empty($gate['strip'])) {
        $opts['strip_cc'] = true;
    }
    $opts['cc'] = $gate['cc'];

    return ['cc' => $gate['cc'], 'opts' => $opts, 'block_to' => !empty($gate['block_to'])];
}

/** Bokningen är ett testlead: ingen Outlook-händelse. */
function flow_calendar_test_lead(array $row): bool
{
    $match = flow_test_lead_strict([
        'email' => (string) ($row['email'] ?? ''),
        'emails' => is_array($row['emails'] ?? null) ? $row['emails'] : [],
        'is_test' => !empty($row['is_test']),
        'flag_reason' => (string) ($row['flag_reason'] ?? ''),
    ]);
    if (!$match['test']) {
        return false;
    }
    flow_test_lead_log('kalender', (string) $match['reason'], (string) $match['email'], (string) $match['phone']);

    return true;
}

/**
 * @param array<string, mixed> $row
 * @return array{emails:list<string>,names:list<string>,phones:list<string>,is_test:bool,flag_reason:string}
 */
function flow_test_lead_audit_lead(array $row): array
{
    $emails = [];
    $names = [];
    $phones = [];
    $take = static function (array $src) use (&$emails, &$names, &$phones): void {
        foreach (['email', 'customer_email', 'from', 'epost'] as $key) {
            if (isset($src[$key]) && is_scalar($src[$key]) && trim((string) $src[$key]) !== '') {
                $emails[] = (string) $src[$key];
            }
        }
        foreach (['name', 'customer_name', 'customer', 'huvudsokande', 'from_name'] as $key) {
            if (isset($src[$key]) && is_scalar($src[$key]) && trim((string) $src[$key]) !== '') {
                $names[] = (string) $src[$key];
            }
        }
        foreach (['phone', 'telefon', 'customer_phone'] as $key) {
            if (isset($src[$key]) && is_scalar($src[$key]) && trim((string) $src[$key]) !== '') {
                $phones[] = (string) $src[$key];
            }
        }
    };
    $take($row);
    foreach (['owners', 'medsokande', 'agare', 'applicant'] as $list) {
        if (!isset($row[$list]) || !is_array($row[$list])) {
            continue;
        }
        $people = $row[$list] === [] || array_key_exists(0, $row[$list]) ? $row[$list] : [$row[$list]];
        foreach ($people as $person) {
            if (is_array($person)) {
                $take($person);
            }
        }
    }

    return [
        'emails' => $emails,
        'names' => $names,
        'phones' => $phones,
        'is_test' => !empty($row['is_test']),
        'flag_reason' => (string) ($row['flag_reason'] ?? ''),
    ];
}

/**
 * Bara domän och flaggor. Inget namn, ingen hel adress, inget personnummer.
 *
 * @param array<string, mixed> $lead
 * @return array{domains:list<string>,has_real_email:bool,is_test:bool,has_name:bool}
 */
function flow_test_lead_audit_public(array $lead): array
{
    $domains = [];
    $hasReal = false;
    foreach (flow_test_lead_customer_emails($lead) as $email) {
        $addr = flow_test_lead_email_address($email);
        $domain = $addr === '' ? '' : (string) substr((string) strrchr($addr, '@'), 1);
        if ($domain !== '') {
            $domains[$domain] = true;
        }
        if (flow_test_lead_strict_email_reason($email) === '') {
            $hasReal = true;
        }
    }
    $hasName = false;
    foreach (flow_test_lead_list($lead, 'name', 'names') as $name) {
        if ($name !== '') {
            $hasName = true;
            break;
        }
    }
    ksort($domains);

    return [
        'domains' => array_keys($domains),
        'has_real_email' => $hasReal,
        'is_test' => !empty($lead['is_test']),
        'has_name' => $hasName,
    ];
}

/** @return array{count:int,reasons:array<string,array{count:int,ids:list<string>,hits:list<array{id:string,domains:list<string>,has_real_email:bool,is_test:bool,has_name:bool}>}>} */
function flow_test_lead_audit_empty(): array
{
    return ['count' => 0, 'reasons' => []];
}

/**
 * @param array{count:int,reasons:array<string,array{count:int,ids:list<string>,hits:list<array{id:string,domains:list<string>,has_real_email:bool,is_test:bool,has_name:bool}>}>} $bucket
 * @param array{test?:bool,reason?:string} $match
 * @param array<string, mixed> $lead
 */
function flow_test_lead_audit_hit(array &$bucket, array $match, string $id, array $lead = []): void
{
    if ($id === '' || empty($match['test'])) {
        return;
    }
    $reason = trim((string) ($match['reason'] ?? ''));
    if ($reason === '') {
        $reason = 'test';
    }
    $bucket['count']++;
    if (!isset($bucket['reasons'][$reason])) {
        $bucket['reasons'][$reason] = ['count' => 0, 'ids' => [], 'hits' => []];
    }
    $public = flow_test_lead_audit_public($lead);
    $bucket['reasons'][$reason]['count']++;
    $bucket['reasons'][$reason]['ids'][] = $id;
    $bucket['reasons'][$reason]['hits'][] = [
        'id' => $id,
        'domains' => $public['domains'],
        'has_real_email' => $public['has_real_email'],
        'is_test' => $public['is_test'],
        'has_name' => $public['has_name'],
    ];
}

/**
 * Läser kontakter, ordrar, påminnelser och bokningar. Skriver inget.
 *
 * @return array{ok:bool,tables:array<string,array{strict:array{count:int,reasons:array<string,array{count:int,ids:list<string>,hits:list<array{id:string,domains:list<string>,has_real_email:bool,is_test:bool,has_name:bool}>}>},broad:array{count:int,reasons:array<string,array{count:int,ids:list<string>,hits:list<array{id:string,domains:list<string>,has_real_email:bool,is_test:bool,has_name:bool}>}>}}>}
 */
function flow_test_lead_audit(): array
{
    $tables = [
        'contacts' => ['strict' => flow_test_lead_audit_empty(), 'broad' => flow_test_lead_audit_empty()],
        'purchases' => ['strict' => flow_test_lead_audit_empty(), 'broad' => flow_test_lead_audit_empty()],
        'reminders' => ['strict' => flow_test_lead_audit_empty(), 'broad' => flow_test_lead_audit_empty()],
        'bookings' => ['strict' => flow_test_lead_audit_empty(), 'broad' => flow_test_lead_audit_empty()],
    ];
    $scan = static function (string $table, string $id, array $row) use (&$tables): void {
        if ($id === '' || !isset($tables[$table])) {
            return;
        }
        $lead = flow_test_lead_audit_lead($row);
        flow_test_lead_audit_hit($tables[$table]['strict'], flow_test_lead_strict($lead), $id, $lead);
        flow_test_lead_audit_hit($tables[$table]['broad'], flow_test_lead_match($lead), $id, $lead);
    };
    if (function_exists('flow_kontakter_load')) {
        foreach (flow_kontakter_load() as $id => $row) {
            if (is_array($row)) {
                $scan('contacts', (string) ($row['id'] ?? $id), $row);
            }
        }
    }
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['reminder_id'] ?? $row['id'] ?? ''));
            $scan('purchases', $id, $row);
        }
    }
    $store = function_exists('flow_store') ? flow_store() : null;
    if ($store instanceof FlowStore) {
        foreach ($store->listReminders(true) as $row) {
            if (is_array($row)) {
                $scan('reminders', (string) ($row['id'] ?? ''), $row);
            }
        }
        foreach ($store->listAllBookings() as $row) {
            if (is_array($row)) {
                $scan('bookings', (string) ($row['id'] ?? ''), $row);
            }
        }
    }
    foreach ($tables as &$table) {
        foreach (['strict', 'broad'] as $side) {
            ksort($table[$side]['reasons']);
            foreach ($table[$side]['reasons'] as &$reason) {
                $reason['ids'] = array_values(array_unique($reason['ids']));
                sort($reason['ids'], SORT_STRING);
                $byId = [];
                foreach ($reason['hits'] ?? [] as $hit) {
                    if (!is_array($hit)) {
                        continue;
                    }
                    $hid = (string) ($hit['id'] ?? '');
                    if ($hid !== '') {
                        $byId[$hid] = $hit;
                    }
                }
                ksort($byId, SORT_STRING);
                $reason['hits'] = array_values($byId);
            }
            unset($reason);
        }
    }
    unset($table);

    return ['ok' => true, 'tables' => $tables];
}

function flow_test_lead_audit_authorized(): bool
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        return false;
    }
    if (function_exists('flow_inkorg_hook_authorized') && flow_inkorg_hook_authorized()) {
        return true;
    }
    $expected = function_exists('flow_config') ? trim((string) (flow_config()['incoming_webhook_token'] ?? '')) : '';

    return $expected !== '' && function_exists('flow_incoming_token_ok') && flow_incoming_token_ok($expected);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_test_lead_audit_dispatch(array $input): array
{
    unset($input);
    if (!flow_test_lead_audit_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_test_lead_audit();
    $result['status'] = 200;

    return $result;
}

function flow_mark_test_undo_path(): string
{
    $dir = function_exists('flow_inkorg_dir') ? flow_inkorg_dir() : sys_get_temp_dir();

    return $dir . '/mark_test_undo.json';
}

/** @return list<array<string, mixed>> */
function flow_mark_test_undo_load(): array
{
    $path = flow_mark_test_undo_path();
    if (!is_file($path)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($path), true);

    return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
}

/** @param list<array<string, mixed>> $rows */
function flow_mark_test_undo_store(array $rows): void
{
    $path = flow_mark_test_undo_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $rows = array_slice($rows, -20);
    file_put_contents($path, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/** @param array<string, mixed> $input @return list<string> */
function flow_mark_test_thread_ids(array $input): array
{
    $raw = $input['thread_ids'] ?? $input['threads'] ?? [];
    if (is_string($raw)) {
        $raw = preg_split('/\s*,\s*/', $raw) ?: [];
    }
    if (!is_array($raw)) {
        $raw = [];
    }
    $one = trim((string) ($input['thread_id'] ?? ''));
    if ($one !== '') {
        $raw[] = $one;
    }
    $out = [];
    foreach ($raw as $id) {
        if (!is_scalar($id)) {
            continue;
        }
        $id = trim((string) $id);
        if ($id === '' || isset($out[$id])) {
            continue;
        }
        $out[$id] = true;
        if (count($out) >= 50) {
            break;
        }
    }

    return array_keys($out);
}

/** @param array<string, mixed> $input @return list<int> */
function flow_mark_test_reminder_ids(array $input): array
{
    $raw = $input['reminder_ids'] ?? $input['reminders'] ?? [];
    if (is_string($raw)) {
        $raw = preg_split('/\s*,\s*/', $raw) ?: [];
    }
    if (!is_array($raw)) {
        $raw = [];
    }
    if (isset($input['reminder_id']) && is_scalar($input['reminder_id'])) {
        $raw[] = $input['reminder_id'];
    }
    $out = [];
    foreach ($raw as $id) {
        if (!is_scalar($id)) {
            continue;
        }
        $id = (int) $id;
        if ($id <= 0 || isset($out[$id])) {
            continue;
        }
        $out[$id] = true;
        if (count($out) >= 50) {
            break;
        }
    }

    return array_map('intval', array_keys($out));
}

/** @return list<array<string, mixed>> */
function flow_mark_test_reminders_for(array $threadIds, array $reminderIds): array
{
    $wantThread = array_fill_keys($threadIds, true);
    $wantId = array_fill_keys($reminderIds, true);
    if ($wantThread === [] && $wantId === []) {
        return [];
    }
    $rows = [];
    if (function_exists('flow_reminders_every') && function_exists('flow_store')) {
        try {
            $rows = flow_reminders_every(flow_store());
        } catch (Throwable) {
            $rows = [];
        }
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        $tid = trim((string) ($row['thread_id'] ?? ''));
        if ($id > 0 && (isset($wantId[$id]) || ($tid !== '' && isset($wantThread[$tid])))) {
            $out[$id] = $row;
        }
    }

    return array_values($out);
}

/**
 * inbox.mark_test. dry=1 är standard. Sätter is_test på ärenden och taggen test
 * på kopplade påminnelser. dry=0 kräver confirm=CONFIRM. Sparar ångring.
 * Raderar inget och skickar inget.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inbox_mark_test(array $input): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($input) : true;
    $base = [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'sent' => 0,
        'deleted' => 0,
        'would_send' => false,
    ];
    if (!empty($input['undo'])) {
        return flow_inbox_mark_test_undo($input, $dry) + ['would_send' => false];
    }
    $threadIds = flow_mark_test_thread_ids($input);
    $reminderIds = flow_mark_test_reminder_ids($input);
    if ($threadIds === [] && $reminderIds === []) {
        return ['ok' => false, 'error' => 'thread_ids eller reminder_ids krävs', 'dry' => $dry ? 1 : 0, 'sent' => 0, 'deleted' => 0, 'would_send' => false];
    }
    if (!$dry && (string) ($input['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'error' => 'dry=0 kräver confirm=CONFIRM', 'dry' => 1, 'sent' => 0, 'deleted' => 0, 'would_send' => false, 'written' => 0];
    }
    $threads = [];
    $missingThreads = [];
    foreach ($threadIds as $tid) {
        $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];
        $known = is_array($meta) && trim((string) ($meta['created_at'] ?? '')) !== '';
        if (!$known && function_exists('flow_inkorg_messages')) {
            foreach (flow_inkorg_messages() as $message) {
                if (is_array($message) && (string) ($message['thread_id'] ?? '') === $tid) {
                    $known = true;
                    break;
                }
            }
        }
        if (!$known) {
            $missingThreads[] = $tid;
            continue;
        }
        $tags = array_map('strval', (array) ($meta['tags'] ?? []));
        $threads[] = [
            'id' => $tid,
            'is_test' => !empty($meta['is_test']) || !empty($meta['test_lead']) || in_array('test', $tags, true),
            'would_set' => true,
        ];
    }
    $reminderRows = flow_mark_test_reminders_for(array_column($threads, 'id'), $reminderIds);
    $foundReminder = [];
    $reminders = [];
    foreach ($reminderRows as $row) {
        $id = (int) ($row['id'] ?? 0);
        $foundReminder[$id] = true;
        $tags = function_exists('flow_parse_tags') ? flow_parse_tags($row['tags'] ?? []) : [];
        $reminders[] = [
            'id' => $id,
            'thread_id' => trim((string) ($row['thread_id'] ?? '')),
            'has_test' => in_array('test', $tags, true),
            'would_tag' => 'test',
            'excluded' => true,
        ];
    }
    $missingReminders = [];
    foreach ($reminderIds as $id) {
        if (!isset($foundReminder[$id])) {
            $missingReminders[] = $id;
        }
    }
    if ($threads === [] && $reminders === []) {
        return $base + [
            'ok' => false,
            'error' => 'not_found',
            'threads' => [],
            'reminders' => [],
            'missing_threads' => $missingThreads,
            'missing_reminders' => $missingReminders,
            'written' => 0,
        ];
    }
    if ($dry) {
        return $base + [
            'threads' => $threads,
            'reminders' => $reminders,
            'missing_threads' => $missingThreads,
            'missing_reminders' => $missingReminders,
            'written' => 0,
        ];
    }
    $undoThreads = [];
    $undoMessages = [];
    foreach ($threads as $one) {
        $tid = (string) $one['id'];
        $meta = flow_inkorg_thread_meta($tid);
        $undoThreads[$tid] = [
            'is_test' => !empty($meta['is_test']),
            'test_lead' => !empty($meta['test_lead']),
            'tags' => array_values(array_map('strval', (array) ($meta['tags'] ?? []))),
        ];
        if (function_exists('flow_inkorg_thread_write')) {
            flow_inkorg_thread_write($tid, static function (array $t): array {
                $tags = array_map('strval', (array) ($t['tags'] ?? []));
                if (!in_array('test', $tags, true)) {
                    $tags[] = 'test';
                }
                $t['tags'] = array_values($tags);
                $t['test_lead'] = true;
                $t['is_test'] = true;
                $t['updated_at'] = date('c');

                return $t;
            });
        }
        if (function_exists('flow_inkorg_messages') && function_exists('flow_inkorg_update')) {
            foreach (flow_inkorg_messages() as $message) {
                if (!is_array($message) || (string) ($message['thread_id'] ?? '') !== $tid) {
                    continue;
                }
                $mid = (string) ($message['id'] ?? '');
                if ($mid === '') {
                    continue;
                }
                $labels = (array) ($message['labels'] ?? []);
                $undoMessages[$mid] = [
                    'thread_id' => $tid,
                    'test' => !empty($message['test']),
                    'is_test' => !empty($message['is_test']),
                    'flag_reason' => (string) ($message['flag_reason'] ?? ''),
                    'labels_is_test' => !empty($labels['is_test']),
                    'test_reason' => (string) ($labels['test_reason'] ?? ''),
                    'add_tags' => array_values(array_map('strval', (array) ($labels['add_tags'] ?? []))),
                ];
                flow_inkorg_update($mid, static function (array $m): array {
                    $m['test'] = true;
                    $m['is_test'] = true;
                    if (trim((string) ($m['flag_reason'] ?? '')) === '') {
                        $m['flag_reason'] = 'mark_test';
                    }
                    $labels = (array) ($m['labels'] ?? []);
                    $labels['is_test'] = true;
                    if (trim((string) ($labels['test_reason'] ?? '')) === '') {
                        $labels['test_reason'] = 'mark_test';
                    }
                    $tags = array_map('strval', (array) ($labels['add_tags'] ?? []));
                    if (!in_array('test', $tags, true)) {
                        $tags[] = 'test';
                    }
                    $labels['add_tags'] = array_values($tags);
                    $m['labels'] = $labels;

                    return $m;
                });
            }
        }
    }
    $undoReminders = [];
    foreach ($reminders as $one) {
        $id = (int) $one['id'];
        $row = null;
        foreach ($reminderRows as $candidate) {
            if ((int) ($candidate['id'] ?? 0) === $id) {
                $row = $candidate;
                break;
            }
        }
        if (!is_array($row) || !function_exists('flow_store')) {
            continue;
        }
        $tags = function_exists('flow_parse_tags') ? flow_parse_tags($row['tags'] ?? []) : [];
        $undoReminders[(string) $id] = ['tags' => $tags];
        if (!in_array('test', $tags, true)) {
            $tags[] = 'test';
        }
        try {
            flow_store()->saveReminder($id, ['tags' => array_values($tags), 'updated_at' => function_exists('flow_now') ? flow_now() : date('c')]);
        } catch (Throwable) {
        }
    }
    $batch = bin2hex(random_bytes(16));
    $stored = flow_mark_test_undo_load();
    $stored[] = [
        'batch' => $batch,
        'at' => date('c'),
        'threads' => $undoThreads,
        'messages' => $undoMessages,
        'reminders' => $undoReminders,
    ];
    flow_mark_test_undo_store($stored);

    return $base + [
        'batch' => $batch,
        'threads' => $threads,
        'reminders' => $reminders,
        'missing_threads' => $missingThreads,
        'missing_reminders' => $missingReminders,
        'written' => count($threads) + count($undoReminders),
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inbox_mark_test_undo(array $input, bool $dry): array
{
    $batch = trim((string) ($input['batch'] ?? ''));
    $base = ['ok' => true, 'dry' => $dry ? 1 : 0, 'sent' => 0, 'deleted' => 0, 'undo' => 1];
    if ($batch === '') {
        return ['ok' => false, 'error' => 'batch krävs', 'dry' => $dry ? 1 : 0, 'sent' => 0, 'deleted' => 0];
    }
    $found = null;
    foreach (flow_mark_test_undo_load() as $row) {
        if ((string) ($row['batch'] ?? '') === $batch) {
            $found = $row;
        }
    }
    if (!is_array($found)) {
        return ['ok' => false, 'error' => 'not_found', 'dry' => $dry ? 1 : 0, 'sent' => 0, 'deleted' => 0, 'batch' => $batch];
    }
    $threadIds = array_keys((array) ($found['threads'] ?? []));
    $reminderIds = array_map('intval', array_keys((array) ($found['reminders'] ?? [])));
    if ($dry) {
        return $base + ['batch' => $batch, 'threads' => $threadIds, 'reminders' => $reminderIds, 'written' => 0];
    }
    if ((string) ($input['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'error' => 'dry=0 kräver confirm=CONFIRM', 'dry' => 1, 'sent' => 0, 'deleted' => 0, 'batch' => $batch, 'written' => 0];
    }
    foreach ((array) ($found['threads'] ?? []) as $tid => $before) {
        if (!is_array($before) || !function_exists('flow_inkorg_thread_write')) {
            continue;
        }
        $tid = (string) $tid;
        flow_inkorg_thread_write($tid, static function (array $t) use ($before): array {
            $t['tags'] = array_values(array_map('strval', (array) ($before['tags'] ?? [])));
            if (!empty($before['test_lead'])) {
                $t['test_lead'] = true;
            } else {
                unset($t['test_lead']);
            }
            if (!empty($before['is_test'])) {
                $t['is_test'] = true;
            } else {
                unset($t['is_test']);
            }
            $t['updated_at'] = date('c');

            return $t;
        });
    }
    foreach ((array) ($found['messages'] ?? []) as $mid => $before) {
        if (!is_array($before) || !function_exists('flow_inkorg_update')) {
            continue;
        }
        flow_inkorg_update((string) $mid, static function (array $m) use ($before): array {
            if (!empty($before['test'])) {
                $m['test'] = true;
            } else {
                unset($m['test']);
            }
            if (!empty($before['is_test'])) {
                $m['is_test'] = true;
            } else {
                unset($m['is_test']);
            }
            $flag = (string) ($before['flag_reason'] ?? '');
            if ($flag !== '') {
                $m['flag_reason'] = $flag;
            } else {
                unset($m['flag_reason']);
            }
            $labels = (array) ($m['labels'] ?? []);
            if (!empty($before['labels_is_test'])) {
                $labels['is_test'] = true;
            } else {
                unset($labels['is_test']);
            }
            $reason = (string) ($before['test_reason'] ?? '');
            if ($reason !== '') {
                $labels['test_reason'] = $reason;
            } else {
                unset($labels['test_reason']);
            }
            $labels['add_tags'] = array_values(array_map('strval', (array) ($before['add_tags'] ?? [])));
            $m['labels'] = $labels;

            return $m;
        });
    }
    foreach ((array) ($found['reminders'] ?? []) as $id => $before) {
        if (!is_array($before) || !function_exists('flow_store')) {
            continue;
        }
        try {
            flow_store()->saveReminder((int) $id, [
                'tags' => array_values(array_map('strval', (array) ($before['tags'] ?? []))),
                'updated_at' => function_exists('flow_now') ? flow_now() : date('c'),
            ]);
        } catch (Throwable) {
        }
    }

    return $base + [
        'batch' => $batch,
        'threads' => $threadIds,
        'reminders' => $reminderIds,
        'written' => count($threadIds) + count($reminderIds),
    ];
}
