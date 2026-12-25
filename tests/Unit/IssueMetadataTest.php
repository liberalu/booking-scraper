<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Issues\CrawlerIssueType;
use App\Issues\ValidatorIssueType;
use App\Support\IssueMetadata;
use BackedEnum;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class IssueMetadataTest extends TestCase
{
    /**
     * @param class-string<BackedEnum> $issues
     */
    #[TestWith([ValidatorIssueType::class])]
    #[TestWith([CrawlerIssueType::class])]
    public function testEveryIssueHasASeverityAndADescription(string $issues): void
    {
        $keys = array_column($issues::cases(), 'value');

        self::assertSame([], array_values(array_diff($keys, array_keys(IssueMetadata::SEVERITY))));
        self::assertSame([], array_values(array_diff($keys, array_keys(IssueMetadata::DESCRIPTIONS))));
    }

    public function testEverySeverityIsOneTheUiStyles(): void
    {
        foreach (IssueMetadata::SEVERITY as $issue => $severity) {
            self::assertContains(
                $severity,
                ['info', 'warning', 'critical'],
                "unknown severity for {$issue}",
            );
        }
    }
}
