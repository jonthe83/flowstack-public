<?php

declare(strict_types=1);

/**
 * Nyhetsbrev: visuellt designade brev (editor = 'design'), lagrade som sanerad e-post-HTML.
 *
 * Fas 3, steg 1-3: lagring, sanering, mallar och länkextraktion. Inget UI och inga publika endpoints.
 * design_json (editorns projekt) används aldrig vid rendering. Bara design_html, och den läses alltid
 * genom samma saneringsvandring som länkarna fryses med, så klickindex = ordningen i det renderade brevet.
 * Allt är bundet till aktuell kund (flow_tenant_param / flow_tenant_sql_id).
 */

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Ett designat brev som inte kan renderas säkert (skadad design, fel antal klicklänkar, saknad avregistrering). */
class FlowUtskickDesignException extends RuntimeException
{
    public function __construct(string $message, public readonly string $why = 'design_ogiltig')
    {
        parent::__construct($message);
    }
}

/** Sanerad design_html högst 80 kB. Hela renderade brevet (med sidfot och klicklänkar) högst ca 95 kB: Gmail klipper vid ca 102 kB. */
const FLOW_UTSKICK_DESIGN_MAX_HTML = 80000;
const FLOW_UTSKICK_DESIGN_MAX_RENDERED = 95000;
const FLOW_UTSKICK_DESIGN_MAX_JSON = 1500000;
const FLOW_UTSKICK_DESIGN_MAX_DEPTH = 100;
const FLOW_UTSKICK_TEMPLATE_MAX_ACTIVE = 100;
const FLOW_UTSKICK_TEMPLATE_MAX_TOTAL = 500;

/** Tillåtna taggar (e-post). Allt annat packas upp (innehållet behålls) eller slängs helt, se nedan. */
const FLOW_UTSKICK_DESIGN_TAGS = [
    'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'colgroup', 'col',
    'p', 'div', 'span', 'a', 'img', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    'ul', 'ol', 'li', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'sub', 'sup', 'small', 'center', 'font', 'blockquote',
];

/** Slängs med allt innehåll. */
const FLOW_UTSKICK_DESIGN_DROP = [
    'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button',
    'select', 'option', 'optgroup', 'textarea', 'link', 'meta', 'base', 'svg', 'math', 'video', 'audio', 'source',
    'track', 'canvas', 'noscript', 'template', 'title', 'head', 'xml', 'noembed', 'noframes', 'plaintext', 'xmp',
    'image', 'picture', 'map', 'area', 'dialog', 'portal', 'slot', 'details', 'summary', 'fieldset', 'label',
];

const FLOW_UTSKICK_DESIGN_ATTRS = [
    'style', 'class', 'align', 'valign', 'width', 'height', 'bgcolor', 'colspan', 'rowspan', 'cellpadding',
    'cellspacing', 'border', 'alt', 'href', 'src', 'target', 'rel', 'title', 'role', 'color', 'face', 'size', 'dir', 'lang',
];

const FLOW_UTSKICK_DESIGN_CSS_PROPS = [
    'color', 'background', 'background-color', 'background-image', 'background-repeat', 'background-position',
    'background-size', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
    'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
    'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-color', 'border-style',
    'border-width', 'border-radius', 'border-collapse', 'border-spacing',
    'font', 'font-family', 'font-size', 'font-weight', 'font-style', 'text-align', 'text-decoration',
    'text-transform', 'text-indent', 'letter-spacing', 'line-height', 'width', 'height', 'max-width', 'min-width',
    'max-height', 'min-height', 'display', 'vertical-align', 'white-space', 'word-break', 'word-wrap', 'list-style-type',
];

/**
 * Kontrollerar en länk. Ger länken (trimmad) eller null om den inte får vara med.
 * Skemat måste stå först och skrivas rakt ut: blanksteg, kontrolltecken och // utan schema nekas.
 *
 * @param list<string> $schemes små bokstäver, utan kolon
 */
function flow_utskick_design_url(string $raw, array $schemes): ?string
{
    $url = trim($raw, ' ');
    if ($url === '' || strlen($url) > 2000) {
        return null;
    }
    // Fail closed: ogiltig UTF-8 ger false från preg_match, och det nekas också.
    if (preg_match('/[\x00-\x20\x7f<>"\'`\\\\{}]/', $url) !== 0 || preg_match('/[\p{Z}\p{C}]/u', $url) !== 0) {
        return null;
    }
    if (preg_match('/^([a-z][a-z0-9+.\-]*):(.*)$/is', $url, $m) !== 1) {
        return null;
    }
    $scheme = strtolower($m[1]);
    if (!in_array($scheme, $schemes, true)) {
        return null;
    }
    $rest = $m[2];
    if ($scheme === 'https') {
        return flow_utskick_design_https_host_ok($rest) ? $url : null;
    }

    return $rest !== '' && !str_starts_with($rest, '//') ? $url : null;
}

/**
 * https-adressens värd ($rest börjar med //). Nekar användarinfo (https://bank.se@evil), IP-adresser,
 * localhost och namn utan punkt.
 */
function flow_utskick_design_https_host_ok(string $rest): bool
{
    if (preg_match('#^//([^/?\\#]+)#', $rest, $m) !== 1) {
        return false;
    }
    $authority = $m[1];
    if (str_contains($authority, '@') || str_contains($authority, '[')) {
        return false;
    }
    if (preg_match('/^([^:]+)(:\d{1,5})?$/u', $authority, $h) !== 1) {
        return false;
    }
    $host = strtolower($h[1]);
    if (filter_var($host, FILTER_VALIDATE_IP) !== false || preg_match('/^(0x[0-9a-f]+|\d+)$/', $host) === 1 || preg_match('/^[\d.]+$/', $host) === 1) {
        return false;
    }
    if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
        return false;
    }

    return preg_match('/^[\p{L}\p{N}]([\p{L}\p{N}-]*[\p{L}\p{N}])?(\.[\p{L}\p{N}]([\p{L}\p{N}-]*[\p{L}\p{N}])?)+$/u', $host) === 1;
}

