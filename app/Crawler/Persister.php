<?php

declare(strict_types=1);

namespace App\Crawler;

use App\DTO\UpsertResult;
use App\Issues\CrawlerIssueType;
use App\Repositories\Contracts\CrawlerPersistenceRepositoryInterface;
use App\Repositories\CrawlerPersistenceRepository;
use App\Repositories\DiscoveredUrlRepository;
use App\Repositories\ShopBookRepository;
use App\Services\Books\ShopBookUpsertService;
use InvalidArgumentException;

/**
 * @phpstan-import-type ParsedItem from CrawlerTypes
 * @phpstan-import-type AttributeSchema from CrawlerTypes
 */
final readonly class Persister
{
    /**
     * @param AttributeSchema|null $attributeSchema
     */
    public function __construct(
        private ShopBookUpsertService $upserts = new ShopBookUpsertService(),
        private ShopBookRepository $shopBooks = new ShopBookRepository(),
        private DiscoveredUrlRepository $urls = new DiscoveredUrlRepository(),
        private CrawlerPersistenceRepositoryInterface $persistence = new CrawlerPersistenceRepository(),
        private ?array $attributeSchema = null,
        private IssueBuffer $issues = new IssueBuffer(),
    ) {
    }

    /**
     * @param  ParsedItem  $parsed
     * @return array{result: UpsertResult, price_written: bool}
     */
    public function persist(
        int $shopId,
        string $url,
        array $parsed,
        ?int $runId = null,
        ?string $canonicalUrl = null,
    ): array {

        $item = ItemValidator::apply(
            $parsed,
            $url,
            $this->attributeSchema,
            $this->issues,
        );
        if ($item->rejection !== null) {
            throw new InvalidArgumentException("{$item->rejection} ({$url})");
        }
        $parsed = $item->fields;

        $title = $parsed['title'] ?? null;
        if (!is_string($title)) {
            throw new InvalidArgumentException("Parsed page for {$url} has no title");
        }

        ['data' => $data, 'properties' => $properties] = ItemBuilder::fromParsed($parsed);

        $isConfirmedBook = ($parsed['is_book_product'] ?? null) === true;

        // The page said it really lives at $canonicalUrl: the book is keyed by
        // that, the fetched URL is just one more discovered_url pointing at it,
        // and any book row keyed by the alias itself is delisted.
        $bookUrl = $canonicalUrl ?? $url;

        return $this->persistence->transaction(function () use ($shopId, $url, $bookUrl, $title, $data, $properties, $runId, $isConfirmedBook): array {
            $result = $this->upserts->upsert($shopId, $bookUrl, $title, $data, $properties, $runId);

            $this->persistence->recordChanges($result, $runId);
            $this->recordClearedFields($result, $bookUrl);
            $priceWritten = $this->persistence->appendPrice($result, $data, $runId);

            $bookId = $result->shopBook->id;
            $isPartial = $result->shopBook->isbn === null;
            $this->urls->linkToShopBook($shopId, $bookUrl, $bookId, $runId, $isPartial, $isConfirmedBook);
            if ($bookUrl !== $url) {
                $this->urls->linkToShopBook($shopId, $url, $bookId, $runId, $isPartial, $isConfirmedBook);
                $this->shopBooks->delistAliases($shopId, $url, $bookId);
            }

            return [
                'result' => $result,
                'price_written' => $priceWritten,
            ];
        });
    }

    private function recordClearedFields(UpsertResult $result, string $url): void
    {
        foreach ($result->changes as $change) {
            if ($change->old !== null && $change->new === null) {
                $this->issues->add(
                    CrawlerIssueType::FieldCleared,
                    $change->field,
                    $url,
                    'was: ' . $change->old,
                );
            }
        }
    }
}
