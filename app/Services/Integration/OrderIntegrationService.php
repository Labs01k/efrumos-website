<?php

namespace App\Services\Integration;

use App\Contracts\Integration\OneCOrderGateway;
use App\Exceptions\Integration\InsufficientStockException;
use App\Exceptions\Integration\IntegrationGatewayException;
use App\Models\IntegrationIdMapping;
use App\Models\Orders;
use Illuminate\Support\Facades\Log;

/**
 * Epic 0 / 0.1 — accepts an order from the site and drives it through
 * check+reserve+create in 1С, as one logical operation from the caller's
 * point of view.
 *
 * Idempotent by construction (0.3): submitOrder() always starts from the
 * order's IntegrationIdMapping row (unique per orders_id) and skips the leg
 * if already marked synced, so a retried/duplicate call never creates a
 * second 1С document.
 *
 * 2026-09-11 — Bitrix24 integration cancelled by the client (was mock-only,
 * never had real credentials). Used to also drive create-deal in Bitrix24
 * as a second, isolated leg (syncToBitrix()) — removed. The manager-facing
 * CRM is Platon/Progression (App\Services\AmoOrder\SendOrderToAmoCrm),
 * called separately at order creation, unaffected by this.
 */
class OrderIntegrationService
{
    public function __construct(
        private readonly OneCOrderGateway $oneC,
    ) {
    }

    /**
     * @throws InsufficientStockException|IntegrationGatewayException
     */
    public function submitOrder(Orders $order): IntegrationIdMapping
    {
        $mapping = IntegrationIdMapping::firstOrCreate(['orders_id' => $order->id]);

        if ($mapping->onec_status !== 'synced') {
            $this->syncToOneC($order, $mapping);
        }

        return $mapping->fresh();
    }

    public function releaseReservation(Orders $order): void
    {
        $mapping = IntegrationIdMapping::where('orders_id', $order->id)->first();

        if ($mapping?->onec_document_id) {
            $this->oneC->releaseReservation($mapping->onec_document_id);
        }
    }

    private function syncToOneC(Orders $order, IntegrationIdMapping $mapping): void
    {
        try {
            $quantities = $this->skuQuantities($order);

            if ($quantities !== []) {
                $stock = $this->oneC->checkStock(array_keys($quantities));

                foreach ($quantities as $sku => $requested) {
                    $available = $stock[$sku] ?? 0;
                    if ($available < $requested) {
                        throw new InsufficientStockException($sku, $requested, $available);
                    }
                }
            }

            $onecOrder = $this->oneC->reserveOrder($order);

            $mapping->update([
                'onec_document_id' => $onecOrder->documentId,
                'onec_order_number' => $onecOrder->number,
                'onec_status' => 'synced',
                'last_error' => null,
            ]);

            // total от 1С (AdditionalInfo) — это сумма, которую спишет банк
            // (VictoriaBankController::initiate()) и которая уйдёт обратно в
            // CreatePayment (OneCOrderIntegrationNotifier). Отсутствует —
            // OrdersData::amountDue() сам упадёт на расчёт сайта.
            //
            // total_price/delivery_cost (сайтовская оценка на момент
            // оформления) тоже подтягиваем к цифрам 1С, когда они известны —
            // иначе весь остальной код (письмо-подтверждение, админка,
            // отчёты) продолжает показывать старую сайтовскую оценку, а не
            // то, что реально спишет банк (живой случай: заказ 3308 — банк
            // списал 400 по цифрам 1С, а письмо показывало 410 по
            // сайтовскому delivery_cost=80 вместо 1С-шных 70). deliverySum
            // отдельно может быть null (доставку обслуживает сторонний
            // курьер, 1С её стоимость не знает, клиент платит курьеру сам) —
            // в этом случае сайтовскую оценку не трогаем.
            if ($onecOrder->total !== null) {
                $order->ordersData->update([
                    'onec_order_sum' => $onecOrder->orderSum,
                    'onec_delivery_sum' => $onecOrder->deliverySum,
                    'onec_total_sum' => $onecOrder->total,
                    ...($onecOrder->orderSum !== null ? ['total_price' => $onecOrder->orderSum] : []),
                    ...($onecOrder->deliverySum !== null ? ['delivery_cost' => $onecOrder->deliverySum] : []),
                ]);
            }
        } catch (InsufficientStockException $e) {
            // Not a transient failure — retrying won't create stock. Record
            // and let it propagate; the caller decides how to tell the customer.
            $mapping->update(['onec_status' => 'failed', 'last_error' => $e->getMessage()]);
            throw $e;
        } catch (\Throwable $e) {
            $mapping->increment('onec_attempts');
            $mapping->update(['onec_status' => 'failed', 'last_error' => $e->getMessage()]);
            Log::error('OrderIntegrationService: 1С sync failed', ['orders_id' => $order->id, 'error' => $e->getMessage()]);
            throw new IntegrationGatewayException("1С sync failed for order {$order->id}: {$e->getMessage()}", previous: $e);
        }
    }

    /** @return array<string,int> 1C SKU code => quantity ordered */
    private function skuQuantities(Orders $order): array
    {
        $quantities = [];

        foreach ($order->basket as $item) {
            $sku = $item->goods_one_c_code;
            if (!$sku) {
                continue; // no 1C code on this line — nothing to check/reserve against
            }
            $quantities[$sku] = ($quantities[$sku] ?? 0) + (int) $item->items_count;
        }

        return $quantities;
    }
}
