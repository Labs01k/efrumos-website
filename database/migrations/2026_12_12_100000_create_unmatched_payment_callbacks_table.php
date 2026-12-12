<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EFA-24 — банковский callback, по которому не нашёлся заказ или платёж
 * (`VictoriaBankController::callback()`) — раньше это терялось в
 * `Log::warning`, никто не видел. Храним, чтобы отчёт сверки мог это
 * показать оператору, а не только написать в лог, который не читают.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unmatched_payment_callbacks', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 32);
            $table->string('order_id_raw', 64)->nullable();
            $table->json('payload');
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unmatched_payment_callbacks');
    }
};
