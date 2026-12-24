<?php

declare(strict_types=1);

namespace App\Discovery;

use stdClass;

final class IbibliotekaApiUrls
{
    private const string ENDPOINT = 'https://ibiblioteka.lt/metis-api/bibliographic-records'
        . '/public/detailed-search/page';

    /**
     * The API answers 500 for anything past this offset.
     */
    private const int RESULT_WINDOW = 10_000;

    /**
     * The API's default order (MATCH) reshuffles between pages; these two do not.
     */
    private const string FORWARDS = 'TITLE_VIEW_ASC';

    private const string BACKWARDS = 'TITLE_VIEW_DESC';

    /**
     * Languages big enough for a pass of their own, then every other one seen since 1990.
     */
    private const array LANGUAGE_GROUPS = [
        'lit', 'rus', 'eng',
        'deu,pol,fre,ukr,lav,nor,ita,bel,spa,swe,zho,est,lat,heb,jpn,dan,yid,ell,fin,por,kat,mul,grc,ron,sla,'
        . 'esp,srp,aze,bul,kor,ara,hun,slv,arc,kaz,mis,hrv,tus,scr,cat,isl,hye,arz,san,kdr,fas,sqi,roh,vie,rue,'
        . 'tur,mkd,prg,fra',
    ];

    /**
     * One pass per year: the API ignores the month, so monthly seeds fetched
     * every year twelve times over.
     *
     * @return list<string>
     */
    public static function buildSeedUrls(int $yearFrom, int $yearTo, int $pageSize): array
    {
        $urls = [];
        for ($year = $yearFrom; $year < $yearTo; $year++) {
            $urls[] = self::ENDPOINT . '?' . http_build_query([
                'psi' => '0',
                'ps' => (string) $pageSize,
                'df' => "{$year}-01-01",
                'dt' => "{$year}-12-31",
                'sb' => self::FORWARDS,
            ]);
        }

        return $urls;
    }

    /**
     * What else a pass needs once its first page has said how many records match:
     * its other pages, the same list from the far end when it outgrows the result
     * window, and a pass per language when even both ends do not meet.
     *
     * @return list<string>
     */
    public static function followUps(string $url, int $total): array
    {
        $params = QueryString::parse($url);
        [$offset, $pageSize] = self::parseParams($url);
        if ($offset > 0 || $pageSize < 1) {
            return [];
        }

        $forwards = ($params['sb'] ?? null) === self::FORWARDS;
        // One page of overlap, in case a record is added in between.
        $needed = $forwards ? $total : $total - self::RESULT_WINDOW + $pageSize;
        $urls = [];
        for ($next = $pageSize; $next < $needed && $next + $pageSize <= self::RESULT_WINDOW; $next += $pageSize) {
            $urls[] = self::advance($url, $next);
        }
        if ($forwards && $total > self::RESULT_WINDOW) {
            $urls[] = self::withParams($url, [
                'sb' => self::BACKWARDS,
            ]);
        }
        if ($forwards && $total > 2 * self::RESULT_WINDOW && !isset($params['lg'])) {
            foreach (self::LANGUAGE_GROUPS as $languages) {
                $urls[] = self::withParams($url, [
                    'lg' => $languages,
                ]);
            }
        }

        return $urls;
    }

    /**
     * @return array{int, int, string, string}
     */
    public static function parseParams(string $url): array
    {
        $params = QueryString::parse($url);
        $psi = (int) ($params['psi'] ?? 0);
        $ps = (int) ($params['ps'] ?? 100);

        if (isset($params['df'], $params['dt'])) {
            return [$psi, $ps, $params['df'], $params['dt']];
        }
        $yearFrom = (int) ($params['yf'] ?? 2020);
        $yearTo = (int) ($params['yt'] ?? 2021);

        return [$psi, $ps, sprintf('%04d-01-01', $yearFrom), sprintf('%04d-01-01', $yearTo)];
    }

    public static function advance(string $url, int $newPsi): string
    {
        return self::withParams($url, [
            'psi' => (string) $newPsi,
        ]);
    }

    /**
     * @return array{method: 'POST', body: string, headers: array<string, string>}
     */
    public static function postRequest(string $url): array
    {
        [$psi, $ps, $from, $to] = self::parseParams($url);

        $body = self::fixedBody();
        $body['pageStartIndex'] = $psi;
        $body['pageSize'] = $ps;
        $body['publicationDateRange'] = [
            'from' => "{$from}T00:00:00.000Z",
            'to' => "{$to}T00:00:00.000Z",
        ];

        $params = QueryString::parse($url);
        $body['sortBy'] = $params['sb'] ?? $body['sortBy'];
        $body['languages'] = array_map(
            static fn (string $code): array => [
                'code' => $code,
            ],
            isset($params['lg']) ? explode(',', $params['lg']) : [],
        );

        return [
            'method' => 'POST',
            'body' => json_encode(
                $body,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ),
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json, text/plain, */*',
                'Accept-Language' => 'en-GB,en;q=0.5',
            ],
        ];
    }

    /**
     * @param array<string, string> $changes
     */
    private static function withParams(string $url, array $changes): string
    {
        $params = [...QueryString::parse($url), ...$changes];
        $ordered = [];

        foreach (['psi', 'ps', 'df', 'dt', 'yf', 'yt', 'sb', 'lg'] as $key) {
            if (array_key_exists($key, $params)) {
                $ordered[$key] = $params[$key];
            }
        }

        return explode('?', $url, 2)[0] . '?' . http_build_query($ordered);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fixedBody(): array
    {
        return [
            'hierarchicalListMode' => false,
            'selectedFilters' => [
                'audiences' => [],
                'authors' => [],
                'languages' => [],
                'typeFilter' => [],
                'subjects' => [],
                'sources' => [],
                'libraries' => [],
                'releaseStatus' => [],
                'rateAverages' => [],
                'accessibleOnline' => [],
                'accessiblePublications' => [],
                'accessibilityFeatures' => [],
                'mediaProperties' => [],
                'recordStatuses' => [],
                'dateRange' => new stdClass(),
            ],
            'searchFields' => [],
            'librariesData' => [
                [
                    'bookReceivedDateTypeEnumLastTwoWeeks' => false,
                    'bookReceivedDateTypeEnumLastMonth' => false,
                    'bookReceivedDateTypeEnumLastThreeMonths' => false,
                    'bookReceivedDateTypeEnumLastSixMonths' => false,
                    'bookReceivedDateTypeEnumLastYear' => false,
                    'bookReceivedDateTypes' => [],
                ],
            ],
            'publicationTypes' => ['BOOK'],
            'publicationAttributes' => [],
            'serialPublicationTypes' => [],
            'publicationFormats' => [],
            'rubricSubjects' => [],
            'audiences' => [],
            'udcSubjects' => [],
            'articleSubjects' => [],
            'publicationCountries' => [],
            'translateFromLanguages' => [],
            'page' => 0,
            'sortBy' => 'MATCH',
            'recentlySearchedByFilters' => false,
            'accessiblePublications' => [],
            'accessibilityType' => [],
            'informationAccessibilityMethod' => [],
            'accessibilityFeatures' => [],
            'accessibilityHazards' => [],
            'contentManagement' => [],
        ];
    }
}
