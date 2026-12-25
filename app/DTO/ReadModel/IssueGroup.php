<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Support\IssueMetadata;

final readonly class IssueGroup
{
    /**
     * @param ?int $shopId null when the group spans every shop
     */
    public function __construct(
        public string $issueType,
        public ?string $shopName,
        public ?int $shopId,
        public IssueStateCounts $counts,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'issue_type' => $this->issueType,
            'shop_name' => $this->shopName,
            'shop_id' => $this->shopId,
            'severity' => IssueMetadata::severity($this->issueType),
            'total' => $this->counts->total(),
            'by_state' => $this->counts->toArray(),
        ];
    }
}
