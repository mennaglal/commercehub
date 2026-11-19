<?php

namespace App\Services\Payment\Gateways;

use App\Models\Order;
use App\Services\Payment\Contracts\PaymentGatewayInterface;
use App\Services\Payment\PaymentAmountConverter;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PaymobGateway implements PaymentGatewayInterface
{
    private const HMAC_FIELDS = [
        'amount_cents',
        'created_at',
        'currency',
        'error_occured',
        'has_parent_transaction',
        'id',
        'integration_id',
        'is_3d_secure',
        'is_auth',
        'is_capture',
        'is_refunded',
        'is_standalone_payment',
        'is_voided',
        'order.id',
        'owner',
        'pending',
        'source_data.pan',
        'source_data.sub_type',
        'source_data.type',
        'success',
    ];

    public function __construct(
        private PaymentAmountConverter $amountConverter
    ) {
    }

    public function createPayment(Order $order): array
    {
        $baseUrl = rtrim((string) config('services.paymob.base_url'), '/');
        $secretKey = config('services.paymob.secret_key');
        $publicKey = config('services.paymob.public_key');
        $integrationId = config('services.paymob.integration_id');

        if (! $baseUrl || ! $secretKey || ! $publicKey || ! $integrationId) {
            throw new RuntimeException('Paymob configuration is incomplete.');
        }

        $notificationUrl = config('services.paymob.notification_url');
        $redirectionUrl = config('services.paymob.redirection_url');

        if (! $notificationUrl || ! $redirectionUrl) {
            throw new RuntimeException('Paymob callback URLs are not configured.');
        }

        $order->loadMissing([
            'items',
            'user',
            'country',
            'city',
        ]);

        $currency = strtoupper(
            (string) (
            $order->currency_code
                ?: config('services.payments.currency', 'EGP')
            )
        );

        $decimalPlaces = (int) ($order->currency_decimal_places ?? 2);

        if (! $currency) {
            throw new RuntimeException('Order currency is missing.');
        }

        $items = $this->buildItems($order, $decimalPlaces);
        $amount = $this->amountConverter->toMinorUnits(
            (string) $order->total,
            $decimalPlaces
        );

        if ($amount <= 0 || empty($items)) {
            throw new RuntimeException('Invalid order amount or items.');
        }

        $itemsTotal = array_sum(array_column($items, 'amount'));

        if ($itemsTotal !== $amount) {
            throw new RuntimeException(
                'Order items total does not match the order total.'
            );
        }

        $payload = [
            'amount' => $amount,
            'currency' => $currency,
            'payment_methods' => [(int) $integrationId],
            'items' => $items,
            'billing_data' => $this->buildBillingData($order),
            'special_reference' => $order->order_number,
            'expiration' => (int) config('services.paymob.expiration', 3600),
            'notification_url' => $notificationUrl,
            'redirection_url' => $redirectionUrl,
        ];

        $response = Http::acceptJson()
            ->withHeaders([
                'Authorization' => 'Token ' . $secretKey,
            ])
            ->timeout(30)
            ->post($baseUrl . '/v1/intention/', $payload);

        if (! $response->successful()) {
            throw new RuntimeException(
                'Paymob intention creation failed: ' .
                $response->body()
            );
        }

        $data = $response->json();

        $intentionId = $data['id'] ?? null;
        $paymobOrderId = $data['intention_order_id'] ?? null;
        $clientSecret = $data['client_secret'] ?? null;

        if (! $intentionId || ! $paymobOrderId || ! $clientSecret) {
            throw new RuntimeException(
                'Paymob returned an incomplete intention response.'
            );
        }

        $checkoutUrl = $baseUrl . '/unifiedcheckout/?' . http_build_query([
                'publicKey' => $publicKey,
                'clientSecret' => $clientSecret,
            ], '', '&', PHP_QUERY_RFC3986);

        return [
            'gateway' => 'paymob',
            'payment_id' => null,
            'invoice_id' => null,
            'checkout_url' => $checkoutUrl,
            'raw' => [
                'intention_id' => (string) $intentionId,
                'intention_order_id' => (string) $paymobOrderId,
                'special_reference' => $order->order_number,
                'currency' => $currency,
                'amount' => (string) $order->total,
            ],
        ];
    }

    public function verifyWebhook(
        array $payload,
        ?string $signature = null
    ): array {
        $hmacSecret = config('services.paymob.hmac_secret');

        if (! $hmacSecret || ! $signature) {
            throw new RuntimeException('Paymob webhook signature is missing.');
        }

        $transaction = $payload['obj'] ?? null;

        if (! is_array($transaction)) {
            throw new RuntimeException('Invalid Paymob webhook payload.');
        }

        $computedSignature = $this->calculateHmac(
            $transaction,
            $hmacSecret
        );

        if (! hash_equals(
            strtolower($computedSignature),
            strtolower($signature)
        )) {
            throw new RuntimeException('Invalid Paymob webhook signature.');
        }

        $success = ($transaction['success'] ?? false) === true;
        $pending = ($transaction['pending'] ?? false) === true;
        $isRefunded = ($transaction['is_refunded'] ?? false) === true;
        $isVoided = ($transaction['is_voided'] ?? false) === true;
        $errorOccurred = ($transaction['error_occured'] ?? false) === true;
        $status = 'failed';


        if ($isRefunded) {
            $status = 'refunded';
        } elseif ($isVoided) {
            $status = 'voided';
        } elseif ($pending) {
            $status = 'pending';
        } elseif ($success && ! $errorOccurred) {
            $status = 'success';
        } else {
            $status = 'failed';
        }

        $currency = strtoupper((string) ($transaction['currency'] ?? ''));

        $decimalPlaces = $this->getCurrencyDecimalPlaces($currency);

        $amount = isset($transaction['amount_cents'])
            ? $this->amountConverter->fromMinorUnits(
                (string) $transaction['amount_cents'],
                $decimalPlaces
            )
            : null;

        return [
            'verified' => true,
            'status' => $status,
            'payment_id' => isset($transaction['id'])
                ? (string) $transaction['id']
                : null,
            'invoice_id' => isset($transaction['order']['id'])
                ? (string) $transaction['order']['id']
                : null,
            'amount' => $amount,
            'currency' => $currency ?: null,
            'reference' => $transaction['order']['merchant_order_id'] ?? null,
            'raw' => $transaction,
        ];
    }

    private function buildItems(
        Order $order,
        int $decimalPlaces
    ): array {
        $items = [];

        foreach ($order->items as $orderItem) {
            $lineAmount = $this->amountConverter->toMinorUnits(
                (string) $orderItem->line_total,
                $decimalPlaces
            );

            $discountAmount = $this->amountConverter->toMinorUnits(
                (string) ($orderItem->discount_amount ?? '0'),
                $decimalPlaces
            );

            $netAmount = $lineAmount - $discountAmount;

            if ($netAmount < 0) {
                throw new RuntimeException(
                    'An order item has an invalid discount amount.'
                );
            }

            if ($netAmount === 0) {
                continue;
            }

            $description = 'Quantity: ' . $orderItem->quantity;

            if ($orderItem->variant_label) {
                $description .= ' - ' . $orderItem->variant_label;
            }

            $items[] = [
                'name' => mb_substr(
                    (string) $orderItem->product_name,
                    0,
                    255
                ),
                'amount' => $netAmount,
                'description' => $description,
                'quantity' => 1,
            ];
        }

        $shippingAmount = $this->amountConverter->toMinorUnits(
            (string) $order->shipping_total,
            $decimalPlaces
        );

        if ($shippingAmount > 0) {
            $items[] = [
                'name' => 'Shipping',
                'amount' => $shippingAmount,
                'description' => 'Order shipping fees',
                'quantity' => 1,
            ];
        }

        return $items;
    }

    private function buildBillingData(Order $order): array
    {
        $customerName = trim((string) $order->customer_name);
        $nameParts = preg_split('/\s+/', $customerName, 2);

        $firstName = $nameParts[0] ?? 'Customer';
        $lastName = $nameParts[1] ?? 'Customer';

        $userEmail = $order->user?->email;

        $countryCode = data_get($order->country, 'iso2')
            ?? data_get($order->country, 'code')
            ?? 'NA';

        $cityName = data_get($order->city, 'name')
            ?? data_get($order->city, 'name_en')
            ?? 'NA';

        return [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $userEmail ?: 'NA',
            'phone_number' => $order->customer_phone ?: 'NA',
            'apartment' => 'NA',
            'floor' => 'NA',
            'building' => 'NA',
            'street' => $order->shipping_address ?: 'NA',
            'city' => $cityName,
            'state' => $cityName,
            'country' => strtoupper((string) $countryCode),
            'postal_code' => 'NA',
        ];
    }

    private function calculateHmac(
        array $transaction,
        string $secret
    ): string {
        $concatenated = '';

        foreach (self::HMAC_FIELDS as $field) {
            $value = data_get($transaction, $field);

            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } elseif ($value === null) {
                $value = '';
            } elseif (is_scalar($value)) {
                $value = (string) $value;
            } else {
                throw new RuntimeException(
                    'Invalid value in Paymob HMAC payload.'
                );
            }

            $concatenated .= $value;
        }

        return hash_hmac('sha512', $concatenated, $secret);
    }

    private function getCurrencyDecimalPlaces(string $currency): int
    {
        $decimalPlaces = match ($currency) {
            'KWD', 'BHD', 'OMR' => 3,
            'JPY', 'KRW' => 0,
            default => 2,
        };

        return $decimalPlaces;
    }
}
