<?php

/**
 * Artikeluppslag.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxArtiklar
{
    /** Artikelnummer från fortnox_config, samma karta som orderraderna. */
    public function configuredArticle(string $key): string
    {
        return trim((string) ($this->articles[$key] ?? ''));
    }

    /**
     * Slår upp en artikel med samma GET som övriga Fortnox-anrop.
     * Direkt /articles/{nummer} först. Vid 404 eller ett tomt 200-svar
     * samma lista som ordrar använder: http_build_query, limit och page,
     * filtrerat på articlenumber.
     *
     * @return array{http:int,direct_http:int,list_http:?int,reason:string,lookup:string,article:?array,detail:string}
     */
    public function probeArticle(string $number): array
    {
        $number = trim($number);
        $empty = [
            'http' => 0,
            'direct_http' => 0,
            'list_http' => null,
            'reason' => 'other',
            'lookup' => '',
            'article' => null,
            'detail' => 'Artikelnummer saknas.',
        ];
        if ($number === '') {
            return $empty;
        }
        $direct = $this->articleGet('/articles/' . rawurlencode($number));
        if ($direct['reason'] === 'auth') {
            return $this->articleProbe($direct, null, '', null);
        }
        $article = $this->articleFromPayload($direct['data'], $number, '');
        if ($direct['reason'] === 'ok' && is_array($article)) {
            return $this->articleProbe($direct, null, 'direct', $article);
        }
        if ($direct['reason'] === 'other') {
            return $this->articleProbe($direct, null, '', null);
        }
        $list = $this->articleFindInList(['articlenumber' => $number], $number, '');
        if ($list['reason'] === 'auth' || ($list['reason'] === 'other' && $list['http'] >= 400)) {
            return [
                'http' => $list['http'],
                'direct_http' => $direct['http'],
                'list_http' => $list['http'],
                'reason' => $list['reason'],
                'lookup' => '',
                'article' => null,
                'detail' => $list['detail'],
            ];
        }
        if (is_array($list['article'])) {
            return [
                'http' => $list['http'],
                'direct_http' => $direct['http'],
                'list_http' => $list['http'],
                'reason' => 'found',
                'lookup' => 'articlenumber',
                'article' => $list['article'],
                'detail' => '',
            ];
        }
        $reason = $direct['reason'] === 'not_found' ? 'not_found' : 'not_found';
        $detail = $direct['detail'] !== '' ? $direct['detail'] : 'ingen träff';
        return [
            'http' => $direct['http'] >= 400 ? $direct['http'] : $list['http'],
            'direct_http' => $direct['http'],
            'list_http' => $list['http'],
            'reason' => $reason,
            'lookup' => '',
            'article' => null,
            'detail' => $detail,
        ];
    }

    /**
     * Beskrivningssökning med samma query-byggare som orderlistan, sida för sida.
     *
     * @return array{http:int,direct_http:int,list_http:?int,reason:string,lookup:string,article:?array,detail:string}
     */
    public function probeArticleByDescription(string $description): array
    {
        $description = trim($description);
        if ($description === '') {
            return [
                'http' => 0,
                'direct_http' => 0,
                'list_http' => null,
                'reason' => 'other',
                'lookup' => '',
                'article' => null,
                'detail' => 'Beskrivning saknas.',
            ];
        }
        $fold = function_exists('flow_sigen_articles_fold')
            ? flow_sigen_articles_fold($description)
            : strtolower($description);
        $list = $this->articleFindInList(['description' => $description], '', $fold);
        return [
            'http' => $list['http'],
            'direct_http' => 0,
            'list_http' => $list['http'],
            'reason' => $list['reason'] === 'found' ? 'found' : $list['reason'],
            'lookup' => $list['reason'] === 'found' ? 'description' : '',
            'article' => $list['article'],
            'detail' => $list['reason'] === 'found' ? '' : ($list['detail'] !== '' ? $list['detail'] : 'ingen träff'),
        ];
    }

    /** @return array<string,mixed>|null */
    public function getArticle(string $number): ?array
    {
        $probe = $this->probeArticle($number);
        if ($probe['reason'] === 'found') {
            return $probe['article'];
        }
        if ($probe['reason'] === 'not_found') {
            return null;
        }
        throw new FortnoxApiException(
            $probe['detail'] !== '' ? $probe['detail'] : 'Fortnox-fel.',
            $probe['http']
        );
    }

    /** @return list<array<string,mixed>> */
    public function searchArticles(string $description): array
    {
        $probe = $this->probeArticleByDescription($description);
        if ($probe['reason'] === 'auth' || ($probe['reason'] === 'other' && $probe['http'] >= 400)) {
            throw new FortnoxApiException(
                $probe['detail'] !== '' ? $probe['detail'] : 'Fortnox-fel.',
                $probe['http']
            );
        }
        return is_array($probe['article']) ? [$probe['article']] : [];
    }

    /** @param array{http:int,reason:string,detail:string} $direct */
    private function articleProbe(array $direct, ?int $listHttp, string $lookup, ?array $article): array
    {
        $reason = $direct['reason'] === 'ok' && is_array($article) ? 'found' : $direct['reason'];
        if ($reason === 'ok') {
            $reason = 'other';
        }
        return [
            'http' => $direct['http'],
            'direct_http' => $direct['http'],
            'list_http' => $listHttp,
            'reason' => $reason,
            'lookup' => $lookup,
            'article' => $article,
            'detail' => $reason === 'found' ? '' : $direct['detail'],
        ];
    }

    /** @return array{http:int,data:array<string,mixed>,reason:string,detail:string} */
    private function articleGet(string $path): array
    {
        flow_fortnox_article_pause();
        try {
            $data = $this->request('GET', $path);
            return [
                'http' => 200,
                'data' => is_array($data) ? $data : [],
                'reason' => 'ok',
                'detail' => '',
            ];
        } catch (FortnoxApiException $e) {
            return [
                'http' => $e->httpStatus,
                'data' => [],
                'reason' => flow_fortnox_article_lookup_reason($e->httpStatus, $e->fortnoxCode, $e->getMessage()),
                'detail' => flow_fortnox_article_safe_detail($e->getMessage()),
            ];
        }
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>|null
     */
    private function articleFromPayload(array $data, string $number, string $descriptionFold): ?array
    {
        $one = $data['Article'] ?? null;
        if (!is_array($one) && isset($data['ArticleNumber'])) {
            $one = $data;
        }
        if (is_array($one) && ($number === '' || trim((string) ($one['ArticleNumber'] ?? '')) === $number)) {
            if ($descriptionFold === '' || $this->articleFold((string) ($one['Description'] ?? '')) === $descriptionFold) {
                return $one;
            }
        }
        return null;
    }

    /**
     * @param array<string,scalar> $query
     * @return array{http:int,reason:string,article:?array,detail:string}
     */
    private function articleFindInList(array $query, string $number, string $descriptionFold): array
    {
        $page = 1;
        $lastHttp = 0;
        $lastDetail = '';
        do {
            $params = ['limit' => 100, 'page' => $page];
            foreach ($query as $key => $value) {
                $params[$key] = $value;
            }
            $res = $this->articleGet('/articles?' . http_build_query($params));
            $lastHttp = $res['http'];
            $lastDetail = $res['detail'];
            if ($res['reason'] === 'auth' || ($res['reason'] === 'other' && $res['http'] >= 400)) {
                return ['http' => $res['http'], 'reason' => $res['reason'], 'article' => null, 'detail' => $res['detail']];
            }
            $rows = $res['data']['Articles'] ?? [];
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $gotNumber = trim((string) ($row['ArticleNumber'] ?? ''));
                    if ($number !== '' && $gotNumber === $number) {
                        return ['http' => 200, 'reason' => 'found', 'article' => $row, 'detail' => ''];
                    }
                    if ($descriptionFold !== '' && $this->articleFold((string) ($row['Description'] ?? '')) === $descriptionFold) {
                        return ['http' => 200, 'reason' => 'found', 'article' => $row, 'detail' => ''];
                    }
                }
            }
            $meta = is_array($res['data']['MetaInformation'] ?? null) ? $res['data']['MetaInformation'] : [];
            $pages = (int) ($meta['@TotalPages'] ?? $meta['TotalPages'] ?? 1);
            if ($pages < 1) {
                $pages = 1;
            }
            $page++;
        } while ($page <= $pages && $page <= 20);
        return [
            'http' => $lastHttp,
            'reason' => 'not_found',
            'article' => null,
            'detail' => $lastDetail !== '' ? $lastDetail : 'ingen träff',
        ];
    }

    private function articleFold(string $value): string
    {
        if (function_exists('flow_sigen_articles_fold')) {
            return flow_sigen_articles_fold($value);
        }
        $value = trim($value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }
}
