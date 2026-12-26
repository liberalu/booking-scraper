<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\Discovery\GraphQlUrls;
use App\Crawler\Discovery\IbibliotekaApiUrls;
use App\Crawler\Discovery\LupaSearchUrls;
use PHPUnit\Framework\TestCase;
use Tests\Support\Typed;

/**
 * @phpstan-type WireRequest array{method: string, body: string, headers: array<string, string>}
 * @phpstan-type GraphQlCase array{label: string, base_url: string, category_ids: list<string>, page_size: int, page: int, subdivision_depth: int, url: string, parsed: array<string, int>}
 * @phpstan-type LupaCase array{label: string, endpoint: string, category_ids: list<string>, page_size: int, extra_filters: array<string, list<string>>, seed_url: string, offsets: list<int>, advanced_url: string, advanced_offsets: list<int>, seed_request: WireRequest, advanced_request: WireRequest}
 * @phpstan-type IbibliotekaCase array{label: string, page_size: int, seed_urls: non-empty-list<string>, params: list<mixed>, advanced_url: string, advanced_params: list<mixed>, seed_request: WireRequest, legacy_url: string, legacy_params: list<mixed>, legacy_advanced: string, legacy_request: WireRequest}
 * @phpstan-type Golden array{graphql: list<GraphQlCase>, lupasearch: list<LupaCase>, ibiblioteka_api: list<IbibliotekaCase>}
 */
final class DiscoveryUrlsTest extends TestCase
{
    public function testGraphQlUrlsMatchPython(): void
    {
        foreach ($this->golden()['graphql'] as $case) {
            $url = GraphQlUrls::buildPageUrl(
                $case['base_url'],
                $case['category_ids'],
                $case['page_size'],
                $case['page'],
                $case['subdivision_depth'],
            );
            self::assertSame($case['url'], $url, "graphql url: {$case['label']}");
            self::assertSame(
                $case['parsed'],
                GraphQlUrls::parsePageUrl($url),
                "graphql parse: {$case['label']}",
            );
        }
    }

    public function testSubdivisionDepthSurvivesTheRoundTrip(): void
    {
        $url = GraphQlUrls::buildPageUrl('https://x.lt', ['1', '2'], 10, 4, 1);
        self::assertSame(1, GraphQlUrls::parsePageUrl($url)['subdivision_depth']);
        self::assertSame(
            0,
            GraphQlUrls::parsePageUrl(
                GraphQlUrls::buildPageUrl('https://x.lt', ['1', '2'], 10, 4),
            )['subdivision_depth'],
        );
    }

    public function testLupaSearchUrlsMatchPython(): void
    {
        foreach ($this->golden()['lupasearch'] as $case) {
            $seed = LupaSearchUrls::buildSeedUrl(
                $case['endpoint'],
                $case['category_ids'],
                $case['page_size'],
                $case['extra_filters'],
            );
            self::assertSame($case['seed_url'], $seed, "lupa seed: {$case['label']}");
            self::assertSame(
                $case['offsets'],
                LupaSearchUrls::parseOffsets($seed),
                "lupa offsets: {$case['label']}",
            );

            $advanced = LupaSearchUrls::advance($seed, $case['page_size'] * 3);
            self::assertSame($case['advanced_url'], $advanced, "lupa advance: {$case['label']}");
            self::assertSame(
                $case['advanced_offsets'],
                LupaSearchUrls::parseOffsets($advanced),
            );

            self::assertSame(
                $case['seed_request'],
                LupaSearchUrls::postRequest($seed),
                "lupa body: {$case['label']}",
            );
            self::assertSame(
                $case['advanced_request'],
                LupaSearchUrls::postRequest($advanced),
                "lupa advanced body: {$case['label']}",
            );
        }
    }

    public function testDottedFilterKeysSurviveParsing(): void
    {
        $seed = LupaSearchUrls::buildSeedUrl(
            'https://api.lupasearch.com/v1/query/x',
            ['1'],
            42,
            [
                'publisher' => ['Alma littera'],
            ],
        );
        $body = Typed::json(LupaSearchUrls::postRequest($seed)['body']);
        self::assertSame(['Alma littera'], Typed::array($body['filters'])['publisher']);
    }

