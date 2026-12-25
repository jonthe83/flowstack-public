<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Delade SQL-bitar för «Senast i kontakt» och tidslinjen. Bara fragment utan tabellnamn; frågorna själva ligger i
 * varje områdes repository (inkorg, påminnelser, bokningar, affärer, anteckningar). Allt är läsning.
 */
final class FlowKontaktAktivitetSql
{
    /**
     * Kontakt-id som jämförs mot contacts.id i en underfråga. contacts är utf8mb4_unicode_ci men affärer och anteckningar är
     * swedish_ci, och två kolumner med olika kollation ger «Illegal mix of collations» i MySQL. Explicit kollation vinner.
     * SQLite (bara testharnessen) har ingen sådan kollation och får kolumnen som den är.
     */
    public static function contactIdExpr(PDO $pdo, string $col = 'contact_id'): string
    {
        if (!flow_sql_ident_ok($col)) {
            throw new InvalidArgumentException('Ogiltig kolumn.');
        }
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return $col;
        }

        return 'CONVERT(' . $col . ' USING utf8mb4) COLLATE utf8mb4_unicode_ci';
    }

    /**
     * Villkor för «raderna efter markören» i en tidslinjekälla sorterad på tid fallande, id fallande.
     * Markör: at = tid (Y-m-d H:i:s), id = radens id (null = hela tiden), incl = ta med rader med exakt samma tid.
     * $atExpr kommer från repositoryt (aldrig indata); $idCol kontrolleras som kolumnnamn.
     *
     * @param array{at:string,id:?string,incl:bool}|null $cursor
     * @return array{sql:string,args:list<mixed>}
     */
    public static function cursorWhere(string $atExpr, string $idCol, ?array $cursor, bool $idNumeric): array
    {
        if ($cursor === null) {
            return ['sql' => '', 'args' => []];
        }
        if (!flow_sql_ident_ok($idCol)) {
            throw new InvalidArgumentException('Ogiltig kolumn.');
        }
        $at = (string) $cursor['at'];
        if ($cursor['id'] !== null) {
            $id = $idNumeric ? (int) $cursor['id'] : (string) $cursor['id'];

            return ['sql' => ' AND (' . $atExpr . ' < ? OR (' . $atExpr . ' = ? AND ' . $idCol . ' < ?))', 'args' => [$at, $at, $id]];
        }

        return ['sql' => ' AND ' . $atExpr . (!empty($cursor['incl']) ? ' <= ?' : ' < ?'), 'args' => [$at]];
    }
}
