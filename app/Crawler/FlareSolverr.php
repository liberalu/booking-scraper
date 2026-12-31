<?php

declare(strict_types=1);

namespace App\Crawler;

use App\DTO\FetchedPage;
use App\Support\FlareSolverrSettings;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Date;
use RuntimeException;
use Throwable;

final class FlareSolverr
{
    private const int PRE_ROTATION_BUFFER_S = 90;
    private const int TIMEOUT_MARGIN_S = 30;
    private const int CONNECT_TIMEOUT_S = 10;
    private const int OK = 200;
    private const int BAD_GATEWAY = 502;

    private ?string $sessionId = null;
    private int $sessionStartedAt = 0;
    private readonly int $sessionTtlSeconds;

    public function __construct(
        private readonly string $endpoint,
        private readonly int $maxTimeoutMs,
        int $sessionTtlMinutes,
        private readonly Client $client = new Client(),
    ) {
        $this->sessionTtlSeconds = $sessionTtlMinutes * 60;
    }

    public static function fromSettings(FlareSolverrSettings $settings): self
    {
        return new self($settings->endpoint, $settings->maxTimeoutMs, $settings->sessionTtlMinutes);
    }

    public function get(string $url): FetchedPage
    {
        $data = $this->call([
            'cmd' => 'request.get',
            'url' => $url,
            'session' => $this->ensureSession(),
            'maxTimeout' => $this->maxTimeoutMs,
        ]);
        if (($data['status'] ?? null) !== 'ok') {
            return new FetchedPage(self::BAD_GATEWAY, $this->string($data['message'] ?? null, 'FlareSolverr error'));
        }

        $solution = is_array($data['solution'] ?? null) ? $data['solution'] : [];

        return new FetchedPage(
            is_int($solution['status'] ?? null) ? $solution['status'] : self::OK,
            $this->unwrapJson($this->string($solution['response'] ?? null, '')),
        );
    }

    public function ensureSession(): string
    {
        $now = Date::now()->getTimestamp();

        if ($this->sessionId !== null) {
            $age = $now - $this->sessionStartedAt;

            if ($age < $this->sessionTtlSeconds - self::PRE_ROTATION_BUFFER_S) {
                return $this->sessionId;
            }

            if ($age < $this->sessionTtlSeconds) {
                $old = $this->sessionId;

                try {
                    $new = $this->createSession($now);
                } catch (Throwable) {
                    fwrite(STDERR, "  flaresolverr: pre-rotation failed, staying on the old session\n");

                    return $old;
                }

                $this->destroySession($old);

                return $new;
            }

            $this->destroySession($this->sessionId);
        }

        return $this->createSession($now);
    }

    public function close(): void
    {
        if ($this->sessionId !== null) {
            $this->destroySession($this->sessionId);
            $this->sessionId = null;
        }
    }

    /**
     * Chrome shows a JSON response as text inside a page of its own.
     */
    private function unwrapJson(string $body): string
    {
        return preg_match('~^<html><head>.{0,300}?</head><body><pre[^>]*>([{\[].*)</pre>(?:<div class="json-formatter-container"></div>)?</body></html>\s*$~s', $body, $match) === 1
            ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : $body;
    }

    private function createSession(int $now): string
    {
        $data = $this->call([
            'cmd' => 'sessions.create',
        ]);
        $session = $data['session'] ?? null;
        if (!is_string($session) || $session === '') {
            throw new RuntimeException('FlareSolverr sessions.create returned no session id');
        }

        $this->sessionId = $session;
        $this->sessionStartedAt = $now;
        fwrite(STDERR, "  flaresolverr: session {$session}\n");

        return $session;
    }

    private function destroySession(string $session): void
    {
        try {
            $this->call([
                'cmd' => 'sessions.destroy',
                'session' => $session,
            ]);
        } catch (Throwable) {
            fwrite(STDERR, "  flaresolverr: destroy of session {$session} failed (continuing)\n");
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function call(array $body): array
    {
        try {
            $response = $this->client->post($this->endpoint, [
                'json' => $body,
                'timeout' => $this->maxTimeoutMs / 1000 + self::TIMEOUT_MARGIN_S,
                'connect_timeout' => self::CONNECT_TIMEOUT_S,
            ]);
        } catch (GuzzleException $guzzleException) {
            throw new RuntimeException('FlareSolverr request failed: ' . $guzzleException->getMessage(), $guzzleException->getCode(), previous: $guzzleException);
        }

        $decoded = json_decode((string) $response->getBody(), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('FlareSolverr returned a non-JSON body');
        }

        $object = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $object[$key] = $value;
            }
        }

        return $object;
    }

    private function string(mixed $value, string $default): string
    {
        return is_string($value) ? $value : $default;
    }
}
