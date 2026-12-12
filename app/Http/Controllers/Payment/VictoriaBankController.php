<?php

namespace App\Http\Controllers\Payment;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Jobs\Payment\PollVictoriaBankStatusJob;
use App\Models\OrderPayment;
use App\Models\Orders;
use App\Models\UnmatchedPaymentCallback;
use App\Services\Payment\OrderPaymentStatusService;
use App\Services\Payment\Victoriabank\VictoriaBankClient;
use App\Services\Payment\Victoriabank\VictoriaBankPaymentResultHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Epic 1 / 1.1 — VictoriaBank e-Gateway. authorize() starts TRTYPE=0 and
 * redirects the customer to the bank; backref() is where their browser
 * lands afterwards (informational only — never trust it); callback() is
 * the server-to-server webhook and the only place a payment status ever
 * moves, per the bank's own docs ("always process from the server-side
 * callback, not from BACKREF").
 */
class VictoriaBankController extends Controller
{
    public function initiate(Request $request, Orders $order, VictoriaBankClient $client): View|RedirectResponse
    {
        $lang = $this->resolveLang($request);

        // Only card orders that haven't already been paid get sent to the
        // bank — guards against someone hitting this URL directly for a
        // cash order, or clicking a stale "pay" link on an order that
        // already confirmed.
        // Онлайн-оплата выключена (нет ключей мерчанта или так решили) —
        // роут не должен запускать платёж в обход формы оформления.
        if (!config('custom.front.online_payment_enabled')) {
            return redirect($this->localizedHomeUrl($lang));
        }

        $status = $order->payment_status ?? PaymentStatus::Pending;
        $is_retry = $status !== PaymentStatus::Pending;

        if ($order->pay_method !== 'card' || ($is_retry && !$order->canRetryPayment())) {
            return redirect($this->localizedHomeUrl($lang));
        }

        // 1С (AdditionalInfo в CreateOrder, живьём подтверждено 2026-10-01)
        // или, пока её нет (сбой 1С на оформлении, заказ не в 1С), расчёт
        // сайта — см. OrdersData::amountDue().
        $amount = $order->ordersData->amountDue();
        $email = $order->ordersUsers->email ?? $order->ordersFrontUser->email ?? '';

        // Договор с банком (3.2.24) — защитный дубль-чек. Основная проверка
        // уже отсекает это при создании заказа (OrderController), но сумма
        // может измениться позже (ручная правка в админке, скидка и т.д.) —
        // к банку с суммой <10 MDL не идём ни при каких обстоятельствах.
        if ($amount < 10) {
            Log::warning('VictoriaBank: сумма заказа меньше минимальной (3.2.24) — платёж не инициирован', [
                'order' => $order->id,
                'amount' => $amount,
            ]);

            return redirect($this->localizedHomeUrl($lang, 'checkout-fail') . '?' . http_build_query([
                'order' => $order->id,
                'payment_error' => 1,
            ]));
        }

        // Reuse the pending attempt if the customer is retrying (e.g. they
        // abandoned 3DS and came back) instead of piling up new rows.
        // Попытку, по которой уже заявлен капчур, не переиспользуем: её
        // авторизация — отдельные деньги, и заявка на неё не должна ни
        // заблокировать капчур новой попытки, ни позволить второй.
        $payment = $order->payments()
            ->where('provider', 'victoriabank')
            ->whereNull('confirmed_at')
            ->whereNull('capture_requested_at')
            ->first();

        if ($payment) {
            // RRN/INT_REF прошлой, отклонённой попытки не должны уйти в капчур новой
            $payment->update(['amount_bani' => (int) round($amount * 100), 'rrn' => null, 'int_ref' => null, 'lang' => $lang]);
        } else {
            OrderPayment::create([
                'orders_id' => $order->id,
                'provider' => 'victoriabank',
                'amount_bani' => (int) round($amount * 100),
                'currency' => 'MDL',
                // orders сам язык оформления не хранит — письмо после оплаты
                // шлётся отложенно, из вебхука банка (без Accept-Language от
                // покупателя), так что берём его неоткуда, кроме как отсюда.
                'lang' => $lang,
            ]);
        }

        $backrefUrl = route('payments.bank.backref', ['order' => $order->id, 'lang' => $lang]);

        try {
            $form = $client->buildAuthorizationForm((string) $order->id, $amount, $email, $backrefUrl);
        } catch (\Throwable $e) {
            // Ключи мерчанта не заведены или эквайер недоступен. Заказ уже создан,
            // поэтому вместо 500 отправляем покупателя на экран неуспешной оплаты
            // с возможностью повторить — заказ остаётся в Pending и виден менеджеру.
            Log::error('VictoriaBank: не удалось собрать форму оплаты', [
                'order' => $order->id,
                'error' => $e->getMessage(),
            ]);

            // payment_error — заказ остаётся Pending (банк вообще не отвечал),
            // но покупателю показываем ошибку с повтором, а не «обрабатывается»
            return redirect($this->localizedHomeUrl($lang, 'checkout-fail') . '?' . http_build_query([
                'order' => $order->id,
                'payment_error' => 1,
            ]));
        }

        // Повтор после ошибки: заказ снова ждёт оплаты. Только когда форма
        // банка собрана — иначе заказ застрял бы в Pending без попытки.
        // Без этого опрос статуса не запустится (он работает только с
        // Pending), а покупатель, вернувшись раньше callback, увидел бы
        // старую ошибку вместо «платёж обрабатывается».
        if ($is_retry) {
            app(OrderPaymentStatusService::class)->transition(
                order: $order,
                to: PaymentStatus::Pending,
                source: 'payment_retry',
                comment: 'Покупатель повторил оплату после статуса ' . $status->value,
                // Cancelled → Pending переходом не разрешён: отмену банком
                // пропускает canRetryPayment() выше, отмену менеджером — нет
                force: $status === PaymentStatus::Cancelled,
            );
        }

        // Fallback in case the callback never arrives (bank docs: TRTYPE=90
        // polling) — no-ops on its own once the callback resolves the order first.
        PollVictoriaBankStatusJob::startFor($order);

        // страница видна доли секунды, но её текст должен быть на языке покупателя
        app()->setLocale($lang);

        return view('payment.victoriabank-redirect', [
            'endpoint' => $form['endpoint'],
            'fields' => $form['fields'],
            'lang' => $lang,
            // Договор с банком (2.3) — показать покупателю № заказа, состав,
            // стоимость доставки и итог непосредственно перед оплатой.
            'order' => $order->load('basket'),
        ]);
    }

