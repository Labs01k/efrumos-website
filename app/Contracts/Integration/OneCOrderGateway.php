<?php

namespace App\Contracts\Integration;

use App\Models\Orders;

/**
 * Epic 0 / 0.2 — the boundary to 1С for the order flow (separate from the
 * existing catalog-sync SOAP client in App\Services\GoodsRequest1C, which
 * only reads product data). No real 1C endpoint exists yet for creating an
 * order or reserving stock — see the blocker already raised with the client
 * ("1С physically doesn't see orders from the site today"). Implement a
 * real gateway here once 1С exposes one; until then LoggingOneCOrderGateway
 * stands in so the rest of Epic 0 can be built and tested against it.
 */
interface OneCOrderGateway
{
    /**
     * @param array<string> $skuCodes 1C SKU codes (Basket.goods_one_c_code)
     * @return array<string,int> sku => available quantity
     */
    public function checkStock(array $skuCodes): array;

    /**
     * Reserve stock and create the order document in 1С.
     * @return OneCOrderResult 1C document id/GUID and order number
     */
    public function reserveOrder(Orders $order): OneCOrderResult;

    public function releaseReservation(string $onecDocumentId): void;

    /**
     * Epic 0 / 0.5 — push the confirmed payment onto the 1C document:
     * status, sum, payment id, and the transition into sborka/processing.
     */
    public function markPaid(string $onecDocumentId, float $amount, string $paymentId): void;

    /**
     * Refund ticket (16.10.2026/26.10.2026) — CreateRefunds, same shape as
     * CreatePayment per 1С's own answer (OrderId/PaymentAmount/PaymentDate/
     * PaymentID in, ObjectResponce out).
     */
    public function markRefunded(string $onecDocumentId, float $amount, string $paymentId): void;

    /**
     * Письмо 1С по итогам созвона (2026-12-17/18), п.3 — SendTransactionConfirm:
     * подтверждает 1С, что банк реально списал захолдованные деньги по заказу
     * (TRTYPE=21 прошёл). Отдельная операция от CreatePayment/markPaid — та
     * продолжает идти как шла, эта новая, специально под цепочку "1С шлёт
     * статус TRTYPE21 → сайт делает TRTYPE=21 в банке → сайт подтверждает
     * 1С, что списание прошло". Уточнить с 1С, не дублирует ли она markPaid
     * по смыслу — пока оставляем обе, безопаснее добавить, чем что-то убрать.
     */
    public function confirmTransaction(string $onecDocumentId, string $paymentId, float $amount): void;
}
