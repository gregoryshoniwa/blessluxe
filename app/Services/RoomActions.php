<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\Product;
use App\Services\Payments\Payments;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a War Room member may ASK to have done, and how it is done once a person says yes.
 *
 * It lives outside app/Services/WarRoom on purpose (as Sourcing does): the room's own code
 * still cannot reach the shop — a test greps it. A member's tool call only ever writes a
 * row in `war_room_actions`; THIS class is the one place that row becomes a change, and
 * only from `run()`, which the owner's Approve button calls.
 *
 * Every action has two halves:
 *   check()  — when the member asks: read the live records, refuse what cannot be done,
 *              and write the title and the before → after the owner will read. Written
 *              by code from the records, never by the model.
 *   run()    — when the owner approves: check AGAIN (the shop may have changed since), then do it.
 *
 * WHAT IS NOT HERE, AND MUST NOT BE ADDED WITHOUT THE OWNER: anything that moves money
 * (refunds, payouts, store credit, Bees, vouchers), anything that writes to a customer
 * (WhatsApp, email, Messenger), anything that posts in public (the Publisher, TikTok,
 * YouTube — those keep their own approval screens), a price, and an order's state.
 * `RoomAgentsTest` pins the list of actions so adding one is noticed.
 */
class RoomActions
{
    /** Menu links whose pages do not exist: switching one ON would put a dead link in the footer. */
    private const NO_PAGE = ['shipping', 'sizing', 'about'];

    /** The house rules every word a member wants on the site is held to. */
    private const NEVER_SAY = [
        '/\bfree\s+(shipping|delivery)\b/i'                         => 'The shop never says shipping or delivery is free.',
        '/\b(money|cash)\s+back\b|\brefund(ed)?\s+to\s+(your\s+)?card\b/i' => 'A series that doesn\'t fill comes back as BLESSLUXE credit or a voucher — never "money back".',
        '/\b(only\s+\d+\s+left|selling\s+fast|hurry|last\s+chance|ends\s+tonight)\b/i' => 'No urgency the records don\'t prove.',
        '/\bblits\b/i'                                              => 'The loyalty points are called Bees.',
    ];

    public const ACTIONS = ['set_hero_slide', 'update_product', 'save_faq', 'submit_whatsapp_template', 'set_menu_link', 'check_pending_payments', 'draft_series_from_telegram', 'watch_telegram_channel', 'request_tool'];

    // ─── Asking ────────────────────────────────────────────────────────────

    /**
     * Can this be done, and what exactly would change?
     *
     * @return array{ok: bool, error?: string, title?: string, summary?: string, args?: array}
     */
    public static function check(string $tool, array $a): array
    {
        return match ($tool) {
            'set_hero_slide'           => self::checkHero($a),
            'update_product'           => self::checkProduct($a),
            'save_faq'                 => self::checkFaq($a),
            'submit_whatsapp_template' => self::checkTemplate($a),
            'set_menu_link'            => self::checkMenu($a),
            'draft_series_from_telegram' => self::checkTelegramDraft($a),
            'watch_telegram_channel'   => self::checkWatch($a),
            'request_tool'             => self::checkRequest($a),
            'check_pending_payments'   => ['ok' => true, 'title' => 'Ask the gateways about every pending payment', 'args' => [],
                'summary' => "Runs the payment check now (the same button as on Payments): each gateway is asked about payments still pending.\nA payment that was really paid becomes its order; one nobody finished in 24 hours is closed and gives back the Bees, credit or voucher it was holding. No money is moved."],
            default                    => ['ok' => false, 'error' => 'That is not something that can be done from the room.'],
        };
    }

    private static function words(string ...$texts): ?string
    {
        foreach ($texts as $t) {
            foreach (self::NEVER_SAY as $pattern => $why) {
                if (preg_match($pattern, $t)) return $why;
            }
        }

        return null;
    }

    private static function text($v, int $max): string
    {
        return Str::limit(trim(preg_replace('/[ \t]+/', ' ', strip_tags((string) $v))), $max, '');
    }

