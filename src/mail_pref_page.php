<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/mail_pref.php';
require_once __DIR__ . '/system_mail.php';
require_once __DIR__ . '/utskick_events.php';
require_once __DIR__ . '/powered_by.php';

/**
 * Publik inställningssida. Token är HMAC över adressen. Ingen inloggning.
 *
 * @return array{company:string,name:string}
 */
function flow_mail_pref_brand(string $email, string $hint): array
{
    $companies = flow_system_mail_company_ids();
    if (!in_array($hint, $companies, true)) {
        $hint = '';
    }
    if ($hint === '' && function_exists('flow_store')) {
        try {
            if (!function_exists('flow_contacts_repo')) {
                require_once __DIR__ . '/contacts/ContactRepository.php';
            }
            $pdo = flow_store()->pdo();
            $found = flow_contacts_repo($pdo)->selectColumn('contacts', 'company', 'owner_email = ?', [$email], 'LIMIT 1');
            $company = (string) ($found[0] ?? '');
            if (in_array($company, $companies, true)) {
                $hint = $company;
            }
        } catch (Throwable) {
            $hint = '';
        }
    }
    if ($hint !== '') {
        return ['company' => $hint, 'name' => flow_mail_pref_company_name($hint)];
    }

    return ['company' => '', 'name' => implode(' och ', array_map('flow_mail_pref_company_name', $companies))];
}

function flow_mail_pref_company_name(string $company): string
{
    return flow_system_mail_identity($company)['name'];
}

/**
 * @param array{purpose:string,campaign_id:int,recipient_id:int,email:string,extra:string,exp:int} $opened
 * @return array{company:string,category:int}
 */
function flow_mail_pref_token_extra(array $opened): array
{
    $extra = (string) ($opened['extra'] ?? '');
    $company = '';
    $category = 2;
    if (str_contains($extra, '|')) {
        [$company, $cat] = explode('|', $extra, 2);
        $category = (int) $cat;
    } elseif (in_array($extra, flow_system_mail_company_ids(), true)) {
        $company = $extra;
    } elseif ($extra === '2' || $extra === '3') {
        $category = (int) $extra;
    }
    if (!in_array($company, flow_system_mail_company_ids(), true)) {
        $company = '';
    }
    if ($category !== 2 && $category !== 3) {
        $category = 2;
    }

    return ['company' => $company, 'category' => $category];
}

function flow_mail_pref_opt_out_category(string $email, int $category): bool
{
    $row = flow_mail_pref_row($email);
    $news = is_array($row) && $row['opt_news'] === 1;
    $info = is_array($row) && $row['opt_info'] === 1;
    if ($category === 3) {
        $info = true;
    } else {
        $news = true;
    }

    return flow_mail_pref_save($email, $news, $info, 'page');
}

/**
 * @return array{code:int,headers:array<string,string>,body:string}
 */
function flow_mail_pref_public(string $method, string $token, array $post, string $rawBody): array
{
    if (!function_exists('flow_utskick_token_open')) {
        require_once __DIR__ . '/utskick_token.php';
    }
    $opened = flow_utskick_token_open($token);
    if ($opened === null || $opened['purpose'] !== 'pref' || $opened['email'] === '') {
        return flow_mail_pref_public_html(400, 'Länken är ogiltig', '', '', false, 'Länken är ogiltig.');
    }
    $email = flow_mail_pref_email($opened['email']);
    if ($email === '') {
        return flow_mail_pref_public_html(400, 'Länken är ogiltig', '', '', false, 'Länken är ogiltig.');
    }
    $extra = flow_mail_pref_token_extra($opened);
    $oneClick = trim($rawBody) === 'List-Unsubscribe=One-Click' || (($post['List-Unsubscribe'] ?? '') === 'One-Click');
    if (strtoupper($method) === 'POST' && $oneClick) {
        flow_mail_pref_opt_out_category($email, $extra['category']);
        // Avregistrering från mejlprogrammet ska synas i kampanjrapporten (som avreg-sidan gör).
        if ($opened['campaign_id'] > 0 && function_exists('flow_store')) {
            flow_utskick_event(flow_store()->pdo(), (int) $opened['campaign_id'], (int) $opened['recipient_id'], $email, 'unsubscribe', null, '', 'one-click');
        }

        return [
            'code' => 200,
            'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
            'body' => 'ok',
        ];
    }
    $slip = false;
    $notice = '';
    if (strtoupper($method) === 'POST' && (string) ($post['op'] ?? '') === 'slip') {
        flow_mail_pref_save($email, true, true, 'page');
        $slip = true;
    } elseif (strtoupper($method) === 'POST' && (string) ($post['op'] ?? '') === 'save') {
        $newsOut = (string) ($post['news'] ?? '1') !== '1';
        $infoOut = (string) ($post['info'] ?? '1') !== '1';
        flow_mail_pref_save($email, $newsOut, $infoOut, 'page');
        $notice = 'Sparat.';
    }
    $row = flow_mail_pref_row($email);
    $newsOn = !(is_array($row) && $row['opt_news'] === 1);
    $infoOn = !(is_array($row) && $row['opt_info'] === 1);
    $brand = flow_mail_pref_brand($email, $extra['company']);

    return flow_mail_pref_public_html(200, 'E-post från ' . $brand['name'], $email, $brand['name'], $slip, $notice, $newsOn, $infoOn);
}

