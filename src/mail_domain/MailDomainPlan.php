<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * E-postautentisering per avsändardomän: den exakta postlistan (DKIM, MAIL FROM, SPF, DMARC). Ren funktion, inget nät, ingen SQL.
 * Post: type, name (FQDN), value, priority (bara MX), action = add | merge (befintlig SPF slås ihop) | ok (redan som önskat).
 */
final class FlowMailDomainPlan
{
    public const SPF_INCLUDE = 'include:amazonses.com';
    /** Förälderidentiteten i SES (eu-north-1): alla underdomäner får skicka utan egen identitet. */
    public const PARENT = 'flowstack.se';
    /** Den delade domänen har redan egen identitet och MX och följer den fulla rutinen. */
    public const SHARED_DOMAIN = 'app.example.com';
    /** Inkommande SES (eu-west-1). */
    public const INBOUND_MX = 'inbound-smtp.eu-west-1.amazonaws.com';

    /** Äkta underdomän av flowstack.se (inte flowstack.se själv och inte den delade domänen): ingen egen SES-identitet, bara MX. */
    public static function isParentSub(string $domain): bool
    {
        $d = strtolower(trim($domain));

        return str_ends_with($d, '.' . self::PARENT) && $d !== self::SHARED_DOMAIN;
    }

    public static function dmarcValue(string $rua, bool $strict): string
    {
        return 'v=DMARC1; p=' . ($strict ? 'quarantine' : 'none') . '; rua=mailto:' . $rua;
    }

    /** Lägger SES före sista «all»-mekanismen. En SPF som redan har SES lämnas orörd. Aldrig två SPF-poster. */
    public static function mergeSpf(string $existing): string
    {
        $e = trim($existing);
        if (str_contains($e, self::SPF_INCLUDE)) {
            return $e;
        }
        if (preg_match('/^(.*?)\s+([~+?-]?all)\s*$/i', $e, $m) === 1) {
            return $m[1] . ' ' . self::SPF_INCLUDE . ' ' . $m[2];
        }

        return $e . ' ' . self::SPF_INCLUDE . ' ~all';
    }

    /** Styrka på p=: reject 2, quarantine 1, annars 0. Används så att en strängare befintlig DMARC aldrig mjukas upp. */
    private static function strength(string $dmarc): int
    {
        return preg_match('/\bp=(reject|quarantine)\b/i', $dmarc, $m) === 1 ? (strtolower($m[1]) === 'reject' ? 2 : 1) : 0;
    }

    /**
     * @param list<string> $tokens DKIM-tokens (tomma tills SES-identiteten finns)
     * @param list<array{type:string,name:string,value:string}> $existing Poster som redan finns i zonen (valfritt)
     * @return list<array{type:string,name:string,value:string,priority:int,action:string}>
     */
    public static function records(string $domain, string $region, array $tokens, array $existing, bool $verified, string $rua): array
    {
        if (self::isParentSub($domain)) {
            // Förälderidentiteten täcker utskick (ingen DKIM, MAIL FROM, SPF eller DMARC här). Egna DNS-poster på värden gör att wildcard-MX inte
            // gäller, så inkommande kräver en explicit MX. Finns redan en MX på namnet (vilket värde som helst) rörs den aldrig.
            $has = array_filter($existing, static fn (array $r): bool => strtoupper($r['type']) === 'MX' && strtolower($r['name']) === strtolower($domain));

            return [['type' => 'MX', 'name' => $domain, 'value' => self::INBOUND_MX, 'priority' => 10, 'action' => $has === [] ? 'add' : 'ok']];
        }
        $out = [];
        $has = static function (string $type, string $name) use ($existing): array {
            return array_values(array_filter($existing, static fn (array $r): bool => strtoupper($r['type']) === $type && strtolower($r['name']) === $name));
        };
        $add = static function (string $type, string $name, string $value, int $prio = 0, string $action = 'add') use (&$out): void {
            $out[] = ['type' => $type, 'name' => $name, 'value' => $value, 'priority' => $prio, 'action' => $action];
        };
        // Finns posten med annat värde ska den uppdateras på samma namn, aldrig läggas till som en andra.
        $act = static fn (array $found, string $value): string => self::same($found, $value) ? 'ok' : ($found === [] ? 'add' : 'update');
        foreach ($tokens as $t) {
            $name = $t . '._domainkey.' . $domain;
            $value = $t . '.dkim.amazonses.com';
            $add('CNAME', $name, $value, 0, $act($has('CNAME', $name), $value));
        }
        $mf = 'mail.' . $domain;
        $mx = 'feedback-smtp.' . $region . '.amazonses.com';
        $add('MX', $mf, $mx, 10, $act($has('MX', $mf), $mx));
        $mfSpf = 'v=spf1 ' . self::SPF_INCLUDE . ' ~all';
        $add('TXT', $mf, $mfSpf, 0, $act($has('TXT', $mf), $mfSpf));
        $spf = array_values(array_filter($has('TXT', $domain), static fn (array $r): bool => str_starts_with(strtolower($r['value']), 'v=spf1')));
        if ($spf === []) {
            $add('TXT', $domain, $mfSpf);
        } else {
            $merged = self::mergeSpf($spf[0]['value']);
            $add('TXT', $domain, $merged, 0, $merged === $spf[0]['value'] ? 'ok' : 'merge');
        }
        $dm = '_dmarc.' . $domain;
        $want = self::dmarcValue($rua, $verified);
        $cur = array_values(array_filter($has('TXT', $dm), static fn (array $r): bool => str_starts_with(strtolower($r['value']), 'v=dmarc1')));
        if ($cur !== [] && self::strength($cur[0]['value']) > self::strength($want)) {
            $want = $cur[0]['value']; // strängare redan: rör inte
        }
        $add('TXT', $dm, $want, 0, $act($cur, $want));

        return $out;
    }

    /** @param list<array{value:string}> $found */
    private static function same(array $found, string $value): bool
    {
        foreach ($found as $r) {
            if (strtolower(rtrim($r['value'], '.')) === strtolower($value)) {
                return true;
            }
        }

        return false;
    }
}
