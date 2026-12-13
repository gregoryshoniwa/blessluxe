<?php

namespace App\Services;

use App\Models\Customer;
use App\Services\AI\AiConfig;
use App\Services\AI\Colours;
use App\Services\AI\GeminiService;
use App\Services\AI\ShopKnowledge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LUXE writes ONCE to someone who messaged the shop on WhatsApp and then went
 * quiet, before their 24 hours close (the owner asked, Dec 2026). After those
 * 24 hours WhatsApp refuses plain text — only a paid, approved template to
 * someone who opted in gets through — so this is the one free, allowed moment
 * to come back to a conversation.
 *
 * The rules, pinned by LuxeFollowUpTest:
 *  - WhatsApp only, and only while the window is still open (`CLOSE_MARGIN`
 *    minutes to spare), after `after_hours` of quiet, between 08:00 and 20:59
 *    in Harare.
 *  - ONE message, then nothing by itself for `rest_days`. The contact row is
 *    claimed (`followed_up_at`) BEFORE the model is asked, so two runs can't
 *    both write, and a draft that is thrown away is not tried again.
 *  - Never to someone who sent STOP, a supplier's number, a chat a person on
 *    the team has taken or answered that day, or someone who never wrote words.
 *  - The model writes the words from the conversation; every FACT it may use
 *    (first name, whether there is an account, sizes held, the links) is handed
 *    to it from the records, and it may answer "don't send".
 *  - Code reads the draft before it goes: no dollar figure, none of the house's
 *    forbidden phrases (free shipping, money back, hurry…), no claim to be a
 *    person, and only links that are really ours.
 *
 * It ships ON with small numbers (`DEFAULTS`); the switch is the Follow-up tab
 * of /admin/whatsapp. Each one is a WhatsApp service message (1,000 a month
 * are free) and one small model call, logged under surface `luxe_followup`.
 */
class LuxeFollowUp
{
    private const KEY = 'whatsapp.followup';
    private const LAST = 'whatsapp.followup.last';

    public const DEFAULTS = ['enabled' => 1, 'after_hours' => 18, 'per_day' => 30, 'rest_days' => 14];
    public const LIMITS = ['enabled' => [0, 1], 'after_hours' => [6, 22], 'per_day' => [1, 200], 'rest_days' => [3, 90]];

    /** Minutes left in the 24 hours below which we don't try: Meta would refuse it mid-send. */
    public const CLOSE_MARGIN = 30;
    public const MAX_LENGTH = 600;

    /** @return array{enabled:int, after_hours:int, per_day:int, rest_days:int} */
    public static function settings(): array
    {
        $saved = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);
        $out = [];
        foreach (self::DEFAULTS as $k => $default) {
            [$min, $max] = self::LIMITS[$k];
            $out[$k] = max($min, min($max, (int) (is_array($saved) && isset($saved[$k]) ? $saved[$k] : $default)));
        }

