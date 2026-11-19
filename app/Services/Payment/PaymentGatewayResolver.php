<?php

namespace App\Services\Payment;

use App\Services\Payment\Contracts\PaymentGatewayInterface;
use App\Services\Payment\Gateways\PaymobGateway;
use InvalidArgumentException;

class PaymentGatewayResolver
{
    public function resolve(string $gateway): PaymentGatewayInterface
    {
        switch (strtolower($gateway)) {
            case 'paymob':
                return app(PaymobGateway::class);

            default:
                throw new InvalidArgumentException(
                    'Unsupported payment gateway.'
                );
        }
    }
}
