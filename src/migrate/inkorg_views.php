<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * Vyer ur data/inkorg/rules.json. Listor och etiketter i samma fil lämnas.
 * position behåller menyns ordning.
 */

function flow_migrate_inkorg_views_module(): array
{
    return flow_migrate_declare(
        'inkorg_views',
        'inkorg_views',
        'data/inkorg/rules.json',
        'view_id',
        ['view_id', 'name', 'position', 'payload', 'filter', 'priority'],
        <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_views (
    view_id VARCHAR(64) NOT NULL,
    tenant_id INT NOT NULL,
    name VARCHAR(80) NOT NULL,
    position INT NOT NULL,
    payload LONGTEXT NOT NULL,
    filter LONGTEXT NOT NULL,
    priority INT NOT NULL DEFAULT 0,
    PRIMARY KEY (view_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_views (
    view_id TEXT PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    position INTEGER NOT NULL,
    payload TEXT NOT NULL,
    filter TEXT NOT NULL DEFAULT '',
    priority INTEGER NOT NULL DEFAULT 0
)
SQL
    );
}

/**
 * Vyerna där appen läser dem: rules.json genom inkorgens egen läsare, som tar sidodokumentet
 * i SQL när inkorgen ligger där. Filen på disk kan då vara äldre. null = läs filen som förut.
 *
 * @return array{views: list<mixed>}|null
 */
function flow_migrate_inkorg_views_source(): ?array
{
    // Återgångsflaggan: sidan läser diskfilen (flow_inkorg_views_read), så omslaget gör det också.
    if (!function_exists('flow_inkorg_json_file') || (function_exists('flow_inkorg_views_json_rollback') && flow_inkorg_views_json_rollback())) {
        return null;
    }
    $doc = flow_inkorg_json_file('rules.json');
    if (is_array($doc) && is_array($doc['views'] ?? null)) {
        return ['views' => array_values($doc['views'])];
    }

    // Sidodokumentet gick inte att läsa: inga vyer (omslaget vägrar), inte den äldre diskfilen.
    return function_exists('flow_inkorg_side_sql') && flow_inkorg_side_sql() ? ['views' => []] : null;
}

/** @param array<string, mixed> $source */
function flow_migrate_inkorg_views_rows(array $source): array
{
    if (isset($source['views']) && is_array($source['views'])) {
        $views = array_values($source['views']);
    } elseif (array_is_list($source)) {
        $views = $source;
    } else {
        $views = [];
    }
    $rows = [];
    $pos = 0;
    foreach ($views as $view) {
        if (!is_array($view)) {
            continue;
        }
        $id = trim((string) ($view['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $filter = is_array($view['filter'] ?? null) ? $view['filter'] : [];
        $filterJson = json_encode($filter, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $priority = $view['priority'] ?? ($filter['priority'] ?? 0);
        $rows[] = [
            'view_id' => $id,
            'name' => trim((string) ($view['name'] ?? '')),
            'position' => $pos,
            'payload' => flow_migrate_payload($view),
            'filter' => is_string($filterJson) ? $filterJson : '',
            'priority' => (int) $priority,
        ];
        $pos++;
    }

    return flow_migrate_project($rows, 'view_id', flow_migrate_inkorg_views_module()['columns']);
}

function flow_migrate_inkorg_views_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_inkorg_views_rows($source));
}