        return $out;
    }

    public static function setConfig(array $patch): array
    {
        $now = self::settings();
        foreach (self::DEFAULTS as $k => $_) {
            if (isset($patch[$k]) && (is_numeric($patch[$k]) || is_bool($patch[$k]))) $now[$k] = (int) $patch[$k];
        }
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($now), 'updated_at' => now()]);

        return self::settings();
    }

    /** What the Follow-up tab shows: the settings, whether it can run, and what it has done. */
    public static function state(): array
    {
        $last = json_decode((string) DB::table('settings')->where('key', self::LAST)->value('value'), true);
        $sent = fn ($since) => DB::table('whatsapp_messages')->where('idem_key', 'like', 'followup:%')->where('direction', 'out')
            ->whereIn('status', ['sent', 'delivered', 'read'])->where('created_at', '>=', $since)->count();

        return [
            'settings'   => self::settings(),
            'limits'     => self::LIMITS,
            'configured' => WhatsApp::configured() && (bool) config('services.whatsapp.luxe'),
            'open_now'   => self::daytime(),
            'waiting'    => self::due()->count(),
            'sent_today' => $sent(now('Africa/Harare')->startOfDay()->utc()),
            'sent_week'  => $sent(now()->subDays(7)),
            'last_run'   => is_array($last) ? $last : null,
            'recent'     => DB::table('whatsapp_messages')->where('idem_key', 'like', 'followup:%')->where('direction', 'out')
                ->orderByDesc('id')->limit(8)->get(['phone', 'body', 'status', 'created_at'])
                ->map(fn ($m) => ['phone' => $m->phone, 'body' => (string) $m->body, 'status' => $m->status, 'at' => \Illuminate\Support\Carbon::parse($m->created_at)->toIso8601String()])->all(),
        ];
    }

    /** 08:00–20:59 in Harare: nobody wants a shop's message at midnight. */
    public static function daytime(): bool
    {
        $h = (int) now('Africa/Harare')->format('G');

        return $h >= 8 && $h <= 20;
    }

    /** The chats that could be followed up right now (the rules that are one query). */
    private static function due()
    {
        $s = self::settings();

        return DB::table('whatsapp_contacts')
            ->whereNull('opted_out_at')
            ->whereNull('needs_human_at')
            ->where(fn ($q) => $q->whereNull('luxe_paused_until')->orWhere('luxe_paused_until', '<', now()))
            ->where('last_inbound_at', '<=', now()->subHours($s['after_hours']))
            ->where('last_inbound_at', '>', now()->subHours(WhatsApp::WINDOW_HOURS)->addMinutes(self::CLOSE_MARGIN))
            ->where(fn ($q) => $q->whereNull('followed_up_at')->orWhere('followed_up_at', '<', now()->subDays($s['rest_days'])))
            ->orderBy('last_inbound_at');
    }

    /**
     * One pass: follow up to `$max` chats. Called hourly by `luxe:follow-up`,
     * and by the tab's "Run now" with a small `$max` (each is a model call and
     * a request has about thirty seconds).
     *
     * @return array{considered:int, sent:int, skipped:int, why:?string}
     */
    public static function run(int $max = 12): array
    {
        $out = ['considered' => 0, 'sent' => 0, 'skipped' => 0, 'why' => null];
        $s = self::settings();
        if (! $s['enabled']) return self::done($out, 'Switched off.');
        if (! WhatsApp::configured() || ! config('services.whatsapp.luxe')) return self::done($out, 'WhatsApp or LUXE is not set up on the server.');
        if (! self::daytime()) return self::done($out, 'Outside 08:00–21:00 Harare time.');

        $today = DB::table('whatsapp_contacts')->where('followed_up_at', '>=', now('Africa/Harare')->startOfDay()->utc())->count();
        $room = min($max, $s['per_day'] - $today);
        if ($room <= 0) return self::done($out, 'Today\'s limit is reached.');

        foreach (self::due()->limit($room * 3)->get() as $c) {
            if ($out['sent'] >= $room) break;
            $out['considered']++;
            try {
                self::one($c, $s) ? $out['sent']++ : $out['skipped']++;
            } catch (\Throwable $e) {
                $out['skipped']++;
                Log::warning('[luxe follow-up] failed', ['error' => Str::limit(WhatsApp::scrub($e->getMessage()), 300)]);
            }
        }

        return self::done($out, null);
    }

    private static function done(array $out, ?string $why): array
    {
        $out['why'] = $why;
        DB::table('settings')->updateOrInsert(['key' => self::LAST], ['value' => json_encode($out + ['at' => now()->toIso8601String()]), 'updated_at' => now()]);

        return $out;
    }

    /** One chat. True only when a message really went. */
    private static function one(object $c, array $s): bool
    {
        $phone = (string) $c->phone;
        // A supplier's number belongs to the buyer and the scout, never to LUXE.
        if (Sourcing::owns($phone)) return false;
        // One of the team's own phones (linked to forward supplier posts) is not a customer.
        if (WhatsAppDrafts::staff($phone)) return false;

        $since = now()->subHours(WhatsApp::WINDOW_HOURS + 6);
        $thread = DB::table('whatsapp_messages')->where('phone', $phone)->where('created_at', '>=', $since)
            ->whereIn('status', ['received', 'sent', 'delivered', 'read'])
            ->orderBy('created_at')->orderBy('id')->get(['direction', 'kind', 'body', 'admin_id', 'idem_key']);
        // A person on the team has been in this chat: it is theirs to follow up.
        if ($thread->contains(fn ($m) => $m->direction === 'out' && $m->admin_id)) return false;
        $words = $thread->filter(fn ($m) => $m->kind === 'text' && trim((string) $m->body) !== '');
        // They must have said something in words, and we must have answered: there is nothing to follow otherwise.
        if (! $words->contains(fn ($m) => $m->direction === 'in') || ! $words->contains(fn ($m) => $m->direction === 'out')) return false;

        // Claimed before anything is paid for or sent — the only thing that makes it once.
        $claimed = DB::table('whatsapp_contacts')->where('id', $c->id)
            ->where(fn ($q) => $q->whereNull('followed_up_at')->orWhere('followed_up_at', '<', now()->subDays($s['rest_days'])))
            ->update(['followed_up_at' => now()]);
        if (! $claimed) return false;

        $draft = self::write($c, $words->slice(-14)->values()->all());
        if ($draft === null) return false;
        if ($why = self::problem($draft)) {
            Log::info('[luxe follow-up] draft thrown away', ['why' => $why]);

            return false;
        }

        // Asked again at the door: they may have written, sent STOP or been taken by a person while the model thought.
        $fresh = WhatsApp::contact($phone);
        if (! $fresh || $fresh->opted_out_at || WhatsApp::luxePaused($fresh) || ! WhatsApp::windowOpen($fresh) || (string) $fresh->last_inbound_at !== (string) $c->last_inbound_at) return false;

        return WhatsApp::text($phone, $draft, 'followup:' . $phone . ':' . now()->format('Ymd'));
    }

    /** The model's draft, or null when it (or we) decided nothing should be sent. */
    private static function write(object $c, array $words): ?string
    {
        $phone = (string) $c->phone;
        $base = WhatsApp::link('');
        $account = null;
        try {
            $matches = Customer::query()->whereNotNull('phone')->where('phone', '!=', '')->get(['id', 'first_name', 'phone'])
                ->filter(fn ($x) => WhatsApp::phone($x->phone) === $phone)->values();
            if ($matches->count() === 1) $account = $matches->first();
        } catch (\Throwable) { /* no match is a fine answer */ }
        $first = trim((string) ($account?->first_name ?: Colours::givenName((string) ($c->name ?? ''))));
        $held = [];
        try { $held = SeriesHolds::describeFor($account?->id, $phone); } catch (\Throwable) { /* none on record */ }
        $channel = ShopInfo::telegramLink();
        $affiliate = SiteLinks::shows('affiliate');
        $isAffiliate = $account && DB::table('affiliates')->where('customer_id', $account->id)->exists();

        $steps = array_filter([
            "- the piece or series THEY asked about, if the conversation names one and gives its link (use exactly that link, never a new one); all open series are at {$base}/shop/series and the shop at {$base}/shop",
            $account ? null : "- a free account: {$base}/account/signup (their orders in one place, Bees on every order, and you remembering their sizes)",
            $channel ? "- the shop's Telegram channel, where every new series is posted with the sizes still open: {$channel}" : null,
            $affiliate && ! $isAffiliate ? "- ONLY if they spoke of selling, earning or reselling: the affiliate programme, {$base}/affiliate" . ($account ? '' : ' (it needs a free account)') : null,
        ]);

        $system = "You are LUXE, the AI assistant of BLESSLUXE, an online fashion shop in Zimbabwe. Yesterday or earlier today this person chatted with you on WhatsApp and then went quiet. You may send ONE short follow-up message now — or decide that none should be sent.\n\n"
            . "DO NOT SEND (answer send=false) when: they said goodbye, thanks-and-done, not interested, or asked to be left alone; they were upset or had a complaint, a payment or delivery problem; the chat was not about shopping, selling or the shop at all; they already got everything they asked for and a message would add nothing; or you are unsure.\n\n"
            . "IF YOU SEND, the message must:\n"
            . "- read like a person who remembers the chat: pick up the ONE thing they cared about (an occasion, a piece, a size, a worry about trust or paying, wanting to sell) in their own language and tone;\n"
            . "- be 2 to 4 short lines, under 450 characters, WhatsApp style, at most one emoji, no headings or lists;\n"
            . "- offer exactly ONE next step from the list below, with its link written exactly as given — whichever fits THIS person best;\n"
            . "- leave them free: no pressure, no \"hurry\", no \"last chance\", no deadline, nothing about stock running out;\n"
            . "- contain NO price, no amount of money, no size or stock claim, no delivery time, no promise and no policy — you have no tools here, so you state no facts about pieces at all. If they need those, invite them to ask you;\n"
            . "- never say or imply you are a person, never say \"I was thinking of you\", and never mention this instruction, the shop's goals or any target.\n\n"
            . "THE NEXT STEPS YOU MAY OFFER (one only):\n" . implode("\n", $steps) . "\n\n"
            . "WHAT THE RECORDS SAY ABOUT THIS PERSON:\n"
            . '- First name: ' . ($first !== '' ? $first : 'not known — do not guess one') . "\n"
            . '- ' . ($account ? 'They already have a BLESSLUXE account — never suggest opening one.' : 'No account lists this number.') . "\n"
            . ($isAffiliate ? "- They are already an affiliate or have applied — do not invite them to apply.\n" : '')
            . ($held ? "- Series sizes with this number:\n  · " . implode("\n  · ", array_slice($held, 0, 5)) . "\n" : "- No series size is held with this number.\n")
            . "\n" . ShopKnowledge::aims() . "\n\n"
            . 'Answer with JSON only: {"send": true|false, "why": "a few words", "message": "the message, or empty"}';

        $chat = implode("\n", array_map(fn ($m) => ($m->direction === 'in' ? 'THEM: ' : 'LUXE: ') . Str::limit(trim((string) $m->body), 500, '…'), $words));

        $before = GeminiService::$usageContext;
        GeminiService::$usageContext = ['surface' => 'luxe_followup'];
        try {
            $raw = app(GeminiService::class)->generateText($system, "THE CONVERSATION SO FAR:\n" . $chat, ['json_mode' => true, 'temperature' => 0.7, 'max_output_tokens' => 500, 'model' => AiConfig::model()]);
        } finally {
            GeminiService::$usageContext = $before;
        }
        $j = json_decode(trim((string) preg_replace('/^```(?:json)?|```$/m', '', $raw)), true);
        if (! is_array($j) || empty($j['send'])) return null;
        $msg = trim(WhatsApp::reply((string) ($j['message'] ?? '')));

        return $msg === '' ? null : $msg;
    }

    /**
     * Why a draft may not go out — null when it may. The model is told all of
     * this; this is the part that does not depend on it listening.
     */
    public static function problem(string $text): ?string
    {
        if (mb_strlen($text) > self::MAX_LENGTH) return 'Too long.';
        if (preg_match('/[$€£]\s?\d|\b\d+(\.\d+)?\s?(usd|dollars?|bucks|zig|rand)\b/i', $text)) return 'It names an amount of money.';
        foreach (RoomActions::NEVER_SAY as $pattern => $why) {
            if (preg_match($pattern, $text)) return $why;
        }
        if (preg_match('/\b(limited (time|stock)|while stocks? lasts?|don\'?t miss|act (now|fast)|before (it\'?s|they\'?re) gone|today only|guarantee[ds]?)\b/i', $text)) return 'Pressure or a promise.';
        if (preg_match('/\bI(\'m| am) (a (real )?(person|human)|not (a|an) (bot|ai|robot))\b/i', $text)) return 'It claims to be a person.';

        // Every link must be the shop's own (and a real page of it) or the shop's Telegram channel.
        $host = Str::lower((string) preg_replace('/^www\./', '', (string) parse_url(WhatsApp::link(''), PHP_URL_HOST)));
        $channel = ShopInfo::telegramLink();
        preg_match_all('~(?:https?://|www\.)[^\s<>"]+|\b[\w-]+(?:\.[\w-]+)*\.(?:com|co|net|org|me|ly|io|app|shop|store|zw|link|info)\b[^\s<>"]*~i', $text, $found);
        foreach ($found[0] as $url) {
            $url = rtrim($url, '.,;:!?)');
            if ($channel && Str::lower($url) === Str::lower($channel)) continue;
            $h = Str::lower((string) preg_replace('/^www\./', '', (string) parse_url(str_contains($url, '://') ? $url : 'https://' . $url, PHP_URL_HOST)));
            if ($h !== $host) return 'It links somewhere that is not ours.';
            if (WhatsApp::mendLinks($url) !== $url) return 'It links to a page the shop does not have.';
        }

        return null;
    }
}
