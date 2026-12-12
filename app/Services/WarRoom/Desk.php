<?php

namespace App\Services\WarRoom;

use App\Services\ShopInfo;
use App\Services\StoreCredit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * What a member of the War Room is handed before they speak: the shop's own
 * figures, read from the database at that moment. This is their only source of
 * numbers — the model is told that a figure not written here is not known.
 *
 * Every desk is READ-ONLY. Nobody in the War Room can change an order, a price
 * or a post; they can only tell the owner what they see and propose what to do.
 * No customer's name, phone or email is ever put in front of the model here —
 * counts and titles only.
 */
class Desk
{
    /** Desk key => what it is, as the hiring form shows it. */
    public const DESKS = [
        'sales'      => 'Sales: orders paid, money in, what sold',
        'orders'     => 'Orders: paid orders still to be dealt with, supplier confirmations',
        'delivery'   => 'Delivery: packages on the way, deliveries to arrange',
        'support'    => 'Customer care: WhatsApp chats waiting, returns',
        'catalogue'  => 'Catalogue: what is on sale, by department',
        'series'     => 'Series: group buys open, filling and closing',
        'marketing'  => 'Marketing: drafts, posts made, the agents\' budget',
        'affiliates' => 'Affiliates: who sells for us, what is owed',
        'finance'    => 'Finance: revenue, margin, refunds, AI spend, what the shop owes',
        'market'     => 'Market brief: the research on competitors and what works',
        'policy'     => 'Shop rules: returns, delivery, refunds — as the software enforces them',
        'journey'    => 'Customer journey: bags, checkouts started, payments finished or lost, accounts, LUXE chats',
        'analytics'  => 'Google Analytics: visits, where they came from, devices, pages (when connected)',
        'tech'       => 'Technology: hosting, database size and capacity, limits, background work, AI spend',
        'features'   => 'Features: what is built, what is switched on, and how much each is used',
    ];

    /** The facts for these desks, as plain text. A desk that fails says so and the rest still arrive. */
    public static function facts(array $desks): string
    {
        $out = ['Today is ' . now(WarRoom::TIMEZONE)->format('l j F Y, H:i') . ' in Harare. All money is US dollars.'];
        foreach (array_intersect(array_keys(self::DESKS), $desks) as $desk) {
            try {
                $out[] = '## ' . Str::upper($desk) . "\n" . self::$desk();
            } catch (\Throwable $e) {
                Log::warning('[war room] a desk could not be read', ['desk' => $desk, 'error' => $e->getMessage()]);
                $out[] = '## ' . Str::upper($desk) . "\n(not available right now)";
            }
        }

        return implode("\n\n", $out);
    }

    private static function usd(int|float|null $cents): string
    {
        return '$' . number_format(((float) $cents) / 100, 2);
    }

    private static function paid()
    {
        return DB::table('orders')->where('payment_status', 'paid');
    }

    private static function sales(): string
    {
        $span = function (string $label, $from) {
            $q = self::paid()->where('created_at', '>=', $from);

            return "{$label}: " . (clone $q)->count() . ' paid orders, ' . self::usd((clone $q)->sum('total'));
        };
        $lines = [
            $span('Today', now(WarRoom::TIMEZONE)->startOfDay()->utc()),
            $span('Last 7 days', now()->subDays(7)),
            $span('Last 30 days', now()->subDays(30)),
            'All time: ' . self::paid()->count() . ' paid orders, ' . self::usd(self::paid()->sum('total')),
        ];
        $sessions = DB::table('payment_sessions')->where('created_at', '>=', now()->subDays(7))->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
        $lines[] = 'Payments started in the last 7 days, by how they ended: ' . ($sessions ? self::pairs($sessions) : 'none');
        $top = DB::table('order_line_items as l')->join('orders as o', 'o.id', '=', 'l.order_id')->where('o.payment_status', 'paid')->where('o.created_at', '>=', now()->subDays(30))
            ->selectRaw('l.title, SUM(l.quantity) units')->groupBy('l.title')->orderByDesc('units')->limit(6)->get();
        $lines[] = 'Best sellers, last 30 days: ' . ($top->isEmpty() ? 'nothing sold' : $top->map(fn ($r) => "{$r->title} ({$r->units})")->implode('; '));
        $lines[] = 'Customer accounts: ' . DB::table('customers')->count() . ' (' . DB::table('customers')->where('created_at', '>=', now()->subDays(7))->count() . ' new in 7 days)';

        return implode("\n", $lines);
    }

