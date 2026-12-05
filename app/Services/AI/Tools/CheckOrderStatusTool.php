<?php

namespace App\Services\AI\Tools;

use App\Models\Order;
use App\Models\Package;
use App\Services\AI\AgentContext;

class CheckOrderStatusTool extends AiTool
{
    public function definition(): array
    {
        return [
            'name' => 'check_order_status',
            'description' => 'Follow an order. Pass tracking_code (works for anyone — the code is the proof) to see where a parcel is, or order_number to read an order\'s status (signed-in customer, or on WhatsApp the number given at checkout).',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'order_number'  => ['type' => 'string'],
                    'tracking_code' => ['type' => 'string', 'description' => 'The parcel\'s tracking code, as printed on the receipt or the tracking page.'],
                ],
            ],
        ];
    }

    public function execute(array $params, AgentContext $context): array
    {
        // A tracking code is its own proof (the public /track page works the same way): no sign-in needed.
        $code = strtoupper(trim((string) ($params['tracking_code'] ?? '')));
        if ($code !== '') {
            $pkg = \App\Services\Shipping::verifyCode($code) ? Package::with('order:id,order_number')->where('package_code', $code)->first() : null;
            if (! $pkg) return $this->fail('That tracking code isn\'t one of ours. Ask them to check it, or follow it at /track.');
            // Never the collection sub-codes: on a series consignment those are what a buyer shows to collect.
            $t = \App\Services\Shipping::shipmentPayload($pkg, null, includeSubCodes: false);

            return $this->ok([
                'tracking_code'      => $t['code'],
                'status'             => $t['status_label'],
                'where'              => $t['current_location'] ?? null,
                'estimated_delivery' => $t['estimated_delivery'] ?? null,
                'shipped_at'         => $t['shipped_at'] ?? null,
                'delivered_at'       => $t['delivered_at'] ?? null,
                'pieces'             => collect($t['items'])->map(fn ($i) => trim(($i['product_title'] ?? '') . ' ' . ($i['variant_title'] ?? '')))->filter()->values()->all(),
                'latest'             => collect($t['events'])->take(-3)->map(fn ($e) => trim(($e['status_label'] ?? '') . (! empty($e['location']) ? ' — ' . $e['location'] : '')))->values()->all(),
                'page'               => '/track/' . $t['code'],
            ]);
        }

        $num = trim((string) ($params['order_number'] ?? ''));
        // On WhatsApp nobody is signed in, but the number they are writing from is
        // proven by WhatsApp itself. An order opens for the number that was given
        // at checkout — the order number alone is never enough.
        $waPhone = $context->extra['whatsapp_phone'] ?? null;
        if (! $context->isAuthenticated() && $waPhone) {
            if ($num === '') return $this->fail('Order number is required.');
            $order = Order::query()->where('order_number', $num)->first();
            $onOrder = $order ? array_filter([
                \App\Services\WhatsApp::phone(($order->metadata ?? [])['contact']['phone'] ?? null),
                \App\Services\WhatsApp::phone(($order->shipping_address ?? [])['phone'] ?? null),
            ]) : [];
            if (! $order || ! in_array($waPhone, $onOrder, true)) {
                return $this->fail('No order with that number was placed with this WhatsApp number. Check the number, or follow the parcel at ' . \App\Services\WhatsApp::link('/track') . '.');
            }
        } else {
            if (! $context->isAuthenticated()) {
                return $this->fail('Please sign in to check order status.');
            }
            if ($num === '') return $this->fail('Order number is required.');

            $order = Order::query()
                ->where('customer_id', $context->customer->id)
                ->where('order_number', $num)
                ->first();
            if (! $order) return $this->fail('No order found with that number on your account.');
        }

        $package = \App\Services\Shipping::packagesForOrder($order)->first();
        return $this->ok([
            'order_number'   => $order->order_number,
            'status'         => $order->status,
            'payment_status' => $order->payment_status,
            'total_label'    => '$' . number_format($order->total / 100, 2),
            'placed_at'      => $order->created_at?->toIso8601String(),
            'tracking_code'  => $package?->package_code,
            'carrier'        => $package?->carrier,
        ]);
    }
}