/** Delar CSS-deklarationer på ; utanför parenteser och citattecken. @return list<string> */
function flow_utskick_design_css_split(string $css): array
{
    $parts = [];
    $buf = '';
    $depth = 0;
    $quote = '';
    $len = strlen($css);
    for ($i = 0; $i < $len; $i++) {
        $c = $css[$i];
        if ($quote !== '') {
            if ($c === $quote) {
                $quote = '';
            }
        } elseif ($c === '"' || $c === "'") {
            $quote = $c;
        } elseif ($c === '(') {
            $depth++;
        } elseif ($c === ')') {
            $depth = max(0, $depth - 1);
        } elseif ($c === ';' && $depth === 0) {
            $parts[] = $buf;
            $buf = '';
            continue;
        }
        $buf .= $c;
    }
    $parts[] = $buf;

    return $parts;
}

/** Saneras deklaration för deklaration. Ger kanonisk text (name:value;name:value) eller ''. */
function flow_utskick_design_style(string $css): string
{
    $out = [];
    foreach (flow_utskick_design_css_split($css) as $decl) {
        $pos = strpos($decl, ':');
        if ($pos === false) {
            continue;
        }
        $name = strtolower(trim(substr($decl, 0, $pos)));
        $value = trim((string) preg_replace('/\s+/', ' ', substr($decl, $pos + 1)));
        if ($value === '' || !in_array($name, FLOW_UTSKICK_DESIGN_CSS_PROPS, true)) {
            continue;
        }
        // Escape, kommentarer, klamrar, @-regler, taggar, platshållare och farliga ord: hela deklarationen bort.
        if (preg_match('/[\\\\{}<>@\x00-\x1f\x7f]|\/\*|\*\//', $value) === 1
            || preg_match('/expression|javascript|vbscript|behavior|binding|\bimport\b|data:/i', $value) === 1) {
            continue;
        }
        // Negativa värden kunde skjuta designen över sidfotens yta.
        if ((str_starts_with($name, 'margin') || in_array($name, ['text-indent', 'letter-spacing'], true))
            && (preg_match('/(^|[\s(,])-\s*[\d.]/', $value) === 1 || stripos($value, 'calc(') !== false)) {
            continue;
        }
        if (preg_match('/^[A-Za-z0-9 #%.,()\'"\-+_!\/:?=&~]*$/', $value) !== 1) {
            continue;
        }
        $value = str_replace('"', "'", $value);
        if (preg_match_all('/([a-z][a-z0-9-]*)\s*\(/i', $value, $fn) > 0) {
            $bad = false;
            foreach ($fn[1] as $f) {
                if (!in_array(strtolower($f), ['rgb', 'rgba', 'hsl', 'hsla', 'calc', 'url'], true)) {
                    $bad = true;
                }
            }
            if ($bad) {
                continue;
            }
        }
        if (preg_match('/\burl\s*\(/i', $value) === 1) {
            // Bara https och bara som bakgrundsbild.
            if (!in_array($name, ['background', 'background-image'], true)) {
                continue;
            }
            $count = preg_match_all('/\burl\s*\(\s*([\'"]?)([^\'"()\s]+)\1\s*\)/i', $value, $um);
            if ($count !== preg_match_all('/\burl\s*\(/i', $value)) {
                continue;
            }
            $ok = true;
            foreach ($um[2] as $u) {
                if (flow_utskick_design_url($u, ['https']) === null) {
                    $ok = false;
                }
            }
            if (!$ok) {
                continue;
            }
        }
        $out[] = $name . ':' . $value;
    }

    return implode(';', $out);
}

/** Värde för ett tillåtet attribut, eller null om attributet ska bort. */
function flow_utskick_design_attr(string $tag, string $name, string $value): ?string
{
    $value = trim($value);
    switch ($name) {
        case 'style':
            $s = flow_utskick_design_style($value);

            return $s !== '' ? $s : null;
        case 'class':
            return preg_match('/^[A-Za-z0-9_ \-]{1,200}$/', $value) === 1 ? $value : null;
        case 'align':
            return in_array(strtolower($value), ['left', 'right', 'center', 'justify'], true) ? strtolower($value) : null;
        case 'valign':
            return in_array(strtolower($value), ['top', 'middle', 'bottom', 'baseline'], true) ? strtolower($value) : null;
        case 'dir':
            return in_array(strtolower($value), ['ltr', 'rtl'], true) ? strtolower($value) : null;
        case 'lang':
            return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})?$/', $value) === 1 ? $value : null;
        case 'width':
        case 'height':
            return preg_match('/^\d{1,4}%?$/', $value) === 1 ? $value : null;
        case 'border':
        case 'cellpadding':
        case 'cellspacing':
            return preg_match('/^\d{1,3}$/', $value) === 1 ? $value : null;
        case 'colspan':
        case 'rowspan':
            return preg_match('/^\d{1,3}$/', $value) === 1 && (int) $value >= 1 ? $value : null;
        case 'size':
            return preg_match('/^[+-]?[1-7]$/', $value) === 1 ? $value : null;
        case 'bgcolor':
        case 'color':
            return preg_match('/^(#[0-9a-fA-F]{3,8}|[A-Za-z]{3,20})$/', $value) === 1 ? $value : null;
        case 'face':
            return preg_match('/^[A-Za-z0-9 ,\'\-]{1,100}$/', $value) === 1 ? $value : null;
        case 'alt':
        case 'title':
            return substr((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value), 0, 300);
        case 'role':
            return in_array(strtolower($value), ['presentation', 'none', 'article', 'banner', 'main', 'contentinfo', 'region'], true) ? strtolower($value) : null;
        case 'src':
            return $tag === 'img' ? flow_utskick_design_url($value, ['https']) : null;
        case 'href':
            if ($tag !== 'a') {
                return null;
            }
            if ($value === '{{avregistrera}}') {
                return $value;
            }

            return flow_utskick_design_url($value, ['https', 'mailto', 'tel']);
    }

    return null;
}

function flow_utskick_design_esc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * @param array{links:list<string>,error:string,click:?list<string>,ph:string,tbl:int} $st
 */
