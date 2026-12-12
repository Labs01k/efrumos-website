<?php

namespace App\Http\Controllers\AppApi;

use App\Http\Controllers\Controller;
use App\Services\Reconciliation\ReconciliationService;
use Illuminate\Http\JsonResponse;

/**
 * EFA-24 — внутренний эндпоинт для отчёта сверки в Filament бэкенда
 * приложения (там живёт панель оператора, не на сайте — см.
 * RestrictedToAdmin на той стороне). Та же service-to-service авторизация
 * (appApiAuth), что и у остального /api/app/v1/* — только бэкенд знает
 * APP_API_TOKEN, человек сюда напрямую не ходит.
 */
class ReconciliationController extends Controller
{
    public function __construct(private readonly ReconciliationService $reconciliationService)
    {
    }

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->reconciliationService->report()]);
    }
}
