<?php

namespace App\Services;

use App\Models\Area;
use App\Models\Coupon;
use App\Models\Currency;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(private CouponService $coupons)
    {
    }

    /* ---------------- Create ---------------- */

    /**
     * Create an order with its items, inside one transaction:
     * if anything fails, nothing is saved, no stock and no coupon use is changed.
     */
    public function create(array $data): Order
    {
        return DB::transaction(function () use ($data) {
            $lines = $this->buildLines($data['items']);

            $subtotal = round(collect($lines)->sum('line_total'), 2);
            // Shipping is calculated by the server from the selected area (the client can never send it).
            $shipping = $this->shippingFor($data['area_id'] ?? null);

            // Coupon: discount + blogger commission (both calculated here, once).
            $coupon = null;
            $discount = 0.0;
            $commission = 0.0;

            // Each item also gets its own share of the discount and of the commission.
            // The returns system needs them to refund exactly what the customer paid for each item.
            $discountShares = [];
            $commissionShares = [];
            $couponMessage = null;

            if (! empty($data['coupon_code'])) {
                $applied = $this->coupons->apply($data['coupon_code'], $lines);

                $coupon = $applied['coupon'];
                $discount = $applied['discount'];
                $commission = $applied['commission'];

                $eligibleLines = collect($lines)->only($applied['eligible_keys']);

                // The discount is split by line total, the commission by what is left after the discount.
                $discountShares = $this->allocate(
                    $eligibleLines->map(fn ($line) => $line['line_total'])->all(),
                    $discount
                );

                $commissionShares = $this->allocate(
                    $eligibleLines->map(fn ($line, $key) => $line['line_total'] - ($discountShares[$key] ?? 0))->all(),
                    $commission
                );
            }

            $isOnline = $data['payment_method'] === Order::PAYMENT_ONLINE;
            $currency = ! empty($data['currency_id'])
                ? Currency::where('is_active', true)->findOrFail($data['currency_id'])
                : Currency::where('code', 'EGP')->where('is_active', true)->firstOrFail();

            $order = Order::create([
                'user_id' => $data['user_id'] ?? null,
                'currency_id' => $currency->id,
                'currency_code' => $currency->code,
                'currency_decimal_places' => $currency->decimal_places,
                'exchange_rate_to_egp' => $currency->rate_to_egp ?? 1,
                'order_number' => $this->makeOrderNumber(),
                'status' => Order::STATUS_PENDING,

                'customer_name' => $data['customer_name'],
                'customer_phone' => $data['customer_phone'],
                'country_id' => $data['country_id'] ?? null,
                'city_id' => $data['city_id'] ?? null,
                'area_id' => $data['area_id'] ?? null,
                'shipping_address' => $data['shipping_address'],
                'shipping_notes' => $data['shipping_notes'] ?? null,
                'notes' => $data['notes'] ?? null,

                'subtotal' => $subtotal,
                'discount_total' => $discount,
                'shipping_total' => $shipping,
                'total' => round($subtotal - $discount + $shipping, 2),

                'coupon_id' => $coupon?->id,
                'coupon_code' => $coupon?->code,
                'blogger_id' => $coupon?->blogger_id,
                'commission_amount' => $commission,
                'commission_status' => $coupon?->blogger_id ? Order::COMMISSION_PENDING : null,

                'payment_method' => $data['payment_method'],
                'payment_gateway' => $isOnline ? $data['payment_gateway'] : null,
                'payment_status' => Order::PAYMENT_PENDING,
                'delivery_status' => Order::DELIVERY_PENDING,
            ]);


            foreach ($lines as $index => $line) {
                $order->items()->create([
                    'store_id' => $line['store_id'],
                    'store_name' => $line['store_name'],
                    'product_id' => $line['product']->id,
                    'variant_id' => $line['variant']?->id,
                    'product_name' => $line['product_name'],
                    'variant_label' => $line['variant_label'],
                    'sku' => $line['sku'],
                    'unit_price' => $line['unit_price'],
                    'quantity' => $line['quantity'],
                    'line_total' => $line['line_total'],
                    'discount_amount' => $discountShares[$index] ?? 0,
                    'commission_amount' => $commissionShares[$index] ?? 0,
                ]);

                // Take the quantity out of stock (rows are locked, so two orders cannot sell the same piece).
                if ($line['variant']) {
                    $line['variant']->decrement('quantity', $line['quantity']);
                } else {
                    $line['product']->decrement('stock', $line['quantity']);
                }
            }

            $coupon?->increment('used_count');

            return $order;
        });
    }

    /* ---------------- Status changes ---------------- */

    /**
     * Order status: pending -> confirmed -> cancelled.
     * Cancelling is allowed only before shipping, and gives everything back (stock, coupon use, commission).
     */
    public function changeStatus(Order $order, string $status): void
    {
        DB::transaction(function () use ($order, $status) {
            $order = $this->lock($order);

            if (! in_array($status, Order::STATUS_TRANSITIONS[$order->status], true)) {
                $this->fail(__('orders.errors.status_not_allowed'), 'status');
            }

            $oldStatus = $order->status;
            $changes = ['status' => $status];

            if ($status === Order::STATUS_CANCELLED) {
                if (! in_array($order->delivery_status, [Order::DELIVERY_PENDING, Order::DELIVERY_PREPARING], true)) {
                    $this->fail(__('orders.errors.cannot_cancel'), 'status');
                }

                $changes += $this->release($order);
            }

            $order->update($changes);
        });
    }

    /**
     * Delivery status: pending -> preparing -> shipped -> delivered (or returned).
     */
    public function changeDelivery(Order $order, string $status, ?string $trackingNumber = null): void
    {
        DB::transaction(function () use ($order, $status, $trackingNumber) {
            $order = $this->lock($order);

            if ($order->status !== Order::STATUS_CONFIRMED) {
                $this->fail(__('orders.errors.order_not_confirmed'), 'delivery_status');
            }

            if (! in_array($status, Order::DELIVERY_TRANSITIONS[$order->delivery_status], true)) {
                $this->fail(__('orders.errors.delivery_not_allowed'), 'delivery_status');
            }

            // A delivered order that already has customer returns is handled by the returns system.
            // (Otherwise the same pieces would be given back to the stock twice.)
            if (
                $status === Order::DELIVERY_RETURNED
                && $order->returns()->where('status', '!=', OrderReturn::STATUS_REJECTED)->exists()
            ) {
                $this->fail(__('returns.errors.order_has_returns'), 'delivery_status');
            }

            $oldDeliveryStatus = $order->delivery_status;
            $changes = ['delivery_status' => $status];

            if ($trackingNumber) {
                $changes['tracking_number'] = $trackingNumber;
            }

            if ($status === Order::DELIVERY_SHIPPED) {
                $changes['shipped_at'] = now();
            }

            if ($status === Order::DELIVERY_DELIVERED) {
                $changes['delivered_at'] = now();

                // The blogger earns the commission only when the customer really received the order.
                if ($order->blogger_id) {
                    $changes['commission_status'] = Order::COMMISSION_EARNED;
                }

                // Cash on delivery: the money is collected at the door.
                if ($order->payment_method === Order::PAYMENT_COD && $order->payment_status === Order::PAYMENT_PENDING) {
                    $changes['payment_status'] = Order::PAYMENT_PAID;
                    $changes['paid_at'] = now();
                }
            }

            if ($status === Order::DELIVERY_RETURNED) {
                $changes += $this->release($order);
            }

            $order->update($changes);

        });
    }

    /**
     * Update the payment data. The admin form uses it now,
     * and a gateway webhook (Fatura, Tabby...) can call the same method later.
     */
    public function updatePayment(Order $order, array $data): void
    {
        DB::transaction(function () use ($order, $data) {

            $order = $this->lock($order);

            $changes = Arr::only($data, [
                'payment_status',
                'payment_id',
                'invoice_id',
                'invoice_url',
                'payment_data',
            ]);

            if (isset($changes['payment_status'])) {

                $newStatus = $changes['payment_status'];

                if (
                    $newStatus !== $order->payment_status &&
                    ! in_array(
                        $newStatus,
                        Order::PAYMENT_TRANSITIONS[$order->payment_status] ?? [],
                        true
                    )
                ) {
                    $this->fail(
                        __('orders.errors.payment_not_allowed'),
                        'payment_status'
                    );
                }

                if ($newStatus === Order::PAYMENT_PAID && ! $order->paid_at) {
                    $changes['paid_at'] = now();
                }
            }

            $order->update($changes);
        });
    }
    /* ---------------- Prices ---------------- */

    /**
     * The price the customer pays for ONE piece. Single source of truth:
     * the order form and the saved order both use this method.
     */
    public function unitPrice(Product $product, ?ProductVariant $variant = null): float
    {
        if ($variant) {
            $price = (float) $variant->price;
            $discount = (float) $variant->discount_price;

            return $discount > 0 && $discount < $price ? $discount : $price;
        }

        return $product->is_sale && (float) $product->sale_price > 0
            ? (float) $product->sale_price
            : (float) $product->price;
    }

    // "Red / S"
    public function variantLabel(ProductVariant $variant): string
    {
        return $variant->values->pluck('value_en')->implode(' / ');
    }

    /* ---------------- Internals ---------------- */

    /**
     * Turns the submitted rows into trusted lines:
     * merges duplicates, loads products from the DB, checks the rules, computes prices.
     */
    private function buildLines(array $items): array
    {
        // 1) Same product + variant twice => one line with the quantities added.
        $merged = [];
        foreach ($items as $item) {
            $variantId = ! empty($item['variant_id']) ? (int) $item['variant_id'] : null;
            $key = $item['product_id'] . '-' . ($variantId ?? 0);

            $merged[$key] ??= [
                'product_id' => (int) $item['product_id'],
                'variant_id' => $variantId,
                'quantity' => 0,
            ];
            $merged[$key]['quantity'] += (int) $item['quantity'];
        }

        // 2) Load (and lock) everything with two queries, not one query per row.
        $products = Product::whereIn('id', collect($merged)->pluck('product_id'))
            ->with('store:id,name,status,approval_status')
            ->lockForUpdate()->get()->keyBy('id');

        $variants = ProductVariant::whereIn('id', collect($merged)->pluck('variant_id')->filter())
            ->with('values')->lockForUpdate()->get()->keyBy('id');

        // 3) Check the rules and build the lines.
        $lines = [];
        foreach ($merged as $row) {
            $product = $products->get($row['product_id']);
            $variant = $row['variant_id'] ? $variants->get($row['variant_id']) : null;

            // The product, its store and the chosen variant must all be active (and the store approved).
            if (
                ! $product || ! $product->status
                || ! $product->store?->status || $product->store?->approval_status !== 'approved'
                || ($variant && ! $variant->status)
            ) {
                $this->fail(__('orders.errors.product_unavailable'));
            }

            $name = $product->name;

            if ($product->has_variants && ! $variant) {
                $this->fail(__('orders.errors.variant_required', ['product' => $name]));
            }

            if ($variant && (! $product->has_variants || $variant->product_id !== $product->id)) {
                $this->fail(__('orders.errors.variant_mismatch', ['product' => $name]));
            }

            $available = $variant ? $variant->quantity : $product->stock;
            if ($available < $row['quantity']) {
                $this->fail(__('orders.errors.not_enough_stock', ['product' => $name, 'available' => $available]));
            }

            $unitPrice = $this->unitPrice($product, $variant);

            $lines[] = [
                'product' => $product,
                'variant' => $variant,
                'store_id' => $product->store_id,
                'store_name' => $product->store?->name,
                'product_name' => $name,
                'variant_label' => $variant ? $this->variantLabel($variant) : null,
                'sku' => ($variant?->sku) ?: $product->sku,
                'unit_price' => $unitPrice,
                'quantity' => $row['quantity'],
                'line_total' => round($unitPrice * $row['quantity'], 2),
            ];
        }

        return $lines;
    }

    /**
     * Gives back what the order took (used by cancel and return):
     * the stock and one coupon use. Returns the order columns to change for the commission.
     */
    private function release(Order $order): array
    {
        foreach ($order->items as $item) {
            if ($item->variant_id) {
                ProductVariant::whereKey($item->variant_id)->increment('quantity', $item->quantity);
            } elseif ($item->product_id && $item->variant_label === null) {
                // Simple product only. (An item whose variant was deleted has a label, so it is skipped.)
                Product::whereKey($item->product_id)->increment('stock', $item->quantity);
            }
        }

        if ($order->coupon_id) {
            Coupon::whereKey($order->coupon_id)->where('used_count', '>', 0)->decrement('used_count');
        }

        return $order->blogger_id ? ['commission_status' => Order::COMMISSION_CANCELLED] : [];
    }

    /**
     * Splits an amount between lines, in proportion to their weights.
     * The last line takes what is left, so the shares always add up to the exact amount (no lost cents).
     *
     * @param  array<int, float>  $weights  [line index => weight]
     * @return array<int, float>            [line index => share]
     */
    private function allocate(array $weights, float $amount): array
    {
        $totalWeight = array_sum($weights);

        if ($amount <= 0 || $totalWeight <= 0) {
            return array_fill_keys(array_keys($weights), 0.0);
        }

        $shares = [];
        $left = $amount;
        $lastKey = array_key_last($weights);

        foreach ($weights as $key => $weight) {
            $share = $key === $lastKey
                ? $left
                : min(round($amount * $weight / $totalWeight, 2), $left);

            $shares[$key] = $share;
            $left = round($left - $share, 2);
        }

        return $shares;
    }

    /**
     * The same calculation as create(), but NOTHING is saved.
     * The app uses it to show the cart summary (prices, coupon, shipping, total) before the customer orders.
     */
    public function preview(array $data): array
    {
        $lines = $this->buildLines($data['items']);

        $subtotal = round(collect($lines)->sum('line_total'), 2);
        $discount = 0.0;
        $couponCode = null;

        if (! empty($data['coupon_code'])) {
            $applied = $this->coupons->apply($data['coupon_code'], $lines);

            $discount = $applied['discount'];
            $couponCode = $applied['coupon']->code;
            $couponMessage = $applied['message'] ?? null;
        }

        $shipping = $this->shippingFor($data['area_id'] ?? null);

        return [
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount_total' => $discount,
            'shipping_total' => $shipping,
            'total' => round($subtotal - $discount + $shipping, 2),
            'coupon_code' => $couponCode,
            'coupon_message' => $couponMessage,

        ];
    }

    // One shipping price per order: the price of the customer's area.
    private function shippingFor(?int $areaId): float
    {
        if (! $areaId) {
            return 0.0;
        }

        return round((float) Area::whereKey($areaId)->where('is_active', true)->value('shipping_price'), 2);
    }

    private function lock(Order $order): Order
    {
        return Order::lockForUpdate()->findOrFail($order->id);
    }



    private function makeOrderNumber(): string
    {
        return 'ORD-' . now()->format('ymd') . '-' . Str::upper(Str::random(5));
    }

    private function fail(string $message, string $field = 'items'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
