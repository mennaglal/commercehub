<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payment\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class PaymentInitiationController extends Controller
{
    public function create(
        Request $request,
        string $orderNumber,
        PaymentService $paymentService
    ) {
        $validator = Validator::make($request->all(), [
            'idempotency_key' => ['required', 'uuid'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $result = $paymentService->createPayment(
            $request->user(),
            $orderNumber,
            $request->input('idempotency_key')
        );

        return response()->json([
            'message' => 'Payment session created.',
            'data' => $result,
        ]);
    }
}