    private static function checkHero(array $a): array
    {
        $brief = self::text($a['picture_brief'] ?? '', 900);
        $pic = DB::table('site_pictures')->where('id', (string) ($a['picture_id'] ?? ''))->first();
        if (! $pic && $brief === '') return ['ok' => false, 'error' => 'Give either picture_id (a wide 16:9 picture already in the library — look_up what=pictures) or picture_brief (a description of a new picture to make).'];
        if ($pic && $pic->shape !== '16:9') return ['ok' => false, 'error' => 'That picture is ' . $pic->shape . '; a home banner needs a wide 16:9 picture.'];
        if (! $pic && preg_match('/\b(child|children|kid|kids|baby|toddler|girl|boy|teen)\b/i', $brief)) return ['ok' => false, 'error' => 'We never make pictures of children. For a children\'s banner describe the clothes on their own.'];
        $args = [
            'picture_id'   => $pic->id ?? null,
            'picture_brief' => $pic ? '' : $brief,
            'heading'      => self::text($a['heading'] ?? '', 80),
            'subheading'   => self::text($a['subheading'] ?? '', 160),
            'button_label' => self::text($a['button_label'] ?? '', 30),
            'button_link'  => trim((string) ($a['button_link'] ?? '')),
            'text_align'   => in_array($a['text_align'] ?? '', ['left', 'center', 'right'], true) ? $a['text_align'] : 'left',
            '_image'       => $pic->url ?? null,
        ];
        if ($args['heading'] === '') return ['ok' => false, 'error' => 'A banner needs a heading.'];
        if ($args['button_link'] !== '' && ! preg_match('~^/[\w\-/?=&%.]*$~', $args['button_link'])) return ['ok' => false, 'error' => 'The button must lead to a page of the shop, written as a path like /shop/series.'];
        if ($args['button_label'] === '') $args['button_link'] = '';
        if ($why = self::words($args['heading'], $args['subheading'], $args['button_label'])) return ['ok' => false, 'error' => $why];

        $now = Announcement::where('position', 'hero')->where('is_active', true)->orderBy('sort_order')->limit(4)->pluck('heading')->map(fn ($h) => '“' . ($h ?: 'no heading') . '”')->implode(', ');

        return ['ok' => true, 'args' => $args, 'title' => 'New first slide on the home page: “' . $args['heading'] . '”',
            'summary' => "Adds a slide at the FRONT of the home page's banner. The slides there now stay, after it" . ($now ? " ($now)" : '') . ".\n"
                . 'Heading: ' . $args['heading'] . "\n" . ($args['subheading'] ? 'Line under it: ' . $args['subheading'] . "\n" : '')
                . ($args['button_label'] ? 'Button: ' . $args['button_label'] . ' → ' . $args['button_link'] . "\n" : 'No button.' . "\n")
                . 'Words sit on the ' . $args['text_align'] . '. '
                . ($pic ? 'The picture is an AI mood picture already in the library.'
                    : "A NEW picture is made when you approve (about $" . number_format(SitePictures::estimate(), 2) . "), from this description:\n  " . $brief . "\nBecause nobody has seen that picture yet, the slide is saved SWITCHED OFF — look at it under Content → Hero and switch it on.")];
    }

    private static function checkProduct(array $a): array
    {
        $p = Product::withoutGlobalScopes()->where('handle', (string) ($a['handle'] ?? ''))->first();
        if (! $p) return ['ok' => false, 'error' => 'No piece has that handle. Use look_up what=products to find it.'];
        if ($p->owner_affiliate_id) return ['ok' => false, 'error' => 'That piece belongs to an affiliate; it is theirs to change.'];
        $args = ['handle' => $p->handle];
        $lines = [];
        foreach (['title' => 150, 'subtitle' => 200, 'description' => 4000] as $field => $max) {
            if (! isset($a[$field]) || trim((string) $a[$field]) === '') continue;
            $new = self::text($a[$field], $max);
            if ($new === trim(strip_tags((string) $p->$field))) continue;
            $args[$field] = $new;
            $lines[] = ucfirst($field) . ":\n  now: " . Str::limit(trim(strip_tags((string) $p->$field)) ?: '(empty)', 300) . "\n  new: " . Str::limit($new, 600);
        }
        if (isset($a['status']) && in_array($a['status'], ['published', 'draft'], true) && $a['status'] !== $p->status) {
            $args['status'] = $a['status'];
            $lines[] = $a['status'] === 'draft' ? 'Taken OFF sale (hidden from the shop; nothing is deleted).' : 'Put ON sale (shown in the shop).';
        }
        if (! $lines) return ['ok' => false, 'error' => 'Nothing would change — say what the new title, subtitle, description or status should be. A price is not changed from the room.'];
        if ($why = self::words($args['title'] ?? '', $args['subtitle'] ?? '', $args['description'] ?? '')) return ['ok' => false, 'error' => $why];

        return ['ok' => true, 'args' => $args, 'title' => 'Change “' . $p->title . '”', 'summary' => implode("\n", $lines) . "\nIts price, sizes, photos and stock are not touched."];
    }

