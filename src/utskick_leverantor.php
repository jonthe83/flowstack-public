<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';
require_once __DIR__ . '/utskick_provider_meta.php';
require_once __DIR__ . '/mail_transport/secrets.php';

/**
 * @param array<string, mixed> $post
 */
function flow_utskick_provider_action(array $post): string
{
    if (!function_exists('flow_is_admin') || !flow_is_admin()) {
        return 'Utskick. Bara admin.';
    }
    $op = strtolower(trim((string) ($post['op'] ?? 'save')));
    $provider = strtolower(trim((string) ($post['provider'] ?? '')));
    if ($op === 'test') {
        return flow_utskick_provider_test_mail();
    }
    // Utskick går alltid via Amazon SES. Ingen annan leverantör kan väljas eller sparas.
    if ($op !== 'dns' && $provider !== 'ses') {
        return 'Utskick. Utskick går alltid via Amazon SES.';
    }
    if ($op === 'dns') {
        if (!function_exists('flow_utskick_dns_check')) {
            require_once __DIR__ . '/utskick_dns.php';
        }
        flow_utskick_dns_check(true);

        return 'Utskick. DNS kontrollerad.';
    }
    if (!in_array($provider, flow_utskick_provider_ids(), true)) {
        return 'Utskick. Okänd leverantör.';
    }
    // Leverantörsnycklarna ligger i kund 1:s krypterade fil. Egna nycklar per kund stöds inte än.
    if ($op !== 'choose' && flow_tenant_param() !== 1) {
        return 'Utskick. Egna leverantörsnycklar per kund stöds inte än.';
    }
    if ($op === 'clear') {
        $field = (string) ($post['field'] ?? '');
        if (!flow_utskick_secret_put($provider, $field, '')) {
            return flow_utskick_secret() === '' ? 'Utskick. Hemlighet saknas.' : 'Utskick. Nyckeln kunde inte tas bort.';
        }

        return 'Utskick. Nyckel borttagen.';
    }
    if ($op === 'webhook') {
        return flow_utskick_provider_webhook($provider);
    }
    if ($op === 'choose') {
        return 'Utskick. Utskick går alltid via Amazon SES.';
    }

    return flow_utskick_provider_save($provider, $post);
}

function flow_utskick_provider_webhook(string $provider): string
{
    $field = match ($provider) {
        'postmark', 'sendora' => 'webhook_secret',
        'mailjet' => 'webhook_password',
        default => '',
    };
    if ($field === '') {
        return 'Utskick. Den här leverantören har ingen webhook-hemlighet.';
    }
    $secret = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    if (!flow_utskick_secret_put($provider, $field, $secret)) {
        return 'Utskick. Hemlighet saknas.';
    }
    if ($provider === 'mailjet' && flow_utskick_secret_get('mailjet', 'webhook_user') === '') {
        flow_utskick_secret_put('mailjet', 'webhook_user', 'mailjet');
    }

    return 'Utskick. Webhook-hemlighet skapad.';
}

