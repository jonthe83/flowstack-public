<?php

declare(strict_types=1);

/**
 * Utskick: de fem färdiga mallarna och valet av mall när en kampanj skapas (bara kunder, tenant 2 och uppåt).
 *
 * De färdiga mallarna ligger i koden och kan inte arkiveras bort. Kundens egna ligger i newsletter_templates
 * (src/utskick_design.php). Färgerna är hårda med flit: det är e-post, som inte kan läsa sidans tokens.
 */

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_design.php';

/**
 * Knapparna saknar länk med flit: användaren sätter den i editorn. Sidfot och avregistrering läggs på av renderaren.
 *
 * @return array<string,array{name:string,desc:string,design_html:string}>
 */
function flow_utskick_ready_templates(): array
{
    $font = 'font-family:Arial,Helvetica,sans-serif;';
    $row = static fn (string $html, string $style = 'padding:8px 32px'): string => '<tr><td style="' . $style . '">' . $html . '</td></tr>';
    $text = static fn (string $t): string => $row($t, 'padding:8px 32px;' . $font . 'font-size:16px;line-height:1.6;color:#333a45');
    $head = static fn (string $over, string $t): string => $row(
        '<p style="margin:0 0 8px 0;font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#2f7fbf">' . $over . '</p><h1 style="margin:0;font-size:30px;line-height:1.2;color:#1a1f27">' . $t . '</h1>',
        'padding:36px 32px 12px 32px;' . $font
    );
    $sub = static fn (string $t): string => $row('<h2 style="margin:0;font-size:19px;color:#1a1f27">' . $t . '</h2>', 'padding:20px 32px 0 32px;' . $font);
    $line = $row('<hr style="border:0;border-top:1px solid #e3e6ea">', 'padding:16px 32px 0 32px');
    $box = static fn (string $html): string => $row(
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tbody><tr><td bgcolor="#e6f0f8" style="background-color:#e6f0f8;padding:20px 24px;' . $font . 'font-size:16px;line-height:1.6;color:#1a1f27">' . $html . '</td></tr></tbody></table>',
        'padding:16px 32px'
    );
    $btn = static fn (string $t): string => $row(
        '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tbody><tr><td bgcolor="#1a1f27" style="background-color:#1a1f27"><a style="display:inline-block;padding:14px 26px;' . $font . 'font-size:16px;font-weight:bold;color:#ffffff;text-decoration:none">' . $t . '</a></td></tr></tbody></table>',
        'padding:20px 32px 32px 32px'
    );
    $hi = $text('Hej {{fornamn}},');
    $raw = [
        'nyhetsbrev' => ['Nyhetsbrev', 'Rubrik och tre korta nyheter', $head('Nyhetsbrev', 'Det senaste från oss')
            . $hi . $text('Här är det viktigaste sedan sist, på en minut.')
            . $line . $sub('Första nyheten') . $text('Berätta vad som har hänt och varför det spelar roll för läsaren.')
            . $line . $sub('Andra nyheten') . $text('Två eller tre meningar räcker. Länka vidare till resten.')
            . $line . $sub('På gång') . $text('Datum, öppettider eller något att se fram emot.') . $btn('Läs mer')],
        'erbjudande' => ['Erbjudande', 'Ett tydligt erbjudande med slutdatum', $head('Erbjudande', 'Ett erbjudande till dig')
            . $hi . $text('Beskriv erbjudandet i en mening. Vad får kunden, och vad kostar det?')
            . $box('<strong>Det här ingår</strong><br>Första delen<br>Andra delen<br>Tredje delen')
            . $text('<strong>Gäller till och med:</strong> skriv datum här.') . $btn('Ta del av erbjudandet')],
        'inbjudan' => ['Inbjudan', 'Tid, plats och en knapp för anmälan', $head('Inbjudan', 'Välkommen till oss')
            . $hi . $text('Vi vill gärna träffa dig. Berätta kort vad som händer och vem det passar för.')
            . $box('<strong>När:</strong> dag, datum och tid<br><strong>Var:</strong> adress<br><strong>Kostnad:</strong> ingen')
            . $text('Svara gärna så snart du kan, så vet vi hur många som kommer.') . $btn('Anmäl dig')],
        'uppdatering' => ['Uppdatering', 'Något har ändrats och kunden behöver veta', $head('Uppdatering', 'Det här ändras')
            . $hi . $text('Vi vill berätta om en förändring som rör dig som kund.')
            . $box('<strong>Vad:</strong> beskriv ändringen<br><strong>Från och med:</strong> datum<br><strong>Behöver du göra något?</strong> ja eller nej')
            . $text('Har du frågor? Svara på det här mejlet så hjälper vi dig.') . $btn('Läs mer')],
        'enkel' => ['Enkel text', 'Som ett vanligt personligt mejl', $hi . $text('Skriv ditt meddelande här. Ett kort brev utan bilder läses ofta mer än ett långt.')
            . $text('Vänliga hälsningar,<br>ditt namn')],
    ];
    $out = [];
    foreach ($raw as $key => [$name, $desc, $rows]) {
        $clean = flow_utskick_design_sanitize('<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#ffffff"><tbody>' . $rows . '</tbody></table>');
        if ($clean['ok']) {
            $out[$key] = ['name' => $name, 'desc' => $desc, 'design_html' => $clean['html']];
        }
    }

    return $out;
}

/**
 * Mallen bakom ett formulärvärde: nyckeln till en färdig mall eller id på en egen. Null när den inte finns hos kunden.
 *
 * @return array{design_json:string,design_html:string}|null
 */
function flow_utskick_template_pick(string $value): ?array
{
    if (ctype_digit($value)) {
        return flow_utskick_template_get((int) $value);
    }
    $ready = flow_utskick_ready_templates()[$value] ?? null;

    return $ready === null ? null : ['design_json' => '{}', 'design_html' => $ready['design_html']];
}
