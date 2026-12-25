<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Book;
use App\Models\DiscoveredUrl;
use App\Models\ValidationIssue;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class IssueDetailReadRepository
{
    public function withContext(ValidationIssue $issue): ValidationIssue
    {
        return $issue->load(['lastSeenRun.shop', 'shopBook', 'discoveredUrl.shopBook']);
    }

    public function discoveredUrl(string $url, int $shopId): ?DiscoveredUrl
    {
        return DiscoveredUrl::with('shopBook')->where('url', $url)->where('shop_id', $shopId)->first();
    }

    public function bookWithIsbns(int $bookId): ?Book
    {
        return Book::with([
            'isbns' => static fn (HasMany $isbns): HasMany => $isbns->orderByDesc('isbn_type'),
        ])->find($bookId);
    }
}
