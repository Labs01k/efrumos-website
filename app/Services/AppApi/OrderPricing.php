<?php

namespace App\Services\AppApi;

use App\Models\DeliveryState;
use App\Models\GoodsItemId;

/**
 * Расчёт заказа для приложения: цены строк и стоимость доставки по тем же
 * правилам, что в Front\OrderController::ajaxNewOrder (сайт не трогаем —
 * логика продублирована сознательно, чтобы не менять живой чекаут).
 *
 * Промокоды (EFA-82 / E5-BES-02) — через PromoCodeApplier, по тем же
 * правилам, что Front\CartController::ajaxCheckPromoCode, но против
 * переданных строк, не cookie-корзины.
 *
 * НЕ реализовано в v1 (на сайте это считает корзина при добавлении товара):
 * автоматические скидки по акциям (basket.promo_one_c_id / discount_*,
 * применяемые без кода, по типу товара), подарки (cadou). Строки считаются
 * по цене товара с учётом его промо-цены.
 *
 * Стоимость доставки — тариф сайта (config custom.front.delivery_price_*).
 * По ответу 1С (25.09.2026) итоговую сумму с доставкой будет отдавать 1С в
 * AdditionalInfo ответа CreateOrder — после этого сумма здесь заменяется.
 */
final class OrderPricing
{
    public const MAX_LINES = 50;
    public const MAX_QTY = 99;

    /**
     * @param array<int, array{product_id: int, qty: int, expected_price?: int|null}> $items
     */
    public static function quote(array $items, string $deliveryMethod, ?int $districtId = null, ?string $promoCode = null): Quote
    {
        // одинаковые товары в запросе складываем в одну строку
        $wanted = [];
        foreach ($items as $item) {
            $id = (int) $item['product_id'];
            if (!isset($wanted[$id])) {
                $wanted[$id] = ['qty' => 0, 'expected_price' => isset($item['expected_price']) ? (int) $item['expected_price'] : null];
            }
            $wanted[$id]['qty'] += (int) $item['qty'];
        }

        $goods = GoodsItemId::whereIn('id', array_keys($wanted))
            ->where('active', 1)
            ->where('deleted', 0)
            ->has('itemByLang')
            ->with('itemByLang', 'oImage')
            ->get()
            ->keyBy('id');

        $lines = [];
        $problems = [];
        $itemsTotal = 0;

        foreach ($wanted as $id => $want) {
            $qty = $want['qty'];
            $one = $goods->get($id);
            $price = $one ? getGoodsPrice($one) : null;

            if (!$one || !$price) {
                $problems[] = ['product_id' => $id, 'reason' => 'not_found'];
                continue;
            }

            // 1С проверяет заказ по остатку основного склада (products_count) —
            // заказ больше остатка сайт создал бы, а 1С отклонила
            if ((int) $one->in_stoc !== 1 || (int) $one->products_count === 0) {
                $problems[] = ['product_id' => $id, 'reason' => 'out_of_stock'];
                continue;
            }

            $available = (int) $one->products_count;
            if ($qty > $available) {
                $problems[] = ['product_id' => $id, 'reason' => 'qty_reduced', 'requested' => $qty, 'available' => $available];
                $qty = $available;
            }

            $unit = (int) $price->price;

            if ($want['expected_price'] !== null && $want['expected_price'] !== $unit) {
                $problems[] = ['product_id' => $id, 'reason' => 'price_changed', 'expected_price' => $want['expected_price'], 'price' => $unit];
            }

            $lines[] = new QuoteLine($one, $qty, $unit);
            $itemsTotal += $unit * $qty;
        }

        $districtCode = $districtId
            ? DeliveryState::where('active', 1)->where('id', $districtId)->value('code')
            : null;

        $promo = ($promoCode !== null && $promoCode !== '' && $lines !== [])
            ? PromoCodeApplier::apply($promoCode, $lines)
            : null;
        $discount = $promo?->discount ?? 0;

        $delivery = self::deliveryCost($itemsTotal - $discount, $deliveryMethod, $districtCode);

        return new Quote($lines, $problems, $itemsTotal, $discount, $delivery, $promo);
    }

    /**
     * Самовывоз и заказ от порога бесплатной доставки — 0; иначе Кишинёв
     * (код района CU или район не найден) — тариф Кишинёва, остальные — по стране.
     */
    public static function deliveryCost(int $itemsTotalAfterDiscount, string $deliveryMethod, ?string $districtCode): int
    {
        if ($deliveryMethod === 'pickup' || $itemsTotalAfterDiscount >= (int) config('custom.front.until_free_delivery')) {
            return 0;
        }

        return $districtCode !== null && $districtCode !== 'CU'
            ? (int) config('custom.front.delivery_price_moldova')
            : (int) config('custom.front.delivery_price_chisinau');
    }
}
