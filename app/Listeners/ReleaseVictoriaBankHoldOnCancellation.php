<?php

namespace App\Listeners;

use App\Enums\PaymentStatus;
use App\Events\OrderPaymentStatusChanged;
use App\Mail\OperatorAlertMail;
use App\Models\OrderPayment;
use App\Services\Payment\Victoriabank\VictoriaBankClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Заказ может уйти в Cancelled/Failed, пока карта клиента только
 * авторизована (холд поставлен), но ещё не списана (капчур TRTYPE=21 не
 * уходил — по договору с банком он откладывается до доставки). До этого
 * листенера такая отмена не трогала банк вообще: холд просто висел на
 * карте клиента до естественного истечения. 1С в любом случае не уведомить
 * — у неё нет метода отмены заказа в WSDL (см. releaseReservation()).
 *
 * TRTYPE=24 reverse здесь — не возврат (деньги ещё не списаны, 1С
 * CreateRefunds тут неприменим, OrderRefundService рассчитан только на уже
 * захваченный платёж), а именно снятие холда.
 */
class ReleaseVictoriaBankHoldOnCancellation
{
    public function __construct(private readonly VictoriaBankClient $client)
    {
    }

    public function handle(OrderPaymentStatusChanged $event): void
    {
        if (!in_array($event->to, [PaymentStatus::Cancelled, PaymentStatus::Failed], true)) {
            return;
        }

        if ($event->order->pay_method !== 'card') {
            return;
        }

        $payment = $event->order->payments()
            ->where('provider', 'victoriabank')
            ->whereNotNull('authorized_at')
            ->whereNotNull('rrn')
            ->whereNotNull('int_ref')
            ->whereNull('confirmed_at')
            ->latest()
            ->first();

        if (!$payment) {
            return;
        }

        // Банк разрешает ровно один reversal на транзакцию — атомарная
        // заявка, тот же приём, что у capture_requested_at/
        // onec_payment_requested_at: кто первым проставил
        // hold_released_at, тот и шлёт TRTYPE=24.
        $claimed = OrderPayment::query()
            ->whereKey($payment->id)
            ->whereNull('hold_released_at')
            ->update(['hold_released_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        try {
            $result = $this->client->reverse(
                (string) $event->order->id,
                $payment->amount_bani / 100,
                (string) $payment->rrn,
                (string) $payment->int_ref,
            );

            $rc = $result['RC'] ?? null;

            if ($rc !== '00' && $rc !== '95') {
                // RC=95 — «уже снято раньше» (банк сам так отвечает на
                // повторный reverse) — не ошибка, не алертим.
                throw new \RuntimeException("VictoriaBank reverse RC={$rc}");
            }

            Log::info('VictoriaBank: холд снят по отменённому заказу', [
                'orders_id' => $event->order->id,
                'rc' => $rc,
            ]);
        } catch (\Throwable $e) {
            // Сетевой сбой/ошибка банка — снимаем заявку, чтобы при
            // следующей отмене того же заказа (или повторном запуске)
            // можно было попробовать ещё раз.
            OrderPayment::query()->whereKey($payment->id)->update(['hold_released_at' => null]);

            Log::error('VictoriaBank: не удалось снять холд по отменённому заказу', [
                'orders_id' => $event->order->id,
                'error' => $e->getMessage(),
            ]);

            $this->alertOperator(
                "VictoriaBank: холд не снят — заказ #{$event->order->id}",
                "Заказ #{$event->order->id} отменён, но снять холд с карты клиента (TRTYPE=24) не удалось: {$e->getMessage()}. Деньги клиента останутся захолдированы до истечения срока авторизации — проверить и, при необходимости, повторить вручную."
            );
        }
    }

    private function alertOperator(string $subject, string $message): void
    {
        $alertTo = config('services.integration.alert_email');
        if (!$alertTo) {
            return;
        }

        try {
            Mail::to($alertTo)->send(new OperatorAlertMail($subject, $message));
        } catch (\Throwable $e) {
            Log::error('ReleaseVictoriaBankHoldOnCancellation: не удалось отправить алерт оператору', ['error' => $e->getMessage()]);
        }
    }
}
