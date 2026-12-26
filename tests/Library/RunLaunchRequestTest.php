<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Enums\RunPhase;
use App\Runs\RunLaunchRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RunLaunchRequestTest extends TestCase
{
    private const string URL = 'https://shop.test/book';

    public function testARequestIsUnlimitedAndFirstAttemptUnlessToldOtherwise(): void
    {
        $request = new RunLaunchRequest(RunPhase::Discover, 'vaga');

        self::assertSame(0, $request->maxPages);
        self::assertSame(0, $request->maxBands);
        self::assertSame(0, $request->resumedAttempt);
    }

    #[DataProvider('validScans')]
    public function testAcceptsOneSourceOfUrls(string $urls, ?string $urlsFile, ?int $adoptRunId): void
    {
        $request = new RunLaunchRequest(
            RunPhase::Scan,
            'vaga',
            urls: $urls,
            adoptRunId: $adoptRunId,
            urlsFile: $urlsFile,
        );

        self::assertSame([$urls, $urlsFile, $adoptRunId], [$request->urls, $request->urlsFile, $request->adoptRunId]);
    }

    /**
     * @return iterable<string, array{string, string|null, int|null}>
     */
    public static function validScans(): iterable
    {
        yield 'the shop queue' => ['', null, null];
        yield 'explicit URLs' => [self::URL, null, null];
        yield 'a URL file' => ['', '/tmp/urls', null];
        yield 'an adopted queue' => ['', null, 42];
    }

    #[DataProvider('conflicts')]
    public function testRejectsAConflictingRequest(
        string $message,
        RunPhase $phase,
        string $strategy = '',
        string $urls = '',
        ?string $urlsFile = null,
        ?int $adoptRunId = null,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);

        new RunLaunchRequest(
            $phase,
            'vaga',
            strategy: $strategy,
            urls: $urls,
            adoptRunId: $adoptRunId,
            urlsFile: $urlsFile,
        );
    }

    /**
     * @return iterable<string, array{message: string, phase: RunPhase, strategy?: string, urls?: string, urlsFile?: string, adoptRunId?: int}>
     */
    public static function conflicts(): iterable
    {
        yield 'adopted queue and URLs' => [
            'message' => 'An adopted queue cannot be combined with explicit URLs',
            'phase' => RunPhase::Scan,
            'urls' => self::URL,
            'adoptRunId' => 42,
        ];
        yield 'adopted queue and URL file' => [
            'message' => 'An adopted queue cannot be combined with an explicit URL file',
            'phase' => RunPhase::Scan,
            'urlsFile' => '/tmp/urls',
            'adoptRunId' => 42,
        ];
        yield 'URLs and URL file' => [
            'message' => 'Explicit URLs must use one transport',
            'phase' => RunPhase::Scan,
            'urls' => self::URL,
            'urlsFile' => '/tmp/urls',
        ];
        yield 'URL file for a discover' => [
            'message' => 'Only scan runs accept explicit URL files',
            'phase' => RunPhase::Discover,
            'urlsFile' => '/tmp/urls',
        ];
        yield 'strategy for a scan' => [
            'message' => 'A discovery strategy only applies to discover runs',
            'phase' => RunPhase::Scan,
            'strategy' => 'sitemap',
        ];
    }
}
