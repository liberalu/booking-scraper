<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Requests\BookListingRequest;
use App\Http\Requests\BookQueryRequest;
use App\Http\Requests\BookStoreRequest;
use App\Http\Requests\BookUpdateRequest;
use App\Models\Book;
use App\Queries\Api\BooksQuery;
use App\Services\Books\CreateBookService;
use App\Services\Books\LinkListingService;
use App\Services\Books\UpdateBookService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class BooksController
{
    public function __construct(
        private BooksQuery $query,
        private CreateBookService $createBook,
        private UpdateBookService $updateBook,
        private LinkListingService $linkListing,
    ) {
    }

    public function index(BookQueryRequest $request): JsonResponse
    {
        return new JsonResponse($this->query->index($request->toDto()), Response::HTTP_OK);
    }

    public function stats(): JsonResponse
    {
        return new JsonResponse($this->query->stats(), Response::HTTP_OK);
    }

    public function years(): JsonResponse
    {
        return new JsonResponse($this->query->years(), Response::HTTP_OK);
    }

    public function languages(): JsonResponse
    {
        return new JsonResponse($this->query->languages(), Response::HTTP_OK);
    }

    public function show(Book $book): JsonResponse
    {
        return new JsonResponse($this->query->show($book), Response::HTTP_OK);
    }

    public function prices(Book $book): JsonResponse
    {
        return new JsonResponse($this->query->prices($book), Response::HTTP_OK);
    }

    public function store(BookStoreRequest $request): JsonResponse
    {
        return new JsonResponse(
            $this->createBook->create($request->toDto())->toArray(),
            Response::HTTP_OK,
        );
    }

    public function update(BookUpdateRequest $request, Book $book): JsonResponse
    {
        return new JsonResponse($this->updateBook->update($book, $request->toDto())->toArray(), Response::HTTP_OK);
    }

    public function addListing(BookListingRequest $request, Book $book): JsonResponse
    {
        return new JsonResponse($this->linkListing->link($book, $request->toDto())->toArray(), Response::HTTP_OK);
    }
}
