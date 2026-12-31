<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Crawler\FlareSolverr;
use App\Parsers\Almalittera\Parser;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Date;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Tests\Support\StderrCapture;
use Throwable;

final class FlareSolverrTest extends TestCase
{
    private const string STARTED = '2026-03-04 05:00:00';

    /**
     * @var list<mixed>
     */
    private array $sent = [];

    /**
     * @var array<array-key, mixed>
     */
    private array $lastOptions = [];

    protected function setUp(): void
    {
        Date::setTestNow(self::STARTED);
    }

    protected function tearDown(): void
    {
        Date::setTestNow();
    }

    public function testAJsonFeedComesBackWithoutTheBrowsersPageAroundIt(): void
    {
        $json = '{"products":[{"title":"Tyla & <b>kiti</b> &quot;x&quot;","handle":"tyla","variants":[{"sku":"000000000001110001","price":"9.99","available":true}]}]}';
        $body = $this->fetch($this->browserPage(htmlspecialchars($json, ENT_NOQUOTES)));

        self::assertSame($json, $body);
        self::assertCount(1, Parser::parseCategoryPage($body)->products);
    }

    public function testJsonMayTakeSeveralLinesAndEscapeItsQuotes(): void
    {
        self::assertSame("{\n\"a\": \"l'x\"\n}", $this->fetch($this->browserPage("{\n&quot;a&quot;: \"l&apos;x\"\n}")));
    }

