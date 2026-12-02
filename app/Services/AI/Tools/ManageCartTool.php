<?php

namespace App\Services\AI\Tools;

use App\Models\Cart;
use App\Models\CartLineItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\AI\AgentContext;
use Illuminate\Support\Str;

class ManageCartTool extends AiTool
{
    public function definition(): array
    {
        return [
            'name' => 'manage_cart',
            'description' => 'Add / remove / update / view / clear the customer cart. Prefer variant_id; fall back to product_id or handle when unknown.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'action'     => ['type' => 'string', 'enum' => ['add', 'remove', 'update_quantity', 'clear', 'view']],
                    'variant_id' => ['type' => 'string'],
                    'product_id' => ['type' => 'string'],
                    'handle'     => ['type' => 'string'],
                    'quantity'   => ['type' => 'number'],
                ],
                'required' => ['action'],
            ],
        ];
    }

    public function execute(array $params, AgentContext $context): array
    {
        $action = (string) ($params['action'] ?? '');
        // Carts are session-scoped — the controller has already resolved
        // the right one via the customer's HTTP session cookie. Only spin
        // up a brand-new cart when none exists on this session.
        $cart = $context->cart;
        if (! $cart) {
            $cart = Cart::create(['id' => 'cart_' . Str::random(20)]);
            // Remembered on the session, or the bag LUXE just filled is one the
            // shopper never sees.
            if (request()->hasSession()) request()->session()->put('cart_id', $cart->id);
        }

        if ($action === 'view') {
            // A bag line holds only the variant and the price; what it IS comes
            // from the piece. (This used to read title/size off the line itself,
            // which has neither, so LUXE saw a bag of nameless items.)
            $items = $cart->lineItems()->with('variant.product:id,title,handle')->get()->map(fn ($it) => [
                'id'            => $it->id,
                'variant_id'    => $it->variant_id,
                'product_id'    => $it->variant?->product_id,
                'title'         => $it->variant?->product?->title ?? 'Item',
                'handle'        => $it->variant?->product?->handle,
                'variant_title' => $it->variant?->title,
                'quantity'      => (int) $it->quantity,
                'unit_price'    => (int) $it->unit_price,
                'price_label'   => '$' . number_format($it->unit_price / 100, 2),
                // A size held in a series: held for a few minutes until it's paid.
                'series'        => (bool) ($it->metadata['pack_slot_id'] ?? null),
            ])->all();
            return $this->ok([
                'cart_id' => $cart->id,
                'items'   => $items,
                'count'   => array_sum(array_column($items, 'quantity')),
                'subtotal_label' => '$' . number_format(array_sum(array_map(fn ($i) => $i['unit_price'] * $i['quantity'], $items)) / 100, 2),
            ]);
        }

        if ($action === 'clear') {
            $cart->lineItems()->delete();
            return $this->ok(['cart_id' => $cart->id, 'cleared' => true]);
        }

        if ($action === 'add') {
            $variant = $this->resolveVariant($params);
            if (! $variant) return $this->fail('Could not find that variant.');
            $qty = max(1, (int) ($params['quantity'] ?? 1));

            // The same rules as the Add to Bag button (CartController::addItem) —
            // LUXE must not be a way round any of them.
            if ($variant->product?->isSeriesOnly()) {
                return $this->fail('That piece is sold as a series — the customer claims a size on its series page, it can\'t be added to the bag.');
            }
            $existing = $cart->lineItems()->where('variant_id', $variant->id)->first();
            $wanted = ($existing?->quantity ?? 0) + $qty;
            if ($variant->manage_inventory && $wanted > (int) $variant->inventory_quantity) {
                $left = max(0, (int) $variant->inventory_quantity);

                return $this->fail($left > 0 ? "Only {$left} left in {$variant->title}." : "{$variant->title} is sold out.");
            }

            if ($existing) {
                $existing->update(['quantity' => $wanted]);
            } else {
                // Inside an affiliate's shop the line is theirs and carries their
                // price, exactly as when the shopper presses the button themselves.
                $base = (int) (optional($variant->prices()->where('currency_code', 'usd')->first())->amount ?? 0);
                $session = request()->hasSession() ? request()->session() : null;
                $code = $session?->get('affiliate_code');
                $affiliate = $code ? \App\Models\Affiliate::where('code', $code)->where('status', 'active')->first() : null;
                $priced = \App\Services\AffiliatePricing::priceFor($affiliate, (string) $variant->product_id, $base);

                $metadata = null;
                if ($code) {
                    $metadata = ['affiliate_code' => $code, 'base_price' => $priced['base']];
                    if ($lookId = $session->get('hive_look_id')) $metadata['hive_look_id'] = (string) $lookId;
                    if ($priced['markup'] > 0) {
                        $metadata['markup_amount'] = $priced['markup'];
                        $metadata['markup_type']   = $priced['markup_type'];
                        $metadata['markup_value']  = $priced['markup_value'];
                    }
                }

                // Only the columns a bag line has. This used to write the order
                // line's columns (title, sku, thumbnail…), which a bag line doesn't
                // have — every add failed and LUXE apologised for a "glitch".
                CartLineItem::create([
                    'id'         => 'cli_' . Str::random(20),
                    'cart_id'    => $cart->id,
                    'variant_id' => $variant->id,
                    'quantity'   => $qty,
                    'unit_price' => $priced['total'],
                    'metadata'   => $metadata,
                ]);
            }

            return $this->ok([
                'cart_id' => $cart->id,
                'added'   => true,
                'message' => "Added {$qty}× " . ($variant->product?->title ?? 'item') . " ({$variant->title}) to the bag.",
            ], uiAction: ['type' => 'open_cart_drawer']);
        }

        if ($action === 'update_quantity') {
            $variantId = (string) ($params['variant_id'] ?? '');
            $line = $cart->lineItems()->where('variant_id', $variantId)->first();
            if (! $line) return $this->fail('Item not in cart.');
            $qty = max(0, (int) ($params['quantity'] ?? 1));
            if ($qty === 0) $line->delete();
            else $line->update(['quantity' => $qty]);
            return $this->ok(['cart_id' => $cart->id, 'updated' => true]);
        }

        if ($action === 'remove') {
            $variantId = (string) ($params['variant_id'] ?? '');
            $cart->lineItems()->where('variant_id', $variantId)->delete();
            return $this->ok(['cart_id' => $cart->id, 'removed' => true]);
        }

        return $this->fail('Unknown action: '.$action);
    }

    private function resolveVariant(array $params): ?ProductVariant
    {
        $vid = trim((string) ($params['variant_id'] ?? ''));
        if ($vid !== '') return ProductVariant::with('product')->find($vid);

        $pid = trim((string) ($params['product_id'] ?? ''));
        $handle = trim((string) ($params['handle'] ?? ''));
        if ($pid === '' && $handle === '') return null;
        $product = Product::query()
            ->when($pid !== '', fn ($q) => $q->where('id', $pid))
            ->when($handle !== '', fn ($q) => $q->where('handle', $handle))
            ->with(['variants' => fn ($q) => $q->orderBy('created_at')])
            ->first();
        return $product?->variants->first();
    }
}