    /**
     * BACKREF — browser redirect after the bank page. Informational only;
     * ACTION/RC here are query params and are not verified (P_SIGN on a
     * GET redirect can be replayed/edited by the customer) — they're never
     * used to decide anything. The actual status was already decided by
     * callback() below, which normally arrives first or within moments of
     * this request; we only read that already-decided status from the DB
     * to pick which of the two routes to send the browser to.
     */
    public function backref(Request $request, Orders $order): RedirectResponse
    {
        $lang = $this->resolveLang($request);

        $this->captureCardFromBackref($request, $order);

        // [FE+BE] Экран возврата с оплаты — route choice is cosmetic, both
        // point at the same checkoutSuccess() handler, which re-reads
        // payment_status itself and would show the right thing either way.
        // Splitting them here just satisfies "separate route for Ok/Fail"
        // without weakening the "status only from Callback" guarantee.
        $path = $order->payment_status === \App\Enums\PaymentStatus::Failed
            || $order->payment_status === \App\Enums\PaymentStatus::Cancelled
            ? 'checkout-fail'
            : 'checkout-success';

        $url = $this->localizedHomeUrl($lang, $path) . '?' . http_build_query(['order' => $order->id]);

        return redirect($url);
    }

    /**
     * VictoriaBank compliance / electronic receipt — CARD (masked card
     * number) is never sent on the server-to-server callback we already
     * store (confirmed empirically on 8 real captures: always empty), only
     * on this unsigned browser redirect. BACKREF is explicitly untrusted
     * for payment status (see class docblock), so this never touches
     * payment_status — it only fills a cosmetic receipt field, and only
     * when the RRN here matches the RRN the verified server callback
     * already recorded for this payment. That guard means a forged hit on
     * this URL (no signature) can at best fail to set the card digits, not
     * plant a fake one: it would have to guess a real, already-settled RRN.
     */
    private function captureCardFromBackref(Request $request, Orders $order): void
    {
        $card = trim((string) $request->query('CARD', ''));
        $rrn = trim((string) $request->query('RRN', ''));

        if ($card === '' || $rrn === '') {
            return;
        }

        $payment = $order->payments()
            ->where('provider', 'victoriabank')
            ->where('rrn', $rrn)
            ->whereNull('card_masked')
            ->first();

        $payment?->update(['card_masked' => $card]);
    }

