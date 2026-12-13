<?php

namespace App\Services\WarRoom;

use App\Services\RoomActions;
use App\Services\SiteLinks;
use App\Services\TelegramChannels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * What a member of the War Room can DO while answering the owner.
 *
 * Three kinds, and the difference is the whole design:
 *
 *   read    — looks something up (the web, the shop's records, a channel). Free to use: nothing changes.
 *   note    — writes in the member's OWN notebook. Nothing in the shop changes.
 *   action  — would change the shop. Calling one does NOT change anything: it writes a row in
 *             `war_room_actions` for the owner, rings the bell, and waits. App\Services\RoomActions
 *             decides whether it can be asked for at all, writes what the owner reads, and is the
 *             only thing that carries it out — from the Approve button.
 *
 * This file may read anything, but like the rest of the room it never reaches the shop's
 * writers (a test greps the folder), and a read NEVER returns a customer's name, phone,
 * email or address — a member is an AI model at Google; what it is shown leaves the building.
 *
 * `for` is who holds a tool: '*' (everyone), or departments / roster keys. The owner can
 * give any member any tool by approving that member's `request_tool`.
 */
class Tools
{
    public const TOOLS = [
        // ── reading ──
        'web_search' => [
            'label' => 'Search the web', 'kind' => 'read', 'for' => '*',
            'does' => 'Looks things up on Google: best practice, what competitors do, trends, how a platform\'s rules work.',
            'description' => 'Search Google and get a short report with sources. Use it BEFORE giving advice that depends on what works today (ad formats, UGC scripts, hooks, WhatsApp marketing rules, prices abroad). Ask one focused question per call.',
            'params' => ['query' => ['string', 'What to find out, as a full question.', true]],
        ],
        'read_desk' => [
            'label' => 'Read a desk', 'kind' => 'read', 'for' => '*',
            'does' => 'Reads any of the shop\'s fifteen desks of live figures (sales, orders, series, finance, technology…), not only their own.',
            'description' => 'Read one desk of the shop\'s live figures. Desks: sales, orders, delivery, support, catalogue, series, marketing, affiliates, finance, market, policy, journey, analytics, tech, features.',
            'params' => ['desk' => ['string', 'The desk to read.', true]],
        ],
        'look_up' => [
            'label' => 'Look up the shop\'s records', 'kind' => 'read', 'for' => '*',
            'does' => 'Searches pieces, series, orders, payments, reviews, FAQs, banners, pictures, menu links, post drafts and WhatsApp templates. Never shown a customer\'s name, phone, email or address.',
            'description' => 'Query the shop\'s database (read-only). what = products | series | orders | payments | reviews | faqs | banners | pictures | menu | drafts | whatsapp_templates | telegram. `search` filters by words (a title, a handle, an order number, a payment reference). `status` filters where the record has one. Customer names, phones, emails and addresses are never returned — do not ask for them.',
            'params' => [
                'what' => ['string', 'Which records.', true],
                'search' => ['string', 'Words to match (optional).', false],
                'status' => ['string', 'A status to filter by (optional), e.g. pending, paid, published, draft, open.', false],
                'days' => ['integer', 'Only the last N days (optional).', false],
                'limit' => ['integer', 'How many rows, at most 25 (default 10).', false],
            ],
        ],
        'social_posts' => [
            'label' => 'Read our social posts', 'kind' => 'read', 'for' => ['marketing', 'creative', 'pr', 'executive'],
            'does' => 'Reads the Facebook Page\'s and Instagram account\'s latest posts with their likes, comments and shares, using the shop\'s own Meta connection.',
            'description' => 'The shop\'s latest Facebook and Instagram posts with likes, comments and shares, read from Meta. Use it to see what has worked before proposing the next post.',
            'params' => [],
        ],
        'read_telegram_channel' => [
            'label' => 'Read a Telegram channel', 'kind' => 'read', 'for' => ['sourcing', 'executive', 'merch'],
            'does' => 'Reads the newest posts of a PUBLIC Telegram channel (a supplier\'s): the words and how many photos. A private channel cannot be read.',
            'description' => 'Read the newest posts of a public Telegram channel. Each post has a `ref` (channel/number) to pass to draft_series_from_telegram. Private channels and groups cannot be read.',
            'params' => ['channel' => ['string', 'The channel, as @name or its t.me link.', true]],
        ],

        'find_communities' => [
            'label' => 'Find where buyers and sellers gather', 'kind' => 'read', 'for' => ['marketing', 'sales', 'pr', 'executive'],
            'does' => 'Searches the web for PUBLIC groups, channels and pages where people in Zimbabwe buy and resell clothes in series, and for sellers who publish their own business contact. Places and businesses only — never the members of a group.',
            'description' => 'Search the web for PUBLIC places where people buy or resell clothing in series / group buys / bulk from Turkey, China or South Africa (Facebook groups and pages, Telegram channels, publicly posted WhatsApp group or channel links, Instagram shops), and for SELLERS and runners who publish a business contact. Returns each with the link it was read on. It does not and cannot list who is IN a group — never ask for members, admins\' personal numbers or private individuals. Follow it with save_outreach_lead for the few worth a conversation.',
            'params' => ['query' => ['string', 'What to look for, e.g. "Facebook groups Zimbabwe ladies clothing series orders from Turkey" or a named group or cargo company.', true]],
        ],
        'our_case' => [
            'label' => 'Read why buying here is safer', 'kind' => 'read', 'for' => '*',
            'does' => 'Reads, from the shop\'s own rules, how buying a series at BLESSLUXE differs from buying in a chat group — the facts a comparison may use, and what it may not claim.',
            'description' => 'The shop\'s own facts for comparing BLESSLUXE with buying in a WhatsApp or Telegram group: who is paid, when, what each buyer can see, what happens when a run falls through. Read it BEFORE writing any comparison, advert, script or opening line about safety or price. It also says what must never be claimed.',
            'params' => [],
        ],

        // ── their own notebook ──
        'save_lesson' => [
            'label' => 'Write in their notebook', 'kind' => 'note', 'for' => '*',
            'does' => 'Keeps one thing they learned — what you liked, what you turned down, a practice worth repeating — and reads it back before every answer.',
            'description' => 'Save ONE durable lesson to your own notebook (you will be shown it in every future conversation): what the owner prefers, a best practice you found and verified, a mistake not to repeat. One sentence, specific. Not for facts that change (figures, today\'s stock).',
            'params' => ['lesson' => ['string', 'The lesson, in one or two sentences.', true]],
        ],
        'save_outreach_lead' => [
            'label' => 'Keep a place to start a conversation', 'kind' => 'note', 'for' => ['marketing', 'sales', 'pr', 'executive'],
            'does' => 'Writes one public group, channel, page or seller on the Outreach list with an opening line. It sends nothing: you open it and write from your own phone.',
            'description' => 'Keep ONE public place or seller for the owner, with the first message a person could send there. kind = group | channel | page | seller. `link` is the public https page you read it on. `contact` only for a page or seller, and only the BUSINESS contact they publish themselves — never a group member, an admin\'s personal number or a private person. `opener` is a first message of one or two sentences that says it is BLESSLUXE writing, shows you read what THEY do, and ends with a genuine question — no link, no price, no offer, nothing about other sellers. It is a conversation, not an advert. Nothing is sent by this.',
            'params' => [
                'kind' => ['string', 'group | channel | page | seller.', true],
                'name' => ['string', 'Its name as written there.', true],
                'platform' => ['string', 'Facebook, Telegram, WhatsApp, Instagram, TikTok or a website.', true],
                'link' => ['string', 'The public https link.', true],
                'about' => ['string', 'What it is and who is there, one or two sentences, with any size it states.', true],
                'opener' => ['string', 'The first message a person could send.', true],
                'contact' => ['string', 'A page\'s or seller\'s own published business number or email (optional).', false],
            ],
        ],
        'request_tool' => [
            'label' => 'Ask for a tool', 'kind' => 'note', 'for' => '*',
            'does' => 'Asks you for a tool they do not have. An existing tool is theirs once you approve; one that does not exist is listed as wanted, for a developer.',
            'description' => 'Ask the owner for a tool you do not have and needed for this task. `name` is an existing tool\'s name if one fits, otherwise a short snake_case name for the new ability. Say exactly what you would do with it.',
            'params' => ['name' => ['string', 'The tool\'s name.', true], 'why' => ['string', 'What you needed it for, in one or two sentences.', true]],
        ],

        // ── changes: each becomes a request the owner approves ──
        'set_hero_slide' => [
            'label' => 'Change the home banner', 'kind' => 'action', 'for' => ['marketing', 'creative', 'executive', 'it'],
            'does' => 'Puts a new first slide on the home page\'s banner: heading, a line, a button, and a wide picture from the library — or a new one made from their description.',
            'description' => 'Ask the owner to add a new FIRST slide to the home page banner. Give picture_id (a 16:9 picture from look_up what=pictures) OR picture_brief (50–80 words describing ONE new photograph: no words in it, adults only, never a child). The button link is a path inside the shop, e.g. /shop/series.',
            'params' => [
                'heading' => ['string', 'The big line, at most 8 words.', true],
                'subheading' => ['string', 'One line under it (optional).', false],
                'button_label' => ['string', 'The button\'s words (optional).', false],
                'button_link' => ['string', 'Where the button leads — a path like /shop/series.', false],
                'text_align' => ['string', 'left | center | right — where the words sit. Default left.', false],
                'picture_id' => ['string', 'A 16:9 library picture\'s id.', false],
                'picture_brief' => ['string', 'Or: a description of a new picture to make.', false],
                'reason' => ['string', 'Why this is worth doing, one sentence with the fact behind it.', true],
            ],
        ],
        'update_product' => [
            'label' => 'Rewrite or hide a piece', 'kind' => 'action', 'for' => ['marketing', 'creative', 'sales', 'sourcing', 'executive'],
            'does' => 'Changes a piece\'s title, subtitle or description, or takes it off sale / puts it back. Never its price, sizes, photos or stock.',
            'description' => 'Ask the owner to change one piece: its title, subtitle, description, and/or status (published | draft). Find the handle with look_up what=products. Prices, sizes, photos and stock cannot be changed here.',
            'params' => [
                'handle' => ['string', 'The piece\'s handle.', true],
                'title' => ['string', 'New title (optional).', false],
                'subtitle' => ['string', 'New subtitle (optional).', false],
                'description' => ['string', 'New description (optional).', false],
                'status' => ['string', 'published | draft (optional).', false],
                'reason' => ['string', 'Why, one sentence with the fact behind it.', true],
            ],
        ],
        'save_faq' => [
            'label' => 'Add or change an FAQ', 'kind' => 'action', 'for' => ['sales', 'pr', 'operations', 'finance', 'it', 'executive'],
            'does' => 'Adds a question and answer to the shop\'s FAQ page, or rewrites one.',
            'description' => 'Ask the owner to add an FAQ, or change one (give its id from look_up what=faqs). An answer states a rule of the shop: take it from the policy desk, never invent one.',
            'params' => [
                'question' => ['string', 'The question, as a shopper asks it.', true],
                'answer' => ['string', 'The answer, plain and exact.', true],
                'category' => ['string', 'The group it sits under (optional).', false],
                'id' => ['string', 'An existing FAQ\'s id, to change it (optional).', false],
                'reason' => ['string', 'Why, one sentence.', true],
            ],
        ],
        'submit_whatsapp_template' => [
            'label' => 'Send a WhatsApp template for review', 'kind' => 'action', 'for' => ['marketing', 'sales', 'pr', 'executive'],
            'does' => 'Writes a WhatsApp message template and sends it to Meta for review. It messages nobody — a person sends it later from the inbox.',
            'description' => 'Ask the owner to submit a WhatsApp message template to Meta. Body up to 1,024 characters with numbered blanks {{1}}, {{2}}… and one example per blank. It does not send anything to customers. Check look_up what=whatsapp_templates first so you do not duplicate one.',
            'params' => [
                'name' => ['string', 'lower_case_with_underscores.', true],
                'category' => ['string', 'MARKETING | UTILITY.', true],
                'body' => ['string', 'The message.', true],
                'examples' => ['array', 'One example value per blank, in order.', false],
                'footer' => ['string', 'A short footer (optional), e.g. Reply STOP to opt out.', false],
                'reason' => ['string', 'What it is for, one sentence.', true],
            ],
        ],
        'set_menu_link' => [
            'label' => 'Show or hide a menu link', 'kind' => 'action', 'for' => ['it', 'executive'],
            'does' => 'Switches a link in the header or footer on or off (the Hive, the Fitting Room, Sale…). It never blocks the page itself.',
            'description' => 'Ask the owner to show or hide one header/footer link. Keys are listed by look_up what=menu.',
            'params' => ['key' => ['string', 'The link\'s key.', true], 'show' => ['boolean', 'true to show, false to hide.', true], 'reason' => ['string', 'Why, one sentence.', true]],
        ],
        'check_pending_payments' => [
            'label' => 'Settle pending payments', 'kind' => 'action', 'for' => ['it', 'finance', 'operations', 'executive'],
            'does' => 'Runs the payment check: asks each gateway about payments still pending, completes the ones really paid and closes the abandoned ones. Moves no money.',
            'description' => 'Ask the owner to run the pending-payment check now (the gateways are asked about every payment still pending). Use it when look_up what=payments shows payments stuck pending. A BUG in the payment code cannot be fixed from the room — describe it exactly for a developer instead.',
            'params' => ['reason' => ['string', 'What you saw that makes it worth running.', true]],
        ],
        'draft_series_from_telegram' => [
            'label' => 'Draft a series from a Telegram post', 'kind' => 'action', 'for' => ['sourcing', 'executive', 'merch'],
            'does' => 'Turns a supplier\'s Telegram post into a DRAFT series (photos copied, read by AI, the usual markup). It is never published — you check and publish it in Quick process.',
            'description' => 'Ask the owner to draft a series from one Telegram post (its `ref` from read_telegram_channel). The draft is not on sale until the owner publishes it.',
            'params' => ['post' => ['string', 'The post\'s ref: channel/number.', true], 'reason' => ['string', 'Why this piece, one sentence.', true]],
        ],
        'watch_telegram_channel' => [
            'label' => 'Watch a Telegram channel', 'kind' => 'action', 'for' => ['sourcing', 'executive', 'merch'],
            'does' => 'Adds a public channel to the ones the morning sitting checks; each new post with photos is then put to you as a possible draft series.',
            'description' => 'Ask the owner to start (or stop) watching a public Telegram channel at the morning sitting.',
            'params' => ['channel' => ['string', '@name or t.me link.', true], 'watch' => ['boolean', 'true to watch, false to stop.', true], 'reason' => ['string', 'Why this channel, one sentence.', true]],
        ],
    ];

    public const MAX_LESSONS = 30;
    public const MAX_PENDING = 12;

    /** What `look_up` can read. */
    public const RECORDS = ['products', 'series', 'orders', 'payments', 'reviews', 'faqs', 'banners', 'pictures', 'menu', 'drafts', 'whatsapp_templates', 'telegram'];

    /** What this turn's tool calls cost on top of the conversation itself (a web search is its own paid call). */
    public static float $spent = 0.0;

    // ─── Who holds what ────────────────────────────────────────────────────

    public static function notes(object $m): array
    {
        $n = json_decode((string) ($m->notes ?? ''), true);

        return ['lessons' => array_values((array) ($n['lessons'] ?? [])), 'tools' => array_values((array) ($n['tools'] ?? []))];
    }

    /** @return list<string> the names of the tools this member holds */
    public static function namesFor(object $m): array
    {
        $granted = self::notes($m)['tools'];

        return array_values(array_filter(array_keys(self::TOOLS), function ($name) use ($m, $granted) {
            $for = self::TOOLS[$name]['for'];

            return $for === '*' || in_array($m->department, $for, true) || ($m->key && in_array($m->key, $for, true)) || in_array($name, $granted, true);
        }));
    }

    /** The member's tools as the page lists them. */
    public static function listFor(object $m): array
    {
        $granted = self::notes($m)['tools'];

        return array_map(fn ($n) => ['name' => $n, 'label' => self::TOOLS[$n]['label'], 'does' => self::TOOLS[$n]['does'], 'kind' => self::TOOLS[$n]['kind'], 'granted' => in_array($n, $granted, true)], self::namesFor($m));
    }

    /** The member's tools as the model is told them. */
    public static function defsFor(object $m): array
    {
        return array_map(function ($n) {
            $props = [];
            $required = [];
            foreach (self::TOOLS[$n]['params'] as $key => [$type, $what, $must]) {
                $props[$key] = ['type' => $type, 'description' => $what] + ($type === 'array' ? ['items' => ['type' => 'string']] : []);
                if ($must) $required[] = $key;
            }

            return ['name' => $n, 'description' => self::TOOLS[$n]['description'], 'parameters' => ['properties' => $props ?: new \stdClass(), 'required' => $required]];
        }, self::namesFor($m));
    }

    // ─── Using one ─────────────────────────────────────────────────────────

    /**
     * Run one tool call for a member. Never throws: a tool that fails answers with why,
     * so the member can say so or try another way.
     *
     * @param  list<string>  $raised  filled with the ids of actions put to the owner
     */
    public static function run(object $m, string $name, array $a, array &$raised = []): array
    {
        if (! in_array($name, self::namesFor($m), true)) {
            return ['error' => isset(self::TOOLS[$name]) ? 'You do not hold that tool. Ask for it with request_tool.' : 'There is no such tool. If you need it, ask with request_tool.'];
        }
        try {
            if (self::TOOLS[$name]['kind'] === 'action' || $name === 'request_tool') return self::raise($m, $name, $a, $raised);

            return match ($name) {
                'web_search'            => self::search($m, (string) ($a['query'] ?? '')),
                'read_desk'             => isset(Desk::DESKS[$a['desk'] ?? '']) ? ['facts' => Desk::facts([$a['desk']])] : ['error' => 'No such desk. Desks: ' . implode(', ', array_keys(Desk::DESKS)) . '.'],
                'look_up'               => self::lookUp($a),
                'social_posts'          => self::socialPosts(),
                'read_telegram_channel' => self::telegram((string) ($a['channel'] ?? '')),
                'save_lesson'           => self::learn($m, (string) ($a['lesson'] ?? '')),
                'find_communities'      => self::communities($m, (string) ($a['query'] ?? '')),
                'our_case'              => ['facts' => \App\Services\AI\ShopKnowledge::versusGroupChats()],
                'save_outreach_lead'    => Outreach::save($m, $a),
            };
        } catch (\App\Services\Agents\OutOfBudget $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return ['error' => 'That could not be read just now.'];
        }
    }

    /** An action is never done here: it is checked, written down for the owner, and waits. */
    private static function raise(object $m, string $tool, array $a, array &$raised): array
    {
        $reason = Str::limit(trim(strip_tags((string) ($a['reason'] ?? $a['why'] ?? ''))), 590, '');
        unset($a['reason']);
        if ($tool === 'request_tool') $a['staff_id'] = $m->id;
        $c = RoomActions::check($tool, $a);
        if (! $c['ok']) return ['raised' => false, 'error' => $c['error']];

        $same = DB::table('war_room_actions')->where('staff_id', $m->id)->where('tool', $tool)->where('status', 'pending')->where('title', $c['title'])->first();
        if ($same) return ['raised' => true, 'note' => 'This is already waiting for the owner\'s approval. Do not ask again.'];
        if (DB::table('war_room_actions')->where('staff_id', $m->id)->where('status', 'pending')->count() >= self::MAX_PENDING) {
            return ['raised' => false, 'error' => 'You already have ' . self::MAX_PENDING . ' things waiting for the owner. Ask them to decide those first.'];
        }
        $id = (string) Str::ulid();
        DB::table('war_room_actions')->insert([
            'id' => $id, 'staff_id' => $m->id, 'tool' => $tool, 'args' => json_encode($c['args'] ?? []), 'title' => Str::limit($c['title'], 195, ''),
            'summary' => $c['summary'] ?? null, 'reason' => $reason ?: null, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $raised[] = $id;

        return ['raised' => true, 'note' => 'NOT DONE YET. It is now waiting for the owner under Approvals: "' . $c['title'] . '". Tell the owner it is waiting for their approval — never say it has been done.'];
    }

    private static function search(object $m, string $query): array
    {
        $query = Str::limit(trim($query), 400, '');
        if ($query === '') return ['error' => 'Say what to search for.'];
        [$text, $cost] = WarRoom::ask($m, 'You are a researcher. Search Google and report what you FOUND, in under 220 words: concrete practices, numbers and examples, each with the name of the site it came from. Say plainly when sources disagree or are about another country. No advice of your own.', $query, ['search' => true, 'temperature' => 0.3, 'max_output_tokens' => 1200]);
        self::$spent += $cost;

        return ['found' => trim($text) ?: 'Nothing useful came back.'];
    }

    /** Public places and sellers, as the web shows them. Places and businesses — never who is in a group. */
    private static function communities(object $m, string $query): array
    {
        $query = Str::limit(trim($query), 300, '');
        if ($query === '') return ['error' => 'Say what to look for.'];
        [$text, $cost] = WarRoom::ask($m, 'You are a researcher for an online clothing shop in Zimbabwe. Search Google and list up to 8 PUBLIC places or businesses that match: Facebook groups and pages, Telegram channels, WhatsApp group or channel links that are posted publicly, Instagram or TikTok shops, cargo and runner businesses. For each give: its name; the platform; the exact public link you found it on; what it is and who uses it; a member or follower count ONLY if the page states one; and, for a BUSINESS only, the business phone or email it publishes itself. '
            . 'Never list private individuals, group members, or an admin\'s personal number that is not published as the business contact. Say plainly what you could not open or verify — many groups are private and cannot be read from outside. Report only what the pages say; no guesses, no advice.',
            $query, ['search' => true, 'temperature' => 0.2, 'max_output_tokens' => 1400]);
        self::$spent += $cost;

        return ['found' => trim($text) ?: 'Nothing useful came back.',
            'rules' => 'These are PLACES and BUSINESSES. Nobody can be messaged from the room. Keep the few worth a conversation with save_outreach_lead; the owner writes there in person. Contacts found on the web can be wrong — say so.'];
    }

    private static function learn(object $m, string $lesson): array
    {
        $lesson = Str::limit(trim(strip_tags($lesson)), 300, '');
        if (mb_strlen($lesson) < 12) return ['error' => 'A lesson is a full sentence.'];
        $notes = self::notes($m);
        foreach ($notes['lessons'] as $l) {
            if (Str::lower($l['t'] ?? '') === Str::lower($lesson)) return ['saved' => true];
        }
        $notes['lessons'][] = ['t' => $lesson, 'at' => now(WarRoom::TIMEZONE)->toDateString()];
        $notes['lessons'] = array_slice($notes['lessons'], -self::MAX_LESSONS);
        DB::table('war_room_staff')->where('id', $m->id)->update(['notes' => json_encode($notes), 'updated_at' => now()]);
        $m->notes = json_encode($notes);

        return ['saved' => true];
    }

    private static function telegram(string $channel): array
    {
        $r = TelegramChannels::posts($channel, 8);
        if (! $r['ok']) return ['error' => $r['error']];

        return ['channel' => $r['title'], 'watched' => isset(TelegramChannels::watched()[(string) TelegramChannels::name($channel)]),
            'posts' => array_map(fn ($p) => ['ref' => $p['ref'], 'posted' => $p['at'], 'photos' => count($p['photos']), 'video' => $p['video'], 'text' => Str::limit($p['text'], 500)], $r['posts'])];
    }

    /** The Page's and the Instagram account's latest posts and how each did. Counts only — never who reacted. */
    private static function socialPosts(): array
    {
        $c = config('services.meta_social');
        if (empty($c['token']) || empty($c['page_id'])) return ['error' => 'The Facebook Page is not connected on this server, so posts cannot be read.'];

        return Cache::remember('war-room:social-posts', now()->addMinutes(30), function () use ($c) {
            $base = "https://graph.facebook.com/{$c['graph_version']}";
            $out = ['facebook' => [], 'instagram' => []];
            try {
                $fb = Http::timeout(8)->get("{$base}/{$c['page_id']}/posts", ['fields' => 'message,created_time,permalink_url,shares,likes.summary(true).limit(0),comments.summary(true).limit(0)', 'limit' => 8, 'access_token' => $c['token']]);
                foreach ((array) $fb->json('data') as $p) {
                    $out['facebook'][] = ['posted' => $p['created_time'] ?? null, 'text' => Str::limit((string) ($p['message'] ?? ''), 220), 'likes' => (int) data_get($p, 'likes.summary.total_count'), 'comments' => (int) data_get($p, 'comments.summary.total_count'), 'shares' => (int) data_get($p, 'shares.count'), 'link' => $p['permalink_url'] ?? null];
                }
                if (! $fb->successful()) $out['facebook_note'] = 'Facebook would not list the posts: ' . Str::limit((string) $fb->json('error.message'), 160);
                $ig = Http::timeout(8)->get("{$base}/{$c['page_id']}", ['fields' => 'instagram_business_account{media.limit(8){caption,like_count,comments_count,media_type,permalink,timestamp}}', 'access_token' => $c['token']]);
                foreach ((array) $ig->json('instagram_business_account.media.data') as $p) {
                    $out['instagram'][] = ['posted' => $p['timestamp'] ?? null, 'kind' => $p['media_type'] ?? null, 'text' => Str::limit((string) ($p['caption'] ?? ''), 220), 'likes' => (int) ($p['like_count'] ?? 0), 'comments' => (int) ($p['comments_count'] ?? 0), 'link' => $p['permalink'] ?? null];
                }
            } catch (\Throwable $e) {
                $out['note'] = 'Meta could not be reached just now.';
            }
            $out['not_on_record'] = 'Reach, views and advert results are not read here — ask the owner for those.';

            return $out;
        });
    }

    // ─── The shop's records, without anybody's personal details ───────────

    private static function usd($cents): string
    {
        return '$' . number_format(((float) $cents) / 100, 2);
    }

    private static function lookUp(array $a): array
    {
        $what = (string) ($a['what'] ?? '');
        if (! in_array($what, self::RECORDS, true)) return ['error' => 'what must be one of: ' . implode(', ', self::RECORDS) . '.'];
        $q = Str::limit(trim((string) ($a['search'] ?? '')), 80, '');
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
        $status = preg_replace('/[^a-z_]/', '', Str::lower((string) ($a['status'] ?? '')));
        $days = max(0, min(365, (int) ($a['days'] ?? 0)));
        $limit = max(1, min(25, (int) ($a['limit'] ?? 10)));
        $since = fn ($query, string $col = 'created_at') => $days ? $query->where($col, '>=', now()->subDays($days)) : $query;

        switch ($what) {
            case 'products':
                $price = DB::table('variant_prices as vp')->join('product_variants as pv', 'pv.id', '=', 'vp.variant_id')->whereColumn('pv.product_id', 'products.id')->where('vp.currency_code', 'usd')->selectRaw('MIN(vp.amount)');
                $rows = $since(DB::table('products')->whereNull('owner_affiliate_id'))
                    ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('title', 'like', $like)->orWhere('handle', 'like', $like)))
                    ->when($status !== '', fn ($w) => $w->where('status', $status))
                    ->select('handle', 'title', 'subtitle', 'description', 'status', 'sourcing', 'purchases_count', 'rating_count', 'rating_sum', 'likes_count', 'metadata', 'created_at')->selectSub($price, 'min_price')
                    ->orderByDesc('created_at')->limit($limit)->get();

                return ['products' => $rows->map(fn ($p) => [
                    'handle' => $p->handle, 'title' => $p->title, 'subtitle' => $p->subtitle, 'description' => Str::limit(trim(strip_tags((string) $p->description)), $limit <= 3 ? 1200 : 160),
                    'status' => $p->status, 'sourcing' => $p->sourcing, 'price_from' => $p->min_price !== null ? self::usd($p->min_price) : 'no price',
                    'sold' => (int) $p->purchases_count, 'rating' => $p->rating_count ? round($p->rating_sum / $p->rating_count, 1) . ' from ' . $p->rating_count : 'none', 'hearts' => (int) $p->likes_count,
                    'series_only' => str_contains((string) $p->metadata, 'quick_series'), 'listed' => substr((string) $p->created_at, 0, 10),
                ])->all()];

            case 'series':
                $rows = $since(DB::table('pack_campaigns')->whereNull('deleted_at'))
                    ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('title', 'like', $like)->orWhere('public_code', 'like', $like)))
                    ->when($status !== '', fn ($w) => $w->where('status', $status))
                    ->orderByDesc('created_at')->limit($limit)->get(['id', 'public_code', 'title', 'status', 'expires_at', 'filled_at', 'created_at']);
                $slots = DB::table('pack_slots')->whereIn('pack_campaign_id', $rows->pluck('id'))->whereNull('deleted_at')->selectRaw('pack_campaign_id, status, COUNT(*) n')->groupBy('pack_campaign_id', 'status')->get()->groupBy('pack_campaign_id');

                return ['series' => $rows->map(function ($c) use ($slots) {
                    $by = ($slots[$c->id] ?? collect())->pluck('n', 'status');

                    return ['code' => $c->public_code, 'page' => '/shop/series/' . $c->public_code, 'title' => $c->title, 'status' => $c->status, 'sizes' => (int) $by->sum(), 'paid' => (int) ($by['paid'] ?? 0), 'held' => (int) ($by['reserved'] ?? 0),
                        'closes' => $c->expires_at ? substr((string) $c->expires_at, 0, 16) : 'no deadline', 'opened' => substr((string) $c->created_at, 0, 10)];
                })->all()];

            case 'orders':
                $rows = $since(DB::table('orders'))
                    ->when($q !== '', fn ($w) => $w->where('order_number', 'like', $like))
                    ->when($status !== '', fn ($w) => $w->where(fn ($x) => $x->where('status', $status)->orWhere('payment_status', $status)->orWhere('fulfillment_status', $status)))
                    ->orderByDesc('created_at')->limit($limit)->get(['id', 'order_number', 'customer_id', 'total', 'shipping_total', 'status', 'payment_status', 'fulfillment_status', 'payment_method', 'created_at']);
                $lines = DB::table('order_line_items')->whereIn('order_id', $rows->pluck('id'))->get(['order_id', 'title', 'variant_title', 'quantity'])->groupBy('order_id');

                return ['orders' => $rows->map(fn ($o) => [
                    'number' => $o->order_number, 'placed' => substr((string) $o->created_at, 0, 16), 'total' => self::usd($o->total), 'shipping' => self::usd($o->shipping_total),
                    'status' => $o->status, 'payment' => $o->payment_status, 'fulfilment' => $o->fulfillment_status, 'paid_with' => $o->payment_method, 'buyer' => $o->customer_id ? 'an account holder' : 'a guest',
                    'pieces' => ($lines[$o->id] ?? collect())->map(fn ($l) => $l->quantity . ' × ' . $l->title . ($l->variant_title ? ' (' . $l->variant_title . ')' : ''))->all(),
                ])->all(), 'note' => 'Who the buyer is — name, phone, email, address — is not shown here. The owner sees it on the order\'s page.'];

            case 'payments':
                $rows = $since(DB::table('payment_sessions'))
                    ->when($q !== '', fn ($w) => $w->where('reference', 'like', $like))
                    ->when($status !== '', fn ($w) => $w->where('status', $status))
                    ->orderByDesc('created_at')->limit($limit)->get(['reference', 'provider', 'method', 'kind', 'status', 'provider_status', 'amount', 'created_at', 'updated_at']);
                $by = $since(DB::table('payment_sessions'))->selectRaw('provider, status, COUNT(*) n')->groupBy('provider', 'status')->get();

                return ['payments' => $rows->map(fn ($p) => ['reference' => $p->reference, 'gateway' => $p->provider, 'method' => $p->method, 'for' => $p->kind, 'status' => $p->status, 'gateway_said' => $p->provider_status, 'amount' => self::usd($p->amount), 'started' => substr((string) $p->created_at, 0, 16), 'last_change' => substr((string) $p->updated_at, 0, 16)])->all(),
                    'counts_by_gateway_and_status' => $by->map(fn ($r) => "{$r->provider} {$r->status}: {$r->n}")->all()];

            case 'reviews':
                $rows = $since(DB::table('product_comments as c')->join('products as p', 'p.id', '=', 'c.product_id'), 'c.created_at')
                    ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('p.title', 'like', $like)->orWhere('c.body', 'like', $like)))
                    ->orderByDesc('c.created_at')->limit($limit)->get(['p.title', 'p.handle', 'c.body', 'c.hidden_at', 'c.created_at']);

                return ['reviews' => $rows->map(fn ($r) => ['piece' => $r->title, 'handle' => $r->handle, 'said' => Str::limit((string) $r->body, 300), 'hidden' => (bool) $r->hidden_at, 'on' => substr((string) $r->created_at, 0, 10)])->all()];

            case 'faqs':
                $rows = DB::table('faqs')->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('question', 'like', $like)->orWhere('answer', 'like', $like)))->orderBy('sort_order')->limit(max($limit, 25))->get();

                return ['faqs' => $rows->map(fn ($f) => ['id' => $f->id, 'category' => $f->category, 'question' => $f->question, 'answer' => Str::limit((string) $f->answer, 400), 'shown' => (bool) $f->is_active])->all()];

            case 'banners':
                $rows = DB::table('announcements')->orderBy('position')->orderBy('sort_order')->limit(25)->get();

                return ['banners' => $rows->map(fn ($b) => ['where' => $b->position === 'hero' ? 'home banner slide' : 'top bar line', 'heading' => $b->heading, 'line' => $b->subheading, 'button' => $b->cta_label ? $b->cta_label . ' → ' . $b->cta_href : null, 'showing' => (bool) $b->is_active, 'has_picture' => (bool) $b->media_url])->all()];

            case 'pictures':
                $rows = DB::table('site_pictures')->when($q !== '', fn ($w) => $w->where('prompt', 'like', $like))->orderByDesc('created_at')->limit($limit)->get(['id', 'shape', 'prompt', 'made_by', 'created_at']);

                return ['pictures' => $rows->map(fn ($p) => ['id' => $p->id, 'shape' => $p->shape, 'fits_home_banner' => $p->shape === '16:9', 'shows' => Str::limit((string) $p->prompt, 220), 'made' => substr((string) $p->created_at, 0, 10)])->all(),
                    'note' => 'These are AI mood pictures (invented clothes). You cannot see them — go by the description.'];

            case 'menu':
                return ['links' => collect(SiteLinks::ALL)->map(fn ($l, $k) => ['key' => $k, 'label' => $l[0], 'page' => $l[1], 'where' => $l[2], 'shown' => SiteLinks::shows($k)])->values()->all()];

            case 'drafts':
                $rows = $since(DB::table('content_items'))->when($q !== '', fn ($w) => $w->where('title', 'like', $like))->when($status !== '', fn ($w) => $w->where('status', $status))
                    ->orderByDesc('created_at')->limit($limit)->get(['title', 'status', 'angle', 'caption', 'reject_reason', 'posted_at', 'video_status', 'created_at']);

                return ['drafts' => $rows->map(fn ($d) => ['title' => $d->title, 'status' => $d->status, 'angle' => $d->angle, 'caption' => Str::limit((string) $d->caption, 260), 'turned_down_because' => $d->reject_reason, 'posted' => $d->posted_at ? substr((string) $d->posted_at, 0, 10) : null, 'has_reel' => $d->video_status === 'ready'])->all()];

            case 'whatsapp_templates':
                return RoomActions::whatsappTemplates();

            case 'telegram':
                return ['watched_channels' => array_map(fn ($c) => '@' . $c, array_keys(TelegramChannels::watched())) ?: 'none yet'];
        }

        return ['error' => 'Nothing to read.'];
    }

    // ─── The morning's look at the watched channels ───────────────────────

    /**
     * New posts in the watched Telegram channels become requests to draft a series — one each,
     * for the owner to approve or turn down. No model is asked and nothing is drafted here.
     *
     * @return int how many were put to the owner
     */
    public static function watchTelegram(): int
    {
        $who = DB::table('war_room_staff')->where('status', 'active')->whereIn('key', ['scout', 'buyer', 'merch', 'chief'])->orderByRaw("CASE `key` WHEN 'scout' THEN 0 WHEN 'buyer' THEN 1 WHEN 'merch' THEN 2 ELSE 3 END")->first();
        if (! $who || ! TelegramChannels::watched()) return 0;
        $raised = [];
        foreach (TelegramChannels::fresh() as $post) {
            self::raise($who, 'draft_series_from_telegram', ['post' => $post['ref'], 'reason' => 'New in ' . $post['title'] . ', a channel you asked the room to watch.'], $raised);
        }

        return count($raised);
    }
}