    private static function orders(): string
    {
        $by = self::paid()->where('status', '!=', 'refunded')->selectRaw("COALESCE(fulfillment_status, 'not set') f, COUNT(*) n")->groupBy('f')->pluck('n', 'f')->all();
        $lines = ['Paid orders by fulfilment: ' . ($by ? self::pairs($by) : 'none')];
        $oldest = self::paid()->whereNotIn('status', ['refunded', 'cancelled', 'completed'])->where(fn ($w) => $w->whereNull('fulfillment_status')->orWhereNotIn('fulfillment_status', ['fulfilled', 'delivered', 'shipped']))->min('created_at');
        if ($oldest) $lines[] = 'The oldest paid order not yet sent was paid ' . \Illuminate\Support\Carbon::parse($oldest)->diffForHumans() . '.';
        $lines[] = 'Orders placed in the last 30 days by state: ' . (self::pairs(DB::table('orders')->where('created_at', '>=', now()->subDays(30))->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all()) ?: 'none');
        $waiting = DB::table('order_line_items as l')->join('orders as o', 'o.id', '=', 'l.order_id')->where('o.payment_status', 'paid')->whereNotIn('o.status', ['refunded', 'cancelled'])
            ->where(fn ($w) => $w->whereNull('l.metadata')->orWhere('l.metadata', 'not like', '%supplier_confirmed_at%'))->sum('l.quantity');
        $lines[] = "Paid pieces not yet confirmed with a supplier (Quick process → Orders): {$waiting}";

        return implode("\n", $lines);
    }

    private static function delivery(): string
    {
        $by = DB::table('packages')->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
        $lines = ['Packages by status: ' . ($by ? self::pairs($by) : 'none yet')];
        $late = DB::table('packages')->whereNull('delivered_at')->where('created_at', '<', now()->subDays(10))->whereNotIn('status', ['delivered', 'cancelled'])->count();
        $lines[] = "Packages older than 10 days and not delivered: {$late}";
        $calls = DB::table('notifications')->where('recipient_type', 'admin')->where('kind', 'delivery_arrange')->whereNull('read_at')->distinct()->count('title');
        $lines[] = "Deliveries to another town still waiting for a call to arrange: {$calls}";
        $filled = DB::table('pack_campaigns')->where('status', 'filled')->whereNull('consignment_package_id')->count();
        $lines[] = "Series that filled and have no consignment yet: {$filled}";
        $p = ShopInfo::policy();
        $lines[] = 'Promises made to buyers: local stock "' . ($p['local_eta'] ?? '') . '", imports "' . ($p['import_eta'] ?? '') . '". Harare door delivery is a flat fee; other towns are arranged by phone.';

        return implode("\n", $lines);
    }

    private static function support(): string
    {
        $c = DB::table('whatsapp_contacts');
        $lines = [
            'WhatsApp chats with unread messages: ' . (clone $c)->where('unread', '>', 0)->count(),
            'Chats where the shopper asked for a person and nobody has answered: ' . (clone $c)->whereNotNull('needs_human_at')->count(),
            'People who wrote on WhatsApp in the last 7 days: ' . (clone $c)->where('last_inbound_at', '>=', now()->subDays(7))->count() . ' (of ' . (clone $c)->count() . ' contacts ever)',
        ];
        $oldest = (clone $c)->where('unread', '>', 0)->min('last_message_at');
        if ($oldest) $lines[] = 'The longest-waiting unread chat has waited since ' . \Illuminate\Support\Carbon::parse($oldest)->diffForHumans() . '.';
        $msgs = DB::table('whatsapp_messages')->where('created_at', '>=', now()->subDays(7))->selectRaw('direction, COUNT(*) n')->groupBy('direction')->pluck('n', 'direction')->all();
        $lines[] = 'WhatsApp messages in 7 days: ' . ($msgs ? self::pairs($msgs) : 'none');
        $failed = DB::table('whatsapp_messages')->where('created_at', '>=', now()->subDays(7))->where('status', 'failed')->count();
        if ($failed) $lines[] = "WhatsApp messages that failed to deliver in 7 days: {$failed}";
        $returns = DB::table('returns')->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
        $lines[] = 'Returns by status: ' . ($returns ? self::pairs($returns) : 'none');
        $lines[] = 'The contact page promises: "' . (ShopInfo::all()['response'] ?: 'no reply time stated') . '"';

        return implode("\n", $lines);
    }

