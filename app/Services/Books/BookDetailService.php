<?php

declare(strict_types=1);

namespace App\Services\Books;

use App\Books\DataSource;
use App\DTO\ReadModel\BookDetail;
use App\DTO\ReadModel\BookPriceHistory;
use App\Models\Book;
use App\Repositories\BookDetailReadRepository;
use Illuminate\Support\Facades\Date;

final readonly class BookDetailService
{
    private const int PRICE_HISTORY_DAYS = 30;
    private const string IBIBLIOTEKA_PAGE_URL = 'https://ibiblioteka.lt/metis/publication/';
    private const string IBIBLIOTEKA_API_URL = 'https://ibiblioteka.lt/metis-api/bibliographic-records/public/';

    public function __construct(
        private BookDetailReadRepository $books,
    ) {
    }

    public function show(Book $book): BookDetail
    {
        $libisCode = $this->ibibliotekaCode($book);

        return new BookDetail(
            book: $this->books->withIsbns($book),
            publisher: $book->publisher_id === null ? null : $this->books->publisherName($book->publisher_id),
            series: $book->series_id === null ? null : $this->books->seriesTitle($book->series_id),
            contributors: $this->books->contributors($book),
            listings: $this->books->listings($book),
            scrapedUrl: $book->source_url ?? ($libisCode === null ? null : self::IBIBLIOTEKA_API_URL . $libisCode),
            ibibliotekaPageUrl: $this->ibibliotekaPageUrl($book, $libisCode),
        );
    }

    public function prices(Book $book): BookPriceHistory
    {
        return new BookPriceHistory(
            $book->id,
            $this->books->dailyPrices($book, Date::now('UTC')->subDays(self::PRICE_HISTORY_DAYS)),
        );
    }

    /**
     * The LIBIS code, when the book itself came from iBiblioteka.
     */
    private function ibibliotekaCode(Book $book): ?string
    {
        return $book->data_source === DataSource::Ibiblioteka->value && $book->libis_code !== '' ? $book->libis_code : null;
    }

    private function ibibliotekaPageUrl(Book $book, ?string $libisCode): ?string
    {
        if ($libisCode !== null) {
            return self::IBIBLIOTEKA_PAGE_URL . $libisCode;
        }
        $recordId = basename(rtrim($book->source_url ?? '', '/'));

        return ctype_digit($recordId) ? self::IBIBLIOTEKA_PAGE_URL . $recordId : null;
    }
}
