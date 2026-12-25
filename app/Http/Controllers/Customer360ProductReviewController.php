<?php

namespace App\Http\Controllers;

use App\Services\Customer360\Customer360ProductReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Customer360ProductReviewController extends Controller
{
    public function __construct(
        private readonly Customer360ProductReviewService $reviews,
    ) {}

    public function links(Request $request, string $orderCode): JsonResponse
    {
        $order = $this->reviews->authorizedOrder($request->user(), $orderCode);
        $result = $this->reviews->links($order);

        return response()->json($result['body'], $result['status']);
    }

    public function store(Request $request, string $orderCode): JsonResponse
    {
        $order = $this->reviews->authorizedOrder($request->user(), $orderCode);

        try {
            $input = $request->validate([
                'channel' => ['required', Rule::in(['email', 'whatsapp', 'copy'])],
                'target' => ['nullable', Rule::in(['product', 'google'])],
                'product_id' => ['nullable', 'string', 'max:64'],
                'signed_review_url' => ['nullable', 'string', 'max:2000'],
                'confirm_undelivered' => ['sometimes', 'boolean'],
                'google_branch' => ['nullable', 'string', Rule::in(['mumbai', 'delhi'])],
            ]);
        } catch (ValidationException $exception) {
            return response()->json([
                'success' => false,
                'message' => collect($exception->errors())->flatten()->first() ?: 'The review request could not be sent.',
            ], 422);
        }

        $input['target'] = $input['target'] ?? 'product';
        $input['confirm_undelivered'] = $request->boolean('confirm_undelivered');

        try {
            $result = $this->reviews->send($order, $request->user(), $input);
        } catch (ValidationException $exception) {
            return response()->json([
                'success' => false,
                'message' => collect($exception->errors())->flatten()->first() ?: 'The review request could not be sent.',
            ], 422);
        }

        return response()->json($result['body'], $result['status']);
    }
}
