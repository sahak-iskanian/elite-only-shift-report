<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Data\TransactionPage;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\FansApi;
use App\Models\Account;
use App\Models\Sale;
use App\Models\SyncRun;
use App\Services\Sync\SyncPause;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $this->api = fakeFansApi()->addAccount('acct_a', 'Ava')->addAccount('acct_b', 'Bea')
        ->addSale('acct_a', 'a1', '2026-12-05 12:00', grossCents: 1000)
        ->addSale('acct_a', 'a2', '2026-12-06 12:00', grossCents: 2000, type: 'tip')
        ->addSale('acct_b', 'b1', '2026-12-07 12:00', grossCents: 1500);
    $this->artisan('sales:sync');
});

it('re-reads nothing when every account matches fansapi', function () {
    $this->artisan('sales:repair')
        ->expectsOutput('Checked 2 account(s) against fansapi for 2026-11-13 to 2026-12-10.')
        ->expectsOutput('0 re-read, 0 flagged as still different, 0 left for later (a sync or re-read is under way).')
        ->assertSuccessful();

    expect(SyncRun::query()->where('kind', SyncKind::Reconcile)->count())->toBe(0);
});

it('finds a late sale the incremental read missed and fetches it with a full re-read', function () {
    // A sale that reaches the API days after its own timestamp: outside every 2-hour overlap.
    $this->api->addSale('acct_a', 'late', '2026-12-03 09:00', grossCents: 700);
    $this->artisan('sales:sync'); // detection sees the change; the incremental read cannot reach it
    expect(Sale::query()->where('external_id', 'late')->exists())->toBeFalse();

    $this->artisan('sales:repair')->expectsOutputToContain('re-read: Ava')->assertSuccessful();

    expect(Sale::query()->where('external_id', 'late')->exists())->toBeTrue();
});

it('finds a refund that was never stored and applies it with a full re-read', function () {
    $this->api->setStatus('acct_b', 'b1', 'undo');
    Account::query()->where('external_id', 'acct_b')->update(['analytics_snapshot' => null]); // as if detection missed it

    $this->artisan('sales:repair')->expectsOutputToContain('re-read: Bea')->assertSuccessful();

    expect(Sale::query()->where('external_id', 'b1')->value('status'))->toBe(Sale::STATUS_REVERSED);
});

it('pays for a difference once, and flags it when the re-read did not fix it, however long it lasts', function () {
    $reads = fn () => SyncRun::query()->where('kind', SyncKind::Reconcile)->count();
    Sale::query()->where('external_id', 'a1')->update(['gross_cents' => 999]);

    $this->artisan('sales:repair')->expectsOutputToContain('re-read: Ava');
    expect(Sale::query()->where('external_id', 'a1')->value('gross_cents'))->toBe(1000)->and($reads())->toBe(1);

    Sale::query()->where('external_id', 'a1')->update(['gross_cents' => 999]); // a difference the re-read cannot fix
    foreach ([1, 4, 8] as $hours) { // all on the same UTC day; when the checked days move, the figures change
        $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC')->addHours($hours)->addMinutes(40));
        $this->artisan('sales:repair')->expectsOutputToContain('flagged: Ava');
    }

    expect($reads())->toBe(1)
        ->and(Account::query()->where('external_id', 'acct_a')->value('last_error'))->toContain('still differ from fansapi');
});

it('re-reads again once fansapi\'s figures for the account change', function () {
    Sale::query()->where('external_id', 'a1')->update(['gross_cents' => 999]);
    $this->artisan('sales:repair');
    Sale::query()->where('external_id', 'a1')->update(['gross_cents' => 999]);
    $this->artisan('sales:repair')->expectsOutputToContain('flagged: Ava');

    $this->api->addSale('acct_a', 'a3', '2026-12-08 12:00', grossCents: 400);
    $this->artisan('sales:repair')->expectsOutputToContain('re-read: Ava');

    expect(Sale::query()->where('external_id', 'a3')->exists())->toBeTrue();
});

it('tries a failed re-read again after six hours, not every hour', function () {
    Sale::query()->where('external_id', 'b1')->delete();
    $this->api->failNextTransactions('acct_b', new FansApiException('fansapi rejected the request'));

    $this->artisan('sales:repair')->expectsOutputToContain('re-read: Bea');
    expect(Sale::query()->where('external_id', 'b1')->exists())->toBeFalse(); // the re-read failed

    $this->travel(1)->hours();
    $this->artisan('sales:repair')->expectsOutputToContain('1 left for later');

    $this->travel(6)->hours();
    $this->artisan('sales:repair')->expectsOutputToContain('re-read: Bea');
    expect(Sale::query()->where('external_id', 'b1')->exists())->toBeTrue();
});

it('does nothing while syncing is paused', function () {
    Sale::query()->where('external_id', 'b1')->delete();
    app(SyncPause::class)->pause();

    $this->artisan('sales:repair')->expectsOutputToContain('Checked 0 account(s)')->assertSuccessful();

    expect(SyncRun::query()->where('kind', SyncKind::Verify)->count())->toBe(0);
});

it('fails, and records the failure, when fansapi answers none of the checks', function () {
    $this->api->analyticsFailure = new FansApiException('fansapi is down');

    $this->artisan('sales:repair')->expectsOutputToContain('nothing was checked')->assertFailed();

    expect(SyncRun::query()->where('kind', SyncKind::Verify)->sole()->outcome)->toBe(RunOutcome::Failed);
});

it('records the check as failed when it stops halfway', function () {
    app()->instance(FansApi::class, new class implements FansApi
    {
        public function accounts(): array
        {
            throw new LogicException('not used');
        }

        public function transactions(string $accountId, CarbonImmutable $from, ?int $marker): TransactionPage
        {
            throw new LogicException('not used');
        }

        public function summary(array $accountIds, DateRange $range): AnalyticsSummary
        {
            throw new LogicException('not used');
        }

        public function summaries(array $accountIds, DateRange $range): array
        {
            throw new RuntimeException('connection reset');
        }

        public function totalsByType(string $accountId, DateRange $range): array
        {
            throw new LogicException('not used');
        }
    });

    expect(fn () => $this->artisan('sales:repair'))->toThrow(RuntimeException::class);

    expect(SyncRun::query()->where('kind', SyncKind::Verify)->sole())
        ->outcome->toBe(RunOutcome::Failed)->error->toBe('connection reset');
});

it('leaves an account alone while a sync for it is already waiting', function () {
    Sale::query()->where('external_id', 'b1')->delete();
    Account::query()->where('external_id', 'acct_b')->update(['sync_requested_at' => now()->subMinutes(5)]);

    $this->artisan('sales:repair')
        ->expectsOutput('0 re-read, 0 flagged as still different, 1 left for later (a sync or re-read is under way).')
        ->assertSuccessful();
});

it('records its free requests like every other run', function () {
    $this->artisan('sales:repair');

    expect(SyncRun::query()->where('kind', SyncKind::Verify)->sole())
        ->requests->toBe(2)->credits_used->toBe(0)->outcome->toBe(RunOutcome::Succeeded);
});

it('runs every hour, only with a key', function () {
    $repair = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'sales:repair'));

    expect($repair)->not->toBeNull()->and($repair->expression)->toBe('40 * * * *')->and($repair->filtersPass(app()))->toBeTrue();

    config(['fansapi.key' => '']);
    expect($repair->filtersPass(app()))->toBeFalse();
});