function flow_utskick_design_emit(DOMNode $node, array &$st, int $depth): string
{
    if ($st['error'] !== '') {
        return '';
    }
    if ($depth > FLOW_UTSKICK_DESIGN_MAX_DEPTH) {
        $st['error'] = 'Brevet är för djupt nästlat.';

        return '';
    }
    if ($node instanceof DOMText) {
        return flow_utskick_design_esc($node->data);
    }
    if (!($node instanceof DOMElement)) {
        return '';
    }
    $tag = strtolower($node->nodeName);
    if (in_array($tag, FLOW_UTSKICK_DESIGN_DROP, true)) {
        return '';
    }
    $inner = static function () use ($node, &$st, $depth): string {
        $s = '';
        foreach (iterator_to_array($node->childNodes) as $child) {
            $s .= flow_utskick_design_emit($child, $st, $depth + 1);
        }

        return $s;
    };
    if (!in_array($tag, FLOW_UTSKICK_DESIGN_TAGS, true)) {
        return $inner();
    }
    // Tabelldelar utan en emitterad table som förfader packas upp, så de inte kan bryta ut ur designcellen.
    if (in_array($tag, ['tr', 'td', 'th', 'tbody', 'thead', 'tfoot', 'caption', 'col', 'colgroup'], true) && $st['tbl'] === 0) {
        return $inner();
    }
    $attrs = [];
    foreach ($node->attributes ?? [] as $attr) {
        $name = strtolower($attr->nodeName);
        if (!in_array($name, FLOW_UTSKICK_DESIGN_ATTRS, true) || $name === 'target' || $name === 'rel' || isset($attrs[$name])) {
            continue;
        }
        $v = flow_utskick_design_attr($tag, $name, (string) $attr->value);
        if ($v !== null) {
            $attrs[$name] = $v;
        }
    }
    if ($tag === 'img' && !isset($attrs['src'])) {
        return '';
    }
    if ($tag === 'a' && isset($attrs['href']) && preg_match('#^https://#i', $attrs['href']) === 1) {
        // Klickindex: https-länkar i dokumentordning. mailto, tel och {{avregistrera}} spåras inte.
        $index = count($st['links']);
        $st['links'][] = $attrs['href'];
        if ($st['ph'] !== '') {
            $attrs['href'] = $st['ph'] . $index . '@@';
        } else {
            $click = $st['click'][$index] ?? '';
            if ($st['click'] !== null && is_string($click) && $click !== '') {
                $attrs['href'] = $click;
            }
        }
    }
    if ($tag === 'a' && isset($attrs['href'])) {
        $attrs['target'] = '_blank';
        $attrs['rel'] = 'noopener';
    }
    $open = '<' . $tag;
    foreach ($attrs as $k => $v) {
        $open .= ' ' . $k . '="' . flow_utskick_design_esc($v) . '"';
    }
    $open .= '>';
    if (in_array($tag, ['br', 'hr', 'img', 'col'], true)) {
        return $open;
    }

    if ($tag === 'table') {
        $st['tbl']++;
        $body = $inner();
        $st['tbl']--;

        return $open . $body . '</' . $tag . '>';
    }

    return $open . $inner() . '</' . $tag . '>';
}

/**
 * Vandrar genom HTML:en och ger sanerad HTML och länkarna. Med $click skrivs https-länkarna om till klicklänkar.
 *
 * Med $placeholder (t.ex. '@@abc') skrivs https-länkarna i stället om till platshållare '@@abcN@@' (för cachen i renderaren).
 *
 * @param ?list<string> $click
 * @return array{ok:bool, html:string, links:list<string>, error:string}
 */
function flow_utskick_design_walk(string $html, ?array $click, string $placeholder = ''): array
{
    $fail = static fn (string $why): array => ['ok' => false, 'html' => '', 'links' => [], 'error' => $why];
    if (strlen($html) > FLOW_UTSKICK_DESIGN_MAX_HTML) {
        return $fail('Brevet är för stort (högst 80 kB).');
    }
    $html = mb_scrub($html, 'UTF-8');
    $html = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $html);
    if (trim($html) === '') {
        return $fail('Brevet är tomt.');
    }
    $prev = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $loaded = $doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $body = $loaded ? $doc->getElementsByTagName('body')->item(0) : null;
    if (!($body instanceof DOMElement)) {
        return $fail('Brevets HTML kunde inte läsas.');
    }
    $st = ['links' => [], 'error' => '', 'click' => $click, 'ph' => $placeholder, 'tbl' => 0];
    $out = '';
    foreach (iterator_to_array($body->childNodes) as $child) {
        $out .= flow_utskick_design_emit($child, $st, 1);
    }
    if ($st['error'] !== '') {
        return $fail($st['error']);
    }
    if (trim($out) === '') {
        return $fail('Brevet blev tomt efter rensning.');
    }
    if (strlen($out) > FLOW_UTSKICK_DESIGN_MAX_HTML) {
        return $fail('Brevet är för stort (högst 80 kB).');
    }

    return ['ok' => true, 'html' => $out, 'links' => $st['links'], 'error' => ''];
}

/**
 * @return array{ok:bool, html:string, links:list<string>, error:string}
 */
function flow_utskick_design_sanitize(string $html): array
{
    return flow_utskick_design_walk($html, null);
}

/**
 * Länkarna som klickspåras, i ordningen de står i brevet (samma index som renderaren skriver om).
 *
 * @return list<string>
 */
function flow_utskick_design_links(string $designHtml): array
{
    $r = flow_utskick_design_walk($designHtml, null);

    return $r['ok'] ? $r['links'] : [];
}

/** Bool, tal, korta strängar utan "<" eller listor/objekt av sådana (högst tre nivåer). */
function flow_utskick_design_json_flex_ok(mixed $v, int $level): bool
{
    if (is_bool($v) || is_int($v) || is_float($v) || $v === null) {
        return true;
    }
    if (is_string($v)) {
        return strlen($v) <= 100 && flow_utskick_design_json_text_error($v) === '';
    }
    if (!is_array($v) || $level >= 3) {
        return false;
    }
    foreach ($v as $k => $x) {
        if (strlen((string) $k) > 100 || flow_utskick_design_json_text_error((string) $k) !== '' || !flow_utskick_design_json_flex_ok($x, $level + 1)) {
            return false;
        }
    }

    return true;
}