/** @param array<string, mixed> $post */
function flow_utskick_provider_save(string $provider, array $post): string
{
    $settings = [
        'dkim_selector' => 'utskick_dkim_selector',
        'ses_region' => 'utskick_ses_region',
        'ses_config_set' => 'utskick_ses_config_set',
        'ses_per_sec' => 'utskick_ses_per_sec',
        'postmark_per_sec' => 'utskick_postmark_per_sec',
        'sendora_per_sec' => 'utskick_sendora_per_sec',
        'sendora_stream' => 'utskick_sendora_stream',
        'sendora_kind' => 'utskick_sendora_kind',
        'sendora_spf' => 'utskick_sendora_spf',
        'mailjet_per_sec' => 'utskick_mailjet_per_sec',
        'smtp_host' => 'utskick_smtp_host',
        'smtp_port' => 'utskick_smtp_port',
        'smtp_mode' => 'utskick_smtp_mode',
        'smtp_user' => 'utskick_smtp_user',
        'smtp_auth' => 'utskick_smtp_auth',
        'smtp_per_sec' => 'utskick_smtp_per_sec',
        'smtp_spf' => 'utskick_smtp_spf',
    ];
    $clean = [];
    foreach ($settings as $input => $key) {
        if (!array_key_exists($input, $post)) {
            continue;
        }
        $value = flow_utskick_provider_setting_value($input, (string) $post[$input]);
        if ($value === null) {
            return 'Utskick. Ett fält har fel form.';
        }
        $clean[$key] = $value;
    }
    flow_utskick_put_setting('utskick_transport', 'ses');
    foreach ($clean as $key => $value) {
        flow_utskick_put_setting($key, $value);
    }
    $fields = flow_utskick_secret_fields()[$provider] ?? [];
    foreach ($fields as $field) {
        $raw = $post['secret_' . $field] ?? null;
        if (!is_string($raw)) {
            continue;
        }
        $raw = trim($raw);
        if ($raw === '') {
            continue;
        }
        if (!flow_utskick_secret_put($provider, $field, $raw)) {
            return 'Utskick. Hemlighet saknas.';
        }
    }

    return 'Utskick. Leverantör sparad.';
}

function flow_utskick_provider_setting_value(string $input, string $value): ?string
{
    $value = trim(str_replace(["\r", "\n", "\0"], '', $value));
    if ($input === 'ses_region') {
        if ($value === '') {
            return '';
        }

        return preg_match('/^[a-z]{2}-[a-z]+-\d+$/', strtolower($value)) === 1 ? strtolower($value) : null;
    }
    if ($input === 'smtp_mode') {
        $value = strtolower($value);

        return $value === 'ssl' || $value === 'starttls' ? $value : null;
    }
    if ($input === 'smtp_auth') {
        $value = strtolower($value);

        return $value === 'login' || $value === 'plain' ? $value : null;
    }
    if ($input === 'sendora_kind') {
        $value = strtolower($value);

        return $value === 'broadcast' || $value === 'transactional' ? $value : null;
    }
    if (str_ends_with($input, '_per_sec') || $input === 'smtp_port') {
        if ($value === '' || preg_match('/^\d{1,6}$/', $value) !== 1) {
            return null;
        }

        return $value;
    }
    if ($input === 'dkim_selector' || $input === 'ses_config_set' || $input === 'sendora_stream') {
        if ($value === '') {
            return '';
        }

        return preg_match('/^[A-Za-z0-9._-]{1,80}$/', $value) === 1 ? $value : null;
    }
    if ($input === 'sendora_spf' || $input === 'smtp_spf') {
        $value = strtolower((string) preg_replace('/^include:/', '', $value));
        if ($value === '') {
            return '';
        }

        return preg_match('/^[a-z0-9.-]{1,253}$/', $value) === 1 ? $value : null;
    }
    if ($input === 'smtp_host') {
        $value = strtolower($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^[a-z0-9.-]{1,253}$/', $value) !== 1 || $value === 'app.example.com' || str_ends_with($value, '.app.example.com')) {
            return null;
        }

        return $value;
    }
    if ($input === 'smtp_user') {
        if ($value === '') {
            return '';
        }

        return preg_match('/^[A-Za-z0-9._@+-]{1,120}$/', $value) === 1 ? $value : null;
    }

    return null;
}