/**
 * @return array{code:int,headers:array<string,string>,body:string}
 */
function flow_mail_pref_public_html(
    int $code,
    string $title,
    string $email,
    string $brand,
    bool $slip,
    string $notice,
    bool $newsOn = true,
    bool $infoOn = true
): array {
    $h = static function (string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $titleSafe = $h($title);
    $css = ':root{color-scheme:dark;--bg-page:#0D0D0F;--bg-subtle:#1C1C1E;--bg-glass:rgba(28,28,30,0.62);--bg-hero-glow:radial-gradient(ellipse 70% 50% at 50% 0%,rgba(10,132,255,0.28),transparent 60%);--text-primary:#F5F5F7;--text-secondary:#A1A1A6;--text-inverse:#FFFFFF;--brand:#0A84FF;--brand-hover:#409CFF;--border:rgba(255,255,255,0.12);--success:#30D158;--font:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;}'
        . 'html,body{margin:0;background:var(--bg-page);color:var(--text-primary);font-family:var(--font);font-size:16px;line-height:1.5;text-align:left;}'
        . 'main{max-width:1280px;margin:0 auto;padding:48px 24px 64px;}'
        . '.hero{background:var(--bg-hero-glow);padding:64px 0 32px;}'
        . '.card{background:var(--bg-glass);backdrop-filter:blur(20px);-webkit-backdrop-filter:blur(20px);border:1px solid var(--border);border-radius:6px;padding:24px;}'
        . '.card-text{background:var(--bg-subtle);color:var(--text-primary);border-radius:6px;padding:16px;}'
        . '.brand{margin:0 0 8px;font-weight:500;color:var(--text-secondary);}'
        . 'h1{margin:0 0 16px;font-size:32px;font-weight:600;letter-spacing:-0.02em;text-align:left;}'
        . 'h2{margin:0 0 8px;font-size:16px;font-weight:600;text-align:left;}'
        . 'p{margin:0 0 16px;}'
        . '.cat{border-top:1px solid var(--border);padding:16px 0;}'
        . '.state{font-weight:600;margin:0 0 8px;}'
        . '.lock{color:var(--text-primary);}'
        . 'label.choice{display:flex;align-items:center;gap:12px;min-height:44px;}'
        . 'button{font:inherit;cursor:pointer;}'
        . '.btn{min-height:44px;padding:12px 20px;border-radius:6px;font-weight:600;font-size:16px;}'
        . '.btn-primary{background:var(--brand);color:var(--text-inverse);border:0;}'
        . '.btn-primary:hover{background:var(--brand-hover);color:var(--text-inverse);}'
        . '.btn-secondary{background:var(--bg-glass);color:var(--text-primary);border:1px solid var(--border);}'
        . '.actions{display:flex;align-items:center;gap:16px;margin-top:24px;flex-wrap:wrap;}'
        . '.slip{min-height:44px;}'
        . '.notice{margin:0 0 16px;font-weight:600;color:var(--success);}'
        . '.fly{position:relative;min-height:96px;margin-top:16px;overflow:hidden;}'
        . '.bird{display:flex;align-items:center;gap:16px;width:max-content;max-width:100%;}'
        . '.bird svg{width:64px;height:48px;flex:0 0 auto;}'
        . '.bird p{margin:0;font-size:16px;font-weight:600;}'
        . '.is-free .bird{animation:flyoff 2.8s ease-in forwards;}'
        . '@keyframes flyoff{0%,28%{transform:translate(0,0);opacity:1}100%{transform:translate(70vw,-32vh) rotate(-8deg);opacity:0}}'
        . '.flow-powered{padding:0 16px 32px;text-align:center;font-size:12px;}'
        . '.flow-powered a{color:var(--text-secondary);text-decoration:none;}'
        . '.flow-powered a:hover,.flow-powered a:focus{text-decoration:underline;}'
        . '@media (prefers-reduced-motion:reduce){.is-free .bird{animation:none;opacity:1;transform:none}}'
        . '@media (max-width:768px){main{padding:24px 16px 48px}.hero{padding:32px 0 24px}.actions{align-items:stretch}.btn{width:100%;}}';
    $bird = '<svg viewBox="0 0 76 48" aria-hidden="true"><path fill="#0A84FF" d="M2 28c12-2 20-12 30-14 2 5 1 10-2 14-8 2-18 4-28 0z"/><path fill="#409CFF" d="M30 16c14-8 28-10 44-7-12 5-22 10-32 18-5-3-8-7-12-11z"/><circle cx="62" cy="12" r="1.6" fill="#F5F5F7"/></svg>';
    $fallbackBrand = implode(' och ', array_map('flow_mail_pref_company_name', flow_system_mail_company_ids()));
    $body = '<p class="brand">' . $h($brand !== '' ? $brand : $fallbackBrand) . '</p><h1 class="section-title">' . $titleSafe . '</h1>';
    if ($email === '') {
        $body .= '<p>' . $h($notice !== '' ? $notice : 'Länken är ogiltig.') . '</p>';
    } elseif ($slip) {
        $body .= '<div class="fly is-free"><div class="bird">' . $bird . '<p>Grattis, du är nu fri som en fågel</p></div></div>';
        $body .= '<p>Mötesbekräftelser och offerter skickas fortfarande. Nyhetsbrev och viktig information är av.</p>';
    } else {
        if ($notice !== '') {
            $body .= '<p class="notice">' . $h($notice) . '</p>';
        }
        $safeMail = $h($email);
        $body .= '<p>Inställningarna gäller <strong>' . $safeMail . '</strong>.</p>';
        $body .= '<section class="cat"><h2>Mötesbekräftelser och offerter</h2><p class="state">Du får</p><p class="lock">De här mejlen skickas alltid. Det går inte att välja bort.</p></section>';
        $body .= '<form method="post"><input type="hidden" name="op" value="save">';
        $body .= '<section class="cat"><h2>Nyhetsbrev</h2><p class="state">' . ($newsOn ? 'Du får' : 'Du får inte') . '</p>';
        $body .= '<label class="choice"><input type="radio" name="news" value="1"' . ($newsOn ? ' checked' : '') . '> Du får</label>';
        $body .= '<label class="choice"><input type="radio" name="news" value="0"' . ($newsOn ? '' : ' checked') . '> Du får inte</label></section>';
        $body .= '<section class="cat"><h2>Viktig information</h2><p class="lock">Till exempel ändring av garantivillkor eller pris.</p><p class="state">' . ($infoOn ? 'Du får' : 'Du får inte') . '</p>';
        $body .= '<label class="choice"><input type="radio" name="info" value="1"' . ($infoOn ? ' checked' : '') . '> Du får</label>';
        $body .= '<label class="choice"><input type="radio" name="info" value="0"' . ($infoOn ? '' : ' checked') . '> Du får inte</label></section>';
        $body .= '<div class="actions"><button class="btn btn-primary" type="submit">Spara</button></div></form>';
        $body .= '<form class="actions" method="post"><input type="hidden" name="op" value="slip"><button class="btn btn-secondary slip" type="submit">Slipp undan</button></form>';
    }
    $view = $email === '' ? 'ogiltig' : ($slip ? 'fri' : 'preferens');
    $html = '<!doctype html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . $titleSafe . '</title><style>' . $css . '</style></head><body><main class="hero"><article class="card"><div class="card-text" data-view="'
        . $view . '">' . $body . '</div></article></main>' . flow_powered_by_footer_html() . '</body></html>';

    return [
        'code' => $code,
        'headers' => ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'],
        'body' => $html,
    ];
}
