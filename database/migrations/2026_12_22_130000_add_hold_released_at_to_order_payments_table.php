<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Отмена заказа ДО капчура (деньги только захолдированы, TRTYPE=21
        // ещё не уходил) сейчас не освобождает холд на карте клиента вообще —
        // ни банк, ни 1С (у неё нет метода отмены) об этом не узнают. Банк
        // разрешает ровно один reversal (TRTYPE=24) на транзакцию — тот же
        // приём идемпотентности, что и везде: атомарная заявка
        // (UPDATE ... WHERE hold_released_at IS NULL), кто первый её
        // проставил, тот и шлёт reverse.
        if (Schema::hasColumn('order_payments', 'hold_released_at')) {
            return;
        }

        Schema::table('order_payments', function (Blueprint $table) {
            $table->timestamp('hold_released_at')->nullable()->after('onec_payment_requested_at');
        });
    }

    public function down(): void
    {
        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropColumn('hold_released_at');
        });
    }
};
