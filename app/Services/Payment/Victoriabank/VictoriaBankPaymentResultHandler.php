<?php

namespace App\Services\Payment\Victoriabank;

use App\Contracts\Integration\OneCOrderGateway;
use App\Enums\PaymentStatus;
use App\Exceptions\Payment\InvalidPaymentStatusTransitionException;
use App\Mail\OperatorAlertMail;
use App\Models\IntegrationIdMapping;
use App\Models\OrderPayment;
use App\Models\Orders;
use App\Services\Order\OrderConfirmationMailer;
use App\Services\Payment\OrderPaymentStatusService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Shared between the callback webhook and the TRTYPE=90 polling fallback —
 * both eventually learn the same thing (ACTION/RC/RRN/AMOUNT for an order)
 * and need to react identically: capture via TRTYPE=21 on success, then move
 * the order's payment status. Kept as one place so that logic can't drift
 * between the two entry points.
 */
class VictoriaBankPaymentResultHandler
{
    public function __construct(
        private readonly VictoriaBankClient $client,
        private readonly OrderPaymentStatusService $paymentStatusService,
        private readonly OrderConfirmationMailer $mailer,
        private readonly OneCOrderGateway $oneC,
    ) {
    }

    /**
     * @param array{ACTION?:string,RC?:string,RRN?:string,INT_REF?:string,AMOUNT?:string} $result
     */
    public function handle(Orders $order, OrderPayment $payment, array $result, string $source): void
    {
        $action = trim((string) ($result['ACTION'] ?? ''));
        $rc = trim((string) ($result['RC'] ?? ''));
        $rrn = trim((string) ($result['RRN'] ?? '')) ?: $payment->rrn;
        $intRef = trim((string) ($result['INT_REF'] ?? '')) ?: $payment->int_ref;
        $amount = (float) ($result['AMOUNT'] ?? ($payment->amount_bani / 100));

        // Капчур уже отработал на предыдущем уведомлении — банк повторно
        // прислал server-callback. Обновляем только идентификаторы, но НЕ
        // трогаем provider_status (иначе "CAPTURE RC=00" затирается обратно
        // на "ACTION=0 RC=00") и НЕ уходим второй раз в капчур.
        if ($payment->confirmed_at !== null) {
            $payment->update(['rrn' => $rrn, 'int_ref' => $intRef]);
            Log::info('VictoriaBank: callback после уже выполненного капчура — игнорируем', [
                'order' => $order->id,
                'source' => $source,
            ]);

            return;
        }

        if ($action !== '0' || $rc !== '00') {
            $payment->update([
                'rrn' => $rrn,
                'int_ref' => $intRef,
                'provider_status' => "ACTION={$action} RC={$rc}",
            ]);
            $target = $rc === '-25' ? PaymentStatus::Cancelled : PaymentStatus::Failed;
            $this->safeTransition($order, $target, $source, "VictoriaBank ACTION={$action} RC={$rc}");
            return;
        }

        // Договор с банком (п.2.7): капчур должен уйти в день доставки, не
        // раньше — не сразу по авторизации. Здесь только фиксируем успешную
        // авторизацию (authorized_at) и выходим; реальный TRTYPE=21 шлёт
        // captureAuthorizedPayment() ниже, вызванный либо по статусу
        // «Доставлен» от 1С (OneCOrderStatusWebhookController), либо
        // защитной job на 6-дневный потолок (ForceCaptureExpiringPayments).
        $wasAlreadyAuthorized = $payment->authorized_at !== null;

        $payment->update([
            'rrn' => $rrn,
            'int_ref' => $intRef,
            'provider_status' => "ACTION={$action} RC={$rc}",
            'authorized_at' => $payment->authorized_at ?? now(),
        ]);

        // 1С-ова согласованная архитектура (1c-open-items.md, обновление
        // 2026-09-25): CreatePayment — это сигнал «покупатель заплатил»,
        // которого 1С ждёт сразу после оформления, не после капчура — у неё
        // своё окно ~1 час, после которого неоплаченный заказ улетает в
        // amoCRM со статусом «Ожидание». Капчур (TRTYPE=21) всё равно остаётся
        // отложенным до доставки (п.2.7 договора с банком) — это отдельный,
        // более поздний сигнал (SendTransactionConfirm, см.
        // confirmTransactionTo1C() ниже), а не то же самое, что CreatePayment.
        // Атомарная заявка — тот же приём, что и capture_requested_at: кто
        // первым проставил onec_payment_requested_at (WHERE ... IS NULL), тот
        // и шлёт CreatePayment, повторный callback банка это не задублирует.
        $claimedPaymentNotice = OrderPayment::query()
            ->whereKey($payment->id)
            ->whereNull('onec_payment_requested_at')
            ->update(['onec_payment_requested_at' => now()]);

        if ($claimedPaymentNotice > 0) {
            $this->notifyPaymentTo1C($order, $payment);
        }

        // Письмо-подтверждение клиенту не обязано ждать капчура (который по
        // договору может уйти только через дни, на доставке) — все нужные
        // для чека поля (RRN/код авторизации) уже есть на этом шаге.
        // OrderConfirmationMailer::send() сам идемпотентен (ordersData.
        // email_sent), так что дублирования с
        // SendOrderConfirmationEmailAfterPayment (срабатывает позже, на
        // переходе в Paid при капчуре) не будет.
        if (!$wasAlreadyAuthorized) {
            try {
                $this->mailer->send($order);
            } catch (\Throwable $e) {
                Log::error('VictoriaBank: не удалось отправить письмо-подтверждение после авторизации', [
                    'orders_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Реальный капчур (TRTYPE=21) авторизованного, но ещё не списанного
     * платежа. Вызывается из двух мест — по факту доставки и по защитной
     * job на 6-дневный потолок банка — поэтому идемпотентность (claim через
     * capture_requested_at) и переход статуса оплаты вынесены сюда одним
     * общим путём, а не продублированы в каждом вызывающем месте.
     */
    public function captureAuthorizedPayment(Orders $order, OrderPayment $payment, string $source): void
    {
        if ($payment->confirmed_at !== null) {
            return;
        }

        $amount = $payment->amount_bani / 100;

        // Идемпотентность capture: TRTYPE=21 должен уйти в банк ровно один раз
        // на авторизацию. Этот метод может вызваться повторно — например,
        // статус «Доставлен» от 1С продублирован, плюс возможна гонка с
        // защитной job. Атомарная заявка: кто первым проставил
        // capture_requested_at (WHERE ... IS NULL), тот и делает капчур.
        $claimed = OrderPayment::query()
            ->whereKey($payment->id)
            ->whereNull('capture_requested_at')
            ->update(['capture_requested_at' => now()]);

        if ($claimed === 0) {
            Log::info('VictoriaBank: повторный TRTYPE=21 пропущен — capture уже инициирован', [
                'order' => $order->id,
                'source' => $source,
            ]);

            return;
        }

        try {
            $completion = $this->client->complete((string) $order->id, $amount, (string) $payment->rrn, (string) $payment->int_ref);
        } catch (\Throwable $e) {
            // Сетевой сбой при обращении к банку — TRTYPE=21 в банк не ушёл,
            // снимаем заявку, чтобы следующий триггер (доставка/job) смог повторить.
            $payment->forceFill(['capture_requested_at' => null])->save();
            throw $e;
        }

        $payment->update([
            'provider_status' => 'CAPTURE RC=' . ($completion['RC'] ?? '?'),
            'confirmed_at' => now(),
        ]);

        if (($completion['RC'] ?? null) === '00') {
            $this->safeTransition($order, PaymentStatus::Paid, $source, 'RRN=' . $payment->rrn);
            $this->confirmTransactionTo1C($order, $payment);
        } else {
            Log::error('VictoriaBank TRTYPE=21 capture failed after successful authorization', [
                'order' => $order->id,
                'rc' => $completion['RC'] ?? null,
                'source' => $source,
            ]);
            $this->alertOperator(
                "VictoriaBank: capture не удался — заказ #{$order->id}",
                "Заказ #{$order->id}: TRTYPE=21 capture не удался после успешной авторизации. RC=" . ($completion['RC'] ?? '?') . ", source={$source}. Деньги не списаны — проверить и, при необходимости, повторить capture вручную."
            );
            $this->safeTransition($order, PaymentStatus::Failed, $source, 'capture failed RC=' . ($completion['RC'] ?? '?'));
        }
    }

    /** @return bool true if the result is final (no more polling needed) */
    public static function isFinal(array $result): bool
    {
        $action = (string) ($result['ACTION'] ?? '');
        $rc = (string) ($result['RC'] ?? '');

        if ($action === '0' && $rc === '00') {
            return true; // paid
        }

        return in_array($action, ['2', '3', '6', '14'], true) || in_array($rc, ['-25', '-30'], true);
    }

    private function safeTransition(Orders $order, PaymentStatus $to, string $source, string $comment): void
    {
        $from = $order->payment_status ?? PaymentStatus::Pending;

        try {
            $this->paymentStatusService->transition(order: $order, to: $to, source: $source, comment: $comment);
        } catch (InvalidPaymentStatusTransitionException $e) {
            // E7-BE-03 — деньги банк уже подтвердил (TRTYPE=21 прошёл,
            // это вызвано только отсюда с $to=Paid), но заказ не может
            // стать Paid: он уже Cancelled/Refunded (например, сработала
            // auto_cancel_24h ПОСЛЕ того, как банк принял оплату, но ДО
            // того, как пришёл этот callback/опрос) — живые деньги на
            // "отменённом" заказе, не тихая гонка статусов. critical, не
            // error — нужна ручная сверка, а не просто строка в логе.
            if ($to === PaymentStatus::Paid) {
                Log::critical('VictoriaBank: деньги списаны банком, но заказ не может стать Paid — нужна РУЧНАЯ СВЕРКА', [
                    'orders_id' => $order->id,
                    'from_status' => $from->value,
                    'source' => $source,
                    'comment' => $comment,
                ]);

                // EFA-118 — скорее всего auto_cancel_24h сработала раньше,
                // чем пришло подтверждение банка: заказ уже отменён/отказан,
                // а деньги реально списаны. БП-9 — возврат через банк делает
                // оператор вручную, но для этого ему нужно сначала узнать,
                // что это произошло — отсюда сразу, не только из
                // ReconciliationService::paymentsAfterCancel() при следующем
                // просмотре отчёта.
                $this->alertOperator(
                    "VictoriaBank: оплата после отмены заказа — заказ #{$order->id}",
                    "Заказ #{$order->id}: банк подтвердил оплату (source={$source}, {$comment}), но заказ уже в статусе «{$from->value}» и не может стать Paid. Нужна ручная сверка и, при необходимости, возврат денег через банк (БП-9)."
                );

                return;
            }

            Log::error($e->getMessage());
        }
    }

    /**
     * 1С-ова согласованная архитектура (1c-open-items.md, 2026-09-25) —
     * CreatePayment, сразу по авторизации (не по капчуру, см. вызов выше).
     * Best-effort: деньги на карте уже реально захолдированы вне зависимости
     * от исхода этого вызова, провал не должен ничего откатывать на сайте —
     * только алертить оператора, т.к. у 1С на это окно ~1 час до эскалации
     * в amoCRM.
     */
    private function notifyPaymentTo1C(Orders $order, OrderPayment $payment): void
    {
        $mapping = IntegrationIdMapping::where('orders_id', $order->id)->first();

        if (!$mapping?->onec_document_id) {
            Log::error('VictoriaBank: нет onec_document_id — не могу передать оплату в 1С (CreatePayment)', [
                'orders_id' => $order->id,
            ]);
            $this->alertOperator(
                "1С CreatePayment не удался — заказ #{$order->id}",
                "Заказ #{$order->id}: карта клиента авторизована, но у заказа нет сопоставления с 1С (onec_document_id) — передать оплату (CreatePayment) не удалось. У 1С окно ~1 час, после которого неоплаченный заказ улетает в amoCRM — нужно разобраться и повторить вручную как можно скорее."
            );

            return;
        }

        try {
            $this->oneC->markPaid($mapping->onec_document_id, $payment->amount_bani / 100, (string) $payment->id);
        } catch (\Throwable $e) {
            Log::error('VictoriaBank: 1С CreatePayment не удался', [
                'orders_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
            $this->alertOperator(
                "1С CreatePayment не удался — заказ #{$order->id}",
                "Заказ #{$order->id}: карта клиента авторизована, но передать оплату в 1С (CreatePayment) не удалось: {$e->getMessage()}. У 1С окно ~1 час, после которого неоплаченный заказ улетает в amoCRM — нужно повторить вручную как можно скорее."
            );
        }
    }

    /**
     * Письмо 1С 2026-12-17/18, п.3 — после реального TRTYPE=21 подтверждаем
     * 1С, что деньги списаны (SendTransactionConfirm). Best-effort: деньги
     * уже реально списаны банком и статус заказа уже Paid — сбой этого шага
     * не должен откатывать ни то, ни другое, только алертить оператора,
     * чтобы подтвердить 1С вручную/повторить позже.
     */
    private function confirmTransactionTo1C(Orders $order, OrderPayment $payment): void
    {
        $mapping = IntegrationIdMapping::where('orders_id', $order->id)->first();

        if (!$mapping?->onec_document_id) {
            Log::error('VictoriaBank: нет onec_document_id — не могу подтвердить списание в 1С (SendTransactionConfirm)', [
                'orders_id' => $order->id,
            ]);
            $this->alertOperator(
                "1С SendTransactionConfirm не удался — заказ #{$order->id}",
                "Заказ #{$order->id}: банк списал деньги (TRTYPE=21 OK), но у заказа нет сопоставления с 1С (onec_document_id) — подтвердить списание (SendTransactionConfirm) не удалось. Деньги и статус заказа в порядке, 1С может не знать о списании — сверить вручную."
            );

            return;
        }

        try {
            $this->oneC->confirmTransaction($mapping->onec_document_id, (string) $payment->id, $payment->amount_bani / 100);
        } catch (\Throwable $e) {
            Log::error('VictoriaBank: 1С SendTransactionConfirm не удался', [
                'orders_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
            $this->alertOperator(
                "1С SendTransactionConfirm не удался — заказ #{$order->id}",
                "Заказ #{$order->id}: банк списал деньги (TRTYPE=21 OK), но подтвердить это 1С (SendTransactionConfirm) не удалось: {$e->getMessage()}. Деньги и статус заказа в порядке, 1С может не знать о списании — сверить вручную."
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
            Log::error('VictoriaBank: не удалось отправить алерт оператору', ['error' => $e->getMessage()]);
        }
    }
}