/** design_json: giltig JSON, högst 1,5 MB och godkänd av vitlistan ovan. Ger '' om ok, annars feltext. */
function flow_utskick_design_json_error(string $json): string
{
    if (strlen($json) > FLOW_UTSKICK_DESIGN_MAX_JSON) {
        return 'Designfilen är för stor.';
    }
    if (trim($json) === '') {
        return 'Designfilen saknas.';
    }
    $data = json_decode($json, true, FLOW_UTSKICK_DESIGN_MAX_DEPTH + 20);
    if (json_last_error() === JSON_ERROR_DEPTH) {
        return 'Designen är för djupt nästlad.';
    }
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
        return 'Designfilen är inte giltig.';
    }
    if ($data === []) {
        return ''; // tom design: ingen editorfil
    }
    if (array_is_list($data)) {
        return 'Designfilen är inte giltig.';
    }
    foreach (array_keys($data) as $k) {
        if (!in_array((string) $k, FLOW_UTSKICK_DESIGN_JSON_TOP_KEYS, true)) {
            return 'Designfilen innehåller okänt fält.';
        }
    }
    if (!isset($data['pages']) || !is_array($data['pages']) || $data['pages'] === [] || !array_is_list($data['pages'])) {
        return 'Designfilen saknar sidor.';
    }
    $st = ['nodes' => 0];

    return flow_utskick_design_json_walk($data, 0, $st);
}
/**
 * design_json är data som lagras och laddas om i nästa användares editor. Servern är den ENDA porten (vid skrivning i
 * flow_utskick_design_save/template_save och vid läsning i editorsidan); klienten validerar ingenting. Valideringen är en
 * vitlista på varje nivå (R1-R7), inte en lista över kända fel:
 *  R1  inga nycklar eller strängar med "<" eller styrtecken (utom content, som går till R4), nyckel högst 100 tecken
 *  R2  bara toppnivånycklarna assets, styles, pages, symbols, dataSources; pages en lista med minst ett element
 *  R3  komponent: bara kända nycklar, typer och tagNames, attribut ur vitlistan
 *  R4  content granskas lexikalt (ingen DOM-parser, alltså ingen parserskillnad): varje "<" ska starta en vitlistad tagg
 *  R5  src och href: schemat bara https, mailto eller tel (efter att entiteter avkodats och blanksteg tagits bort)
 *  R6  stilar: inga \, /*, @import, expression(, -moz-binding, behavior:, javascript:, och url( bara mot https
 *  R7  djup- och nodtak
 * En tom design ({} eller []) är tillåten: startmallarna har ingen editorfil och laddas ur sin sanerade design_html.
 */
const FLOW_UTSKICK_DESIGN_JSON_TOP_KEYS = ['assets', 'styles', 'pages', 'symbols', 'dataSources'];
const FLOW_UTSKICK_DESIGN_JSON_TYPES = [
    'default', 'wrapper', 'text', 'textnode', 'link', 'image', 'table', 'row', 'cell', 'thead', 'tbody', 'tfoot', 'head', 'main',
];
const FLOW_UTSKICK_DESIGN_JSON_TAGS = [
    'html', 'head', 'body', 'main', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'colgroup', 'col',
    'p', 'div', 'span', 'a', 'img', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    'ul', 'ol', 'li', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'sub', 'sup', 'small', 'center', 'font', 'blockquote',
];
const FLOW_UTSKICK_DESIGN_JSON_ATTRS = [
    'id', 'class', 'style', 'title', 'alt', 'href', 'src', 'width', 'height', 'align', 'valign', 'bgcolor', 'colspan', 'rowspan',
    'cellpadding', 'cellspacing', 'border', 'target', 'role', 'rel', 'color', 'face', 'size', 'dir', 'lang',
];
/** Nycklar en komponent får ha i design_json (härledda ur webbläsartestet som sparar alla block och RTE-åtgärder). */
const FLOW_UTSKICK_DESIGN_JSON_COMPONENT_KEYS = [
    'type', 'tagName', 'attributes', 'components', 'content', 'classes', 'style', 'void', 'src',
    'docEl', 'head', 'draggable', 'droppable', 'resizable', 'stylable',
];
/** Egenskaper som är komponenter i sig (sidans html- och head-komponent). */
const FLOW_UTSKICK_DESIGN_JSON_COMPONENT_VALUE_KEYS = ['docEl', 'head'];
/** Egenskaper med bool, tal, korta strängar eller listor/objekt av sådana (preset-newsletter sätter t.ex. draggable: ["table"]). */
const FLOW_UTSKICK_DESIGN_JSON_FLEX_KEYS = ['void', 'draggable', 'droppable', 'resizable', 'stylable'];
const FLOW_UTSKICK_DESIGN_JSON_MAX_NODES = 50000;

/** R1 för en sträng. Ger '' om ok. */
function flow_utskick_design_json_text_error(string $s): string
{
    if (str_contains($s, '<') || preg_match('/[\x00-\x08]/', $s) === 1) {
        return 'Designen innehåller otillåtna tecken.';
    }

    return '';
}

/** R5: src och href. */
function flow_utskick_design_json_url_error(string $value): string
{
    $flat = html_entity_decode(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $flat = (string) preg_replace('/[\x00-\x20\x7f\x{a0}\x{200b}-\x{200f}\x{2028}\x{2029}\x{feff}]+/u', '', $flat);
    if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $flat, $m) === 1 && !in_array(strtolower($m[1]), ['https', 'mailto', 'tel'], true)) {
        return 'Designen innehåller otillåten adress (' . strtolower($m[1]) . ').';
    }

    return '';
}

