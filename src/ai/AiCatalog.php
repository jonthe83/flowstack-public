<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Vad AI-medarbetaren känner till: appar, rättighetsnycklar och loggtyper. Enda sanningen, så att repo, gateway och
 * (senare) formulär släpper in samma nycklar. Allt annat än nycklarna här ignoreras. Rättigheterna är av tills en
 * admin sparar dem. De låsta nycklarna lagras aldrig och är alltid false.
 */
final class AiCatalog
{
    /** @var array<string, string> app => visningsnamn */
    public const APPS = [
        'inkorg' => 'Inkorg',
        'kontakter' => 'Kontakter',
        'attgora' => 'Att göra',
        'kalender' => 'Kalender',
        'salj' => 'Sälj',
        'flowstack' => 'Flowstack',
        'ovrigt' => 'Övrigt',
    ];

    /** @var array<string, array{0: string, 1: string}> nyckel => [grupp (read, do, out), text] */
    public const PERMS = [
        'read.inkorg' => ['read', 'Läsa Inkorg'],
        'read.kontakter' => ['read', 'Läsa Kontakter'],
        'read.kalender' => ['read', 'Läsa Kalender'],
        'read.attgora' => ['read', 'Läsa Att göra'],
        'read.salj' => ['read', 'Läsa Sälj'],
        'read.ekonomi' => ['read', 'Läsa Ekonomi'],
        'do.reply_suggest' => ['do', 'Föreslå svar'],
        'do.summarize' => ['do', 'Sammanfatta'],
        'do.label' => ['do', 'Märka ärenden'],
        'do.task_create' => ['do', 'Skapa uppgifter'],
        'do.contact_edit' => ['do', 'Rätta kontakter'],
        'do.book' => ['do', 'Boka'],
        'out.draft_mail' => ['out', 'Skriva mejlutkast'],
        'out.draft_sms' => ['out', 'Skriva sms-utkast'],
        'out.draft_quote' => ['out', 'Skriva offertutkast'],
    ];

    /** Låsta nycklar: visas men kan aldrig sparas och är alltid false. */
    public const LOCKED = ['out.send_direct', 'out.delete_export'];

    /** @var list<string> */
    public const LOG_KINDS = ['gjort', 'utkast', 'forslag', 'paus', 'aterupptag', 'tak', 'rattighet', 'konto', 'installning', 'godkand', 'avvisad'];

    /** @var array<string, array{0: string, 1: string, 2: string}> utkastets typ => [visningsnamn, rättighetsnyckel, loggtext] */
    public const DRAFT_KINDS = [
        'mail' => ['Mejl', 'out.draft_mail', 'Mejlutkast'],
        'sms' => ['SMS', 'out.draft_sms', 'Sms-utkast'],
        'quote' => ['Offert', 'out.draft_quote', 'Offertutkast'],
    ];

    /** Utkastets status: väntar, godkänd, avvisad. Ett beslut är slutgiltigt (en atomär övergång från «vantar»). */
    public const DRAFT_STATUS = ['vantar', 'godkand', 'avvisad'];

    public static function isDraftKind(string $kind): bool
    {
        return isset(self::DRAFT_KINDS[$kind]);
    }

    public static function isApp(string $app): bool
    {
        return isset(self::APPS[$app]);
    }

    public static function isLocked(string $key): bool
    {
        return in_array($key, self::LOCKED, true);
    }

    /** Nyckel som får sparas: i katalogen och inte låst. */
    public static function isPermKey(string $key): bool
    {
        return isset(self::PERMS[$key]) && !self::isLocked($key);
    }

    /** Beviljad? Okänd och låst nyckel ger alltid false, saknad rad ger förvalet (false). @param array<string, bool> $stored */
    public static function granted(string $key, array $stored): bool
    {
        return self::isPermKey($key) && ($stored[$key] ?? false) === true;
    }

    /** Loggtyp för ett lyckat anrop efter rättighetens grupp. */
    public static function logKindFor(string $permKey): string
    {
        return match (self::PERMS[$permKey][0] ?? '') {
            'out' => 'utkast',
            'read' => 'forslag',
            default => 'gjort',
        };
    }
}
