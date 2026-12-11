<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_runs', function (Blueprint $table) {
            $table->id();
            // Null for a change-detection run, which covers all accounts.
            $table->foreignId('account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('outcome', 20);
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedInteger('credits_used')->default(0);
            $table->unsignedInteger('rows_upserted')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();

            $table->index(['kind', 'outcome', 'finished_at']);
            $table->index('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_runs');
    }
};
