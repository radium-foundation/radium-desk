<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Integrations\ListStorefrontCustomerPosOrdersRequest;
use App\Services\Integrations\StorefrontCustomerPosOrdersService;
use Illuminate\Http\JsonResponse;

final class StorefrontCustomerPosOrdersController extends Controller
{
    public function index(
        ListStorefrontCustomerPosOrdersRequest $request,
        StorefrontCustomerPosOrdersService $orders,
    ): JsonResponse {
        $payload = $orders->listForCustomer(
            $request->normalizedPhone(),
            $request->normalizedEmail(),
        );

        return response()->json(['data' => $payload]);
    }
}
