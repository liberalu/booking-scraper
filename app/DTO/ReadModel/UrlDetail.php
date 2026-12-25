<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\DiscoveredUrl;
use App\Models\ScrapeUrlItem;
use App\Support\RunPresenter;
use App\Support\UrlPresenter;

final readonly class UrlDetail
{
    private const int FIRST_ERROR_STATUS = 400;

    /**
     * @param list<ScrapeUrlItem> $checks newest first, each with its run
     */
    public function __construct(
        public DiscoveredUrl $url,
        public array $checks,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $classification = $this->url->classification;

        return [
            ...UrlPresenter::toArray($this->url),
            ...($classification === null ? [] : [
                'classification' => [
                    'book_score' => $classification->book_score,
                    'is_book_product' => $classification->is_book_product,
                    'reasons' => $classification->reasons,
                ],
            ]),
            'last_http_status' => $this->url->last_http_status,
            'url_type' => $this->url->url_type,
            'last_checked_at' => RunPresenter::iso($this->url->last_checked_at),
            'last_checked_ago' => RunPresenter::relative($this->url->last_checked_at),
            'check_history' => array_map($this->check(...), $this->checks),
        ];
    }

    /**
     * @return array<string, int|string|null>
     */
    private function check(ScrapeUrlItem $check): array
    {
        $isError = $check->http_status === null || $check->http_status >= self::FIRST_ERROR_STATUS;

        return [
            'run_id' => $check->run_id,
            'when' => RunPresenter::relative($check->run->started_at),
            'started_at' => RunPresenter::iso($check->run->started_at),
            'http_status' => $check->http_status,
            'status' => $isError ? UrlPresenter::STATUS_ERROR : UrlPresenter::STATUS_OK,
            'done_at' => RunPresenter::iso($check->done_at),
        ];
    }
}
