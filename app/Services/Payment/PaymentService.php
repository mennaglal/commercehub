<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Payment\PaymentAmountConverter;
use App\Services\Payment\PaymentGatewayResolver;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PaymentService
{
    public function __construct(
        private PaymentGatewayResolver $gatewayResolver,
        private PaymentAmountConverter $amountConverter
    ) {
    }

    public function createPayment(
        User $user,
        string $orderNumber,
        string $idempotencyKey
    ): array {
        if (! Str::isUuid($idempotencyKey)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'A valid idempotency key is required.',
            ]);
        }

        $order = Order::where('user_id', $user->id)
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        if ($order->payment_method !== Order::PAYMENT_ONLINE) {
            throw ValidationException::withMessages([
                'payment' => 'This order does not use online payment.',
            ]);
        }

        if ($order->status === Order::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'payment' => 'Cannot pay for a cancelled order.',
            ]);
        }

        if ($order->payment_status === Order::PAYMENT_PAID) {
            throw ValidationException::withMessages([
                'payment' => 'This order has already been paid.',
            ]);
        }

        $gateway = strtolower((string) $order->payment_gateway);

        if (! in_array($gateway, Order::PAYMENT_GATEWAYS, true)) {
            throw ValidationException::withMessages([
                'gateway' => 'Unsupported payment gateway.',
            ]);
        }


        $attemptResult = DB::transaction(function () use (
            $order,
            $gateway,
            $idempotencyKey
        ) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $existingKeyAttempt = PaymentAttempt::where(
                'idempotency_key',
                $idempotencyKey
            )->first();

            if ($existingKeyAttempt) {
                if (
                    $existingKeyAttempt->order_id !== $lockedOrder->id
                    || $existingKeyAttempt->gateway !== $gateway
                ) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'This key has already been used.',
                    ]);
                }

                return [
                    'attempt' => $existingKeyAttempt,
                    'initialize' => false,
                ];
            }

            $activeAttempt = PaymentAttempt::where('order_id', $lockedOrder->id)
                ->where('gateway', $gateway)
                ->where('status', PaymentAttempt::STATUS_PENDING)
                ->latest('id')
                ->first();

            if ($activeAttempt) {
                return [
                    'attempt' => $activeAttempt,
                    'initialize' => false,
                ];
            }

            if ($lockedOrder->payment_status === Order::PAYMENT_FAILED) {
                $lockedOrder->update([
                    'payment_status' => Order::PAYMENT_PENDING,
                ]);
            }

            $attempt = PaymentAttempt::create([
                'order_id' => $lockedOrder->id,
                'gateway' => $gateway,
                'idempotency_key' => $idempotencyKey,
                'amount' => $lockedOrder->total,
                'currency' => $lockedOrder->currency_code
                    ?: config('services.payments.currency', 'EGP'),
                'status' => PaymentAttempt::STATUS_PENDING,
            ]);

            return [
                'attempt' => $attempt,
                'initialize' => true,
            ];
        });

        $attempt = $attemptResult['attempt'];

        $storedCheckout = data_get(
            $attempt->response_data,
            'checkout_url_encrypted'
        );

        if ($storedCheckout) {
            return $this->paymentResponse(
                $attempt,
                Crypt::decryptString($storedCheckout)
            );
        }

        if (! $attemptResult['initialize']) {
            throw new RuntimeException(
                'Payment initialization is already in progress or incomplete.'
            );
        }


        $gatewayDriver = $this->gatewayResolver->resolve($gateway);

        try {
            $result = $gatewayDriver->createPayment($order);

            $raw = $result['raw'] ?? [];

            if (
                empty($raw['intention_id'])
                || empty($raw['intention_order_id'])
                || empty($result['checkout_url'])
            ) {
                throw new RuntimeException(
                    'Payment gateway returned incomplete payment data.'
                );
            }

            $attempt->update([
                'paymob_intention_id' => (string) $raw['intention_id'],
                'paymob_order_id' => (string) $raw['intention_order_id'],
                'response_data' => [
                    'checkout_url_encrypted' => Crypt::encryptString(
                        $result['checkout_url']
                    ),
                    'special_reference' => $raw['special_reference'] ?? null,
                    'currency' => $raw['currency'] ?? $attempt->currency,
                    'amount' => $raw['amount'] ?? (string) $attempt->amount,
                ],
            ]);

            return $this->paymentResponse(
                $attempt->fresh(),
                $result['checkout_url']
            );
        } catch (\Throwable $exception) {
            report($exception);

            throw $exception;
        }
    }

    public function handlePaymobWebhook(
        array $payload,
        ?string $signature
    ): PaymentAttempt {
        $gatewayDriver = $this->gatewayResolver->resolve('paymob');

        $verified = $gatewayDriver->verifyWebhook(
            $payload,
            $signature
        );

        if (empty($verified['verified'])) {
            throw new RuntimeException('Unverified Paymob webhook.');
        }

        $paymobOrderId = $verified['invoice_id'] ?? null;
        $transactionId = $verified['payment_id'] ?? null;

        if (! $paymobOrderId || ! $transactionId) {
            throw new RuntimeException(
                'Paymob webhook is missing transaction identifiers.'
            );
        }

        return DB::transaction(function () use (
            $verified,
            $paymobOrderId,
            $transactionId
        ) {
            $attempt = PaymentAttempt::where('gateway', 'paymob')
                ->where('paymob_order_id', $paymobOrderId)
                ->lockForUpdate()
                ->firstOrFail();

            $order = Order::whereKey($attempt->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            $currency = strtoupper((string) $verified['currency']);
            $attemptCurrency = strtoupper((string) $attempt->currency);

            if ($currency !== $attemptCurrency) {
                throw new RuntimeException(
                    'Paymob transaction currency does not match the payment attempt.'
                );
            }

            $decimalPlaces = (int) (
                $order->currency_decimal_places ?? 2
            );

            $receivedAmount = $this->amountConverter->toMinorUnits(
                (string) $verified['amount'],
                $decimalPlaces
            );

            $expectedAmount = $this->amountConverter->toMinorUnits(
                (string) $attempt->amount,
                $decimalPlaces
            );

            if ($receivedAmount !== $expectedAmount) {
                throw new RuntimeException(
                    'Paymob transaction amount does not match the payment attempt.'
                );
            }

            $usedTransaction = PaymentAttempt::where('gateway', 'paymob')
                ->where('transaction_id', $transactionId)
                ->where('id', '!=', $attempt->id)
                ->exists();

            if ($usedTransaction) {
                throw new RuntimeException(
                    'This Paymob transaction has already been used.'
                );
            }

            if ($attempt->status === PaymentAttempt::STATUS_SUCCESS) {
                return $attempt;
            }

            if ($verified['status'] === 'pending') {
                return $attempt;
            }
            if (in_array($verified['status'], ['refunded', 'voided'], true)) {
                return $attempt;
            }
            $attempt->update([
                'transaction_id' => $transactionId,
                'status' => $verified['status'] === 'success'
                    ? PaymentAttempt::STATUS_SUCCESS
                    : PaymentAttempt::STATUS_FAILED,
                'verified_at' => now(),
                'response_data' => array_merge(
                    $attempt->response_data ?? [],
                    [
                        'webhook' => $verified['raw'],
                    ]
                ),
            ]);

            if ($verified['status'] === 'success') {
                if ($order->payment_status !== Order::PAYMENT_PAID) {
                    $order->update([
                        'payment_status' => Order::PAYMENT_PAID,
                        'payment_id' => $transactionId,
                        'paid_at' => now(),
                    ]);
                }
            } elseif (
                $verified['status'] === 'failed'
                && $order->payment_status === Order::PAYMENT_PENDING
            ) {
                $order->update([
                    'payment_status' => Order::PAYMENT_FAILED,
                ]);
            }

            return $attempt->fresh();
        });
    }

    private function paymentResponse(
        PaymentAttempt $attempt,
        string $checkoutUrl
    ): array {
        return [
            'attempt_id' => $attempt->id,
            'gateway' => $attempt->gateway,
            'status' => $attempt->status,
            'checkout_url' => $checkoutUrl,
            'amount' => $attempt->amount,
            'currency' => $attempt->currency,
        ];
    }
}