    private static function catalogue(): string
    {
        $single = \App\Models\Product::query()->where('status', 'published')->soldSingly();
        $lines = [
            'Published pieces sold singly: ' . (clone $single)->count() . ' (' . self::pairs((clone $single)->selectRaw('sourcing, COUNT(*) n')->groupBy('sourcing')->pluck('n', 'sourcing')->all()) . ')',
            'Open series: ' . DB::table('pack_campaigns')->where('status', 'open')->whereNull('deleted_at')->count(),
        ];
        // Where the single pieces are filed, by department.
        $by = DB::table('headings as h')->leftJoin('catalogues as c', 'c.heading_id', '=', 'h.id')->where('h.is_active', true)->where('h.is_sale', false)
            ->selectRaw('h.name, COUNT(c.id) cats')->groupBy('h.id', 'h.name', 'h.rank')->orderBy('h.rank')->get();
        $lines[] = 'Departments: ' . $by->map(fn ($r) => "{$r->name} ({$r->cats} catalogues)")->implode(', ');
        $nocost = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->where('p.status', 'published')->where(fn ($w) => $w->whereNull('v.cost_price')->orWhere('v.cost_price', 0))->distinct()->count('v.product_id');
        $lines[] = "Published pieces with no cost on record (no margin known, no affiliate commission): {$nocost}";
        $noweight = DB::table('products')->where('status', 'published')->where('sourcing', 'import')->where(fn ($w) => $w->whereNull('metadata->quick->weight')->orWhere('metadata->quick->weight', 0))->count();
        $lines[] = "Imported pieces with no weight (they say \"shipping paid on collection\" with no amount): {$noweight}";
        $new = (clone $single)->orderByDesc('created_at')->limit(8)->pluck('title')->implode('; ');
        $lines[] = 'Newest single pieces: ' . ($new ?: 'none');
        $rated = DB::table('products')->where('rating_count', '>', 0)->count();
        $lines[] = "Pieces with at least one customer rating: {$rated}. Pieces ever bought: " . DB::table('products')->where('purchases_count', '>', 0)->count();

        return implode("\n", $lines);
    }

    private static function series(): string
    {
        $open = DB::table('pack_campaigns')->where('status', 'open')->whereNull('deleted_at');
        $ids = (clone $open)->pluck('id');
        $slots = DB::table('pack_slots')->whereIn('pack_campaign_id', $ids)->whereNull('deleted_at')->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
        $lines = [
            'Open series: ' . $ids->count() . '. Their sizes: ' . ($slots ? self::pairs($slots) : 'none'),
            'Series with at least one paid size: ' . DB::table('pack_slots')->whereIn('pack_campaign_id', $ids)->where('status', 'paid')->distinct()->count('pack_campaign_id'),
            'Closing within 3 days: ' . (clone $open)->whereNotNull('expires_at')->whereBetween('expires_at', [now(), now()->addDays(3)])->count(),
            'Filled in the last 30 days: ' . DB::table('pack_campaigns')->where('status', 'filled')->where('filled_at', '>=', now()->subDays(30))->count(),
            'Closed unfilled or cancelled in the last 30 days: ' . DB::table('pack_campaigns')->whereIn('status', ['closed', 'cancelled'])->where('updated_at', '>=', now()->subDays(30))->count(),
        ];
        $near = DB::table('pack_campaigns as c')->join('pack_slots as s', 's.pack_campaign_id', '=', 'c.id')->where('c.status', 'open')->whereNull('c.deleted_at')->whereNull('s.deleted_at')
            ->selectRaw("c.title, c.public_code, SUM(CASE WHEN s.status = 'paid' THEN 1 ELSE 0 END) paid, SUM(CASE WHEN s.status = 'reserved' THEN 1 ELSE 0 END) held, COUNT(*) total, MAX(c.approved_at) approved")->groupBy('c.id', 'c.title', 'c.public_code')
            ->orderByRaw('(paid + held) desc')->limit(8)->get()->filter(fn ($r) => $r->paid + $r->held > 0);
        $lines[] = 'Nearest to filling: ' . ($near->isEmpty() ? 'no series has a size taken yet' : $near->map(fn ($r) => "{$r->title} — {$r->held} held, {$r->paid} paid of {$r->total}" . ($r->approved ? ', confirmed with the supplier' : ((int) $r->held + (int) $r->paid === (int) $r->total ? ', EVERY SIZE HELD — waiting for the owner to confirm with the supplier and approve' : '')) . " (/shop/series/{$r->public_code})")->implode('; '));
        $lines[] = 'Rule: a series is hold first, pay last — holding a size is free; nobody pays until every size is held AND the owner has confirmed the run with the supplier and approved it (Quick process → Series); holders then have ' . \App\Services\SeriesHolds::PAY_HOURS . ' hours to pay. A series that closes before that owes nobody anything. Money already paid into a series that then closes comes back as BLESSLUXE credit or a voucher — never to the card.';

        return implode("\n", $lines);
    }

