<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/HttpGate.php';

/**
 * Utbytbar port för geokod (ArcGIS) och Grok. Live anropar samma funktioner som tidigare.
 * Av och test gör inget nätanrop. xAI-transporten ligger kvar i address_extract.php.
 */
interface FlowAddressExtractRemote
{
    /** @return list<array<string, mixed>> */
    public function geocode(string $company, string $address): array;

    /** @return array<string, mixed> */
    public function grok(string $company, string $name, string $street): array;
}

final class FlowAddressExtractRemoteOff implements FlowAddressExtractRemote
{
    public function geocode(string $company, string $address): array
    {
        unset($company, $address);

        return [];
    }

    public function grok(string $company, string $name, string $street): array
    {
        unset($company, $name, $street);

        return [];
    }
}

final class FlowAddressExtractRemoteTest implements FlowAddressExtractRemote
{
    public function geocode(string $company, string $address): array
    {
        $GLOBALS['_FLOW_ADDRESS_REMOTE_CALLS'][] = ['geocode', $company, $address];

        return [];
    }

    public function grok(string $company, string $name, string $street): array
    {
        $GLOBALS['_FLOW_ADDRESS_REMOTE_CALLS'][] = ['grok', $company, $name, $street];

        return [];
    }
}

final class FlowAddressExtractRemoteLive implements FlowAddressExtractRemote
{
    public function geocode(string $company, string $address): array
    {
        if (flow_address_http_locked()) {
            return [];
        }

        return flow_address_geocode_live($company, $address);
    }

    public function grok(string $company, string $name, string $street): array
    {
        if (flow_address_http_locked() || !function_exists('flow_address_grok_live')) {
            return [];
        }
        $hit = flow_address_grok_live($company, $name, $street);

        return is_array($hit) ? $hit : [];
    }
}

function flow_address_extract_remote_is_safe(FlowAddressExtractRemote $remote): bool
{
    $class = $remote::class;

    return $class === FlowAddressExtractRemoteOff::class || $class === FlowAddressExtractRemoteTest::class;
}

function flow_address_extract_remote(): FlowAddressExtractRemote
{
    $injected = $GLOBALS['_FLOW_ADDRESS_EXTRACT_REMOTE'] ?? null;
    if ($injected instanceof FlowAddressExtractRemote) {
        if (flow_address_http_locked() && !flow_address_extract_remote_is_safe($injected)) {
            return new FlowAddressExtractRemoteOff();
        }

        return $injected;
    }
    $mode = getenv('FLOW_ADDRESS_INTEGRATION');
    $forced = $GLOBALS['_FLOW_ADDRESS_HTTP'] ?? null;
    if ($mode === 'test' || $forced === 'test') {
        return new FlowAddressExtractRemoteTest();
    }
    if (!flow_address_http_enabled()) {
        return new FlowAddressExtractRemoteOff();
    }

    return new FlowAddressExtractRemoteLive();
}


/** @return list<array<string, mixed>> */
function flow_address_geocode_live(string $company, string $address): array
{
    // Tester och FLOW_ISOLATION får inte bygga ArcGIS-anropet.
    // I drift är hämtningen samma flow_ordrar_http_json som på main.
    if (flow_address_http_locked()) {
        return [];
    }
    // Tidsboxen för ortuppslaget (flow_reminder_ort_timebox): ingen tid kvar, inget anrop.
    $timeout = function_exists('flow_reminder_ort_timeout_cap') ? flow_reminder_ort_timeout_cap(6) : 6;
    if ($timeout < 1) {
        return [];
    }
    [$xmin, $ymin, $xmax, $ymax] = flow_address_bbox($company);
    $url = 'https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/findAddressCandidates?' . http_build_query([
        'singleLine' => $address,
        'f' => 'json',
        'maxLocations' => 3,
        'outSR' => 4326,
        'countryCode' => 'SE',
        'outFields' => 'Postal,City,Region',
        'searchExtent' => $xmin . ',' . $ymin . ',' . $xmax . ',' . $ymax,
    ], '', '&', PHP_QUERY_RFC3986);
    $t0 = microtime(true);
    $json = function_exists('flow_ordrar_http_json') ? flow_ordrar_http_json($url, $timeout) : null;
    // Syns i ext= i fellogg (geocode:ms/n), annars försvinner upp till 6 s per adress i osynlig tid.
    if (function_exists('flow_ext_add')) {
        flow_ext_add('geocode', (microtime(true) - $t0) * 1000, 'arcgis');
    }
    if (!is_array($json)) {
        return [];
    }
    $out = [];
    foreach (is_array($json['candidates'] ?? null) ? $json['candidates'] : [] as $cand) {
        if (!is_array($cand)) {
            continue;
        }
        $loc = is_array($cand['location'] ?? null) ? $cand['location'] : [];
        $attr = is_array($cand['attributes'] ?? null) ? $cand['attributes'] : [];
        $out[] = [
            'score' => (float) ($cand['score'] ?? 0),
            'lon' => isset($loc['x']) ? (float) $loc['x'] : 0.0,
            'lat' => isset($loc['y']) ? (float) $loc['y'] : 0.0,
            'postal' => (string) ($attr['Postal'] ?? $attr['postal'] ?? ''),
            'city' => (string) ($attr['City'] ?? $attr['city'] ?? ''),
        ];
    }
    return $out;
}
