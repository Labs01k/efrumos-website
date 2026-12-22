<?php

namespace App\Providers;

use App\Events\OrderPaymentStatusChanged;
use App\Listeners\NotifyAppBackendOnPaymentStatusChange;
use App\Listeners\ReleaseVictoriaBankHoldOnCancellation;
use App\Listeners\SendOrderConfirmationEmailAfterPayment;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event to listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
        // ForwardPaymentStatusToIntegrationLayer (Epic 1/1.3) снят отсюда
        // 2026-12-22: раньше это был единственный путь, которым CreatePayment
        // уходил в 1С — на переходе в Paid, то есть по факту капчура (TRTYPE=21
        // на доставке). CreatePayment теперь шлётся сразу по авторизации
        // (VictoriaBankPaymentResultHandler::handle() → notifyPaymentTo1C()),
        // а капчур шлёт отдельный, новый сигнал (SendTransactionConfirm, см.
        // confirmTransactionTo1C()). Если оставить этот листенер — на каждый
        // капчур в 1С уйдёт повторный CreatePayment по уже оплаченному заказу.
        OrderPaymentStatusChanged::class => [
            NotifyAppBackendOnPaymentStatusChange::class,
            SendOrderConfirmationEmailAfterPayment::class,
            ReleaseVictoriaBankHoldOnCancellation::class,
        ],
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        //
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     *
     * @return bool
     */
    public function shouldDiscoverEvents()
    {
        return false;
    }
}
