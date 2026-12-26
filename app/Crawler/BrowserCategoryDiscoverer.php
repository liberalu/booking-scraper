<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Crawler\Discovery\DiscoverOptions;
use App\DTO\ParsedProduct;
use App\Support\BookClassifier;
use App\Support\Config;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final readonly class BrowserCategoryDiscoverer
{
    public function __construct(
        private Config $config,
    ) {
    }

    /**
     * @param (callable(): void)|null $onPage
     * @return list<ParsedProduct>
     */
    public function run(int $maxPages, ?callable $onPage = null, bool $summaryOnly = false): array
    {
        $parser = DiscoverOptions::fromConfig($this->config)->parser();
        $process = new Process([
            'node',
            dirname(__DIR__, 2) . '/bin/browser-category-pages.mjs',
            json_encode($this->config->strategyUrls('browser_categories'), JSON_THROW_ON_ERROR),
            (string) $maxPages,
            (string) ((int) ($this->config->downloadDelay() * 1000)),
            (string) ((int) ($this->config->requestTimeout() * 1000)),
            (string) max(1, $this->config->concurrency()),
            (string) max(0, $this->config->maxRetries()),
        ], timeout: null);
        $process->start();

        $buffer = '';
        $errors = '';
        $products = [];
        $categoryPaths = [];
        $pages = 0;
        $complete = null;
        $failure = null;

        try {
            foreach ($process as $stream => $chunk) {
                if ($stream === Process::ERR) {
                    $errors = substr($errors . $chunk, -4000);

                    continue;
                }
                $buffer .= $chunk;
                while (($end = strpos($buffer, "\n")) !== false) {
                    $record = json_decode(substr($buffer, 0, $end), true, flags: JSON_THROW_ON_ERROR);
                    $buffer = substr($buffer, $end + 1);
                    if (is_array($record) && is_bool($record['complete'] ?? null)) {
                        $complete = $record['complete'];

                        continue;
                    }
                    if (!is_array($record) || !is_string($record['url'] ?? null)
                        || !is_string($record['html'] ?? null) || !is_int($record['cards'] ?? null)) {
                        throw new RuntimeException('Invalid category page from browser worker');
                    }

                    $items = $parser::parseCategoryPage($record['html'])->products;
                    if ($items === [] && $record['cards'] > 0) {
                        throw new RuntimeException('Parser found no products on ' . $record['url']);
                    }
                    foreach ($items as $item) {
                        $url = $item->url();
                        if ($url === null || BookClassifier::rejectsListing($item->fields)) {
                            continue;
                        }
                        if (!isset($products[$url]) || $this->hasAvailability($item) || !$this->hasAvailability($products[$url])) {
                            $products[$url] = $summaryOnly ? $this->summarize($item) : $item;
                        }
                    }
                    $pages++;
                    $path = parse_url($record['url'], PHP_URL_PATH);
                    if (is_string($path)) {
                        $categoryPaths[$path] = true;
                    }
                    if ($onPage !== null) {
                        $onPage();
                    }
                    printf("browser category page %d: %d product(s) %s\n", $pages, count($items), $record['url']);
                    if ($pages % 250 === 0) {
                        printf("browser category progress: %d categories, %d unique books\n", count($categoryPaths), count($products));
                    }
                }
            }
            if (!$process->isSuccessful() || $buffer !== '' || $complete === null) {
                $details = trim($errors);

                throw new RuntimeException('Browser category discovery failed: ' . ($details !== '' ? $details : 'incomplete output'));
            }
            if (!$complete && ($maxPages <= 0 || $pages !== $maxPages)) {
                throw new RuntimeException('Browser stopped before finishing category discovery');
            }
        } catch (Throwable $throwable) {
            $failure = $throwable;
        } finally {
            $process->stop();
        }

        $prices = 0;
        $guestPrices = 0;
        $states = [];
        foreach ($products as $product) {
            if ($product->hasPrice()) {
                $prices++;
            }
            if (($product->fields['price_without_registration'] ?? null) !== null) {
                $guestPrices++;
            }
            $status = $product->property('availability_status');
            $status = is_string($status) ? $status : 'unknown';
            $states[$status] = ($states[$status] ?? 0) + 1;
        }
        ksort($states);
        printf(
            "browser categories: %s, %d pages, %d unique books, %d with price, availability %s\n",
            match (true) {
                $failure instanceof Throwable => 'incomplete',
                $complete === true => 'complete',
                default => 'page limit reached',
            },
            $pages,
            count($products),
            $prices,
            json_encode($states, JSON_THROW_ON_ERROR),
        );
        printf("browser categories coverage: %d categories, %d with price without registration\n", count($categoryPaths), $guestPrices);
        if ($failure instanceof Throwable) {
            throw $failure;
        }

        return $summaryOnly ? [] : array_values($products);
    }

    /**
     * Enough for the closing summary; a dry run would otherwise hold the whole catalogue in memory.
     */
    private function summarize(ParsedProduct $product): ParsedProduct
    {
        return new ParsedProduct([
            'price' => $product->fields['price'] ?? null,
            'price_without_registration' => $product->fields['price_without_registration'] ?? null,
            'properties' => [
                'availability_status' => $product->property('availability_status'),
            ],
        ]);
    }

    private function hasAvailability(ParsedProduct $product): bool
    {
        return is_string($product->property('availability_status'));
    }
}