function flow_utskick_provider_test_mail(): string
{
    $stopFlash = flow_utskick_test_stop_flash();
    if ($stopFlash !== '') {
        return $stopFlash;
    }
    $to = flow_utskick_test_default();
    if ($to === '') {
        return 'Utskick. Ingen testmottagare finns för det här kontot. Inget skickades.';
    }
    if (!flow_utskick_is_test_recipient($to)) {
        return 'Utskick. Testsändning stoppades.';
    }
    if (!flow_utskick_ses_configured()) {
        return flow_utskick_ses_missing_text();
    }
    require_once __DIR__ . '/mail_transport/factory.php';
    $mail = flow_ext_mail_part('utskick_test_mail');
    $mail = is_array($mail) ? $mail : ['subject' => 'Test', 'html' => '<p>Det här är ett test.</p>', 'text' => 'Det här är ett test.'];
    try {
        $transport = flow_mail_transport();
        $message = new FlowMailMessage(
            $to,
            'Jonathan',
            flow_utskick_from_email(),
            flow_utskick_from_name(),
            flow_utskick_from_email(),
            (string) $mail['subject'],
            (string) $mail['html'],
            (string) $mail['text'],
            [],
            ['campaign_id' => '0', 'recipient_id' => '0'],
            'test',
            'broadcast'
        );
        $result = $transport->send($message);
    } catch (Throwable) {
        return 'Utskick. Testsändning stoppades.';
    }
    if ($result->ok) {
        return 'Utskick. Testmail skickat.';
    }
    if ($result->error === 'nyckel_saknas') {
        return 'Utskick. Nyckel saknas.';
    }

    return 'Utskick. Testsändning stoppades.';
}

function flow_utskick_leverantor_html(): string
{
    if (!function_exists('flow_is_admin') || !flow_is_admin()) {
        return '<section class="utsk-panel" data-view="leverantor"><h2 class="notis-section">Leverantör</h2><p class="notis-lead">Bara admin.</p></section>';
    }
    $current = 'ses'; // Utskick går alltid via Amazon SES.
    $self = flow_nyhetsbrev_href_page(['vy' => 'leverantor']);
    $domain = function_exists('flow_utskick_sender_domain') ? flow_utskick_sender_domain() : 'example.test';
    if (!function_exists('flow_utskick_sender_domain')) {
        require_once __DIR__ . '/utskick_dns.php';
        $domain = flow_utskick_sender_domain();
    }
    $bounce = trim(flow_utskick_setting('utskick_bounce_domain', ''));
    if ($bounce === '') {
        $bounce = 'bounce.' . $domain;
    }
    $expected = flow_utskick_provider_expected($current, $domain, $bounce);
    $cached = function_exists('flow_utskick_dns_cache_read') ? flow_utskick_dns_cache_read() : null;
    if (!function_exists('flow_utskick_dns_cache_read')) {
        require_once __DIR__ . '/utskick_dns.php';
        $cached = flow_utskick_dns_cache_read();
    }
    ob_start();
    ?>
<section class="utsk-panel" data-view="leverantor">
    <h2 class="notis-section">Leverantör</h2>
    <p class="notis-lead"><?= e(flow_utskick_provider_note($current)) ?></p>
    <p class="notis-lead">Utskick går alltid via Amazon SES. Ingen annan leverantör kan väljas.</p>
    <?php if (!flow_utskick_ses_configured()): ?>
        <p class="utsk-bad" data-ses-missing="1" style="color:#b00020"><?= e(flow_utskick_ses_missing_text()) ?></p>
    <?php endif; ?>
</section>
<section class="utsk-panel" data-provider="<?= e($current) ?>">
    <h2 class="notis-section"><?= e(flow_utskick_provider_label($current)) ?></h2>
    <form class="utsk-meta" method="post" action="<?= e($self) ?>">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="utskick.provider">
        <input type="hidden" name="op" value="save">
        <input type="hidden" name="provider" value="<?= e($current) ?>">
        <?php
        echo flow_utskick_leverantor_fields($current);
        ?>
        <button class="btn" type="submit">Spara uppgifter</button>
    </form>
    <p class="notis-lead">Webhook</p>
    <p class="utsk-url"><?= e(flow_utskick_public_base() . '/utskick/webhook.php?provider=ses') ?></p>
</section>
<section class="utsk-panel" data-view="testmail">
    <h2 class="notis-section">Testmail</h2>
    <?php $testTo = flow_utskick_test_default(); ?>
    <p class="notis-lead"><?= $testTo !== '' ? 'Knappen skickar bara till ' . e($testTo) . ', via Amazon SES.' : 'Ingen testmottagare finns för det här kontot, så inget testmail kan skickas.' ?></p>
    <form method="post" action="<?= e($self) ?>">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="utskick.provider">
        <input type="hidden" name="op" value="test">
        <button class="btn" type="submit"<?= $testTo === '' ? ' disabled' : '' ?>>Skicka testmail till <?= e($testTo) ?></button>
    </form>
</section>
<section class="utsk-panel" data-view="dns-expected">
    <h2 class="notis-section">Förväntade DNS-poster</h2>
    <ul class="utsk-dns">
        <?php foreach ($expected as $row): ?>
            <li>
                <strong><?= e($row['label']) ?></strong>
                <span><?= e($row['type']) ?> <?= e($row['host']) ?></span>
                <p><?= e($row['value']) ?></p>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if (is_array($cached)): ?>
        <h3 class="notis-section">Senaste kontrollen</h3>
        <p class="notis-lead">Den gäller leverantören som var vald när knappen trycktes.</p>
        <ul class="utsk-dns">
            <?php foreach ($cached as $row): ?>
                <li class="<?= !empty($row['ok']) ? 'is-ok' : 'is-bad' ?>">
                    <strong><?= e((string) $row['label']) ?></strong>
                    <span><?= !empty($row['ok']) ? 'Grön' : 'Röd' ?></span>
                    <p><?= e((string) $row['help']) ?></p>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <form method="post" action="<?= e($self) ?>">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="utskick.provider">
        <input type="hidden" name="op" value="dns">
        <input type="hidden" name="provider" value="<?= e($current) ?>">
        <button class="btn" type="submit">Kolla DNS</button>
    </form>
    <p class="notis-lead"><a class="utsk-dns-link" href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'leverans'])) ?>">Öppna leveranskontrollen</a></p>
