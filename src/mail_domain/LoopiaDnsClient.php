<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/http.php';

/**
 * Loopia XML-RPC (https://api.loopia.se/RPCSERV). Bara getZoneRecords, addSubdomain, addZoneRecord och updateZoneRecord: aldrig radering.
 * Bara zoner i config loopia_dns.zones får skrivas. Saknas nycklar görs inget anrop.
 */
final class FlowLoopiaDnsClient
{
    public const URL = 'https://api.loopia.se/RPCSERV';

    /** @param list<string> $zones */
    public function __construct(private string $user, private string $pass, private array $zones)
    {
    }

    public static function fromSecrets(): self
    {
        $c = flow_mail_domain_secret('loopia-dns.json', 'loopia_dns');
        $zones = array_map(static fn ($z): string => strtolower(trim((string) $z)), (array) flow_mail_domain_cfg('loopia_dns', 'zones', []));

        return new self(trim((string) ($c['username'] ?? '')), trim((string) ($c['password'] ?? '')), array_values(array_filter($zones)));
    }

    public function available(): bool
    {
        return $this->user !== '' && $this->pass !== '';
    }

    /** Apex-zonen i tillåtelselistan som domänen hör till, annars tom sträng. */
    public function zoneFor(string $domain): string
    {
        $d = strtolower($domain);
        foreach ($this->zones as $z) {
            if ($d === $z || str_ends_with($d, '.' . $z)) {
                return $z;
            }
        }

        return '';
    }

    /** FQDN -> underdomän i zonen ('@' = apex). */
    public static function sub(string $fqdn, string $zone): string
    {
        $f = strtolower($fqdn);

        return $f === $zone ? '@' : substr($f, 0, -strlen('.' . $zone));
    }

    private static function xml(mixed $v): string
    {
        if (is_int($v)) {
            return '<value><int>' . $v . '</int></value>';
        }
        if (is_array($v)) {
            $s = '';
            foreach ($v as $k => $x) {
                $s .= '<member><name>' . htmlspecialchars((string) $k, ENT_XML1) . '</name>' . self::xml($x) . '</member>';
            }

            return '<value><struct>' . $s . '</struct></value>';
        }

        return '<value><string>' . htmlspecialchars((string) $v, ENT_XML1 | ENT_SUBSTITUTE) . '</string></value>';
    }

    private static function val(SimpleXMLElement $v): mixed
    {
        $c = $v->children();
        if (count($c) === 0) {
            return (string) $v;
        }
        $n = $c[0];
        switch ($n->getName()) {
            case 'array':
                $o = [];
                foreach ($n->data->value ?? [] as $x) {
                    $o[] = self::val($x);
                }

                return $o;
            case 'struct':
                $o = [];
                foreach ($n->member as $m) {
                    $o[(string) $m->name] = self::val($m->value);
                }

                return $o;
            case 'int':
            case 'i4':
                return (int) $n;
            default:
                return (string) $n;
        }
    }

    /** @return array{ok:bool, value:mixed} ok false vid nätfel, fel i svaret eller saknade nycklar. Lösenordet ligger bara i anropets kropp. */
    private function call(string $method, array $args): array
    {
        if (!$this->available()) {
            return ['ok' => false, 'value' => null];
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><methodCall><methodName>' . $method . '</methodName><params>';
        foreach (array_merge([$this->user, $this->pass], $args) as $a) {
            $xml .= '<param>' . self::xml($a) . '</param>';
        }
        $res = flow_mail_domain_http('POST', self::URL, ['Content-Type: text/xml; charset=UTF-8'], $xml . '</params></methodCall>');
        $doc = (int) ($res['code'] ?? 0) === 200 ? @simplexml_load_string((string) ($res['body'] ?? '')) : false;
        if ($doc === false || isset($doc->fault) || !isset($doc->params->param->value)) {
            return ['ok' => false, 'value' => null];
        }

        return ['ok' => true, 'value' => self::val($doc->params->param->value)];
    }

    /** @return list<array{type:string,name:string,value:string,priority:int,id:int}>|null null vid fel */
    public function records(string $zone, string $fqdn): ?array
    {
        $r = $this->call('getZoneRecords', [$zone, self::sub($fqdn, $zone)]);
        if (!$r['ok'] || !is_array($r['value'])) {
            return null;
        }
        $out = [];
        foreach ($r['value'] as $row) {
            if (is_array($row) && isset($row['type'], $row['rdata'])) {
                $out[] = ['type' => strtoupper((string) $row['type']), 'name' => strtolower($fqdn), 'value' => trim((string) $row['rdata'], '"'), 'priority' => (int) ($row['priority'] ?? 0), 'id' => (int) ($row['record_id'] ?? 0)];
            }
        }

        return $out;
    }

    public function addSubdomain(string $zone, string $fqdn): bool
    {
        return ($this->call('addSubdomain', [$zone, self::sub($fqdn, $zone)])['value'] ?? '') === 'OK';
    }

    /** @param array{type:string,value:string,priority:int} $rec */
    public function add(string $zone, string $fqdn, array $rec): bool
    {
        return $this->write('addZoneRecord', $zone, $fqdn, $rec, null);
    }

    /** @param array{type:string,value:string,priority:int} $rec */
    public function update(string $zone, string $fqdn, array $rec, int $recordId): bool
    {
        return $this->write('updateZoneRecord', $zone, $fqdn, $rec, $recordId);
    }

    private function write(string $method, string $zone, string $fqdn, array $rec, ?int $id): bool
    {
        if ($this->zoneFor($fqdn) !== $zone || $zone === '') { // sista spärren: aldrig utanför tillåtelselistan
            return false;
        }
        $r = ['type' => $rec['type'], 'ttl' => 3600, 'priority' => (int) $rec['priority'], 'rdata' => $rec['value']];
        if ($id !== null) {
            $r['record_id'] = $id;
        }

        return ($this->call($method, [$zone, self::sub($fqdn, $zone), $r])['value'] ?? '') === 'OK';
    }
}
