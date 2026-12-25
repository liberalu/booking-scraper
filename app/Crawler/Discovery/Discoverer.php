<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use Generator;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\Spider\ParseResult;

/**
 * One way of finding a shop's URLs. An instance lives as long as its spider, so it may remember earlier pages.
 */
interface Discoverer
{
    public function seedRequest(string $url): Request;

    /**
     * @return Generator<mixed, ParseResult, mixed, mixed>
     */
    public function parse(Response $response): Generator;
}