</section>
    <?php
    return (string) ob_get_clean();
}

function flow_mailjet_webhook_user_display(): string
{
    if (!function_exists('flow_mailjet_webhook_user')) {
        $user = flow_utskick_secret_get('mailjet', 'webhook_user');

        return $user !== '' ? $user : 'mailjet';
    }

    return flow_mailjet_webhook_user();
}

function flow_utskick_leverantor_fields(string $provider): string
{
    $html = '';
    $hint = static function (string $field) use ($provider): string {
        $text = flow_utskick_secret_hint($provider, $field);

        return $text !== '' ? $text : 'Inte sparad';
    };
    $secret = static function (string $field, string $label) use ($provider, $hint): string {
        return '<label>' . e($label)
            . '<input type="password" name="secret_' . e($field) . '" value="" maxlength="400" autocomplete="new-password" placeholder="Lämna tomt för att behålla"></label>'
            . '<p class="utsk-key" data-secret-hint="' . e($field) . '">' . e($hint($field)) . '</p>';
    };
    $setting = static function (string $key, string $default = ''): string {
        return e(flow_utskick_setting($key, $default));
    };
    if ($provider === 'postmark') {
        $html .= $secret('server_token', 'Server token');
        $html .= '<label>Brev per sekund <input name="postmark_per_sec" inputmode="numeric" value="' . $setting('utskick_postmark_per_sec', '20') . '"></label>';
        $html .= '<label>DKIM-selektor <input name="dkim_selector" value="' . $setting('utskick_dkim_selector', 'selector1') . '"></label>';
    } elseif ($provider === 'ses') {
        $html .= $secret('access_key_id', 'Access key');
        $html .= $secret('secret_access_key', 'Hemlig nyckel');
        $html .= $secret('session_token', 'Session token, valfri');
        $html .= '<label>Region <input name="ses_region" value="' . $setting('utskick_ses_region', 'eu-north-1') . '"></label>';
        $html .= '<label>Configuration set <input name="ses_config_set" value="' . $setting('utskick_ses_config_set', '') . '"></label>';
        $html .= '<label>Brev per sekund <input name="ses_per_sec" inputmode="numeric" value="' . $setting('utskick_ses_per_sec', '10') . '"></label>';
        $html .= '<label>DKIM-token <input name="dkim_selector" value="' . $setting('utskick_dkim_selector', '') . '"></label>';
    } elseif ($provider === 'sendora') {
        $html .= $secret('api_token', 'API-token');
        $kind = flow_utskick_setting('utskick_sendora_kind', 'transactional');
        $html .= '<label>Typ <select name="sendora_kind"><option value="transactional"' . ($kind === 'broadcast' ? '' : ' selected') . '>Transaktion</option><option value="broadcast"' . ($kind === 'broadcast' ? ' selected' : '') . '>Utskick</option></select></label>';
        $html .= '<label>Ström <input name="sendora_stream" value="' . $setting('utskick_sendora_stream', '') . '"></label>';
        $html .= '<label>SPF-include <input name="sendora_spf" value="' . $setting('utskick_sendora_spf', '') . '"></label>';
        $html .= '<label>Brev per sekund <input name="sendora_per_sec" inputmode="numeric" value="' . $setting('utskick_sendora_per_sec', $kind === 'broadcast' ? '10' : '5') . '"></label>';
        $html .= '<label>DKIM-selektor <input name="dkim_selector" value="' . $setting('utskick_dkim_selector', '') . '"></label>';
    } elseif ($provider === 'mailjet') {
        $html .= $secret('api_key', 'API-nyckel');
        $html .= $secret('secret_key', 'Hemlig nyckel');
        $html .= $secret('webhook_user', 'Webhook-användare');
        $html .= '<label>Brev per sekund <input name="mailjet_per_sec" inputmode="numeric" value="' . $setting('utskick_mailjet_per_sec', '10') . '"></label>';
        $html .= '<label>DKIM-selektor <input name="dkim_selector" value="' . $setting('utskick_dkim_selector', 'mailjet') . '"></label>';
    } elseif ($provider === 'smtp') {
        $html .= '<label>Värd <input name="smtp_host" value="' . $setting('utskick_smtp_host', '') . '"></label>';
        $html .= '<label>Port <input name="smtp_port" inputmode="numeric" value="' . $setting('utskick_smtp_port', '587') . '"></label>';
        $mode = flow_utskick_setting('utskick_smtp_mode', 'starttls');
        $html .= '<label>Läge <select name="smtp_mode"><option value="starttls"' . ($mode === 'ssl' ? '' : ' selected') . '>STARTTLS</option><option value="ssl"' . ($mode === 'ssl' ? ' selected' : '') . '>SSL</option></select></label>';
        $auth = flow_utskick_setting('utskick_smtp_auth', 'plain');
        $html .= '<label>Inloggning <select name="smtp_auth"><option value="plain"' . ($auth === 'login' ? '' : ' selected') . '>AUTH PLAIN</option><option value="login"' . ($auth === 'login' ? ' selected' : '') . '>AUTH LOGIN</option></select></label>';
        $html .= '<label>Användare <input name="smtp_user" value="' . $setting('utskick_smtp_user', '') . '" autocomplete="off"></label>';
        $html .= $secret('password', 'Lösenord');
        $html .= '<label>SPF-include <input name="smtp_spf" value="' . $setting('utskick_smtp_spf', '') . '"></label>';
        $html .= '<label>Brev per sekund <input name="smtp_per_sec" inputmode="numeric" value="' . $setting('utskick_smtp_per_sec', '2') . '"></label>';
    } else {
        $html .= '<p class="notis-lead">Graph använder den befintliga Microsoft-kopplingen. Takten är 20 per minut och 8 000 per dygn.</p>';
    }

    return $html;
}
