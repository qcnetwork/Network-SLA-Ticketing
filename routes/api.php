<?php

use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\IncidentController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\ReferenceController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Middleware\AuthenticateApiToken;
use Illuminate\Support\Facades\Route;

// Outside the web group: no session, cookies or CSRF token; the webhook secret authenticates Telegram.
Route::post('/telegram/webhook', TelegramWebhookController::class)->middleware('throttle:120,1')->name('telegram.webhook');

// Customer directory for other applications, behind tokens from CUSTOMER_API_TOKENS (read) and
// CUSTOMER_API_WRITE_TOKENS (read, and set each customer's OLT/ODC/ODP).
Route::prefix('v1')->name('api.')->middleware('throttle:120,1')->group(function () {
    Route::middleware(AuthenticateApiToken::class)->group(function () {
        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('/customers/{code}', [CustomerController::class, 'show'])->name('customers.show');
        Route::get('/customers/{code}/devices', [DeviceController::class, 'ofCustomer'])->name('customers.devices');

        Route::get('/devices', [DeviceController::class, 'index'])->name('devices.index');
        Route::get('/devices/{serial}', [DeviceController::class, 'show'])->name('devices.show');

        Route::get('/tickets', [TicketController::class, 'index'])->name('tickets.index');
        Route::get('/tickets/{number}', [TicketController::class, 'show'])->name('tickets.show');
        Route::get('/incidents', [IncidentController::class, 'index'])->name('incidents.index');
        Route::get('/incidents/{number}', [IncidentController::class, 'show'])->name('incidents.show');

        Route::get('/inventory/categories', [InventoryController::class, 'categories'])->name('inventory.categories');
        Route::get('/inventory/items', [InventoryController::class, 'items'])->name('inventory.items');
        Route::get('/inventory/items/{code}', [InventoryController::class, 'item'])->name('inventory.items.show');
        Route::get('/inventory/warehouses', [InventoryController::class, 'warehouses'])->name('inventory.warehouses');

        Route::get('/reference/ticket-statuses', [ReferenceController::class, 'statuses'])->name('reference.statuses');
        Route::get('/reference/ticket-categories', [ReferenceController::class, 'ticketCategories'])->name('reference.ticket-categories');
        Route::get('/reference/packages', [ReferenceController::class, 'packages'])->name('reference.packages');
    });
    Route::middleware(AuthenticateApiToken::class.':write')->group(function () {
        Route::patch('/customers/network', [CustomerController::class, 'updateNetworkBatch'])->name('customers.network.batch');
        Route::patch('/customers/{code}/network', [CustomerController::class, 'updateNetwork'])->name('customers.network');
    });
});
