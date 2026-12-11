<?php

declare(strict_types=1);

namespace App\FansApi;

use App\Domain\DateRange;
use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Data\TransactionPage;
use App\FansApi\Data\TypeTotals;
use App\FansApi\Exceptions\AccountUnauthenticatedException;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\Exceptions\RateLimitedException;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\Exceptions\TransientApiException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class HttpFansApi implements FansApi
{
    private const SUMMARY = 'analytics/financial/transactions/summary';

    private const BY_TYPE = 'analytics/financial/transactions/by-type';

    // Cloudflare in front of fansapi blocks some default user agents (live test, 2026-12-11).
    private const USER_AGENT = 'elite-only-shift-report/1.0';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $key,
        private readonly int $timeoutSeconds,
        private readonly int $pageSize,
        private readonly int $concurrency,
    ) {}

    public function accounts(): array
    {
        $items = $this->send(fn (PendingRequest $http) => $http->get('accounts'))->json();

        return array_map(
            AccountData::fromApi(...),
            array_values(array_filter(is_array($items) ? $items : [], 'is_array')),
        );
    }

    public function transactions(string $accountId, CarbonImmutable $from, ?int $marker): TransactionPage
    {
        $query = ['limit' => $this->pageSize, 'startDate' => $from->utc()->format('Y-m-d H:i:s')];
        if ($marker !== null) {
            $query['marker'] = $marker;
        }

        $response = $this->send(
            fn (PendingRequest $http) => $http->get(rawurlencode($accountId).'/transactions', $query),
            $accountId,
        );

        return TransactionPage::fromApi((array) $response->json());
    }

    public function summary(array $accountIds, DateRange $range): AnalyticsSummary
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post(self::SUMMARY, self::analyticsBody($accountIds, $range)));

        return AnalyticsSummary::fromApi(self::data($response), $range);
    }

    public function summaries(array $accountIds, DateRange $range): array
    {
        $summaries = [];

        foreach (array_chunk($accountIds, max(1, $this->concurrency)) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $id) => $this->configure($pool->as($id))->post(self::SUMMARY, self::analyticsBody([$id], $range)),
                $chunk,
            ));

            foreach ($chunk as $id) {
                $response = $responses[$id] ?? null;

                if ($response instanceof Response && $response->successful() && is_array($response->json('data'))) {
                    $summaries[$id] = AnalyticsSummary::fromApi(self::data($response), $range);

                    continue;
                }

                Log::warning('fansapi.summary_unavailable', [
                    'account' => $id,
                    'status' => $response instanceof Response ? $response->status() : 'no response',
                ]);
            }
        }

        return $summaries;
    }

    public function totalsByType(string $accountId, DateRange $range): array
    {
        $data = self::data($this->send(
            fn (PendingRequest $http) => $http->post(self::BY_TYPE, self::analyticsBody([$accountId], $range)),
            $accountId,
        ));

        $totals = [];
        foreach ($data as $type => $row) {
            if (is_array($row)) {
                $totals[(string) $type] = TypeTotals::fromApi($row);
            }
        }

        return $totals;
    }

    /**
     * @param  list<string>  $accountIds
     * @return array{account_ids: list<string>, start_date: string, end_date: string}
     */
    private static function analyticsBody(array $accountIds, DateRange $range): array
    {
        return ['account_ids' => $accountIds, 'start_date' => $range->from, 'end_date' => $range->to];
    }

    /** @param Closure(PendingRequest): Response $call */
    private function send(Closure $call, ?string $accountId = null): Response
    {
        try {
            $response = $call($this->configure(Http::createPendingRequest()));
        } catch (ConnectionException $e) {
            throw new TransientApiException('Could not reach fansapi: '.$e->getMessage(), previous: $e);
        } catch (RequestException $e) {
            // Not chained: its message quotes the response body, which must not reach logs (R14).
            throw $this->classify($e->response, $accountId);
        }

        if ($response->successful()) {
            return $response;
        }

        throw $this->classify($response, $accountId);
    }

    private function configure(PendingRequest $request): PendingRequest
    {
        return $request
            ->baseUrl($this->baseUrl)
            ->withToken($this->key)
            ->withUserAgent(self::USER_AGENT)
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout($this->timeoutSeconds);
    }

    private function classify(Response $response, ?string $accountId): FansApiException
    {
        $status = $response->status();
        $where = $accountId === null ? '' : " for account {$accountId}";

        return match (true) {
            $status === 429 => new RateLimitedException(max(1, (int) ($response->header('Retry-After') ?: 60))),
            $status === 402 => TeamBlockedException::outOfCredits(),
            $status === 401 && $accountId !== null && self::isSessionError($response) => new AccountUnauthenticatedException("Account {$accountId} needs re-authentication in fansapi"),
            $status === 401, $status === 403 => TeamBlockedException::keyRejected($status),
            $status === 408, $status >= 500 => new TransientApiException("fansapi returned HTTP {$status}{$where}"),
            default => new FansApiException("fansapi rejected the request with HTTP {$status}{$where}".self::detail($response)),
        };
    }

    /**
     * The analytics payload. A 200 without one (a maintenance page, an error envelope) must fail,
     * never read as an account with no sales.
     *
     * @return array<mixed>
     */
    private static function data(Response $response): array
    {
        $data = $response->json('data');
        if (! is_array($data)) {
            throw new TransientApiException('fansapi returned analytics without data');
        }

        return $data;
    }

    /** Laravel's own bad-token answer is "Unauthenticated.", so only session wording marks one account. */
    private static function isSessionError(Response $response): bool
    {
        $body = strtolower($response->body());

        return str_contains($body, 'session') || str_contains($body, 'reauth');
    }

    /**
     * The API's own error message, if it sent one. Never the raw body: error text is stored and logged,
     * and a body could carry anything (R14).
     */
    private static function detail(Response $response): string
    {
        $message = $response->json('message');

        return is_string($message) ? ': '.Str::limit($message, 200) : '';
    }
}