/** R6: en stilsträng. */
function flow_utskick_design_json_style_error(string $css): string
{
    $flat = html_entity_decode($css, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (str_contains($flat, '\\') || str_contains($flat, '/*')
        || preg_match('/@import|expression\s*\(|-moz-binding|(?<![\w-])behavior\s*:|(?:java|vb)script\s*:/i', $flat) === 1) {
        return 'Designen innehåller otillåten stil.';
    }
    $urls = preg_match_all('/url\s*\(/i', $flat);
    $okUrls = preg_match_all('/url\(\s*[\'"]?\s*https:\/\//i', $flat);
    if ($urls !== $okUrls) {
        return 'Designen innehåller otillåten stil (bara https-adresser i url()).';
    }

    return '';
}

/** R6 för en stil som sträng eller som objekt (värdena kontrolleras, nycklarna med R1). */
function flow_utskick_design_json_style_value_error(mixed $style, array &$st): string
{
    if (is_string($style)) {
        return flow_utskick_design_text_style($style);
    }
    if (!is_array($style) || ($style !== [] && array_is_list($style))) {
        return 'Designen innehåller ogiltig stil.';
    }
    foreach ($style as $k => $v) {
        if (++$st['nodes'] > FLOW_UTSKICK_DESIGN_JSON_MAX_NODES) {
            return 'Designen är för stor.';
        }
        $key = (string) $k;
        if (strlen($key) > 100 || ($err = flow_utskick_design_json_text_error($key)) !== '') {
            return 'Designen innehåller otillåtna tecken.';
        }
        if (!is_scalar($v) && $v !== null) {
            return 'Designen innehåller ogiltig stil.';
        }
        $err = flow_utskick_design_text_style((string) $v);
        if ($err !== '') {
            return $err;
        }
    }

    return '';
}

function flow_utskick_design_text_style(string $s): string
{
    $err = flow_utskick_design_json_text_error($s);

    return $err !== '' ? $err : flow_utskick_design_json_style_error($s);
}

/**
 * R4: content granskas lexikalt. Varje "<" måste starta en vitlistad tagg (med vitlistade attribut) eller en vitlistad sluttagg.
 * "<!" och "<?" nekas. "<" följt av något annat (till exempel "<3") är text.
 */
function flow_utskick_design_markup_error(string $s): string
{
    if (preg_match('/[\x00-\x08]/', $s) === 1) {
        return 'Designen innehåller otillåtna tecken.';
    }
    $i = 0;
    $len = strlen($s);
    while ($i < $len && ($p = strpos($s, '<', $i)) !== false) {
        $next = $s[$p + 1] ?? '';
        if ($next !== '' && ctype_alpha($next)) {
            if (preg_match('~\G<([a-z][a-z0-9]{0,15})((?:\s+[a-z][a-z0-9-]{0,40}(?:\s*=\s*(?:"[^"<`]*"|\'[^\'<`]*\'|[^\s"\'=<>`]+))?)*)\s*/?>~i', $s, $m, 0, $p) !== 1) {
                return 'Designen innehåller ogiltig markup.';
            }
            if (!in_array(strtolower($m[1]), FLOW_UTSKICK_DESIGN_TAGS, true)) {
                return 'Designen innehåller otillåten markup (' . strtolower($m[1]) . ').';
            }
            if ($m[2] !== '' && preg_match_all('~\s+([a-z][a-z0-9-]{0,40})(?:\s*=\s*(?:"([^"<`]*)"|\'([^\'<`]*)\'|([^\s"\'=<>`]+)))?~i', $m[2], $attrs, PREG_SET_ORDER) > 0) {
                foreach ($attrs as $a) {
                    $name = strtolower($a[1]);
                    $val = (string) (($a[2] ?? '') !== '' ? $a[2] : (($a[3] ?? '') !== '' ? $a[3] : ($a[4] ?? '')));
                    if (!in_array($name, FLOW_UTSKICK_DESIGN_JSON_ATTRS, true)) {
                        return 'Designen innehåller otillåten markup (attributet ' . $name . ').';
                    }
                    if (in_array($name, ['href', 'src'], true) && ($err = flow_utskick_design_json_url_error($val)) !== '') {
                        return $err;
                    }
                    if ($name === 'style' && ($err = flow_utskick_design_json_style_error($val)) !== '') {
                        return $err;
                    }
                }
            }
            $i = $p + strlen($m[0]);
        } elseif ($next === '/') {
            if (preg_match('~\G</([a-z][a-z0-9]{0,15})\s*>~i', $s, $m, 0, $p) !== 1 || !in_array(strtolower($m[1]), FLOW_UTSKICK_DESIGN_TAGS, true)) {
                return 'Designen innehåller ogiltig markup.';
            }
            $i = $p + strlen($m[0]);
        } elseif ($next === '!' || $next === '?') {
            return 'Designen innehåller ogiltig markup.';
        } else {
            $i = $p + 1;
        }
    }

    return '';
}

/** R1 för alla nycklar och strängar i ett träd utan komponentsemantik. Hanterar också component, symbols, style, src och href. */
function flow_utskick_design_json_walk(mixed $node, int $depth, array &$st, string $key = ''): string
{
    if ($depth > FLOW_UTSKICK_DESIGN_MAX_DEPTH) {
        return 'Designen är för djupt nästlad.';
    }
    if (++$st['nodes'] > FLOW_UTSKICK_DESIGN_JSON_MAX_NODES) {
        return 'Designen är för stor.';
    }
    if (is_string($node)) {
        if (($err = flow_utskick_design_json_text_error($node)) !== '') {
            return $err;
        }
        if ($key === 'src' || $key === 'href') {
            return flow_utskick_design_json_url_error($node);
        }
        if ($key === 'atRuleType' && $node !== '' && $node !== 'media') {
            return 'Designen innehåller otillåten stilregel.';
        }

        return '';
    }
    if (!is_array($node)) {
        return '';
    }
    foreach ($node as $k => $v) {
        $name = (string) $k;
        if (strlen($name) > 100 || ($err = flow_utskick_design_json_text_error($name)) !== '') {
            return 'Designen innehåller otillåtna tecken.';
        }
        if ($name === 'component') {
            $err = flow_utskick_design_component_error($v, $depth + 1, $st);
        } elseif ($name === 'components') {
            $err = flow_utskick_design_component_list_error($v, $depth + 1, $st);
        } elseif ($name === 'symbols') {
            $err = flow_utskick_design_component_list_error($v, $depth + 1, $st);
        } elseif ($name === 'style') {
            $err = flow_utskick_design_json_style_value_error($v, $st);
        } else {
            $err = flow_utskick_design_json_walk($v, $depth + 1, $st, $name);
        }
        if ($err !== '') {
            return $err;
        }
    }

    return '';
}

/** @param mixed $list */
function flow_utskick_design_component_list_error(mixed $list, int $depth, array &$st): string
{
    if (!is_array($list) || ($list !== [] && !array_is_list($list))) {
        return 'Designen innehåller ogiltiga komponenter (components måste vara en lista).';
    }
    foreach ($list as $child) {
        $err = flow_utskick_design_component_error($child, $depth, $st);
        if ($err !== '') {
            return $err;
        }
    }

    return '';
}

/** R3 (med R1, R4, R5, R6): en komponent och rekursivt dess barn. */
function flow_utskick_design_component_error(mixed $c, int $depth, array &$st): string
{
    if ($depth > FLOW_UTSKICK_DESIGN_MAX_DEPTH) {
        return 'Designen är för djupt nästlad.';
    }
    if (++$st['nodes'] > FLOW_UTSKICK_DESIGN_JSON_MAX_NODES) {
        return 'Designen är för stor.';
    }
    if (!is_array($c) || ($c !== [] && array_is_list($c))) {
        return 'Designen innehåller en ogiltig komponent.';
    }
    foreach ($c as $key => $val) {
        $name = (string) $key;
        if (!in_array($name, FLOW_UTSKICK_DESIGN_JSON_COMPONENT_KEYS, true)) {
            return 'Designen innehåller okänt komponentfält (' . substr(preg_replace('/[^\w\-]/', '?', $name) ?? '', 0, 30) . ').';
        }
        switch ($name) {
            case 'type':
                if (!is_string($val) || !in_array($val, FLOW_UTSKICK_DESIGN_JSON_TYPES, true)) {
                    return 'Designen innehåller otillåten komponent.';
                }
                break;
            case 'tagName':
                if (!is_string($val) || !in_array(strtolower(trim($val)), FLOW_UTSKICK_DESIGN_JSON_TAGS, true)) {
                    return 'Designen innehåller otillåten komponent.';
                }
                break;
            case 'attributes':
                if (!is_array($val) || ($val !== [] && array_is_list($val))) {
                    return 'Designen innehåller ogiltiga attribut.';
                }
                foreach ($val as $ak => $av) {
                    $an = (string) $ak;
                    if (!in_array($an, FLOW_UTSKICK_DESIGN_JSON_ATTRS, true)) {
                        return 'Designen innehåller otillåtet attribut.';
                    }
                    if (!is_scalar($av)) {
                        return 'Designen innehåller ogiltiga attribut.';
                    }
                    $as = (string) $av;
                    if (($err = flow_utskick_design_json_text_error($as)) !== '') {
                        return $err;
                    }
                    if (($an === 'src' || $an === 'href') && ($err = flow_utskick_design_json_url_error($as)) !== '') {
                        return $err;
                    }
                    if ($an === 'style' && ($err = flow_utskick_design_json_style_error($as)) !== '') {
                        return $err;
                    }
                }
                break;
            case 'components':
                $err = flow_utskick_design_component_list_error($val, $depth + 1, $st);
                if ($err !== '') {
                    return $err;
                }
                break;
            case 'content':
                if (!is_string($val)) {
                    return 'Designen innehåller ogiltig text.';
                }
                if (($err = flow_utskick_design_markup_error($val)) !== '') {
                    return $err;
                }
                break;
            case 'classes':
                if (!is_array($val) || ($val !== [] && !array_is_list($val))) {
                    return 'Designen innehåller ogiltiga klasser.';
                }
                foreach ($val as $cl) {
                    $err = is_string($cl) ? flow_utskick_design_json_text_error($cl) : flow_utskick_design_json_walk($cl, $depth + 1, $st, 'classes');
                    if ($err !== '') {
                        return $err;
                    }
                }
                break;
            case 'style':
                $err = flow_utskick_design_json_style_value_error($val, $st);
                if ($err !== '') {
                    return $err;
                }
                break;
            case 'src':
                $err = '';
                if (!is_string($val) || ($err = flow_utskick_design_json_text_error($val)) !== '' || ($err = flow_utskick_design_json_url_error($val)) !== '') {
                    return $err !== '' ? $err : 'Designen innehåller ogiltig adress.';
                }
                break;
            default:
                if (in_array($name, FLOW_UTSKICK_DESIGN_JSON_COMPONENT_VALUE_KEYS, true)) {
                    $err = flow_utskick_design_component_error($val, $depth + 1, $st);
                    if ($err !== '') {
                        return $err;
                    }
                } elseif (!flow_utskick_design_json_flex_ok($val, 0)) {
                    return 'Designen innehåller ogiltiga komponentfält.';
                }
        }
    }

    return '';
}

/**
 * Den enda definitionen av "design-kampanj". Frysning (snapshot) och rendering använder båda den, så de
 * alltid väljer samma väg och klickindex stämmer.
 *
 * @param array<string, mixed> $campaign
 */
function flow_utskick_design_is_design(array $campaign): bool
{
    return (string) ($campaign['editor'] ?? 'block') === 'design' && trim((string) ($campaign['design_html'] ?? '')) !== '';
}

/**
 * Visuell kampanj (editor = design), även innan första sparningen (tom design_html). Bekräfta och frysning använder den för att
 * neka en tom visuell kampanj i stället för att tyst behandla den som ett tomt block-brev.
 *
 * @param array<string, mixed> $campaign
 */
function flow_utskick_design_is_visual(array $campaign): bool
{
    return (string) ($campaign['editor'] ?? 'block') === 'design';
}

/** @param array<string, mixed> $campaign */
function flow_utskick_design_editable(array $campaign): bool
{
    // Vitlista: bara utkast som inte bekräftats. Allt annat (även okända statusar) är låst.
    return (string) ($campaign['status'] ?? '') === 'utkast' && (int) ($campaign['confirmed'] ?? 0) === 0;
}

/**
 * Sparar designen på en av kundens kampanjer. Låsta eller bekräftade kampanjer nekas.
 * Ett utkast som redan fått fryst länklista (testsändning) får den nollställd, så den fryses om från nya designen.
 * Utfallet kontrolleras med en SELECT efter UPDATE (rowCount är 0 på MySQL när inget värde ändrats).
 *
 * design_json är bara giltig JSON och används aldrig som HTML. Editorn får aldrig injicera den som markup.
 *
 * @return array{ok:bool, error:string, links:list<string>}
 */
function flow_utskick_design_save(int $campaignId, string $designJson, string $html): array
{
    $fail = static fn (string $why): array => ['ok' => false, 'error' => $why, 'links' => []];
    $locked = 'Kampanjen är låst och kan inte ändras.';
    if (!function_exists('flow_nyhetsbrev_campaign')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    $row = flow_nyhetsbrev_campaign($campaignId);
    if ($row === null) {
        return $fail('Kampanjen finns inte.');
    }
    if (!flow_utskick_design_editable($row)) {
        return $fail($locked);
    }
    $jsonError = flow_utskick_design_json_error($designJson);
    if ($jsonError !== '') {
        return $fail($jsonError);
    }
    $clean = flow_utskick_design_sanitize($html);
    if (!$clean['ok']) {
        return $fail($clean['error']);
    }
    [$pdo] = flow_nyhetsbrev_write();
    $sql = "UPDATE newsletter_campaigns SET editor = 'design', design_json = ?, design_html = ?, links_json = NULL, updated_at = ?
            WHERE tenant_id = ? AND id = ? AND confirmed = 0 AND status = 'utkast'";
    $pdo->prepare($sql)->execute([$designJson, $clean['html'], flow_nyhetsbrev_now(), flow_tenant_param(), $campaignId]);
    $check = $pdo->prepare('SELECT editor, design_json, design_html, status, confirmed FROM newsletter_campaigns WHERE tenant_id = ? AND id = ?');
    $check->execute([flow_tenant_param(), $campaignId]);
    $after = $check->fetch(PDO::FETCH_ASSOC);
    if (!is_array($after)) {
        return $fail('Kampanjen finns inte.');
    }
    if (!flow_utskick_design_editable($after)) {
        return $fail($locked);
    }
    if ((string) $after['editor'] !== 'design' || (string) $after['design_html'] !== $clean['html'] || (string) $after['design_json'] !== $designJson) {
        return $fail('Sparandet kunde inte bekräftas.');
    }

    return ['ok' => true, 'error' => '', 'links' => $clean['links']];
}

/**
 * @return array{editor:string, design_json:string, design_html:string}|null
 */
function flow_utskick_design_load(int $campaignId): ?array
{
    if ($campaignId <= 0) {
        return null;
    }
    if (!function_exists('flow_nyhetsbrev_read')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    $read = flow_nyhetsbrev_read();
    if ($read === null) {
        return null;
    }
    [$pdo] = $read;
    if (!flow_newsletter_has_design_columns($pdo)) {
        return ['editor' => 'block', 'design_json' => '', 'design_html' => '']; // Inte migrerat än: alla brev är block.
    }
    // Den enda läsningen av design_json (upp till 1,5 MB): kampanjhämtningarna i övrigt tar inte med den.
    $stmt = $pdo->prepare('SELECT editor, design_json, design_html FROM newsletter_campaigns WHERE tenant_id = ? AND id = ?');
    $stmt->execute([flow_tenant_param(), $campaignId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }

    return [
        'editor' => (string) ($row['editor'] ?? 'block') === 'design' ? 'design' : 'block',
        'design_json' => (string) ($row['design_json'] ?? ''),
        'design_html' => (string) ($row['design_html'] ?? ''),
    ];
}

/**
 * Läser kampanjens editor, design och läge (för frysning av länkar). Null bara när raden saknas eller inte är kundens.
 * Databasfel bubblar upp: en design-kampanj får aldrig tyst frysas som ett block-brev.
 *
 * @return array{editor:string, design_html:string, status:string, confirmed:int}|null
 */
function flow_utskick_design_fetch(PDO $pdo, int $campaignId): ?array
{
    $cols = flow_newsletter_has_design_columns($pdo) ? 'editor, design_html, status, confirmed' : 'status, confirmed';
    $sql = 'SELECT ' . $cols . ' FROM newsletter_campaigns WHERE tenant_id = ? AND id = ?';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([flow_tenant_param(), $campaignId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }

    return [
        'editor' => (string) ($row['editor'] ?? 'block'),
        'design_html' => (string) ($row['design_html'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'confirmed' => (int) ($row['confirmed'] ?? 0),
    ];
}

// ---- Mallar per kund ------------------------------------------------------------------------------------------

/** @return array{ok:bool, id:int, error:string} */
function flow_utskick_template_save(string $name, string $designJson, string $html, int $id = 0): array
{
    $fail = static fn (string $why): array => ['ok' => false, 'id' => 0, 'error' => $why];
    $name = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $name));
    if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 120) {
        return $fail('Namnet ska vara 1–120 tecken.');
    }
    $jsonError = flow_utskick_design_json_error($designJson);
    if ($jsonError !== '') {
        return $fail($jsonError);
    }
    $clean = flow_utskick_design_sanitize($html);
    if (!$clean['ok']) {
        return $fail($clean['error']);
    }
    if (!function_exists('flow_nyhetsbrev_write')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    [$pdo] = flow_nyhetsbrev_write();
    $now = flow_nyhetsbrev_now();
    if ($id > 0) {
        $sql = 'UPDATE newsletter_templates SET name = ?, design_json = ?, design_html = ?, updated_at = ? WHERE tenant_id = ? AND id = ? AND archived = 0';
        $pdo->prepare($sql)->execute([$name, $designJson, $clean['html'], $now, flow_tenant_param(), $id]);
        // Kontroll med SELECT: rowCount är 0 på MySQL när inget värde ändrats.
        $check = $pdo->prepare('SELECT name, design_json, design_html, archived FROM newsletter_templates WHERE tenant_id = ? AND id = ?');
        $check->execute([flow_tenant_param(), $id]);
        $after = $check->fetch(PDO::FETCH_ASSOC);
        if (!is_array($after) || (int) $after['archived'] !== 0) {
            return $fail('Mallen finns inte.');
        }
        $ok = (string) $after['name'] === $name && (string) $after['design_json'] === $designJson && (string) $after['design_html'] === $clean['html'];

        return $ok ? ['ok' => true, 'id' => $id, 'error' => ''] : $fail('Sparandet kunde inte bekräftas.');
    }
    // Samma lås som övrig kod använder (flow_db_get_lock, per kund) runt räkna-och-infoga, så taket håller vid samtidiga anrop.
    $lock = 'newsletter_tpl_' . flow_tenant_param();
    if (!flow_db_get_lock($pdo, $lock)) {
        return $fail('Försök igen om en stund.');
    }
    try {
        $countSql = 'SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN archived = 0 THEN 1 ELSE 0 END), 0) AS active FROM newsletter_templates WHERE tenant_id = ?';
        $count = $pdo->prepare($countSql);
        $count->execute([flow_tenant_param()]);
        $have = $count->fetch(PDO::FETCH_ASSOC);
        if (!is_array($have)) {
            return $fail('Antalet mallar kunde inte kontrolleras.'); // Fail-closed.
        }
        if ((int) $have['active'] >= FLOW_UTSKICK_TEMPLATE_MAX_ACTIVE || (int) $have['total'] >= FLOW_UTSKICK_TEMPLATE_MAX_TOTAL) {
            return $fail('Det finns för många mallar. Arkivera några först.');
        }
        $sql = 'INSERT INTO newsletter_templates (tenant_id, name, design_json, design_html, created_by, created_at, updated_at, archived)
                VALUES (?, ?, ?, ?, ?, ?, ?, 0)';
        $pdo->prepare($sql)->execute([flow_tenant_param(), $name, $designJson, $clean['html'], substr(flow_nyhetsbrev_actor(), 0, 191), $now, $now]);

        return ['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'error' => ''];
    } finally {
        flow_db_release_lock($pdo, $lock);
    }
}

/** @return list<array{id:int, name:string, updated_at:string}> */
function flow_utskick_template_list(): array
{
    if (!function_exists('flow_nyhetsbrev_read')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    $read = flow_nyhetsbrev_read();
    if ($read === null) {
        return [];
    }
    [$pdo] = $read;
    try {
        $sql = 'SELECT id, name, updated_at FROM newsletter_templates WHERE tenant_id = ? AND archived = 0 ORDER BY name, id LIMIT 200';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([flow_tenant_param()]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach (is_array($rows) ? $rows : [] as $r) {
        $out[] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'updated_at' => (string) $r['updated_at']];
    }

    return $out;
}

/** @return array{id:int, name:string, design_json:string, design_html:string}|null */
function flow_utskick_template_get(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    if (!function_exists('flow_nyhetsbrev_read')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    $read = flow_nyhetsbrev_read();
    if ($read === null) {
        return null;
    }
    [$pdo] = $read;
    try {
        $sql = 'SELECT id, name, design_json, design_html FROM newsletter_templates WHERE tenant_id = ? AND id = ? AND archived = 0';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), $id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return null;
    }
    if (!is_array($r)) {
        return null;
    }

    return ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'design_json' => (string) $r['design_json'], 'design_html' => (string) $r['design_html']];
}

/** Arkiverar (döljer) en mall. Raderar aldrig. */
function flow_utskick_template_archive(int $id): bool
{
    if ($id <= 0) {
        return false;
    }
    if (!function_exists('flow_nyhetsbrev_write')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    [$pdo] = flow_nyhetsbrev_write();
    // Som förr: false om mallen saknas eller redan är arkiverad.
    $before = $pdo->prepare('SELECT archived FROM newsletter_templates WHERE tenant_id = ? AND id = ?');
    $before->execute([flow_tenant_param(), $id]);
    $was = $before->fetchColumn();
    if ($was === false || (int) $was !== 0) {
        return false;
    }
    $sql = 'UPDATE newsletter_templates SET archived = 1, updated_at = ? WHERE tenant_id = ? AND id = ? AND archived = 0';
    $pdo->prepare($sql)->execute([flow_nyhetsbrev_now(), flow_tenant_param(), $id]);
    $check = $pdo->prepare('SELECT archived FROM newsletter_templates WHERE tenant_id = ? AND id = ?');
    $check->execute([flow_tenant_param(), $id]);
    $archived = $check->fetchColumn();

    return $archived !== false && (int) $archived === 1;
}

/**
 * Tre neutrala startmallar (tabellbaserad e-post-HTML, inline-CSS, inga bilder, inga kundnamn).
 * Knapparna saknar länk med flit: kunden sätter den i editorn. Sidfot och avregistrering läggs på av renderaren.
 *
 * @return list<array{key:string, name:string, design_html:string}>
 */
function flow_utskick_seed_templates(): array
{
    $wrap = static fn (string $rows): string => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#ffffff"><tbody>' . $rows . '</tbody></table>';
    $text = static fn (string $t): string => '<tr><td style="padding:8px 24px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#222222">' . $t . '</td></tr>';
    $head = static fn (string $t): string => '<tr><td style="padding:24px 24px 8px 24px;font-family:Arial,Helvetica,sans-serif;font-size:26px;line-height:1.25;color:#111111"><h1 style="margin:0;font-size:26px">' . $t . '</h1></td></tr>';
    $btn = static fn (string $t): string => '<tr><td style="padding:16px 24px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tbody><tr><td bgcolor="#1f4d3a" style="background-color:#1f4d3a;border-radius:6px"><a style="display:inline-block;padding:12px 22px;font-family:Arial,Helvetica,sans-serif;font-size:16px;color:#ffffff;text-decoration:none">' . $t . '</a></td></tr></tbody></table></td></tr>';
    $raw = [
        ['tom', 'Tom', $wrap($text('Hej {{fornamn}},') . $text('Skriv ditt meddelande här.'))],
        ['nyhet', 'Nyhet med rubrik, text och knapp', $wrap($head('Nytt från oss') . $text('Hej {{fornamn}},') . $text('Här berättar vi vad som är nytt. Byt ut texten mot ditt eget budskap.') . $btn('Läs mer'))],
        ['erbjudande', 'Erbjudande', $wrap($head('Ett erbjudande till dig') . $text('Hej {{fornamn}},') . $text('Beskriv erbjudandet, vad det kostar och hur länge det gäller.') . '<tr><td style="padding:8px 24px"><hr style="border:0;border-top:1px solid #dddddd"></td></tr>' . $text('<strong>Gäller till och med:</strong> skriv datum här.') . $btn('Se erbjudandet'))],
    ];
    $out = [];
    foreach ($raw as [$key, $name, $html]) {
        $clean = flow_utskick_design_sanitize($html);
        if (!$clean['ok']) {
            continue; // Aldrig osanerad HTML.
        }
        $out[] = ['key' => $key, 'name' => $name, 'design_html' => $clean['html']];
    }

    return $out;
}

/**
 * Kopierar startmallarna in i kundens egen tabell. Bara när kunden inte har några mallar alls (arkiverade räknas)
 * och bara när funktionen anropas uttryckligen, aldrig vid sidladdning. Ger antal nya mallar.
 */
function flow_utskick_template_install_seeds(): int
{
    if (!function_exists('flow_nyhetsbrev_write')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    [$pdo] = flow_nyhetsbrev_write();
    // Lås per kund: räkna-sedan-infoga får inte ge dubbla startmallar vid samtidiga anrop.
    $lock = 'newsletter_seed_' . flow_tenant_param();
    if (!flow_db_get_lock($pdo, $lock)) {
        return 0;
    }
    try {
        $sql = 'SELECT COUNT(*) FROM newsletter_templates WHERE tenant_id = ?';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([flow_tenant_param()]);
        if ((int) $stmt->fetchColumn() > 0) {
            return 0;
        }
        $added = 0;
        foreach (flow_utskick_seed_templates() as $seed) {
            $res = flow_utskick_template_save($seed['name'], '{}', $seed['design_html']);
            if ($res['ok']) {
                $added++;
            }
        }

        return $added;
    } finally {
        flow_db_release_lock($pdo, $lock);
    }
}