    private static function marketing(): string
    {
        $a = \App\Services\Agents\Agents::settings();
        $lines = [
            'The drafting agents (/admin/agents) are switched ' . ($a['enabled'] ? 'ON' : 'OFF') . ', ' . $a['posts_per_day'] . ' drafts a day, spent $' . number_format(\App\Services\Agents\Agents::spent(), 2) . ' of a $' . number_format($a['monthly_cap'] / 100, 2) . ' monthly cap.',
            'Drafts in the last 30 days by state: ' . (self::pairs(DB::table('content_items')->where('created_at', '>=', now()->subDays(30))->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all()) ?: 'none'),
            'Posts that went out in the last 30 days, by platform: ' . (self::pairs(DB::table('content_posts')->where('status', 'posted')->where('created_at', '>=', now()->subDays(30))->selectRaw('platform, COUNT(*) n')->groupBy('platform')->pluck('n', 'platform')->all()) ?: 'none'),
            'Drafts waiting for the owner to review now: ' . DB::table('content_items')->whereIn('status', ['review', 'flagged'])->count(),
            'Approved stylists (faces for pictures and reels): ' . DB::table('personas')->where('status', 'approved')->count(),
        ];
        $last = DB::table('content_posts')->where('status', 'posted')->max('created_at');
        $lines[] = 'Last post went out: ' . ($last ? \Illuminate\Support\Carbon::parse($last)->diffForHumans() : 'never');
        $social = array_filter(array_intersect_key(ShopInfo::all(), array_flip(['instagram', 'facebook', 'tiktok', 'youtube'])));
        $lines[] = 'Social pages on record: ' . ($social ? implode(', ', $social) : 'none filled in at /admin/content');
        $lines[] = self::followers();
        $lines[] = 'Reach, advert results, and TikTok and YouTube figures cannot be read from here — ask the owner for those when you need them.';
        $lines[] = 'What the software can make and post, with the owner\'s approval each time: pictures, reels, stories, lookbook albums, tutorial videos; to Facebook, Instagram, TikTok, YouTube.';

        return implode("\n", $lines);
    }

    /**
     * The Facebook Page's and Instagram account's real follower counts, read with the
     * shop's own Meta token — at most once every six
     * hours, and never a reason for a desk to fail.
     */
    private static function followers(): string
    {
        $c = config('services.meta_social');
        if (empty($c['token']) || empty($c['page_id'])) return 'Follower counts are not on record (the Facebook Page is not connected).';
        $got = \Illuminate\Support\Facades\Cache::remember('war-room:followers', now()->addHours(6), function () use ($c) {
            try {
                $r = \Illuminate\Support\Facades\Http::timeout(8)->get("https://graph.facebook.com/{$c['graph_version']}/{$c['page_id']}", [
                    'fields' => 'followers_count,instagram_business_account{username,followers_count,media_count}', 'access_token' => $c['token'],
                ]);

                return $r->successful() ? ['fb' => $r->json('followers_count'), 'ig' => $r->json('instagram_business_account.followers_count'), 'ig_name' => $r->json('instagram_business_account.username'), 'ig_posts' => $r->json('instagram_business_account.media_count')] : [];
            } catch (\Throwable $e) {
                return [];
            }
        });
        if (! isset($got['fb']) && ! isset($got['ig'])) return 'Follower counts could not be read just now — ask the owner.';

        return 'Followers, read from Meta: Facebook Page ' . (int) ($got['fb'] ?? 0)
            . (isset($got['ig']) ? ', Instagram @' . $got['ig_name'] . ' ' . (int) $got['ig'] . ' (' . (int) $got['ig_posts'] . ' posts)' : '') . '.';
    }

    private static function affiliates(): string
    {
        $by = DB::table('affiliates')->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
        $sales = DB::table('affiliate_sales')->where('created_at', '>=', now()->subDays(30));

        return implode("\n", [
            'Affiliates by status: ' . ($by ? self::pairs($by) : 'none yet'),
            'Affiliate sales in 30 days: ' . (clone $sales)->count() . ', commission ' . self::usd((clone $sales)->sum('commission_amount')),
            'Earned and not yet paid out: ' . self::usd(max(0, (int) DB::table('affiliates')->sum('total_earnings') - (int) DB::table('affiliates')->sum('paid_out'))),
            'How it pays: an affiliate earns a share of the PROFIT on a piece (price less its cost), and keeps any markup they add. A piece with no cost on record pays nothing.',
            'The application page is /affiliate/apply.',
        ]);
    }

