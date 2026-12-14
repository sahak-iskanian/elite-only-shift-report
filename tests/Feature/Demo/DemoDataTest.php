<?php

declare(strict_types=1);

use App\Domain\Shift;
use App\Models\Account;
use App\Models\Sale;
use App\Services\Demo\DemoDataService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 15:00:00', 'UTC'));
    config(['fansapi.key' => '']);
});

it('fills an empty database, and the report matches the totals it worked out itself', function () {
    $totals = app(DemoDataService::class)->seed(now());

    expect(Account::count())->toBe(12)->and(Sale::count())->toBeGreaterThanOrEqual(12 * 60);

    $report = $this->getJson('/api/report')
        ->assertOk()
        ->assertJsonPath('data.sync.sync_enabled', false)
        ->assertJsonPath('data.sync.is_stale', false);

    foreach (Shift::cases() as $shift) {
        expect($report->json("data.currencies.0.shift_totals.{$shift->value}"))->toMatchArray($totals[$shift->value]);
    }
});

it('prints the expected totals per shift', function () {
    $this->artisan('demo:seed')
        ->expectsOutputToContain('Demo data added')
        ->expectsOutputToContain('Shift 2 (1pm–9pm)')
        ->assertSuccessful();
});

it('refuses when the database already has accounts', function () {
    Account::factory()->create();

    $this->artisan('demo:seed')->expectsOutputToContain('already has accounts')->assertFailed();

    expect(Account::count())->toBe(1)->and(Sale::count())->toBe(0);
});

it('refuses when a fansapi key is set', function () {
    config(['fansapi.key' => 'a-real-key']);

    $this->artisan('demo:seed')->expectsOutputToContain('FANSAPI_KEY is set')->assertFailed();

    expect(Account::count())->toBe(0);
});

it('runs no scheduled sync without a key', function () {
    $syncs = collect(app(Schedule::class)->events())->filter(
        fn ($event) => str_contains((string) $event->command, 'sales:sync') || str_contains((string) $event->command, 'accounts:refresh'),
    );

    expect($syncs)->toHaveCount(2)
        ->and($syncs->contains(fn ($event) => $event->filtersPass(app())))->toBeFalse();

    config(['fansapi.key' => 'a-real-key']);

    expect($syncs->every(fn ($event) => $event->filtersPass(app())))->toBeTrue();
});