    private static function checkFaq(array $a): array
    {
        $args = ['question' => self::text($a['question'] ?? '', 255), 'answer' => self::text($a['answer'] ?? '', 3000), 'category' => self::text($a['category'] ?? '', 64)];
        if ($args['question'] === '' || $args['answer'] === '') return ['ok' => false, 'error' => 'An FAQ needs a question and an answer.'];
        if ($why = self::words($args['question'], $args['answer'])) return ['ok' => false, 'error' => $why];
        $old = ! empty($a['id']) ? DB::table('faqs')->where('id', (string) $a['id'])->first() : null;
        if (! empty($a['id']) && ! $old) return ['ok' => false, 'error' => 'No FAQ has that id. Use look_up what=faqs.'];
        if ($old) $args['id'] = $old->id;

        return ['ok' => true, 'args' => $args, 'title' => ($old ? 'Change the FAQ' : 'New FAQ') . ': “' . $args['question'] . '”',
            'summary' => ($old ? "Now:\n  Q: {$old->question}\n  A: " . Str::limit((string) $old->answer, 500) . "\nNew:\n" : '')
                . "  Q: {$args['question']}\n  A: {$args['answer']}" . ($args['category'] ? "\nUnder: {$args['category']}" : '')
                . "\nIt is shown on the shop's FAQ page at once. An answer states a rule of the shop — check it is the rule."];
    }

    private static function checkTemplate(array $a): array
    {
        $args = [
            'name'     => Str::lower(trim((string) ($a['name'] ?? ''))),
            'category' => in_array(strtoupper((string) ($a['category'] ?? '')), ['MARKETING', 'UTILITY'], true) ? strtoupper($a['category']) : 'MARKETING',
            'body'     => trim((string) ($a['body'] ?? '')),
            'footer'   => self::text($a['footer'] ?? '', 60),
            'examples' => array_values(array_map(fn ($e) => self::text($e, 80), (array) ($a['examples'] ?? []))),
        ];
        if (! preg_match('/^[a-z][a-z0-9_]{2,59}$/', $args['name'])) return ['ok' => false, 'error' => 'A template name is lower-case letters, digits and underscores, like new_arrivals_december.'];
        if (mb_strlen($args['body']) < 10 || mb_strlen($args['body']) > 1024) return ['ok' => false, 'error' => 'The message must be between 10 and 1,024 characters.'];
        preg_match_all('/\{\{(\d+)\}\}/', $args['body'], $m);
        $blanks = array_values(array_unique(array_map('intval', $m[1])));
        sort($blanks);
        if ($blanks !== ($blanks ? range(1, count($blanks)) : [])) return ['ok' => false, 'error' => 'Blanks must be numbered {{1}}, {{2}}… in order, with none skipped.'];
        if (count($blanks) !== count($args['examples'])) return ['ok' => false, 'error' => 'Give one example for each blank: ' . count($blanks) . ' blank(s), ' . count($args['examples']) . ' example(s).'];
        if ($why = self::words($args['body'], $args['footer'])) return ['ok' => false, 'error' => $why];
        if (! WhatsApp::configured()) return ['ok' => false, 'error' => 'WhatsApp is not connected on this server.'];

        return ['ok' => true, 'args' => $args, 'title' => 'Send the WhatsApp template “' . $args['name'] . '” to Meta for review',
            'summary' => 'Kind: ' . ucfirst(strtolower($args['category'])) . " · English\n\n" . $args['body'] . ($args['footer'] ? "\n\n— " . $args['footer'] : '')
                . ($args['examples'] ? "\n\nExamples for the blanks: " . implode(' · ', $args['examples']) : '')
                . "\n\nNothing is sent to any customer. Meta reviews it (usually within a day); once approved it can be sent from the WhatsApp inbox, and each delivery outside a 24-hour chat is billed by Meta."];
    }

