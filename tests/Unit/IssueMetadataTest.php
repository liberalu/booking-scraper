<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Issues\CrawlerIssueType;
use App\Issues\ValidatorIssueType;
use App\Support\IssueMetadata;
use BackedEnum;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Typed;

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

    public function testEveryIssueTheCrawlerEmitsIsRegistered(): void
    {
        $emitted = [];
        foreach ($this->sourceFiles() as $file) {
            preg_match_all("/->add\\(\\s*'([a-z0-9_]+)'/", (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $key) {
                $emitted[$key] = $file;
            }
        }

        self::assertNotEmpty($emitted, 'the source scan found no issue emitters at all');
        foreach ($emitted as $key => $file) {
            self::assertArrayHasKey($key, IssueMetadata::SEVERITY, "{$key} is emitted by {$file} but has no severity");
            self::assertArrayHasKey($key, IssueMetadata::DESCRIPTIONS, "{$key} is emitted by {$file} but has no description");
        }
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

    /**
     * @return list<string>
     */
    private function sourceFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = Typed::glob($root . '/bin/*');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app'));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return array_values(array_filter($files, is_file(...)));
    }
}
