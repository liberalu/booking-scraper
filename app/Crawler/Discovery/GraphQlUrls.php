<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\Parsers\Pegasas\GraphQl;

final class GraphQlUrls
{
    private const string SUB_PARAM = '_sub';
    private const int NOT_SUBDIVIDED = 0;

    /**
     * @param list<string> $categoryIds
     */
    public static function buildPageUrl(
        string $baseUrl,
        array $categoryIds,
        int $pageSize,
        int $page,
        int $subdivisionDepth = self::NOT_SUBDIVIDED,
    ): string {
        $query = sprintf(
            '{products(filter:{%s},pageSize:%d,currentPage:%d){total_count items{%s}}}',
            self::categoryFilter($categoryIds),
            $pageSize,
            $page,
            GraphQl::PRODUCT_FIELDS,
        );
        $params = [
            'query' => $query,
        ];
        if ($subdivisionDepth > self::NOT_SUBDIVIDED) {
            $params[self::SUB_PARAM] = $subdivisionDepth;
        }

        return rtrim($baseUrl, '/') . '/graphql?' . http_build_query($params);
    }

    /**
     * @return array{page: int, page_size: int, subdivision_depth: int}
     */
    public static function parsePageUrl(string $url): array
    {
        $params = QueryString::parse($url);
        $text = $params['query'] ?? '';

        return [
            'page' => self::intAfter($text, 'currentPage:'),
            'page_size' => self::intAfter($text, 'pageSize:'),
            'subdivision_depth' => (int) ($params[self::SUB_PARAM] ?? 0),
        ];
    }

    /**
     * @param list<string> $categoryIds
     */
    private static function categoryFilter(array $categoryIds): string
    {
        if (count($categoryIds) === 1) {
            return 'category_id:{eq:"' . $categoryIds[0] . '"}';
        }
        $quoted = implode(',', array_map(static fn (string $id): string => '"' . $id . '"', $categoryIds));

        return "category_id:{in:[{$quoted}]}";
    }

    private static function intAfter(string $text, string $marker): int
    {
        return preg_match("/{$marker}(\\d*)/", $text, $m) === 1 ? (int) $m[1] : 0;
    }
}
