<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';
require_once __DIR__ . '/utskick_design.php';
require_once __DIR__ . '/utskick_sender.php';
require_once __DIR__ . '/utskick_token.php';
require_once __DIR__ . '/mail_transport/contract.php';

function flow_utskick_merge_name(string $first): string
{
    $first = trim($first);

    return $first !== '' ? $first : 'du';
}

function flow_utskick_merge_text(string $text, string $first): string
{
    return str_replace('{{fornamn}}', flow_utskick_merge_name($first), $text);
}

/**
 * @param list<array<string, mixed>> $blocks
 * @return list<string>
 */
function flow_utskick_button_links(array $blocks): array
{
    $links = [];
    foreach ($blocks as $block) {
        if ((string) ($block['kind'] ?? '') !== 'button') {
            continue;
        }
        $href = (string) ($block['href'] ?? '');
        if (preg_match('#^https://#i', $href) === 1 && preg_match('/[\s<>"\']/', $href) !== 1) {
            $links[] = $href;
        }
    }

    return $links;
}

function flow_utskick_pixel_gif(): string
{
    return "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";
}

/**
 * @param list<array<string, mixed>> $blocks
 * @param list<string> $clickUrls
 */
function flow_utskick_html(array $blocks, string $preheader, string $first, string $unsubUrl, array $clickUrls, string $postal, string $prefUrl = ''): string
{
    $name = flow_utskick_merge_name($first);
    $html = '<!doctype html><html><body style="margin:0;background:#f4f1ea;color:#1c1915;font-family:Georgia,serif;">';
    if ($preheader !== '') {
        $pre = htmlspecialchars(flow_utskick_merge_text($preheader, $name), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html .= '<div style="display:none;max-height:0;overflow:hidden;">' . $pre . '</div>';
    }
    $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">';
    $html .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#fff;padding:24px;">';
    $button = 0;
    foreach ($blocks as $block) {
        $kind = (string) ($block['kind'] ?? 'text');
        if ($kind === 'text') {
            $body = htmlspecialchars(flow_utskick_merge_text((string) ($block['body'] ?? ''), $name), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html .= '<tr><td style="padding:8px 0;font-size:16px;line-height:1.5;">' . nl2br($body) . '</td></tr>';
        } elseif ($kind === 'image') {
            $src = (string) ($block['href'] ?? '');
            $alt = htmlspecialchars((string) ($block['alt_text'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if (preg_match('#^https://#i', $src) === 1) {
                $html .= '<tr><td style="padding:8px 0;"><img alt="' . $alt . '" src="' . htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" style="max-width:100%;height:auto;"></td></tr>';
            }
        } elseif ($kind === 'button') {
            $label = htmlspecialchars(flow_utskick_merge_text((string) ($block['body'] ?? 'Läs mer'), $name), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $href = (string) ($block['href'] ?? '');
            // Samma kontroll som flow_utskick_button_links: ogiltig knapp räknas inte, så klicklänkarna hamnar rätt.
            if (preg_match('#^https://#i', $href) !== 1 || preg_match('/[\s<>"\']/', $href) === 1) {
                continue;
            }
            if (isset($clickUrls[$button]) && $clickUrls[$button] !== '') {
                $href = $clickUrls[$button];
            }
            $button++;
            if (preg_match('#^https://#i', $href) === 1) {
                $html .= '<tr><td style="padding:12px 0;"><a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" style="display:inline-block;min-height:44px;line-height:44px;padding:0 18px;background:#1f4d3a;color:#fff;text-decoration:none;border-radius:8px;">' . $label . '</a></td></tr>';
            }
        } else {
            $html .= '<tr><td style="padding:8px 0;"><hr style="border:0;border-top:1px solid #ddd;"></td></tr>';
        }
    }
    $postalSafe = htmlspecialchars($postal, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $unsubSafe = htmlspecialchars($unsubUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $prefSafe = htmlspecialchars($prefUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html .= '<tr><td style="padding-top:24px;font-size:13px;color:#5c564c;">' . $postalSafe . '<br>';
    if ($unsubUrl !== '') {
        $html .= '<a href="' . $unsubSafe . '">Avregistrera</a>';
    }
    if ($prefUrl !== '') {
        $html .= ($unsubUrl !== '' ? ' · ' : '') . '<a href="' . $prefSafe . '">E-postinställningar</a>';
    }
    $html .= '</td></tr></table></td></tr></table></body></html>';

    return $html;
}

/**
 * Vandringen över designen cachas per process (nyckel: hash av design_html, så samma design alltid ger samma resultat
 * oavsett kampanj). Cachen har https-länkarna som platshållare; klickomskrivningen görs per mottagare.
 *
 * @return array{html:string, links:list<string>}
 */
function flow_utskick_design_cached_walk(string $designHtml): array
{
    static $cache = [];
    static $nonce = '';
    if ($nonce === '') {
        $nonce = bin2hex(random_bytes(8));
    }
    $key = hash('sha256', $designHtml);
    if (!isset($cache[$key])) {
        $walk = flow_utskick_design_walk($designHtml, null, '@@' . $nonce . '_');
        if (!$walk['ok']) {
            throw new FlowUtskickDesignException('Designen kan inte renderas.', 'design_ogiltig');
        }
        if (count($cache) >= 4) {
            array_shift($cache);
        }
        $cache[$key] = ['html' => $walk['html'], 'links' => $walk['links'], 'ph' => '@@' . $nonce . '_'];
    }

    return $cache[$key];
}

/**
 * Brev som är designat i den visuella editorn (editor = 'design'). Designen (sanerad e-post-HTML) hamnar i en egen cell,
 * https-länkarna skrivs om till klicklänkarna i samma ordning som de frystes. Sidfot, postadress, avregistrering,
 * e-postinställningar och öppningspixel läggs alltid på här, utanför designen, och kan inte tas bort eller döljas av den.
 *
 * Kastar FlowUtskickDesignException (inget skickas) när designen är skadad, när antalet klicklänkar inte är lika med
 * antalet länkar i designen (eller de frysta URL:erna skiljer sig) eller när avregistreringslänken saknas.
 *
 * @param list<string> $clickUrls
 * @param ?list<string> $frozenLinks frysta länkar (links_json) att jämföra med designens
 */
function flow_utskick_html_design(string $designHtml, string $preheader, string $first, string $unsubUrl, array $clickUrls, string $postal, string $prefUrl = '', ?array $frozenLinks = null): string
{
    if ($unsubUrl === '') {
        throw new FlowUtskickDesignException('Avregistreringslänk saknas.', 'avreg_saknas');
    }
    $walk = flow_utskick_design_cached_walk($designHtml);
    if (count($walk['links']) !== count($clickUrls) || ($frozenLinks !== null && array_values($frozenLinks) !== $walk['links'])) {
        throw new FlowUtskickDesignException('Klicklänkarna stämmer inte med designen.', 'klick_antal');
    }
    $map = [];
    foreach ($walk['links'] as $i => $original) {
        $target = $clickUrls[$i] !== '' ? $clickUrls[$i] : $original;
        $map[$walk['ph'] . $i . '@@'] = htmlspecialchars($target, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    $walk['html'] = $map === [] ? $walk['html'] : strtr($walk['html'], $map);
    $name = flow_utskick_merge_name($first);
    $nameSafe = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body = str_replace('{{avregistrera}}', htmlspecialchars($unsubUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $walk['html']);
    $body = str_replace('{{fornamn}}', $nameSafe, $body);
    $html = '<!doctype html><html><body style="margin:0;background:#f4f1ea;color:#1c1915;font-family:Georgia,serif;">';
    if ($preheader !== '') {
        $pre = htmlspecialchars(flow_utskick_merge_text($preheader, $name), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html .= '<div style="display:none;max-height:0;overflow:hidden;">' . $pre . '</div>';
    }
    $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">';
    $html .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#fff;">';
    // Designen i en egen tabell: ett utbrott ur designen stannar i den här cellen och når aldrig sidfoten.
    $html .= '<tr><td><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td>' . $body . '</td></tr></table></td></tr>';
    $postalSafe = htmlspecialchars($postal, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $unsubSafe = htmlspecialchars($unsubUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $prefSafe = htmlspecialchars($prefUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html .= '<tr><td style="padding:24px;font-size:13px;color:#5c564c;">' . $postalSafe . '<br>';
    if ($unsubUrl !== '') {
        $html .= '<a href="' . $unsubSafe . '">Avregistrera</a>';
    }
    if ($prefUrl !== '') {
        $html .= ($unsubUrl !== '' ? ' · ' : '') . '<a href="' . $prefSafe . '">E-postinställningar</a>';
    }
    $html .= '</td></tr></table></td></tr></table></body></html>';
    if (strlen($html) > FLOW_UTSKICK_DESIGN_MAX_RENDERED) {
        // Gmail klipper brev över ca 102 kB och döljer då sidfoten med avregistreringen.
        throw new FlowUtskickDesignException('Brevet blir för stort.', 'for_stor');
    }

    return $html;
}

/**
 * Förkontroll av ett designat brev: provrenderar med längsta möjliga klick-, avregistrerings- och inställnings-URL:er,
 * längsta förnamn och förtext. Ger '' om brevet går att skicka, annars en svensk text. Anropas vid bekräftelse och frysning,
 * så ett för stort brev nekas innan kampanjen startar och inte först stoppas vid första mottagaren.
 */
function flow_utskick_design_precheck(string $designHtml): string
{
    $walk = flow_utskick_design_walk($designHtml, null);
    if (!$walk['ok']) {
        return 'Utskick. Designen går inte att skicka. Öppna och spara den på nytt.';
    }
    $base = flow_utskick_public_base(true);
    $token = flow_utskick_token_mint('click', PHP_INT_MAX, PHP_INT_MAX, str_repeat('a', 240) . '@example.test', (string) PHP_INT_MAX, PHP_INT_MAX);
    if ($token === '') {
        $token = str_repeat('x', 800);
    }
    $url = $base . '/utskick/klick.php?t=' . rawurlencode($token);
    $unsub = $base . '/utskick/avreg.php?t=' . rawurlencode($token);
    $pref = $base . '/utskick/preferens.php?t=' . rawurlencode($token);
    try {
        flow_utskick_html_design($designHtml, str_repeat('&', 180), str_repeat('&', 80), $unsub, array_fill(0, count($walk['links']), $url), flow_utskick_postal(), $pref);
    } catch (FlowUtskickDesignException $e) {
        return $e->why === 'for_stor'
            ? 'Utskick. Brevet blir för stort (över ca 95 kB) och skulle klippas i Gmail. Korta ner det innan det bekräftas.'
            : 'Utskick. Designen går inte att skicka. Öppna och spara den på nytt.';
    }

    return '';
}

function flow_utskick_text(string $html): string
{
    $text = preg_replace('/<br\s*\/?>/i', "\n", $html) ?? $html;
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

    return trim($text);
}

/**
 * @param array<string, mixed> $campaign
 * @param array<string, mixed> $recipient
 * @param list<array<string, mixed>> $blocks
 * @param list<string> $links
 */
function flow_utskick_message(array $campaign, array $recipient, array $blocks, array $links, FlowMailTransport $transport): FlowMailMessage
{
    $campaignId = (int) ($campaign['id'] ?? 0);
    $recipientId = (int) ($recipient['id'] ?? 0);
    $email = (string) ($recipient['email'] ?? '');
    $first = (string) ($recipient['first_name'] ?? '');
    $exp = flow_utskick_unix() + 180 * 24 * 3600;
    $unsub = flow_utskick_token_mint('unsub', $campaignId, $recipientId, $email, 't' . flow_tenant_param(), 0);
    $base = flow_utskick_public_base(true);
    $unsubUrl = $unsub !== '' ? $base . '/utskick/avreg.php?t=' . rawurlencode($unsub) : '';
    if (!function_exists('flow_mail_pref_campaign_category')) {
        require_once __DIR__ . '/mail_pref.php';
    }
    $category = flow_mail_pref_campaign_category($campaign);
    $aud = json_decode((string) ($campaign['audience'] ?? ''), true);
    $companyHint = is_array($aud) && in_array((string) ($aud['company'] ?? ''), flow_utskick_company_ids(), true)
        ? (string) $aud['company']
        : '';
    $prefToken = flow_utskick_token_mint('pref', $campaignId, $recipientId, $email, $companyHint . '|' . $category, 0);
    $prefUrl = ($category === 2 || $category === 3) && $prefToken !== ''
        ? $base . '/utskick/preferens.php?t=' . rawurlencode($prefToken)
        : '';
    $clickUrls = [];
    foreach ($links as $index => $href) {
        unset($href);
        $token = flow_utskick_token_mint('click', $campaignId, $recipientId, $email, (string) $index, $exp);
        $clickUrls[] = $token !== '' ? $base . '/utskick/klick.php?t=' . rawurlencode($token) : '';
    }
    $open = flow_utskick_token_mint('open', $campaignId, $recipientId, $email, '', $exp);
    if ($unsubUrl === '') {
        // Alla brev (block och design) måste ha avregistreringslänk i sidfoten. Saknas den skickas inget.
        throw new FlowUtskickDesignException('Avregistreringslänk saknas.', 'avreg_saknas');
    }
    if (flow_utskick_design_is_design($campaign)) {
        $html = flow_utskick_html_design(
            (string) $campaign['design_html'],
            (string) ($campaign['preheader'] ?? ''),
            $first,
            $unsubUrl,
            $clickUrls,
            flow_utskick_postal(),
            $prefUrl,
            $links
        );
    } else {
        $html = flow_utskick_html(
            $blocks,
            (string) ($campaign['preheader'] ?? ''),
            $first,
            $unsubUrl,
            $clickUrls,
            flow_utskick_postal(),
            $prefUrl
        );
    }
    if ($open !== '') {
        $pixel = $base . '/utskick/pixel.php?t=' . rawurlencode($open);
        $html = str_replace('</body>', '<img src="' . htmlspecialchars($pixel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" width="1" height="1" alt=""></body>', $html);
    }
    $subject = flow_utskick_merge_text((string) ($campaign['subject'] ?? ''), flow_utskick_merge_name($first));
    $subject = str_replace(["\r", "\n"], ' ', $subject);
    $headers = [];
    if ($transport->supportsHeaders() && $prefUrl !== '') {
        $mailto = trim(flow_utskick_setting('utskick_unsub_mailto', ''));
        $parts = [];
        if ($mailto !== '' && str_starts_with(strtolower($mailto), 'mailto:')) {
            $parts[] = '<' . $mailto . '>';
        }
        $parts[] = '<' . $prefUrl . '>';
        $headers['List-Unsubscribe'] = implode(', ', $parts);
        $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
    }
    $headers[flow_ext_header_prefix() . 'Campaign'] = (string) $campaignId;

    return new FlowMailMessage(
        $email,
        flow_utskick_merge_name($first),
        flow_utskick_campaign_from_email($campaign),
        flow_utskick_campaign_from_name($campaign),
        flow_utskick_campaign_from_email($campaign),
        $subject,
        $html,
        flow_utskick_text($html),
        $headers,
        ['campaign_id' => $campaignId, 'recipient_id' => $recipientId],
        'kampanj-' . $campaignId,
        'broadcast'
    );
}

function flow_utskick_apply_template(int $campaignId, string $kind): string
{
    if (!in_array($kind, ['nyhetsbrev', 'erbjudande', 'sasong'], true)) {
        return 'Kampanjen finns inte.';
    }
    $blocks = [
        'nyhetsbrev' => [
            ['text', "Hej {{fornamn}},\n\nHär kommer nytt från oss."],
            ['button', 'Läs mer'],
        ],
        'erbjudande' => [
            ['text', "Hej {{fornamn}},\n\nEtt erbjudande till dig."],
            ['button', 'Se erbjudandet'],
        ],
        'sasong' => [
            ['text', "Hej {{fornamn}},\n\nSäsongens hälsning."],
            ['divider', ''],
            ['button', 'Läs mer'],
        ],
    ];
    if (!function_exists('flow_nyhetsbrev_block_add')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    foreach ($blocks[$kind] as $item) {
        $added = flow_nyhetsbrev_block_add($campaignId, $item[0]);
        if ($added !== 'Sparad.') {
            return $added;
        }
        if ($item[0] === 'text' || $item[0] === 'button') {
            $read = flow_nyhetsbrev_read();
            if ($read === null) {
                return 'Kampanjen finns inte.';
            }
            [$pdo] = $read;
            $stmt = $pdo->prepare('SELECT id FROM newsletter_blocks WHERE tenant_id = ? AND campaign_id = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([flow_tenant_param(), $campaignId]);
            $blockId = (int) $stmt->fetchColumn();
            if ($blockId > 0) {
                $saved = flow_nyhetsbrev_block_store($campaignId, $blockId, $item[0], [
                    'body' => $item[1],
                    'href' => $item[0] === 'button' ? flow_utskick_public_base() : '',
                ]);
                if ($saved !== '') {
                    return $saved;
                }
            }
        }
    }
    try {
        [$pdo] = flow_nyhetsbrev_write();
        $pdo->prepare('UPDATE newsletter_campaigns SET template = ? WHERE tenant_id = ? AND id = ?')->execute([$kind, flow_tenant_param(), $campaignId]);
    } catch (Throwable) {
    }

    return 'Utskick. Mallen sparad.';
}
