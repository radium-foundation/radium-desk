<?php

use App\Http\Controllers\Api\HardwareFulfilmentStatusController;
use App\Http\Controllers\Api\Integrations\CustomerCommunicationIngestController;
use App\Http\Controllers\Api\Integrations\StorefrontCustomerPosOrdersController;
use App\Http\Controllers\Api\Integrations\StorefrontPosSaleStatutoryInvoicePdfController;
use App\Http\Controllers\Api\V1\ChannelOrderIngestController;
use App\Http\Controllers\Webhooks\BonvoiceWebhookController;
use App\Http\Controllers\Webhooks\CashfreeWebhookController;
use App\Http\Controllers\Webhooks\InteraktFlowWebhookController;
use App\Http\Controllers\Webhooks\InteraktWebhookController;
use App\Http\Controllers\Webhooks\MetaWhatsAppWebhookController;
use App\Http\Controllers\Webhooks\ZeptomailWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/cashfree', [CashfreeWebhookController::class, 'handle'])
    ->name('webhooks.cashfree');

Route::post('/webhooks/interakt', [InteraktWebhookController::class, 'handle'])
    ->name('webhooks.interakt');

Route::post('/webhooks/interakt/flow', [InteraktFlowWebhookController::class, 'handle'])
    ->name('webhooks.interakt.flow');

Route::post('/webhooks/bonvoice', [BonvoiceWebhookController::class, 'handle'])
    ->name('webhooks.bonvoice');

Route::get('/webhooks/meta-whatsapp', [MetaWhatsAppWebhookController::class, 'verify'])
    ->name('webhooks.meta-whatsapp.verify');

Route::post('/webhooks/meta-whatsapp', [MetaWhatsAppWebhookController::class, 'handle'])
    ->name('webhooks.meta-whatsapp');

Route::post('/webhooks/zeptomail', [ZeptomailWebhookController::class, 'handle'])
    ->middleware('throttle:120,1')
    ->name('webhooks.zeptomail');

Route::post('/v1/channel-orders', [ChannelOrderIngestController::class, 'store'])
    ->name('api.v1.channel-orders.store');
Route::get('/v1/channel-orders/{sourceType}/{sourceId}', [ChannelOrderIngestController::class, 'show'])
    ->name('api.v1.channel-orders.show');
Route::get('/v1/channel-orders/{sourceType}/{sourceId}/document', [ChannelOrderIngestController::class, 'document'])
    ->name('api.v1.channel-orders.document');

Route::post('/desk/fulfilment-status', [HardwareFulfilmentStatusController::class, 'store'])
    ->name('api.desk.fulfilment-status');

Route::middleware('spoke.integration')
    ->prefix('integrations/v1')
    ->group(function (): void {
        Route::post('customer-communications', [CustomerCommunicationIngestController::class, 'store'])
            ->name('api.integrations.v1.customer-communications.store');

        Route::get('customer-pos-orders', [StorefrontCustomerPosOrdersController::class, 'index'])
            ->name('api.integrations.v1.customer-pos-orders.index');
    });

Route::get(
    'integrations/v1/storefront-pos-sales/{sale}/statutory-invoice-pdf',
    StorefrontPosSaleStatutoryInvoicePdfController::class,
)
    ->middleware(['signed', 'throttle:30,1'])
    ->name('api.integrations.v1.storefront-pos-sales.statutory-invoice-pdf');
