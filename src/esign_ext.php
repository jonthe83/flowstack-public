<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kundens krokar för e-signeringen (krok `esign` i kunder/<mapp>/hooks.php): [namn => callable].
 * Kärnan känner inte till fullmakter, nätbolag eller ordrar. Det som är kundunikt hämtas härifrån:
 * - legacy_doc(array $doc): bool        dokumentet är kundens äldre flöde och går inte in i e-signering v2
 * - v2_refused(array $doc): bool        dokumentet får uttryckligen inte göras om till e-signering v2 (standard: inget spärras)
 * - default_title(array $doc): string   rubrik när dokumentet saknar titel och filnamn (standard: «Dokument»)
 * - display_title(array $doc, string $title): ?string  rubrik efter dokumenttyp som går före titeln (null = behåll; standard: ingen)
 * - party_key(array $doc): string       nyckel för samma part, så att äldre osignerat utskick döljs (standard: ingen)
 * - card_address_fallback(array $doc): string  adress till kortet när dokumentet självt saknar den (standard: tom)
 * - brand_kicker(): string              märkestexten på signeringssidorna när fullmakt_brand_kicker() saknas (standard: tom)
 * - fullmakt_brand(): array             fullmaktens varumärke (etapp 11k): kicker_companies, installer_company, text_names, demo_names, installer, installer_legacy (se fullmakt/lib/bootstrap.php; standard: kundens egna bolag)
 * - contact_lines(string $company): list<string>  kontaktraderna på «länken har gått ut»-sidan (standard: kundens första bolag)
 * Saknad krok eller kund utan kundkod: neutralt standardbeteende.
 */
function flow_esign_ext(string $name): ?callable
{
    if (!function_exists('flow_ext')) {
        return null;
    }
    $hooks = flow_ext('esign');
    $hook = is_array($hooks) ? ($hooks[$name] ?? null) : null;

    return is_callable($hook) ? $hook : null;
}

function flow_esign_brand_kicker(): string
{
    if (function_exists('fullmakt_brand_kicker')) {
        return (string) fullmakt_brand_kicker();
    }
    $hook = flow_esign_ext('brand_kicker');

    return $hook !== null ? (string) $hook() : '';
}
