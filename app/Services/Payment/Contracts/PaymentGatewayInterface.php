<?php

namespace App\Services\Payment\Contracts;

use App\Models\Order;

interface PaymentGatewayInterface
{
    /**
     * Create a payment session with the selected gateway.
     *
     * @return array{
     *     gateway: string,
     *     payment_id: string|null,
     *     invoice_id: string|null,
     *     checkout_url: string,
     *     raw: array
     * }
     */
    public function createPayment(Order $order): array;

    /**
     * Verify and normalize a gateway webhook callback.
     *
     * @return array{
     *     verified: bool,
     *     status: string,
     *     payment_id: string|null,
     *     invoice_id: string|null,
     *     amount: string|null,
     *     currency: string|null,
     *     reference: string|null,
     *     raw: array
     * }
     */
    public function verifyWebhook(
        array $payload,
        ?string $signature = null
    ): array;
}
