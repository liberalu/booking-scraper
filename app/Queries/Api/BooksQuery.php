<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\DTO\Request\BookQueryInput;
use App\DTO\Response\DownloadResponse;
use App\Models\Book;
use App\Repositories\BookStatisticsReadRepository;
use App\Services\Books\BookDetailService;
use App\Services\Books\BookListService;
use RuntimeException;

final readonly class BooksQuery
{
    public function __construct(
        private BookListService $books,
        private BookStatisticsReadRepository $statistics,
        private BookDetailService $details,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function index(BookQueryInput $input): array
    {
        return $this->books->index($input)->toArray();
    }

    /**
     * @return array<string, int|float>
     */
    public function stats(): array
    {
        return $this->statistics->stats()->toArray();
    }

    /**
     * @return list<int>
     */
    public function years(): array
    {
        return $this->statistics->years();
    }

    /**
     * @return list<string>
     */
    public function languages(): array
    {
        return $this->statistics->languages();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Book $book): array
    {
        return $this->details->show($book)->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function prices(Book $book): array
    {
        return $this->details->prices($book)->toArray();
    }

    public function export(BookQueryInput $input): DownloadResponse
    {
        $columns = [
            'id', 'title', 'author', 'isbn', 'year', 'publisher',
            'shop_count', 'price_min', 'price_max', 'data_source', 'has_conflicts',
        ];

        return new DownloadResponse(function () use ($input, $columns): void {
            $handle = fopen('php://output', 'wb');
            if ($handle === false) {
                throw new RuntimeException('Could not open the CSV output stream.');
            }
            fputcsv($handle, $columns, ',', '"', '\\', "\r\n");

            $page = 1;
            do {
                $result = $this->books->index($input->withPagination($page, 500));

                foreach ($result->books as $book) {
                    fputcsv($handle, [
                        $book->id,
                        $book->title,
                        $book->authors[0] ?? '',
                        $book->primaryIsbn ?? '',
                        $book->year ?? '',
                        $book->publisher ?? '',
                        $book->shopCount,
                        $this->csvNumber($book->priceMin),
                        $this->csvNumber($book->priceMax),
                        $book->dataSource,
                        $book->hasConflicts ? 'yes' : 'no',
                    ], ',', '"', '\\', "\r\n");
                }

                flush();
                $page++;
            } while ($page <= $result->pages);

            fclose($handle);
        }, 'books.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    private function csvNumber(?float $value): string
    {
        if ($value === null || $value === 0.0) {
            return '';
        }

        return $value === floor($value) && is_finite($value)
            ? sprintf('%.1f', $value)
            : (string) $value;
    }
}
