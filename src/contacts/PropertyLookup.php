<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

require_once dirname(__DIR__) . '/kontakt_ext.php';

/**
 * Uppslag av postort och fastighet. Standard är av i test och när providern är off.
 * Rot-implementationen kan bytas när spår 1:s gränssnitt finns.
 */
interface FlowPropertyLookup
{
    /** @return array{postal_code:string,city:string,fastighetsbeteckning:string} */
    public function lookup(string $street, string $postal = ''): array;
}

final class FlowOffPropertyLookup implements FlowPropertyLookup
{
    public function lookup(string $street, string $postal = ''): array
    {
        unset($street, $postal);

        return ['postal_code' => '', 'city' => '', 'fastighetsbeteckning' => ''];
    }
}

final class FlowStaticPropertyLookup implements FlowPropertyLookup
{
    /** @param array<string, mixed> $map */
    public function __construct(private array $map)
    {
    }

    public function lookup(string $street, string $postal = ''): array
    {
        unset($postal);
        $key = function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key($street) : '';
        $hit = $key !== '' && is_array($this->map[$key] ?? null) ? $this->map[$key] : [];

        return function_exists('flow_kontakt_lookup_shape')
            ? flow_kontakt_lookup_shape($hit)
            : [
                'postal_code' => trim((string) ($hit['postal_code'] ?? $hit['postnummer'] ?? '')),
                'city' => trim((string) ($hit['city'] ?? $hit['ort'] ?? '')),
                'fastighetsbeteckning' => trim((string) ($hit['fastighetsbeteckning'] ?? '')),
            ];
    }
}

final class FlowRotPropertyLookup implements FlowPropertyLookup
{
    public function lookup(string $street, string $postal = ''): array
    {
        $empty = ['postal_code' => '', 'city' => '', 'fastighetsbeteckning' => ''];
        $file = dirname(__DIR__) . '/address_lookup.php';
        if (is_file($file)) {
            require_once $file;
        }
        if (!function_exists('flow_rot_data_scraping_file') || !function_exists('flow_rot_class_address_search')) {
            return $empty;
        }
        if (flow_rot_data_scraping_file() === '' && !class_exists('LantmaterietAPI', false)) {
            return $empty;
        }
        $query = trim($street . ($postal !== '' ? ' ' . $postal : ''));
        $raw = flow_rot_class_address_search($query);
        if (!is_array($raw) || $raw === []) {
            return $empty;
        }
        $norm = [];
        if (function_exists('flow_rot_pick_lookup') && function_exists('flow_rot_lookup_rows')) {
            $pick = flow_rot_pick_lookup(flow_rot_lookup_rows($raw), $query, '');
            if (empty($pick['accepted']) || !is_array($pick['norm'] ?? null)) {
                return $empty;
            }
            $norm = $pick['norm'];
        } elseif (function_exists('flow_rot_normalize_lookup')) {
            $norm = flow_rot_normalize_lookup($raw);
        }
        if (function_exists('flow_ordrar_lookup_from_rot')) {
            $norm = flow_ordrar_lookup_from_rot($norm);
        }
        if (empty($norm['lookup_exact'])) {
            return $empty;
        }
        $found = [
            'postal_code' => (string) ($norm['postnummer'] ?? $norm['postal_code'] ?? ''),
            'city' => (string) ($norm['ort'] ?? $norm['city'] ?? ''),
            'fastighetsbeteckning' => (string) ($norm['fastighetsbeteckning'] ?? ''),
        ];

        return function_exists('flow_kontakt_lookup_shape') ? flow_kontakt_lookup_shape($found) : $found;
    }
}

function flow_contacts_property_lookup(): FlowPropertyLookup
{
    $injected = $GLOBALS['_FLOW_PROPERTY_LOOKUP'] ?? null;
    if ($injected instanceof FlowPropertyLookup) {
        return $injected;
    }
    $provider = 'rot';
    $map = [];
    if (function_exists('flow_config')) {
        $cfg = flow_config();
        $block = is_array($cfg['kontakter'] ?? null) ? $cfg['kontakter'] : [];
        $provider = trim((string) ($block['lookup_provider'] ?? 'rot'));
        $map = is_array($block['lookup_static'] ?? null) ? $block['lookup_static'] : [];
    }
    // Fastighetsuppslaget (Lantmäteriet/ROT) är kundkod: kund utan katalognyckeln `lantmateriet` får inget uppslag (etapp 9).
    if ($provider === 'rot' && !flow_kontakt_lm_enabled()) {
        return new FlowOffPropertyLookup();
    }
    if ($provider === 'off' || $provider === '') {
        return new FlowOffPropertyLookup();
    }
    if ($provider === 'static') {
        return new FlowStaticPropertyLookup($map);
    }
    if ($provider !== 'rot') {
        return new FlowOffPropertyLookup();
    }

    return new FlowRotPropertyLookup();
}
