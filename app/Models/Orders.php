<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Orders extends Model
{
    use HasFactory;

    protected $table = 'orders';

    protected $fillable = [
        'basket_id', 'type', 'admin_comment', 'active', 'delete', 'paid', 'fast_order', 'delivery_method', 'pickup_shop_id', 'pay_method', 'discount', 'was_sent', 'front_user_id', 'payment_status', 'payment_status_changed_at', 'onec_order_status', 'onec_order_status_synced_at', 'source', 'app_client_id', 'app_request_id'
    ];

    protected $casts = [
        'payment_status' => PaymentStatus::class,
        'payment_status_changed_at' => 'datetime',
        'onec_order_status_synced_at' => 'datetime',
    ];

    /** Магазин самовывоза: разовый выбор на заказ, в профиле не хранится. */
    public function pickupShop()
    {
        return $this->belongsTo('App\Models\ShopsId', 'pickup_shop_id', 'id');
    }

    public function paymentStatusLogs()
    {
        return $this->hasMany(OrderPaymentStatusLog::class, 'orders_id', 'id')->orderBy('created_at', 'desc');
    }

    public function payments()
    {
        // id вторым ключом: повтор оплаты может создать попытку в ту же секунду,
        // а callback и опрос берут первую строку как текущую попытку
        return $this->hasMany(OrderPayment::class, 'orders_id', 'id')->orderBy('created_at', 'desc')->orderBy('id', 'desc');
    }

    /**
     * Отдельный от PaymentStatus::label() текст для админки: голый "Ожидает
     * оплаты" операторы читали как "деньги не пришли" — на деле банк уже
     * заблокировал деньги (authorized_at), просто реальное списание
     * (TRTYPE=21) ещё не прошло (confirmed_at пуст, ждёт доставки или
     * 5-дневного фолбэка). Личный кабинет покупателя этот метод не
     * использует — там обычный label(), не трогаем.
     */
    public function operatorPaymentStatusLabel(): string
    {
        if ($this->payment_status === PaymentStatus::Pending) {
            $authorized = $this->payments->contains(
                fn (OrderPayment $payment) => $payment->authorized_at !== null && $payment->confirmed_at === null
            );

            if ($authorized) {
                return 'Авторизован';
            }
        }

        return $this->payment_status?->label() ?? '—';
    }

    /**
     * Можно ли повторить оплату картой (п.1 ТЗ, только из оформления заказа).
     * Да — после ошибки оплаты или отмены на стороне банка (покупатель
     * отказался на странице банка). Нет — если заказ отменил менеджер:
     * повтор не должен оживлять отменённый в CMS заказ.
     */
    public function canRetryPayment(): bool
    {
        if ($this->pay_method !== 'card') {
            return false;
        }

        if ($this->payment_status === PaymentStatus::Failed) {
            return true;
        }

        if ($this->payment_status !== PaymentStatus::Cancelled) {
            return false;
        }

        $cancelled_by = $this->paymentStatusLogs()->where('to_status', PaymentStatus::Cancelled->value)->value('source');

        return in_array($cancelled_by, ['bank_callback', 'status_poll'], true);
    }

    public function ordersData()
    {
        return $this->hasOne('App\Models\OrdersData', 'orders_id', 'id')->withDefault();
    }

    public function ordersUsers()
    {
        return $this->hasOne('App\Models\OrdersUsers', 'orders_id', 'id')->withDefault();
    }

    /** Обслуживается ли заказ базой 1С: Приднестровье — нет (config services.onec.unserved_state_ids). */
    public function isServedByOneC(): bool
    {
        $district_id = (int) ($this->ordersUsers->district_id ?? 0);

        return !in_array($district_id, array_map('intval', config('services.onec.unserved_state_ids', [])), true);
    }

    public function ordersFrontUser()
    {
        return $this->hasOne('App\Models\FrontUser', 'id', 'front_user_id');
    }

    public function basket()
    {
        return $this->hasMany('App\Models\Basket', 'basket_id', 'basket_id')->orderBy('created_at','desc');
    }
}
