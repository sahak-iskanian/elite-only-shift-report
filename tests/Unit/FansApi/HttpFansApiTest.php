<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\FansApi\Exceptions\AccountUnauthenticatedException;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\Exceptions\RateLimitedException;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\Exceptions\TransientApiException;
use App\FansApi\HttpFansApi;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tests\Support\Fixture;

beforeEach(function () {
    $this->api = new HttpFansApi('https://fansapi.test/api', 'secret-key', timeoutSeconds: 5, pageSize: 100, concurrency: 2);
    $this->from = CarbonImmutable::parse('2026-11-12 10:00:00', 'UTC');
    $this->range = new DateRange('2026-11-12', '2027-01-10');
    $this->failureOf = fn (callable $call) => rescue($call, fn (Throwable $e) => $e, report: false);
});

it('asks for one page from the window start, at the largest page size, from the marker', function () {
    Http::fake(['fansapi.test/api/acct_1/transactions*' => Http::response(Fixture::json('transactions-page'))]);

    $page = $this->api->transactions('acct_1', $this->from, 1796979701);

    expect($page->items)->toHaveCount(3);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://fansapi.test/api/acct_1/transactions?')
        && (int) $request['limit'] === 100
        && $request['startDate'] === '2026-11-12 10:00:00'
        && (int) $request['marker'] === 1796979701
        && $request->hasHeader('Authorization', 'Bearer secret-key')
        && $request->hasHeader('User-Agent', 'elite-only-shift-report/1.0'));
});

it('sends the start instant in UTC whatever zone it arrives in', function () {
    Http::fake(['fansapi.test/*' => Http::response(Fixture::json('transactions-empty'))]);

    $this->api->transactions('acct_1', CarbonImmutable::parse('2026-11-12 05:00:00', 'America/New_York'), null);

    Http::assertSent(fn (Request $request) => $request['startDate'] === '2026-11-12 10:00:00');
});

it('leaves the marker out on the first page', function () {
    Http::fake(['fansapi.test/*' => Http::response(Fixture::json('transactions-empty'))]);

    $this->api->transactions('acct_1', $this->from, null);

    Http::assertSent(fn (Request $request) => ! isset($request['marker']));
});

it('classifies failures so the sync knows what to do', function (int $status, string $body, string $type) {
    Http::fake(['fansapi.test/*' => Http::response($body, $status)]);

    expect(($this->failureOf)(fn () => $this->api->transactions('acct_1', $this->from, null)))->toBeInstanceOf($type);
})->with([
    'out of credits' => [402, '{"message":"Insufficient credits"}', TeamBlockedException::class],
    'key rejected' => [401, '{"message":"Unauthenticated."}', TeamBlockedException::class],
    'blocked' => [403, '<html>blocked</html>', TeamBlockedException::class],
    'account session expired' => [401, '{"error":"SESSION_EXPIRED:NEEDS_REAUTHENTICATION"}', AccountUnauthenticatedException::class],
    'server error' => [500, 'oops', TransientApiException::class],
    'bad gateway' => [502, 'oops', TransientApiException::class],
    'timeout' => [408, '', TransientApiException::class],
]);

it('passes on the Retry-After delay, defaulting to 60 seconds', function (array $headers, int $seconds) {
    Http::fake(['fansapi.test/*' => Http::response('', 429, $headers)]);

    $failure = ($this->failureOf)(fn () => $this->api->transactions('acct_1', $this->from, null));

    expect($failure)->toBeInstanceOf(RateLimitedException::class)
        ->and($failure->retryAfterSeconds)->toBe($seconds);
})->with([
    'header given' => [['Retry-After' => '30'], 30],
    'no header' => [[], 60],
]);

it('does not mark a rejected request as worth retrying', function () {
    Http::fake(['fansapi.test/*' => Http::response('{"message":"The limit may not be greater than 100."}', 422)]);

    $failure = ($this->failureOf)(fn () => $this->api->transactions('acct_1', $this->from, null));

    expect($failure)->toBeInstanceOf(FansApiException::class)
        ->not->toBeInstanceOf(TransientApiException::class)
        ->and($failure->getMessage())->toContain('HTTP 422')->toContain('limit may not be greater');
});

