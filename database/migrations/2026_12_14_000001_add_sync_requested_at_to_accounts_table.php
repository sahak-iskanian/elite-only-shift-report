<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            // When a change was first queued for this account and not yet synced. Cleared by a finished walk,
            // so "Last synced" can tell a working queue from one whose workers are down.
            $table->timestampTz('sync_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('sync_requested_at');
        });
    }
};
