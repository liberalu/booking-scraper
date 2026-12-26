<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\Discovery\IbibliotekaApiUrls;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IbibliotekaApiUrlsTest extends TestCase
{
    private const string ENDPOINT = 'https://ibiblioteka.lt/metis-api/bibliographic-records/public/detailed-search/page';

    public function testSeedUrlsAreComplete(): void
    {
        self::assertSame(
            [
                self::ENDPOINT . '?psi=0&ps=500&df=2023-01-01&dt=2023-12-31&sb=TITLE_VIEW_ASC',
                self::ENDPOINT . '?psi=0&ps=500&df=2024-01-01&dt=2024-12-31&sb=TITLE_VIEW_ASC',
            ],
            IbibliotekaApiUrls::buildSeedUrls(2023, 2025, 500),
        );
    }

    /**
     * @param array{int, int, string, string} $expected
     */
    #[DataProvider('paramUrls')]
    public function testParseParams(string $url, array $expected): void
    {
        self::assertSame($expected, IbibliotekaApiUrls::parseParams($url));
    }

    /**
     * @return Iterator<string, array{string, array{int, int, string, string}}>
     */
    public static function paramUrls(): Iterator
    {
        yield 'defaults' => [self::ENDPOINT, [0, 100, '2020-01-01', '2021-01-01']];
        yield 'legacy years' => [
            self::ENDPOINT . '?psi=200&ps=50&yf=1999&yt=2005',
            [200, 50, '1999-01-01', '2005-01-01'],
        ];
        yield 'a start date alone is not a range' => [
            self::ENDPOINT . '?df=2010-01-01',
            [0, 100, '2020-01-01', '2021-01-01'],
        ];
    }

    /**
     * @param list<int> $expectedPages
     */
    #[DataProvider('totals')]
    public function testFollowUpsAtTheBoundaries(
        int $pageSize,
        int $total,
        array $expectedPages,
        int $expectedOtherPasses,
    ): void {
        $seed = IbibliotekaApiUrls::buildSeedUrls(2024, 2025, $pageSize)[0];
        $offsets = array_map(
            static fn (string $url): int => IbibliotekaApiUrls::parseParams($url)[0],
            IbibliotekaApiUrls::followUps($seed, $total),
        );

        self::assertSame($expectedPages, array_values(array_diff($offsets, [0])));
        self::assertCount($expectedOtherPasses, array_keys($offsets, 0, true));
    }

    /**
     * @return Iterator<string, array{int, int, list<int>, int}>
     */
    public static function totals(): Iterator
    {
        yield 'no page size' => [0, 100, [], 0];
        yield 'one record per page' => [1, 3, [1, 2], 0];
        yield 'total is a whole number of pages' => [500, 1000, [500], 0];
        yield 'total fills the window exactly' => [5000, 10_000, [5000], 0];
        yield 'one record past the window adds the reverse pass' => [5000, 10_001, [5000], 1];
        yield 'both ends just meet' => [5000, 20_000, [5000], 1];
        yield 'one record more splits by language' => [5000, 20_001, [5000], 5];
    }

    public function testRequestBodySendsValuesVerbatim(): void
    {
        $body = IbibliotekaApiUrls::postRequest(self::ENDPOINT . '?df=2024/01&dt=2024/02&sb=%C5%BD')['body'];

        self::assertStringContainsString('"from":"2024/01T00:00:00.000Z"', $body);
        self::assertStringContainsString('"sortBy":"Ž"', $body);
    }
}
