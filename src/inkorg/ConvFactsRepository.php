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

/**
 * Snäv läsning för flow_inkorg_hs_open_cap: arkivets conv-fakta för många id i några IN-frågor
 * (i stället för en SELECT per rad). Läser bara flow_hs_import_conv, alltid med tenant_id.
 */
final class ConvFactsRepository
{
    private const CHUNK = 200;

    /**
     * @param list<string> $ids hsi-id:n
     * @param callable(array<string, mixed>): array{mail: int, closed: bool} $factsOf räknar fakta ur en conv; payloaden släpps direkt (minne)
     * @return array<string, array{mail: int, closed: bool}> id => fakta; id utan rad (eller med trasig payload) saknas
     */
    public static function factsByIds(PDO $pdo, array $ids, callable $factsOf): array
    {
        $out = [];
        $ids = array_values(array_unique(array_filter($ids, static fn ($id): bool => preg_match('/^hsi-[a-f0-9]{16}$/', (string) $id) === 1)));
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = flow_tenant_query($pdo, 'SELECT id, payload FROM flow_hs_import_conv WHERE tenant_id = ? AND id IN (' . $in . ')', $chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $conv = json_decode((string) ($row['payload'] ?? ''), true);
                if (is_array($conv) && $conv !== []) {
                    $out[(string) $row['id']] = $factsOf($conv);
                }
            }
        }

        return $out;
    }
}