    /**
     * payments/bank/* routes sit outside the locale-prefixed route group
     * (see routes/web.php) — a bank redirect/webhook URL isn't a localized
     * page — so LANG isn't derivable from the request's own URL the way the
     * rest of the site does it. The customer's language is captured once,
     * in OrderController at checkout time (where LANG is still valid), and
     * threaded through as a ?lang= param on every hop from there on.
     */
    private function resolveLang(Request $request): string
    {
        $lang = (string) $request->query('lang', '');

        return in_array($lang, config('app.locales'), true) ? $lang : config('app.locale');
    }

    /**
     * Языковой префикс нужен ВСЕГДА, включая fallback-локаль: роуты сайта
     * регистрируются через LocalizationService::langRoutePrefix(), и адрес без
     * префикса отдаёт 404 (проверено: /checkout-fail → 404, /ru/checkout-fail → 200).
     * Раньше здесь для fallback-локали префикс отбрасывался, и покупатель,
     * вернувшись из банка, попадал на несуществующую страницу.
     */
    private function localizedHomeUrl(string $lang, string $path = ''): string
    {
        return $path !== '' ? url('/' . $lang . '/' . ltrim($path, '/')) : url('/' . $lang);
    }

    public function callback(Request $request, VictoriaBankClient $client, VictoriaBankPaymentResultHandler $resultHandler): JsonResponse
    {
        // Bank docs: "Always respond HTTP 200 ... even when rejecting an
        // invalid P_SIGN" — otherwise the bank retries indefinitely.
        if (!$client->verifyCallbackSignature($request)) {
            Log::warning('VictoriaBank callback: P_SIGN verification failed', [
                'order' => $request->input('ORDER'),
                'ip' => $request->ip(),
            ]);

            return response()->json(['status' => 'ignored'], 200);
        }

        $orderId = (int) ltrim((string) $request->input('ORDER', '0'), '0');
        $order = Orders::find($orderId);
        $payment = $order?->payments()->where('provider', 'victoriabank')->first();

        if (!$order || !$payment) {
            Log::warning('VictoriaBank callback for unknown order', ['order' => $orderId]);

            // EFA-24 — раньше терялось в логе, который никто не читает.
            // Храним для отчёта сверки ("оплаты без заказа") — банк
            // подтверждает, что деньги в игре, а мы не знаем, к какому
            // заказу их отнести.
            UnmatchedPaymentCallback::create([
                'provider' => 'victoriabank',
                'order_id_raw' => (string) $request->input('ORDER', ''),
                'payload' => $request->all(),
                'ip' => $request->ip(),
                'created_at' => now(),
            ]);

            return response()->json(['status' => 'ignored'], 200);
        }

        $payment->update(['signature_verified' => true, 'raw_callback_payload' => $request->all()]);

        // VictoriaBank compliance / electronic receipt — APPROVAL (auth
        // code) comes back on this same server callback (confirmed live:
        // populated on both TRTYPE=21 capture and TRTYPE=24 reversal). CARD
        // does not — it's only ever present on the BACKREF browser redirect,
        // see backref() below.
        $approval = trim((string) $request->input('APPROVAL', ''));
        if ($approval !== '' && $payment->approval_code === null) {
            $payment->update(['approval_code' => $approval]);
        }

        $resultHandler->handle($order, $payment, $request->only(['ACTION', 'RC', 'RRN', 'INT_REF', 'AMOUNT']), 'bank_callback');

        return response()->json(['status' => 'ok']);
    }
}
