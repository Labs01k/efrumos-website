<?php

namespace App\Services\Reconciliation;

use App\Models\IntegrationIdMapping;
use App\Models\OrderPayment;
use App\Models\UnmatchedPaymentCallback;
use Illuminate\Support\Carbon;

/**
 * EFA-24 — ежедневная сверка заказов/денег/1С для оператора (раздел 7 ТЗ,
 * риск "оплата после автоотмены" — здесь сводка видимая человеку, не только
 * лог). Бонусы сюда не входят — списания бонусов в коде нет вообще (EFA-17
 * п.3), нечем свериться, пока не появится.
 */
class ReconciliationService
{
    /**
     * @return array{payments_without_order: array<int, array<string, mixed>>, payments_after_cancel: array<int, array<string, mixed>>, onec_sync_issues: array<int, array<string, mixed>>}
     */
    public function report(int $days = 30): array
    {
        $since = now()->subDays($days);

        return [
            'payments_without_order' => $this->paymentsWithoutOrder($since),
            'payments_after_cancel' => $this->paymentsAfterCancel($since),
            'onec_sync_issues' => $this->onecSyncIssues(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function paymentsWithoutOrder(Carbon $since): array
    {
        return UnmatchedPaymentCallback::where('created_at', '>=', $since)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (UnmatchedPaymentCallback $row): array => [
                'order_id_raw' => $row->order_id_raw,
                'provider' => $row->provider,
                'action_rc' => trim(($row->payload['ACTION'] ?? '') . '/' . ($row->payload['RC'] ?? '')),
                'detected_at' => $row->created_at?->toISOString(),
            ])
            ->all();
    }

    /**
     * Деньги списаны банком (`confirmed_at` стоит — реальный TRTYPE=21
     * прошёл), но заказ не в Paid — т.е. он отменён/возвращён ПОСЛЕ того,
     * как банк уже принял деньги (см. VictoriaBankPaymentResultHandler::
     * safeTransition(), Log::critical там же — этот отчёт даёт то же самое,
     * но человеку, который реально открывает Filament, а не grep по логам).
     *
     * @return array<int, array<string, mixed>>
     */
    private function paymentsAfterCancel(Carbon $since): array
    {
        return OrderPayment::query()
            ->whereNotNull('confirmed_at')
            ->where('confirmed_at', '>=', $since)
            ->whereHas('order', fn ($q) => $q->whereIn('payment_status', ['cancelled', 'refunded']))
            ->with('order')
            ->orderByDesc('confirmed_at')
            ->get()
            ->map(fn (OrderPayment $payment): array => [
                'orders_id' => $payment->orders_id,
                'payment_status' => $payment->order?->payment_status?->value,
                'amount' => $payment->amount_bani / 100,
                'rrn' => $payment->rrn,
                'confirmed_at' => $payment->confirmed_at?->toISOString(),
            ])
            ->all();
    }

    /**
     * Тот же критерий, что у `integration:check-desync` (failed/застрявший
     * pending) — здесь не дублируем алерт, просто делаем видимым в отчёте.
     *
     * @return array<int, array<string, mixed>>
     */
    private function onecSyncIssues(): array
    {
        $stuckSince = now()->subMinutes(60);

        return IntegrationIdMapping::query()
            ->where('onec_status', 'failed')
            ->orWhere(function ($q) use ($stuckSince) {
                $q->where('onec_status', 'pending')->where('created_at', '<', $stuckSince);
            })
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (IntegrationIdMapping $mapping): array => [
                'orders_id' => $mapping->orders_id,
                'onec_status' => $mapping->onec_status,
                'onec_attempts' => $mapping->onec_attempts,
                'last_error' => $mapping->last_error,
                'created_at' => $mapping->created_at?->toISOString(),
            ])
            ->all();
    }
}
