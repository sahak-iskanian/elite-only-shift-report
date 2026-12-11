<?php

declare(strict_types=1);

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\Models\Account;
use App\Repositories\SyncRunRepository;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $this->repo = app(SyncRunRepository::class);
});

it('starts, counts and finishes a run', function () {
    $run = $this->repo->start(Account::factory()->create(), SyncKind::Backfill);
    expect($run->outcome)->toBe(RunOutcome::Running);

    $this->repo->recordRequests($run, requests: 1, credits: 1, rows: 100);
    $this->repo->recordRequests($run, requests: 1, credits: 1, rows: 40);
    $this->repo->finish($run, RunOutcome::Failed, str_repeat('x', 600));

    $run->refresh();
    expect([$run->requests, $run->credits_used, $run->rows_upserted])->toBe([2, 2, 140])
        ->and($run->outcome)->toBe(RunOutcome::Failed)
        ->and(strlen((string) $run->error))->toBeLessThanOrEqual(500)
        ->and($run->finished_at?->toIso8601String())->toBe('2026-12-11T15:00:00+00:00');
});

it('knows when a kind of run last succeeded', function () {
    expect($this->repo->lastSuccessAt(SyncKind::Detect))->toBeNull();

    $old = $this->repo->start(null, SyncKind::Detect);
    $this->repo->finish($old, RunOutcome::Succeeded);
    $this->travel(15)->minutes();
    $failed = $this->repo->start(null, SyncKind::Detect);
    $this->repo->finish($failed, RunOutcome::Failed, 'boom');

    expect($this->repo->lastSuccessAt(SyncKind::Detect)?->toIso8601String())->toBe('2026-12-11T15:00:00+00:00');
});

it('sums requests and credits since a moment', function () {
    $this->repo->recordRequests($this->repo->start(null, SyncKind::Detect), requests: 4);
    $this->repo->recordRequests($this->repo->start(null, SyncKind::Incremental), requests: 3, credits: 3);

    expect($this->repo->usageSince(now()->subDay()))->toBe(['requests' => 7, 'credits' => 3])
        ->and($this->repo->usageSince(now()->addMinute()))->toBe(['requests' => 0, 'credits' => 0]);
});