    private static function checkMenu(array $a): array
    {
        $key = (string) ($a['key'] ?? '');
        if (! isset(SiteLinks::ALL[$key])) return ['ok' => false, 'error' => 'There is no menu link called that. The links are: ' . implode(', ', array_keys(SiteLinks::ALL)) . '.'];
        $show = filter_var($a['show'] ?? null, FILTER_VALIDATE_BOOLEAN);
        if ($show && in_array($key, self::NO_PAGE, true)) return ['ok' => false, 'error' => 'That page has not been built — the link would open "page not found". Ask for the page first (request_tool).'];
        if (SiteLinks::shows($key) === $show) return ['ok' => false, 'error' => 'It is already ' . ($show ? 'shown' : 'hidden') . '.'];
        [$label, $path, $where] = SiteLinks::ALL[$key];

        return ['ok' => true, 'args' => ['key' => $key, 'show' => $show], 'title' => ($show ? 'Show' : 'Hide') . ' “' . $label . '” in the ' . ($where === 'header' ? 'menu' : 'footer'),
            'summary' => "The link to {$path} is " . ($show ? 'added to' : 'taken out of') . ' the ' . ($where === 'header' ? 'header menu' : 'footer') . ' for every shopper. The page itself still opens for anyone with its address either way.'];
    }

    private static function checkTelegramDraft(array $a): array
    {
        $post = TelegramChannels::post((string) ($a['post'] ?? ''));
        if (! $post) return ['ok' => false, 'error' => 'That post could not be read. Give it as channel/number, exactly as read_telegram_channel lists it.'];
        if (! $post['photos']) return ['ok' => false, 'error' => 'That post has no photo — a series cannot be listed without one.'];
        if (DB::table('products')->where('metadata', 'like', '%"telegram_post":"' . str_replace('/', ':', $post['ref']) . '"%')->exists()) return ['ok' => false, 'error' => 'A piece was already drafted from that post.'];

        return ['ok' => true, 'args' => ['post' => $post['ref'], '_image' => $post['photos'][0]], 'title' => 'Draft a series from @' . Str::before($post['ref'], '/') . ' (post ' . $post['id'] . ', ' . count($post['photos']) . ' photo' . (count($post['photos']) === 1 ? '' : 's') . ')',
            'summary' => "The post says:\n  " . (Str::limit(str_replace("\n", "\n  ", $post['text']), 500) ?: '(no words, only pictures)')
                . "\n\nOn approval its photos are copied, the post is read by AI (the Quick form's own reader — under a cent) and a DRAFT is saved with the shop's usual markup."
                . "\nNothing goes on sale: the draft waits in Quick process → Series, where you check the price, sizes and photos (and cover any supplier logo) before you publish it."];
    }