    public function testIbibliotekaUrlsMatchPython(): void
    {
        foreach ($this->golden()['ibiblioteka_api'] as $case) {
            // Python's monthly seeds are only an input here: the API filters by
            // year, so seeding by month was dropped on purpose (see below).
            $seeds = $case['seed_urls'];
            self::assertSame(
                $case['params'],
                IbibliotekaApiUrls::parseParams($seeds[0]),
                "ibib params: {$case['label']}",
            );

            $advanced = IbibliotekaApiUrls::advance($seeds[0], $case['page_size'] * 2);
            self::assertSame($case['advanced_url'], $advanced, "ibib advance: {$case['label']}");
            self::assertSame(
                $case['advanced_params'],
                IbibliotekaApiUrls::parseParams($advanced),
            );
            self::assertSame(
                $case['seed_request'],
                IbibliotekaApiUrls::postRequest($seeds[0]),
                "ibib body: {$case['label']}",
            );

            self::assertSame(
                $case['legacy_params'],
                IbibliotekaApiUrls::parseParams($case['legacy_url']),
                "ibib legacy params: {$case['label']}",
            );
            self::assertSame(
                $case['legacy_advanced'],
                IbibliotekaApiUrls::advance($case['legacy_url'], 400),
                "ibib legacy advance: {$case['label']}",
            );
            self::assertSame(
                $case['legacy_request'],
                IbibliotekaApiUrls::postRequest($case['legacy_url']),
                "ibib legacy body: {$case['label']}",
            );
        }
    }

    public function testIbibliotekaSeedsOneStablePassPerYear(): void
    {
        $seeds = IbibliotekaApiUrls::buildSeedUrls(2023, 2025, 500);

        self::assertCount(2, $seeds);
        self::assertSame([0, 500, '2023-01-01', '2023-12-31'], IbibliotekaApiUrls::parseParams($seeds[0]));
        self::assertSame([0, 500, '2024-01-01', '2024-12-31'], IbibliotekaApiUrls::parseParams($seeds[1]));
        self::assertSame('TITLE_VIEW_ASC', $this->body($seeds[0])['sortBy']);
        self::assertSame([], $this->body($seeds[0])['languages']);
    }

    public function testAYearThatFitsTheResultWindowOnlyNeedsItsPages(): void
    {
        $more = IbibliotekaApiUrls::followUps(IbibliotekaApiUrls::buildSeedUrls(2027, 2028, 500)[0], 1200);

        self::assertSame([[500, 'TITLE_VIEW_ASC'], [1000, 'TITLE_VIEW_ASC']], $this->passes($more));
        self::assertSame([], IbibliotekaApiUrls::followUps($more[0], 1200), 'only a first page fans out');
    }

    public function testAYearBeyondTheWindowIsAlsoReadFromTheOtherEnd(): void
    {
        $more = IbibliotekaApiUrls::followUps(IbibliotekaApiUrls::buildSeedUrls(2024, 2025, 500)[0], 14701);

        self::assertCount(20, $more);
        self::assertSame([9500, 'TITLE_VIEW_ASC'], $this->passes($more)[18], 'psi + ps may not pass 10000');
        self::assertSame([0, 'TITLE_VIEW_DESC'], $this->passes($more)[19]);

        $back = $this->passes(IbibliotekaApiUrls::followUps($more[19], 14701));
        self::assertSame([5000, 'TITLE_VIEW_DESC'], end($back), 'stops one page after the ends meet');
    }

    public function testAYearBeyondBothEndsIsAlsoSplitByLanguage(): void
    {
        $more = IbibliotekaApiUrls::followUps(IbibliotekaApiUrls::buildSeedUrls(2012, 2013, 500)[0], 30630);

        self::assertCount(24, $more);
        $groups = array_map(fn (string $url): array => Typed::strings(array_column(Typed::array($this->body($url)['languages']), 'code')), array_slice($more, 20));
        self::assertSame([['lit'], ['rus'], ['eng']], array_slice($groups, 0, 3));
        self::assertContains('deu', $groups[3]);
        self::assertSame([], array_intersect($groups[3], ['lit', 'rus', 'eng']));

        $lithuanian = IbibliotekaApiUrls::followUps($more[20], 19369);
        self::assertCount(20, $lithuanian, 'a language reads both ends too, but never splits again');
        self::assertSame([[
            'code' => 'lit',
        ]], $this->body($lithuanian[19])['languages']);
        self::assertSame('TITLE_VIEW_DESC', $this->body($lithuanian[19])['sortBy']);
    }

    /**
     * @return Golden
     */
    private function golden(): array
    {
        $path = __DIR__ . '/../golden/discovery_urls.json';
        self::assertFileExists($path, 'run `make discovery-golden` first');

        /** @var Golden $golden */
        $golden = Typed::json(Typed::file($path));

        return $golden;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(string $url): array
    {
        return Typed::json(IbibliotekaApiUrls::postRequest($url)['body']);
    }

    /**
     * @param  list<string>  $urls
     * @return list<array{int, string}>
     */
    private function passes(array $urls): array
    {
        return array_map(
            fn (string $url): array => [IbibliotekaApiUrls::parseParams($url)[0], Typed::string($this->body($url)['sortBy'])],
            $urls,
        );
    }
}
