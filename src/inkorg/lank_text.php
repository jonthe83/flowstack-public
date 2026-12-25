<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);

/*
 * Länkar i inkorgen. Länken bevaras i textkroppen (`text <https://…>`, samma form som Graph ger); ingen HTML sparas.
 * Original-vyn gör sedan de verifierade http(s)-URL:erna klickbara. Tvättat-vyn visar bara escapad text.
 */

/**
 * Giltig http(s)-URL eller ''. Aldrig javascript:, data: m.fl. UTF-8 tillåts (https://x.se/ärende); ogiltig UTF-8, blanksteg,
 * kontroll-/formattecken (\p{C}: nollbredd, bidi), <, > och " ger ''. Returnerar URL:en som den står (visningstext).
 * Idn-värdnamn (ä i domänen) blir ingen länk (FILTER_VALIDATE_URL).
 */
function flow_inkorg_safe_url(string $url): string
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 2000 || preg_match('~^https?://[^\s<>"\p{C}]+$~iu', $url) !== 1) {
        return '';
    }

    return filter_var(flow_inkorg_url_href($url), FILTER_VALIDATE_URL) !== false ? $url : '';
}

/** href för en URL från flow_inkorg_safe_url: icke-ASCII-bytes percent-kodas, allt annat orört. */
function flow_inkorg_url_href(string $url): string
{
    return preg_replace_callback('/[\x80-\xff]+/', static fn(array $m): string => rawurlencode($m[0]), $url) ?? '';
}

/** Gamla beteendet: html -> text utan länkhantering. Reserv när en regex ger null (PCRE-fel). Aldrig tom text för icke-tom html. */
function flow_inkorg_html_to_text_plain(string $html): string
{
    return trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/div)[^>]*>/i', "\n", $html) ?? $html), ENT_QUOTES, 'UTF-8'));
}

/**
 * HTML -> text för mejl utan text/plain. `<a href="U">T</a>` blir `T <U>` (bara U om T är tom eller U).
 * Länkarna skrivs in efter strip_tags (platshållare), annars äter strip_tags `<U>`.
 * Omsluter <a> block (br/p/div) behålls innehållets radbrytningar och ` <U>` läggs efter innehållet.
 * Bildlänk utan text (bara <img>) hoppas över: ingen naken spårnings-URL i kroppen.
 * Regexen är linjära: attribut max 2000 tecken utan < >, innehållet är possessivt och stannar vid nästa `<a ` eller `</a>`, så stora
 * mejl med många oavslutade `<a ` inte blir kvadratiska. En <a> utan `</a>` före nästa <a> blir ingen länk (bara text).
 * Ger någon preg_* null faller den tillbaka på flow_inkorg_html_to_text_plain.
 */
function flow_inkorg_mail_html_to_text(string $html): string
{
    $html = str_replace(["\x01", "\x02"], '', $html);
    $links = [];
    $step = preg_replace_callback(
        '~<a\s([^<>]{0,2000}+)>((?>[^<]++|<(?!a[\s>]|/a\s*>))*+)</a\s*>~i',
        static function (array $m) use (&$links): string {
            if (preg_match('~(?<![\w-])href\s*=\s*(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\']++))~i', $m[1], $h) !== 1) {
                return $m[2];
            }
            $url = flow_inkorg_safe_url(html_entity_decode(($h[1] ?? '') . ($h[2] ?? '') . ($h[3] ?? ''), ENT_QUOTES, 'UTF-8'));
            $inner = preg_replace('/<(br|\/p|\/div)[^>]*>/i', "\n", $m[2]) ?? $m[2];
            $label = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES, 'UTF-8'));
            if ($url === '') {
                return $m[2];
            }
            if ($label === '' && stripos($m[2], '<img') !== false) {
                return $m[2];
            }
            // En rad: blanksteg ihop. Flera rader (block i länken): behåll raderna, städa bara tabbar/blanksteg per rad.
            $label = preg_replace('/[ \t\r\f\x{a0}]+/u', ' ', $label) ?? $label;
            $label = preg_replace('/ ?\n ?/', "\n", $label) ?? $label;
            $label = preg_replace("/\n{3,}/", "\n\n", $label) ?? $label;
            if (!str_contains($label, "\n")) {
                $label = preg_replace('/\s+/u', ' ', $label) ?? $label;
            }
            $same = $label === '' || rtrim($label, '/') === rtrim($url, '/');
            $links[] = $same ? $url : $label . ' <' . $url . '>';

            return "\x01" . (count($links) - 1) . "\x02";
        },
        $html
    );
    if ($step === null) {
        return flow_inkorg_html_to_text_plain($html);
    }
    $nl = preg_replace('/<(br|\/p|\/div)[^>]*>/i', "\n", $step);
    if ($nl === null) {
        return flow_inkorg_html_to_text_plain($html);
    }
    $text = trim(html_entity_decode(strip_tags($nl), ENT_QUOTES, 'UTF-8'));
    $out = preg_replace_callback('/\x01(\d+)\x02/', static fn(array $m): string => $links[(int) $m[1]] ?? '', $text);

    return $out ?? flow_inkorg_html_to_text_plain($html);
}

/** strip_tags som låter `<https://…>`, `<mailto:…>` och `<tel:…>` (länkar i Graph-text) vara kvar. Null från preg_ ger vanlig strip_tags. */
function flow_inkorg_strip_tags_keep_links(string $s): string
{
    $s = str_replace(["\x01", "\x02"], '', $s);
    $keep = [];
    $masked = preg_replace_callback('~<((?:https?://|mailto:|tel:)[^<>\s]{0,2000})>~i', static function (array $m) use (&$keep): string {
        $keep[] = $m[0];

        return "\x01" . (count($keep) - 1) . "\x02";
    }, $s);
    if ($masked === null) {
        return strip_tags($s);
    }

    return preg_replace_callback('/\x01(\d+)\x02/', static fn(array $m): string => $keep[(int) $m[1]] ?? '', strip_tags($masked)) ?? strip_tags($s);
}

/**
 * Text -> säker HTML där verifierade http(s)-URL:er är klickbara. Allt annat escapas (som e()).
 * Hanterar `text <https://…>` och nakna URL:er; avslutande skiljetecken ingår inte i länken. UTF-8-URL:er: href percent-kodas,
 * visad text är URL:en som den står. Ogiltig UTF-8 i texten: allt escapas, ingen länk.
 */
function flow_inkorg_linkify_html(string $text): string
{
    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $parts = preg_split('~(https?://[^\s<>"\p{C}]+)~iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return $esc($text);
    }
    $out = '';
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0) {
            $out .= $esc($part);
            continue;
        }
        if (strlen($part) > 2000) { // flow_inkorg_safe_url avvisar ändå allt över 2000; skyddar mot kvadratisk klippning av långa `)`-följder
            $out .= $esc($part);
            continue;
        }
        $url = $part;
        while ($url !== '' && (strpbrk(substr($url, -1), '.,;:!?]}\'*') !== false
            || (substr($url, -1) === ')' && substr_count($url, ')') > substr_count($url, '(')))) {
            $url = substr($url, 0, -1);
        }
        $safe = flow_inkorg_safe_url($url);
        if ($safe === '') {
            $out .= $esc($part);
            continue;
        }
        $out .= '<a href="' . $esc(flow_inkorg_url_href($safe)) . '" rel="noopener nofollow noreferrer" target="_blank">' . $esc($safe) . '</a>' . $esc(substr($part, strlen($url)));
    }

    return $out;
}