    #[DataProvider('pagesThatAreNotAFeed')]
    public function testAnHtmlPageIsLeftAlone(string $page): void
    {
        self::assertSame($page, $this->fetch($page));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pagesThatAreNotAFeed(): iterable
    {
        yield 'more than the feed' => ['<html><head><title>x</title></head><body><pre>{"a":1}</pre><p>Knyga &amp; kita</p></body></html>'];
        yield 'something after the page' => ['<html><head></head><body><pre>{"a":1}</pre></body></html><!-- &amp; -->'];
    }

    public function testAPageIsAskedForInsideTheSession(): void
    {
        $solver = $this->solver($this->session('one'), $this->page('<p>x</p>', 404));

        $page = $this->start($solver)->get('https://shop.test/a');

        self::assertSame(404, $page->status);
        self::assertSame('<p>x</p>', $page->body);
        self::assertSame([
            [
                'cmd' => 'sessions.create',
            ],
            [
                'cmd' => 'request.get',
                'url' => 'https://shop.test/a',
                'session' => 'one',
                'maxTimeout' => 1500,
            ],
        ], $this->sent);
        self::assertSame(31.5, $this->lastOptions['timeout'], 'the browser gives up first');
        self::assertSame(10, $this->lastOptions['connect_timeout']);
    }

    public function testAPageWithoutAStatusCountsAsFetched(): void
    {
        $solver = $this->solver($this->session('one'), $this->page('<p>x</p>', null));

        self::assertSame(200, $this->start($solver)->get('https://shop.test/a')->status);
    }

    public function testAnUnreachableSolverIsNamed(): void
    {
        $solver = $this->solver($this->failure());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^FlareSolverr request failed: down$/D');
        $solver->ensureSession();
    }

    #[DataProvider('unusableSessions')]
    public function testASessionWithoutAnIdIsRefused(mixed $id): void
    {
        $solver = $this->solver($this->session($id));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('FlareSolverr sessions.create returned no session id');
        $solver->ensureSession();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableSessions(): iterable
    {
        yield 'empty' => [''];
        yield 'not text' => [7];
    }

    /**
     * @param list<string> $commands
     */
    #[DataProvider('sessionAges')]
    public function testASessionIsReplacedBeforeItRunsOut(int $age, string $session, array $commands): void
    {
        $solver = $this->solver($this->session('old'), $this->session('new'), $this->session('new'));
        $written = StderrCapture::during(static function () use ($solver): void {
            $solver->ensureSession();
        });
        self::assertSame("  flaresolverr: session old\n", $written);

        Date::setTestNow(Date::parse(self::STARTED)->addSeconds($age));

        self::assertSame($session, $this->start($solver)->ensureSession());
        self::assertSame(['sessions.create', ...$commands], array_column($this->sent, 'cmd'));
    }

    /**
     * The solver keeps a session for two minutes here.
     *
     * @return iterable<string, array{int, string, list<string>}>
     */
    public static function sessionAges(): iterable
    {
        yield 'fresh' => [29, 'old', []];
        yield 'close to its end' => [30, 'new', ['sessions.create', 'sessions.destroy']];
        yield 'in its last second' => [119, 'new', ['sessions.create', 'sessions.destroy']];
        yield 'over' => [120, 'new', ['sessions.destroy', 'sessions.create']];
    }

    public function testTheReplacementStartsItsOwnClock(): void
    {
        $solver = $this->solver($this->session('old'), $this->session('new'), $this->session('x'));
        $this->start($solver);
        Date::setTestNow(Date::parse(self::STARTED)->addSeconds(60));
        $this->start($solver);
        Date::setTestNow(Date::parse(self::STARTED)->addSeconds(89));

        self::assertSame('new', $solver->ensureSession());
        self::assertSame('old', array_column($this->sent, 'session')[0]);
    }

    public function testTheOldSessionStaysWhenNoneCanReplaceItYet(): void
    {
        $solver = $this->solver($this->session('old'), $this->failure());
        $this->start($solver);
        Date::setTestNow(Date::parse(self::STARTED)->addSeconds(60));

        $session = null;
        $written = StderrCapture::during(static function () use ($solver, &$session): void {
            $session = $solver->ensureSession();
        });

        self::assertSame('old', $session);
        self::assertSame("  flaresolverr: pre-rotation failed, staying on the old session\n", $written);
    }

    public function testClosingEndsTheSessionOnce(): void
    {
        $solver = $this->solver($this->session('one'), $this->failure());
        $solver->close();
        $this->start($solver);

        $written = StderrCapture::during(static function () use ($solver): void {
            $solver->close();
            $solver->close();
        });

        self::assertSame("  flaresolverr: destroy of session one failed (continuing)\n", $written);
        self::assertSame([
            [
                'cmd' => 'sessions.create',
            ],
            [
                'cmd' => 'sessions.destroy',
                'session' => 'one',
            ],
        ], $this->sent);
    }

    private function browserPage(string $json): string
    {
        return '<html><head><meta name="color-scheme" content="light dark"><meta charset="utf-8"></head><body><pre>'
            . $json
            . '</pre><div class="json-formatter-container"></div></body></html>';
    }

    private function fetch(string $response): string
    {
        $solver = $this->solver($this->session('s'), $this->page($response, 200));

        return $this->start($solver)->get('https://almalittera.lt/products.json')->body;
    }

    private function solver(Response|Throwable ...$answers): FlareSolverr
    {
        $stack = HandlerStack::create(new MockHandler(array_values($answers)));
        $stack->push(Middleware::tap(function (RequestInterface $request, array $options): void {
            $this->sent[] = json_decode((string) $request->getBody(), true);
            $this->lastOptions = $options;
        }));

        return new FlareSolverr('http://fs/v1', 1500, 2, new Client([
            'handler' => $stack,
        ]));
    }

    private function session(mixed $id): Response
    {
        return new Response(200, [], json_encode([
            'status' => 'ok',
            'session' => $id,
        ], JSON_THROW_ON_ERROR));
    }

    private function page(string $body, ?int $status): Response
    {
        return new Response(200, [], json_encode([
            'status' => 'ok',
            'solution' => [
                'status' => $status,
                'response' => $body,
            ],
        ], JSON_THROW_ON_ERROR));
    }

    private function failure(): ConnectException
    {
        return new ConnectException('down', new Request('POST', 'http://fs/v1'));
    }

    /**
     * Opens the session, or replaces one about to end, without its line on STDERR.
     */
    private function start(FlareSolverr $solver): FlareSolverr
    {
        StderrCapture::during(static function () use ($solver): void {
            $solver->ensureSession();
        });

        return $solver;
    }
}