    private static function finance(): string
    {
        $month = now(WarRoom::TIMEZONE)->startOfMonth()->utc();
        $rev = fn ($from) => (int) self::paid()->where('created_at', '>=', $from)->sum('total');
        $lines = ['Revenue (paid orders): this month ' . self::usd($rev($month)) . ', last 30 days ' . self::usd($rev(now()->subDays(30)))];
        $l = DB::table('order_line_items as l')->join('orders as o', 'o.id', '=', 'l.order_id')->where('o.payment_status', 'paid')->where('o.created_at', '>=', now()->subDays(30));
        $known = (clone $l)->whereNotNull('l.unit_cost')->where('l.unit_cost', '>', 0);
        $sold = (int) (clone $known)->sum(DB::raw('l.unit_price * l.quantity'));
        $cost = (int) (clone $known)->sum(DB::raw('l.unit_cost * l.quantity'));
        $lines[] = 'Goods sold in 30 days where the cost is on record: sold for ' . self::usd($sold) . ', cost ' . self::usd($cost) . ', gross profit ' . self::usd($sold - $cost)
            . '. Lines with no cost on record: ' . (clone $l)->where(fn ($w) => $w->whereNull('l.unit_cost')->orWhere('l.unit_cost', 0))->count() . '.';
        $lines[] = 'Refunded orders in 30 days: ' . DB::table('orders')->where('status', 'refunded')->where('updated_at', '>=', now()->subDays(30))->count();
        $ai = DB::table('ai_usage_logs')->where('created_at', '>=', $month)->selectRaw('surface, ROUND(SUM(cost), 2) c')->groupBy('surface')->orderByDesc('c')->pluck('c', 'surface')->all();
        $lines[] = 'AI spend this month by feature (dollars): ' . ($ai ? self::pairs($ai) : 'nothing yet') . '. Total $' . number_format(array_sum($ai), 2) . '.';
        $owed = StoreCredit::outstanding();
        $lines[] = 'Owed to customers: store credit ' . self::usd($owed['credit']) . ' (' . $owed['holders'] . ' holders), unspent vouchers ' . self::usd(DB::table('gift_vouchers')->where('status', 'active')->sum('remaining')) . '.';
        $lines[] = 'Owed to affiliates: ' . self::usd(max(0, (int) DB::table('affiliates')->sum('total_earnings') - (int) DB::table('affiliates')->sum('paid_out'))) . '.';
        $lines[] = 'Not on record here: rent, wages, advertising spend, the bank balance, tax filings. Ask the owner for them; never assume them.';
        $lines[] = 'Prices shown to the public already include any VAT; VAT registration is required above US$25,000 turnover in 12 months. Turnover in the last 12 months: ' . self::usd(self::paid()->where('created_at', '>=', now()->subYear())->sum('total')) . '.';

        return implode("\n", $lines);
    }

    private static function market(): string
    {
        return WarRoom::brief();
    }

    private static function policy(): string
    {
        $p = ShopInfo::policy();

        return implode("\n", [
            'Returns: ' . ($p['return_window_days'] ?? 30) . ' days from a paid order.',
            'Delivery: within ' . implode(', ', array_column($p['deliver_to'] ?? [], 'name')) . ' only. ' . implode(' · ', array_map(fn ($o) => $o['label'] . ' (' . $o['fee_label'] . ')', $p['delivery_options'] ?? [])),
            'A series that does not fill is paid back as BLESSLUXE credit or a voucher, never cash or to the card.',
            'Store credit cannot be sent to another person or withdrawn; Bees (loyalty points) are earned, never bought or cashed out. Both rules are what keep the shop outside money-transmission law — never propose changing them without a lawyer.',
            'Advertising rules the shop keeps: no fake urgency or countdowns, no invented testimonials or reviews, AI-made pictures are labelled, no AI pictures of children, nothing is posted without a person approving it, no bought followers.',
            'Analytics: Google Analytics only. A Meta pixel or any ads tag would change the privacy page and must be raised with the owner first.',
        ]);
    }

