<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1С CreatePayment must reach 1С exactly once per authorization — same
        // reasoning as capture_requested_at above: handle() can run more than
        // once (bank retries the server callback / races PollVictoriaBankStatusJob).
        // Atomic one-shot claim: the first handler to set it
        // (UPDATE ... WHERE onec_payment_requested_at IS NULL) is the only one
        // that sends CreatePayment.
        if (Schema::hasColumn('order_payments', 'onec_payment_requested_at')) {
            return;
        }

        Schema::table('order_payments', function (Blueprint $table) {
            $table->timestamp('onec_payment_requested_at')->nullable()->after('authorized_at');
        });
    }

    public function down(): void
    {
        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropColumn('onec_payment_requested_at');
        });
    }
};
