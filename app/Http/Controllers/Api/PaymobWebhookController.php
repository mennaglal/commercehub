<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payment\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class PaymobWebhookController extends Controller
{
    public function handle(
        Request $request,
        PaymentService $paymentService
    ) {
        try {
            $attempt = $paymentService->handlePaymobWebhook(
                $request->all(),
                $request->query('hmac')
            );

            return response()->json([
                'message' => 'Webhook processed.',
                'attempt_id' => $attempt->id,
                'status' => $attempt->status,
            ]);
        } catch (RuntimeException $exception) {
            Log::warning('Paymob webhook rejected.', [
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'Invalid payment notification.',
            ], 400);
        }
    }
}