it('keeps a raw response body out of the error message, which is stored and logged', function () {
    Http::fake(['fansapi.test/*' => Http::response('<html>Payment for message from FAN NAME</html>', 400)]);

    $failure = ($this->failureOf)(fn () => $this->api->transactions('acct_1', $this->from, null));

    expect($failure->getMessage())->toContain('HTTP 400')->not->toContain('FAN NAME');
});

it('classifies a failure Laravel raises itself without passing its message on', function () {
    Http::fake(fn () => throw new RequestException(new Response(new Psr7Response(502, [], 'Payment from FAN NAME'))));

    $failure = ($this->failureOf)(fn () => $this->api->transactions('acct_1', $this->from, null));

    expect($failure)->toBeInstanceOf(TransientApiException::class)
        ->and($failure->getMessage())->not->toContain('FAN NAME')
        ->and($failure->getPrevious())->toBeNull();
});

it('treats a dropped connection as transient', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    expect(fn () => $this->api->transactions('acct_1', $this->from, null))->toThrow(TransientApiException::class);
});

it('never puts the API key in an error message', function (int $status) {
    Http::fake(['fansapi.test/*' => Http::response('{"message":"nope"}', $status)]);

    $failure = ($this->failureOf)(fn () => $this->api->transactions('acct_1', $this->from, null));

    expect($failure->getMessage())->not->toContain('secret-key');
})->with([401, 402, 422, 429, 500]);

it('lists accounts from the bare array the API returns', function () {
    Http::fake(['fansapi.test/api/accounts' => Http::response(Fixture::json('accounts'))]);

    $accounts = $this->api->accounts();

    expect($accounts)->toHaveCount(2)
        ->and($accounts[0]->externalId)->toBe('acct_00000000000000000000000000000001')
        ->and($accounts[1]->isAuthenticated)->toBeFalse();
});

it('asks the free summary for a set of accounts and a date range', function () {
    Http::fake(['fansapi.test/api/analytics/financial/transactions/summary' => Http::response(Fixture::json('summary'))]);

    $summary = $this->api->summary(['acct_1', 'acct_2'], $this->range);

    expect($summary->grossCents)->toBe(964233)->and($summary->range)->toBe($this->range);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request['account_ids'] === ['acct_1', 'acct_2']
        && $request['start_date'] === '2026-11-12'
        && $request['end_date'] === '2027-01-10');
});

it('asks for one summary per account in parallel and skips accounts whose call failed', function () {
    Http::fake(fn (Request $request) => $request['account_ids'] === ['acct_2']
        ? Http::response('{"message":"One or more selected accounts are invalid"}', 422)
        : Http::response(Fixture::json('summary')));

    $summaries = $this->api->summaries(['acct_1', 'acct_2', 'acct_3'], $this->range);

    expect(array_keys($summaries))->toBe(['acct_1', 'acct_3']);
    expect(Http::recorded(fn (Request $request) => $request->url() === 'https://fansapi.test/api/analytics/financial/transactions/summary'
        && $request->hasHeader('Authorization', 'Bearer secret-key')
        && $request->hasHeader('User-Agent', 'elite-only-shift-report/1.0')))->toHaveCount(3);
});

it('treats an analytics answer without data as a failure, never as zero sales', function () {
    Http::fake(['fansapi.test/*' => Http::response('<html>maintenance</html>')]);

    expect(fn () => $this->api->summary(['acct_1'], $this->range))->toThrow(TransientApiException::class)
        ->and(fn () => $this->api->totalsByType('acct_1', $this->range))->toThrow(TransientApiException::class)
        ->and($this->api->summaries(['acct_1'], $this->range))->toBe([]);
});

it('leaves out an account whose pooled summary call could not connect', function () {
    Http::fake(fn (Request $request) => $request['account_ids'] === ['acct_2']
        ? Http::failedConnection()
        : Http::response(Fixture::json('summary')));

    expect(array_keys($this->api->summaries(['acct_1', 'acct_2'], $this->range)))->toBe(['acct_1']);
});

it('reads totals per transaction type', function () {
    Http::fake(['fansapi.test/api/analytics/financial/transactions/by-type' => Http::response(Fixture::json('by-type'))]);

    $totals = $this->api->totalsByType('acct_1', $this->range);

    expect(array_keys($totals))->toBe(['tip', 'message'])
        ->and($totals['message']->grossCents)->toBe(343999);
});
