<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Filer som systemmejlet via Inkorg/Graph behöver, samma som sack.send laddar.
 * POST på p=fullmakter hanteras i index.php innan sidmodulerna laddas, så utan
 * dem gav fullmakt_mail_boot "Systemmejlet saknas (Help Scout/Graph)" (m=mejl).
 * Den publika signeringssidan laddar inte src/esign.php, därför finns
 * funktionerna här och anropas vid utskick (nästa signatär, kopia, notis,
 * påminnelse, återkallelse).
 *
 * @return list<string>
 */
function flow_esign_mail_files(): array
{
    return ['system_mail.php', 'kontakter_dedupe.php', 'sms.php', 'inkorg.php', 'inkorg_graph.php', 'inkorg_outbound.php', 'lead_source.php', 'graph_person.php'];
}

function flow_esign_mailer(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    if (function_exists('flow_esign_boot_store')) {
        flow_esign_boot_store();
    } else {
        $root = dirname(__DIR__);
        require_once $root . '/fullmakt/lib/bootstrap.php';
        require_once $root . '/fullmakt/lib/store.php';
        require_once $root . '/fullmakt/lib/status.php';
        if (function_exists('fullmakt_boot')) {
            fullmakt_boot();
        }
    }
    if (function_exists('flow_bootstrap_load_files')) {
        flow_bootstrap_load_files(flow_esign_mail_files());
    } else {
        foreach (flow_esign_mail_files() as $file) {
            require_once __DIR__ . '/' . $file;
        }
    }
    require_once dirname(__DIR__) . '/fullmakt/lib/mailer.php';
    $done = true;
}

function flow_esign_ensure_mailer(): void
{
    flow_esign_mailer();
}

/**
 * @param array<string, mixed> $doc
 * @return array<string, mixed>
 */
function flow_esign_prepare_invite(array $doc): array
{
    $name = trim((string) ($doc['invite_namn'] ?? $doc['namn'] ?? ''));
    $title = trim((string) ($doc['title'] ?? ''));
    if ($title === '') {
        $title = 'Dokument';
    }
    $message = trim((string) ($doc['kundmeddelande'] ?? ''));
    $greeting = $name !== '' ? 'Hej ' . $name . ',' : 'Hej,';
    $company = flow_esign_invite_company($doc);
    $who = $company['name'] !== '' ? $company['name'] : 'Vi';
    $body = $greeting . "\n\n";
    if ($message !== '') {
        $body .= $message . "\n\n";
    }
    $body .= $who . ' har skickat ett dokument till dig för signering: ' . $title . ".\nLänk: {url}\n\n";
    $body .= "Du signerar digitalt via länken. Har du frågor? Svara på det här mejlet.\n";
    if ($company['lines'] !== []) {
        $body .= "\nMed vänlig hälsning\n" . implode("\n", $company['lines']) . "\n";
    }
    $doc['title'] = $title;
    $doc['invite_subject'] = $company['name'] !== ''
        ? $company['name'] . ': ' . $title . ' att signera'
        : 'Dokument att signera — ' . $title;
    $doc['invite_body'] = $body;
    $email = trim((string) ($doc['invite_epost'] ?? $doc['epost'] ?? ''));
    if ($email !== '') {
        $doc['epost'] = $email;
        $doc['invite_epost'] = $email;
    }

    return $doc;
}

/**
 * Avsändande bolag: namn, e-post och kontaktrader (samma som signeringssidan visar). Tomt när kunden saknar bolag.
 *
 * @param array<string, mixed> $doc
 * @return array{name: string, email: string, lines: list<string>}
 */
function flow_esign_invite_company(array $doc): array
{
    if (!function_exists('fullmakt_company_value')) {
        flow_esign_mailer();
    }
    $company = trim((string) ($doc['company'] ?? '')) ?: null;
    $name = trim(fullmakt_company_value('name', $company));
    $email = trim(fullmakt_company_value('email', $company));
    $lines = function_exists('flow_esign_contact_lines') ? flow_esign_contact_lines($doc) : [];
    if ($lines === []) {
        $lines = array_values(array_filter([$name, $email], static fn (string $line): bool => $line !== ''));
    }

    return ['name' => $name, 'email' => $email, 'lines' => $lines];
}

/**
 * HTML-versionen byggs av samma text som text-versionen (samma innehåll). Länkraden blir en knapp och den utskrivna URL:en.
 */
function flow_esign_invite_html(string $text, string $url): string
{
    $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $href = $esc($url);
    $button = '<p style="margin:24px 0"><a href="' . $href . '" style="display:inline-block;padding:12px 20px;background:#1f4e79;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:bold">Öppna dokumentet</a></p>';
    $paragraphs = [];
    $linked = false;
    foreach (preg_split('/\n\s*\n/', str_replace("\r\n", "\n", trim($text))) ?: [] as $para) {
        $lines = [];
        $paraLinked = false;
        foreach (explode("\n", $para) as $line) {
            if ($url !== '' && str_contains($line, $url)) {
                $paraLinked = true;
                $lines[] = $esc(str_replace($url, '', $line)) . '<a href="' . $href . '" style="color:#1f4e79">' . $href . '</a>';
            } else {
                $lines[] = $esc($line);
            }
        }
        $paragraphs[] = '<p style="margin:0 0 16px">' . implode('<br>', $lines) . '</p>';
        if ($paraLinked) {
            $paragraphs[] = $button;
            $linked = true;
        }
    }
    if (!$linked) {
        $paragraphs[] = $button;
    }

    return '<!doctype html><html lang="sv"><head><meta charset="utf-8"></head>'
        . '<body style="margin:0;padding:24px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#222222;background:#ffffff">'
        . '<div style="max-width:560px">' . implode('', $paragraphs) . '</div></body></html>';
}

/**
 * Extra mejlfält för e-sign-inbjudan: HTML, avsändarnamn (bolaget) och svarsadress (handläggaren om giltig, annars bolaget).
 *
 * @param array<string, mixed> $doc
 * @return array<string, string>
 */
function flow_esign_invite_mail_opts(array $doc, string $url, string $text): array
{
    $company = flow_esign_invite_company($doc);
    $staff = trim((string) ($doc['staff_email'] ?? ''));
    $opts = [
        'html' => flow_esign_invite_html($text, $url),
        'reply_to' => filter_var($staff, FILTER_VALIDATE_EMAIL) !== false ? $staff : $company['email'],
    ];
    if ($company['name'] !== '') {
        $opts['from_name'] = $company['name'];
    }

    return $opts;
}

function flow_esign_mail_is_duplicate(string $reason): bool
{
    $reason = trim($reason);
    if ($reason === '') {
        return false;
    }
    $fold = function_exists('mb_strtolower') ? mb_strtolower($reason, 'UTF-8') : strtolower($reason);
    if ($fold === 'duplicate' || $fold === 'dubblett') {
        return true;
    }

    return str_contains($fold, 'dubblett') || str_contains($fold, 'samma meddelande skickades nyligen');
}