    /** A count that never throws: a table this install lacks reads as nothing. */
    private static function n(string $table, ?callable $where = null): int
    {
        try {
            $q = DB::table($table);
            if ($where) $where($q);

            return (int) $q->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** From bag to paid, out of our own tables — what the shop can see without Google. */
    private static function journey(): string
    {
        $lines = [];
        foreach (['Last 7 days' => now()->subDays(7), 'Last 30 days' => now()->subDays(30)] as $label => $from) {
            $bags = (int) DB::table('cart_line_items')->where('created_at', '>=', $from)->distinct()->count('cart_id');
            $sessions = DB::table('payment_sessions')->where('created_at', '>=', $from)->where('kind', 'order');
            $started = (clone $sessions)->count();
            $by = (clone $sessions)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')->all();
            $lines[] = "{$label}: {$bags} bags had something put in them; {$started} payments were started for an order"
                . ($by ? ' (' . self::pairs($by) . ')' : '') . '; ' . self::paid()->where('created_at', '>=', $from)->count() . ' orders were paid.';
        }
        $month = now()->subDays(30);
        $via = DB::table('payment_sessions')->where('created_at', '>=', $month)->selectRaw('provider, status, count(*) c')->groupBy('provider', 'status')->get();
        if ($via->isNotEmpty()) $lines[] = 'Payments by gateway and outcome (30 days): ' . $via->map(fn ($r) => "{$r->provider} {$r->status} {$r->c}")->implode(' · ') . '.';
        $stale = (int) DB::table('cart_line_items')->where('created_at', '<', now()->subDay())->where('created_at', '>=', $month)->distinct()->count('cart_id');
        $lines[] = "Bags older than a day and still holding pieces (30 days): {$stale}. A bag belongs to a browser, not a person — the shop cannot write to whoever left it.";
        $held = self::n('pack_slots', fn ($q) => $q->where('status', 'reserved'));
        $lines[] = "Series sizes held right now but not paid: {$held}. A hold is free and lasts until the series is complete and approved; from then the holder has " . \App\Services\SeriesHolds::PAY_HOURS . ' hours to pay or the size reopens.';

        $lines[] = 'Accounts: ' . self::n('customers') . ' in all, ' . self::n('customers', fn ($q) => $q->where('created_at', '>=', $month)) . ' new in 30 days, '
            . self::n('customers', fn ($q) => $q->whereNull('email_verified_at')) . ' never confirmed their email, '
            . self::n('customers', fn ($q) => $q->where('last_login_at', '>=', $month)) . ' signed in during the last 30 days, '
            . self::n('customers', fn ($q) => $q->whereNotNull('oauth_provider')) . ' use Google sign-in.';
        $guest = self::paid()->whereNull('customer_id')->count();
        $lines[] = 'Paid orders by a guest (no account): ' . $guest . ' of ' . self::paid()->count() . '.';
        $lines[] = 'LUXE on the website (30 days): ' . self::n('ai_conversations', fn ($q) => $q->where('created_at', '>=', $month)) . ' conversations, '
            . self::n('ai_messages', fn ($q) => $q->where('created_at', '>=', $month)->where('role', 'user')) . ' messages from shoppers. WhatsApp messages in: '
            . self::n('whatsapp_messages', fn ($q) => $q->where('created_at', '>=', $month)->where('direction', 'in')) . '.';
        $lines[] = 'Wishlist saves (30 days): ' . self::n('wishlist_items', fn ($q) => $q->where('created_at', '>=', $month)) . '. Reviews written: ' . self::n('product_comments', fn ($q) => $q->where('created_at', '>=', $month)) . '.';
        $now = self::n('sessions', fn ($q) => $q->where('last_activity', '>=', now()->subMinutes(30)->timestamp));
        $phones = self::n('sessions', fn ($q) => $q->where('last_activity', '>=', now()->subMinutes(30)->timestamp)->where(fn ($w) => $w->where('user_agent', 'like', '%Mobile%')->orWhere('user_agent', 'like', '%Android%')));
        $lines[] = "Browser sessions active in the last 30 minutes: {$now} ({$phones} on a phone). This counts search engines' and social networks' robots too.";
        $lines[] = 'Not on record here: how many people VISITED, which page they left from, and how long a page took on their phone. Those are Google Analytics\' — see the analytics desk.';

        return implode("\n", $lines);
    }

    private static function analytics(): string
    {
        return \App\Services\Ga4::summary();
    }

    /** Where the shop runs and how much room it has. Facts the software can read about itself. */
    private static function tech(): string
    {
        $lines = [];
        $lines[] = 'Hosting: Laravel Cloud (managed; a push to the main branch deploys and runs migrations), the "production" environment, served at ' . parse_url((string) config('app.url'), PHP_URL_HOST) . '. Files are in a Cloudflare R2 bucket. The plan\'s size, CPU, memory, bandwidth and monthly bill are NOT on record here — they are on the Laravel Cloud dashboard; ask the owner.';
        $lines[] = 'Software: Laravel ' . app()->version() . ', PHP ' . PHP_VERSION . ', ' . DB::connection()->getDriverName() . ' database; two Vue 3 single-page apps (storefront, admin).';
        $lines[] = 'Limits on this server: a request may run ' . (((int) ini_get('max_execution_time')) ? ((int) ini_get('max_execution_time')) . ' seconds' : 'without a time limit of PHP\'s own (the host cuts a request near 40 seconds)') . ', memory ' . ini_get('memory_limit') . ', one upload ' . ini_get('upload_max_filesize') . ' (a whole form ' . ini_get('post_max_size') . ').';
        $lines[] = 'Moving parts: cache "' . config('cache.default') . '", sessions "' . config('session.driver') . '", queue "' . config('queue.default') . '" with NO queue worker in production (anything slow is done inside the request or by the page asking again), realtime "' . config('broadcasting.default') . '" (chat falls back to polling). Scheduled tasks need the Scheduler switched on in Laravel Cloud.';

        if (DB::connection()->getDriverName() === 'mysql') {
            $db = DB::connection()->getDatabaseName();
            $t = DB::select('SELECT table_name AS name, table_rows AS row_count, data_length + index_length AS bytes FROM information_schema.tables WHERE table_schema = ? ORDER BY bytes DESC', [$db]);
            $total = array_sum(array_map(fn ($x) => (int) $x->bytes, $t));
            $lines[] = 'Database: ' . count($t) . ' tables, about ' . number_format($total / 1048576, 1) . ' MB in all. Largest: '
                . implode(' · ', array_map(fn ($x) => $x->name . ' ' . number_format(((int) $x->bytes) / 1048576, 1) . ' MB (~' . number_format((int) $x->row_count) . ' rows)', array_slice($t, 0, 6))) . '. The database plan\'s storage limit is on the hosting dashboard, not here.';
        }
        $start = microtime(true);
        DB::table('settings')->limit(1)->get();
        $lines[] = 'A simple database read took ' . round((microtime(true) - $start) * 1000, 1) . ' ms just now.';

        $lines[] = 'Volume: ' . self::n('products') . ' products, ' . self::n('product_variants') . ' variants, ' . self::n('product_images') . ' product photos, ' . self::n('orders') . ' orders, ' . self::n('customers') . ' accounts, '
            . self::n('whatsapp_messages') . ' WhatsApp messages, ' . self::n('ai_usage_logs') . ' AI calls logged, ' . self::n('sessions') . ' live browser sessions.';
        $lines[] = 'Background work: ' . self::n('jobs') . ' jobs waiting (should be 0 — nothing runs them), ' . self::n('failed_jobs') . ' failed jobs on record, '
            . self::n('payment_sessions', fn ($q) => $q->where('status', 'pending')->where('created_at', '<', now()->subHour())) . ' payments still "pending" after an hour (payments:reconcile settles them).';
        $failed = self::n('whatsapp_messages', fn ($q) => $q->where('status', 'failed')->where('created_at', '>=', now()->subDays(7)));
        $lines[] = "WhatsApp messages that failed to deliver in 7 days: {$failed}.";

        $ai = DB::table('ai_usage_logs')->where('created_at', '>=', now(WarRoom::TIMEZONE)->startOfMonth()->utc())->selectRaw('surface, count(*) c, sum(cost) cost')->groupBy('surface')->orderByDesc('cost')->get();
        $lines[] = 'AI spend this month by surface: ' . ($ai->map(fn ($r) => "{$r->surface} $" . number_format((float) $r->cost, 2) . " ({$r->c} calls)")->implode(' · ') ?: 'none') . '.';
        $lines[] = 'Keys present (never their values): Google AI ' . ((new \App\Services\AI\GeminiService())->isConfigured() ? 'yes' : 'no') . ', fal.ai ' . (config('services.fal.key') ? 'yes' : 'no')
            . ', WhatsApp ' . (config('services.whatsapp.token') ? 'yes' : 'no') . ', Google Analytics tag ' . (config('services.google_tag.id') ? 'yes' : 'no') . ', Analytics reading ' . (\App\Services\Ga4::configured() ? 'yes' : 'no') . '.';
        $lines[] = 'Not on record here: uptime, error rates, page-load speed on a real phone, and visitor peaks. Laravel Cloud\'s dashboard has the first two; PageSpeed Insights and Google Analytics the others. Say what you would need measured rather than guessing.';

        return implode("\n", $lines);
    }

    /** What exists, whether shoppers can see it, and whether anyone uses it. */
    private static function features(): string
    {
        $on = fn (bool $b) => $b ? 'ON' : 'off';
        $try = function (callable $f, $default = false) {
            try { return $f(); } catch (\Throwable) { return $default; }
        };
        $links = $try(fn () => \App\Services\SiteLinks::settings(), []);
        $month = now()->subDays(30);
        $lines = [];
        $lines[] = 'In the menu: ' . self::pairs(array_map($on, array_intersect_key($links, array_flip(['series', 'hive', 'showroom', 'fitting', 'sale'])))) . '. A hidden page still opens for anyone with its address.';
        $lines[] = 'Footer pages switched on: ' . (implode(', ', array_keys(array_filter(array_diff_key($links, array_flip(['series', 'hive', 'showroom', 'fitting', 'sale']))))) ?: 'none')
            . '. Built but with NO page behind them yet (so kept off): shipping help, size guide, about, sustainability, careers, press.';
        $lines[] = 'The Hive (the community: pages, looks, fit twins, Ask, try-ons that earn Bees, challenges, lives and gifts, sellers) — menu ' . $on((bool) ($links['hive'] ?? false)) . '. '
            . self::n('hive_profiles') . ' pages, ' . self::n('hive_looks') . ' looks (' . self::n('hive_looks', fn ($q) => $q->where('created_at', '>=', $month)) . ' in 30 days), ' . self::n('hive_looks', fn ($q) => $q->whereNotNull('line_item_id')) . ' real try-ons. It is the owner\'s to launch.';
        $lines[] = 'Fitting Room (a shopper\'s photo wearing our pieces, paid from free AI credit then store credit) — menu ' . $on((bool) ($links['fitting'] ?? false)) . '. '
            . self::n('fittings') . ' fittings ever, ' . self::n('fittings', fn ($q) => $q->where('created_at', '>=', $month)) . ' in 30 days, ' . self::n('fitting_videos') . ' videos. Free AI credit ' . $on((bool) $try(fn () => \App\Services\AiCredit::settings()['enabled'])) . '.';
        $lines[] = 'Store credit and gift vouchers: ' . $on((bool) $try(fn () => StoreCredit::settings()['enabled'])) . ' (' . self::n('gift_vouchers') . ' vouchers ever). It cannot be transferred or cashed out — that is the law\'s line, not a missing feature.';
        $lines[] = 'Bees (loyalty points), ratings, hearts and reviews: built. ' . self::n('product_comments') . ' reviews, ' . self::n('wishlist_items') . ' wishlist saves.';
        $lines[] = 'Series (group buys) with a group chat, share-to-WhatsApp message and automatic credit when one does not fill: built and ON. Group-chat posts in 30 days: ' . self::n('pack_campaign_posts', fn ($q) => $q->where('created_at', '>=', $month)) . '.';
        $lines[] = 'Telegram channel (each open series is one post, edited by itself as sizes are held and paid; the button leads to the series page): ' . (config('services.telegram.bot_token') && config('services.telegram.channel') ? 'connected' : 'not connected') . '. Series posted there: ' . self::n('telegram_posts', fn ($q) => $q->whereIn('state', ['posted', 'closed'])) . '. Its subscriber count is not on record.';
        $lines[] = 'LUXE (the AI assistant): website chat and voice, WhatsApp, Messenger. Alerts she has taken: ' . self::n('luxe_alerts', fn ($q) => $q->where('active', true)) . ' active.';
        $lines[] = 'Affiliates: shops with their own design, profit share. Their own pieces: ' . $on((bool) $try(fn () => \App\Services\AffiliateOwn::settings()['enabled'])) . '.';
        $lines[] = 'Marketing agents (drafts a person approves): ' . $on((bool) $try(fn () => \App\Services\Agents\Agents::settings()['enabled'])) . '.';
        $gates = $try(fn () => array_keys(array_filter(\App\Services\Payments\Payments::settings()['gateways'] ?? [], fn ($g) => ! empty($g['enabled']))), []);
        $lines[] = 'Payment gateways switched on: ' . (implode(', ', $gates) ?: 'none') . '. Delivery: within ' . implode(', ', (array) config('shipping.deliver_to', ['ZW'])) . ' only.';
        $lines[] = 'Checkout: guests can buy; a bag of series sizes asks for contact details only; no promo codes exist. Also built: order tracking by code, returns (30 days), Google sign-in, an installable Hive app, breadcrumbs, quick-add sizes on cards.';
        $lines[] = 'NOT built: a size guide page, shipping help page, About page, saved cards, bag reminders by email (a bag has no owner), a customer mobile app, search suggestions, product comparison, back-in-stock on the product page (only through LUXE), Instagram DMs, bulk WhatsApp sends, multiple currencies or languages.';
        $lines[] = 'House rules for any idea: square corners; works from a 320px phone; data-light (nothing autoplays); no fake urgency, invented reviews or dark patterns; no AI pictures of children; store credit and Bees never transferable or withdrawable. An idea that needs a developer is a proposal for the owner to commission — you do not change the software.';

        return implode("\n", $lines);
    }

    private static function pairs(array $map): string
    {
        return implode(', ', array_map(fn ($k, $v) => "{$k} {$v}", array_keys($map), $map));
    }
}
