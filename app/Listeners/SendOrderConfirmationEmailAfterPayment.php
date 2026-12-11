<?php

namespace App\Listeners;

use App\Enums\PaymentStatus;
use App\Events\OrderPaymentStatusChanged;
use App\Services\Order\OrderConfirmationMailer;
use Illuminate\Support\Facades\Log;

/**
 * Подстраховка, не основной путь — основная отправка для card-заказов
 * теперь на успешной авторизации (VictoriaBankPaymentResultHandler::handle(),
 * раньше капчура на дни). Этот листенер ловит переход в Paid на случай,
 * если заказ стал Paid в обход обычной авторизации (например, ручная
 * правка статуса в админке) — тогда письмо ещё не уходило и должно уйти
 * здесь. OrderConfirmationMailer::send() идемпотентен (ordersData.
 * email_sent), так что повторного письма при обычном сценарии не будет.
 * Cash-заказы сюда не попадают вовсе — им письмо уже ушло сразу при
 * оформлении, банковских полей у них не бывает.
 */
class SendOrderConfirmationEmailAfterPayment
{
    public function __construct(private readonly OrderConfirmationMailer $mailer)
    {
    }

    public function handle(OrderPaymentStatusChanged $event): void
    {
        if ($event->to !== PaymentStatus::Paid || $event->order->pay_method !== 'card') {
            return;
        }

        try {
            $this->mailer->send($event->order);
        } catch (\Throwable $e) {
            Log::error('VictoriaBank: не удалось отправить письмо-подтверждение после оплаты', [
                'orders_id' => $event->order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