    private static function checkWatch(array $a): array
    {
        $name = TelegramChannels::name((string) ($a['channel'] ?? ''));
        if (! $name) return ['ok' => false, 'error' => 'That is not a Telegram channel name. Give it as @name or its t.me link.'];
        $stop = ! filter_var($a['watch'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $watched = isset(TelegramChannels::watched()[$name]);
        if ($stop !== $watched) return ['ok' => false, 'error' => $stop ? 'That channel is not being watched.' : 'That channel is already watched.'];
        if (! $stop) {
            $r = TelegramChannels::posts($name, 1);
            if (! $r['ok']) return ['ok' => false, 'error' => $r['error']];
        }

        return ['ok' => true, 'args' => ['channel' => $name, 'watch' => ! $stop], 'title' => ($stop ? 'Stop watching' : 'Watch') . ' the Telegram channel @' . $name,
            'summary' => $stop ? 'The morning sitting no longer looks at this channel.'
                : "Every morning sitting looks at this public channel (“" . ($r['title'] ?? $name) . "”) and, for each NEW post with photos, asks you whether to draft a series from it — up to four a day per channel. Nothing is drafted or listed without your yes; posts already there are not raised."];
    }

    private static function checkRequest(array $a): array
    {
        $name = Str::limit(Str::snake(trim(preg_replace('/[^A-Za-z0-9_ ]/', '', (string) ($a['name'] ?? '')))), 50, '');
        $why = self::text($a['why'] ?? '', 600);
        if ($name === '' || $why === '') return ['ok' => false, 'error' => 'Say what the tool is called and why you need it.'];
        $exists = isset(\App\Services\WarRoom\Tools::TOOLS[$name]);

        return ['ok' => true, 'args' => ['name' => $name, 'why' => $why, 'staff_id' => (string) ($a['staff_id'] ?? '')],
            'title' => $exists ? 'Give me the tool “' . \App\Services\WarRoom\Tools::TOOLS[$name]['label'] . '”' : 'A new tool is wanted: “' . Str::headline($name) . '”',
            'summary' => "Why: {$why}\n\n" . ($exists
                ? 'This tool exists; approving gives it to this member. What it does: ' . \App\Services\WarRoom\Tools::TOOLS[$name]['does']
                : 'This tool has NOT been built — approving only notes that you want it. It needs a developer; the request stays listed under Approvals → Tools wanted.')];
    }

    // ─── Doing (only ever from the owner's Approve) ────────────────────────

    /**
     * Carry out one approved action, once. The row is claimed first, so two presses — or two
     * people — cannot run it twice; and it is checked again against the shop as it is NOW.
     *
     * @return array{ok: bool, result: string}
     */
    public static function run(string $actionId, ?string $by): array
    {
        $claimed = DB::table('war_room_actions')->where('id', $actionId)->where('status', 'pending')
            ->update(['status' => 'running', 'decided_by' => $by, 'decided_at' => now(), 'updated_at' => now()]);
        if (! $claimed) return ['ok' => false, 'result' => 'That was already decided.'];
        $action = DB::table('war_room_actions')->where('id', $actionId)->first();
        $args = (array) json_decode((string) $action->args, true);

        try {
            if (! in_array($action->tool, self::ACTIONS, true)) throw new \RuntimeException('That is not something that can be done from the room.');
            $again = self::check($action->tool, $args);
            if (! $again['ok']) throw new \RuntimeException('It can no longer be done as it was written: ' . $again['error']);
            $result = self::do($action->tool, $again['args'] ?? $args);
            $ok = true;
        } catch (\Throwable $e) {
            $ok = false;
            $result = Str::limit($e->getMessage(), 600);
        }
        DB::table('war_room_actions')->where('id', $actionId)->update(['status' => $ok ? 'done' : 'failed', 'result' => $result, 'updated_at' => now()]);

        return ['ok' => $ok, 'result' => $result];
    }

    private static function do(string $tool, array $a): string
    {
        switch ($tool) {
            case 'set_hero_slide':
                $made = empty($a['_image']);
                if ($made) $a['_image'] = SitePictures::make($a['picture_brief'], '16:9', 'War Room')['url'];
                $first = (int) Announcement::where('position', 'hero')->min('sort_order');
                Announcement::create([
                    'id' => 'ann_' . Str::random(16), 'position' => 'hero', 'media_type' => 'image', 'media_url' => $a['_image'],
                    'heading' => $a['heading'], 'subheading' => $a['subheading'] ?: null,
                    'cta_label' => $a['button_label'] ?: null, 'cta_href' => $a['button_link'] ?: null,
                    'text_align' => $a['text_align'], 'sort_order' => $first - 1, 'is_active' => ! $made,
                ]);

                return $made ? 'The picture was made and the slide is saved, switched OFF. Look at it at Content → Hero and switch it on if it is right.'
                    : 'The slide is on the home page now, first in the banner. Change or remove it at Content → Hero.';

            case 'update_product':
                $p = Product::withoutGlobalScopes()->where('handle', $a['handle'])->firstOrFail();
                $p->update(array_intersect_key($a, array_flip(['title', 'subtitle', 'description', 'status'])));
                MetaCatalog::forget();

                return '“' . $p->title . '” was changed.';

            case 'save_faq':
                $row = ['question' => $a['question'], 'answer' => $a['answer'], 'category' => $a['category'] ?: null, 'updated_at' => now()];
                if (! empty($a['id'])) {
                    DB::table('faqs')->where('id', $a['id'])->update($row);

                    return 'The FAQ was changed.';
                }
                DB::table('faqs')->insert($row + ['id' => 'faq_' . Str::random(16), 'sort_order' => (int) DB::table('faqs')->max('sort_order') + 1, 'is_active' => true, 'created_at' => now()]);

                return 'The FAQ is on the page.';

            case 'submit_whatsapp_template':
                $r = WhatsApp::createTemplate($a['name'], $a['category'], 'en', $a['body'], $a['footer'], $a['examples']);
                if (! $r['ok']) throw new \RuntimeException('Meta refused it: ' . $r['error']);

                return 'Sent to Meta for review (status: ' . strtolower($r['status']) . '). It appears under WhatsApp → Templates.';

            case 'set_menu_link':
                SiteLinks::setConfig([$a['key'] => $a['show']]);

                return 'The link is ' . ($a['show'] ? 'shown' : 'hidden') . ' now.';

            case 'draft_series_from_telegram':
                return self::draftFromTelegram($a['post']);

            case 'watch_telegram_channel':
                if (! $a['watch']) {
                    TelegramChannels::unwatch($a['channel']);

                    return '@' . $a['channel'] . ' is no longer watched.';
                }
                if ($err = TelegramChannels::watch($a['channel'])) throw new \RuntimeException($err);

                return '@' . $a['channel'] . ' is watched from now: new posts with photos are raised at the morning sitting.';

            case 'request_tool':
                if (! isset(\App\Services\WarRoom\Tools::TOOLS[$a['name']])) return 'Noted as wanted. It needs building — tell your developer.';
                $m = DB::table('war_room_staff')->where('id', $a['staff_id'])->first();
                if (! $m) throw new \RuntimeException('That member is no longer on the roster.');
                $notes = (array) json_decode((string) $m->notes, true);
                $notes['tools'] = array_values(array_unique(array_merge((array) ($notes['tools'] ?? []), [$a['name']])));
                DB::table('war_room_staff')->where('id', $m->id)->update(['notes' => json_encode($notes), 'updated_at' => now()]);

                return $m->name . ' now has “' . \App\Services\WarRoom\Tools::TOOLS[$a['name']]['label'] . '”.';

            case 'check_pending_payments':
                $r = Payments::reconcile();

                return "Asked about {$r['checked']} pending payment(s): {$r['settled']} settled" . (! empty($r['recovered']) ? ", {$r['recovered']} found paid after we had closed them" : '') . ($r['left'] ? ", {$r['left']} still to check — run it again" : '') . '.';
        }

        throw new \RuntimeException('That is not something that can be done from the room.');
    }

    /**
     * A supplier's Telegram post → a DRAFT series. The post's photos are copied (through the
     * SSRF-guarded fetcher — the addresses come from someone else's page), the Quick form's
     * reader reads the first three, and `QuickSeries::create` saves it with publish = false.
     */
    private static function draftFromTelegram(string $ref): string
    {
        $post = TelegramChannels::post($ref);
        if (! $post || ! $post['photos']) throw new \RuntimeException('The post is no longer there, or has no photo.');
        $files = [];
        $temp = [];
        $images = [];
        try {
            foreach (array_slice($post['photos'], 0, 6) as $url) {
                try {
                    $kept = RemoteImage::import($url, 'telegram/in');
                } catch (\Throwable $e) {
                    continue;
                }
                $bytes = Media::get($kept);
                Media::delete($kept);
                if (! $bytes) continue;
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'image/jpeg';
                $path = tempnam(sys_get_temp_dir(), 'tg');
                file_put_contents($path, $bytes);
                $temp[] = $path;
                $files[] = new \Illuminate\Http\UploadedFile($path, 'telegram.' . (['image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? 'jpg'), $mime, null, true);
                if (count($images) < 3) $images[] = ['base64' => base64_encode($bytes), 'mime' => $mime];
            }
            if (! $files) throw new \RuntimeException('None of the post\'s photos could be copied.');

            // The reader is shown the pictures; the caption rides along as a picture cannot — so it is read too.
            $read = QuickSeries::read($images);
            if ($post['text'] !== '' && ($read['cost'] === null || ! $read['size_runs'])) {
                $more = self::readCaption($post['text']);
                $read['cost'] ??= $more['cost'];
                if (! $read['size_runs']) $read['size_runs'] = QuickSeries::cleanRuns($more['size_runs'], 1);
                $read['single_price'] ??= $more['single_price'];
            }
            $runs = QuickSeries::cleanRuns($read['size_runs']);
            if ($read['title'] === '' || ! $read['cost'] || ! $runs) {
                throw new \RuntimeException('The post could not be read well enough to draft it (' . implode(', ', array_filter([$read['title'] === '' ? 'no name' : null, ! $read['cost'] ? 'no price' : null, ! $runs ? 'no size run' : null])) . '). Screenshot it into Quick process → Series instead.');
            }
            $defaults = QuickSeries::settings();
            $channel = Str::before($post['ref'], '/');
            $r = QuickSeries::create([
                'title' => $read['title'], 'description' => $read['description'], 'cost' => $read['cost'], 'margin' => $defaults['margin'], 'fixed' => $defaults['fixed'],
                'weight' => $read['weight'], 'ship_rate' => $defaults['ship_rate'], 'single_price' => $read['single_price'], 'single_too' => false,
                'reference' => $read['reference'], 'ai_cost' => $read['ai_cost'], 'origin' => $read['origin'],
                'supplier' => ['id' => $read['supplier']['id'], 'name' => $read['supplier']['name'] ?: '@' . $channel, 'phone' => $read['supplier']['phone'], 'link' => 'https://t.me/' . $channel],
                'size_runs' => $runs, 'catalogue_ids' => $read['catalogue_ids'], 'publish' => false,
            ], $files);
            $p = Product::withoutGlobalScopes()->find($r['product_id']);
            $p?->update(['metadata' => array_merge((array) $p->metadata, ['telegram_post' => str_replace('/', ':', $post['ref'])])]);

            return 'Draft saved: “' . $read['title'] . '”, cost $' . number_format($read['cost'], 2) . ' → price $' . number_format($r['price'] / 100, 2) . ', sizes ' . implode(' · ', array_map(fn ($run) => $run[0] . '–' . end($run), $runs))
                . '. NOT on sale. Check it and publish at /admin/quick?edit=' . $r['product_id'] . ($read['note'] ? ' — the reader was unsure: ' . $read['note'] : '');
        } finally {
            foreach ($temp as $t) @unlink($t);
        }
    }

    /** The post's words, for what the pictures did not show: the run price and the sizes. Words only, a fraction of a cent. */
    private static function readCaption(string $text): array
    {
        try {
            AI\GeminiService::$usageContext = ['surface' => QuickSeries::surface()];
            $raw = app(AI\GeminiService::class)->generateText(
                'You read a clothing wholesaler\'s Telegram caption. "Seri"/"series price" = the price PER PIECE for the whole size run (the cost). "One piece"/"tek" = the single price. List each size run as a list of sizes. Reply with JSON only: {"cost": number|null, "single_price": number|null, "size_runs": [[string]]}',
                $text, ['json_mode' => true, 'temperature' => 0.1, 'max_output_tokens' => 400]);
            $d = json_decode(preg_replace('~^```(?:json)?|```$~m', '', trim($raw)), true) ?: [];
        } catch (\Throwable $e) {
            $d = [];
        } finally {
            AI\GeminiService::$usageContext = [];
        }

        return ['cost' => is_numeric($d['cost'] ?? null) ? round((float) $d['cost'], 2) : null, 'single_price' => is_numeric($d['single_price'] ?? null) ? round((float) $d['single_price'], 2) : null, 'size_runs' => (array) ($d['size_runs'] ?? [])];
    }

    // ─── Reads that belong to other services (the room's own code may not name them) ──

    /** WhatsApp templates and their review status — names and words only. */
    public static function whatsappTemplates(): array
    {
        $r = WhatsApp::templates();
        if (! ($r['ok'] ?? false)) return ['error' => $r['error'] ?? 'WhatsApp is not connected.'];

        return ['templates' => array_map(fn ($t) => ['name' => $t['name'], 'status' => $t['status'] ?? null, 'category' => $t['category'] ?? null, 'body' => Str::limit((string) ($t['body'] ?? ''), 300)], array_slice($r['templates'], 0, 30))];
    }
}
