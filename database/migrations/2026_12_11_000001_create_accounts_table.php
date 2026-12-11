<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('external_id', 64)->unique();
            $table->string('display_name');
            $table->boolean('is_authenticated')->default(true);
            $table->boolean('in_scope')->default(true);
            // Newest sale time from the last completed walk; only moves forward (KTD3).
            $table->timestampTz('watermark')->nullable();
            // The walk in progress, saved with every page so a retry resumes at the failed page (KTD3).
            $table->timestampTz('walk_from')->nullable();
            $table->bigInteger('walk_marker')->nullable();
            $table->timestampTz('walk_newest_at')->nullable();
            $table->timestampTz('backfilled_at')->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            $table->string('last_error', 500)->nullable();
            // The analytics summary committed by the last successful sync (KTD11).
            // json, not jsonb: jsonb re-sorts keys, so the snapshot would not read back identical.
            $table->json('analytics_snapshot')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
