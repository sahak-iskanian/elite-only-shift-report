<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->bigInteger('gross_cents');
            $table->bigInteger('net_cents');
            $table->bigInteger('fee_cents');
            $table->bigInteger('vat_cents');
            $table->bigInteger('tax_cents');
            $table->char('currency', 3);
            // Raw API values; wide enough that an unknown type or status is stored, never rejected (R3).
            $table->string('type');
            $table->string('category', 20);
            $table->string('status');
            $table->timestampTz('sold_at');
            $table->date('shift_date');
            $table->unsignedSmallInteger('shift');
            $table->timestampsTz();

            // The database enforces "stored once" (KTD2).
            $table->unique(['account_id', 'external_id']);
            // The report scans a range of shift dates and groups by account.
            $table->index(['shift_date', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales');
    }
};
