<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\WhatsApp;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The staff inbox for WhatsApp, and the templates the shop may open a chat with.
 *
 * Meta's rule decides what the composer offers: inside 24 hours of the
 * shopper's last message staff can write anything (text, a photo, buttons);
 * outside it only an approved template goes. The server enforces that — the
 * page only mirrors it.
 */
class AdminWhatsAppController extends Controller
{
    private const WINDOW = 50;

    /** GET /api/admin/whatsapp/chats?q=&filter=&page= — one query, drawn from the contact rows. */
    public function chats(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $filter = (string) $request->query('filter', 'all');
        $per = 30;
        $page = max(1, (int) $request->query('page', 1));

        $query = DB::table('whatsapp_contacts')->whereNotNull('last_message_at');
        if ($q !== '') {
            $digits = preg_replace('/\D+/', '', $q);
            $query->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->when($digits !== '', fn ($x) => $x->orWhere('phone', 'like', "%{$digits}%")));
        }
        match ($filter) {
            'unread' => $query->where('unread', '>', 0),
            'person' => $query->where(fn ($w) => $w->whereNotNull('needs_human_at')->orWhere('luxe_paused_until', '>', now())),
            'open'   => $query->where('last_inbound_at', '>', now()->subHours(WhatsApp::WINDOW_HOURS)),
            default  => null,
        };
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('needs_human_at')->orderByDesc('last_message_at')->offset(($page - 1) * $per)->limit($per)->get();

        return [
            'configured' => WhatsApp::configured(),
            'chats' => $rows->map(fn ($c) => self::contactShape($c))->all(),
            'pagination' => ['page' => $page, 'last_page' => max(1, (int) ceil($total / $per)), 'total' => $total],
            'unread_total' => self::unreadTotal(),
        ];
    }

    /**
     * GET /api/admin/whatsapp/chats/{phone}?before=ID|after=ID&peek=1
     * The newest 50; `before` pages back, `after` is the poll. Ids are ULIDs, so id order is time order.
     */
    public function thread(Request $request, string $phone)
    {
        $contact = WhatsApp::contact($phone);
        abort_unless($contact, 404);

        $q = DB::table('whatsapp_messages')->where('phone', $phone);
        if ($after = $request->query('after')) {
            $rows = $q->where('id', '>', (string) $after)->orderBy('id')->limit(200)->get();
            $more = false;
        } else {
            if ($before = $request->query('before')) $q->where('id', '<', (string) $before);
            $rows = $q->orderByDesc('id')->limit(self::WINDOW + 1)->get();
            $more = $rows->count() > self::WINDOW;
            $rows = $rows->take(self::WINDOW)->reverse()->values();
        }

        if (! $request->boolean('peek') && $contact->unread > 0) {
            DB::table('whatsapp_contacts')->where('phone', $phone)->update(['unread' => 0]);
            $contact->unread = 0;
        }

        return [
            'contact'  => self::contactShape($contact),
            'messages' => $rows->map(fn ($m) => self::messageShape($m))->all(),
            'has_more' => $more,
            // Ticks move after a message is sent; the poll only fetches NEW rows, so the
            // latest outgoing statuses ride along and the page patches them in.
            'ticks' => DB::table('whatsapp_messages')->where('phone', $phone)->where('direction', 'out')->orderByDesc('id')->limit(25)
                ->get(['id', 'status', 'error'])->map(fn ($t) => ['id' => $t->id, 'status' => $t->status, 'error' => $t->error])->all(),
            'unread_total' => self::unreadTotal(),
        ];
    }

    /**
     * POST /api/admin/whatsapp/chats/{phone}/messages
     * { type: text|image|buttons|template, body?, image?, buttons?[], template?, language?, params?[] }
     * `phone` may be a number we have never spoken to — then only a template can go.
     */
    public function send(Request $request, string $phone)
    {
        $to = WhatsApp::phone($phone);
        if (! $to) return response()->json(['error' => 'That is not a phone number.'], 422);
        if (! WhatsApp::configured()) return response()->json(['error' => 'WhatsApp is not connected yet.'], 422);

        $data = $request->validate([
            'type'      => ['required', Rule::in(['text', 'image', 'buttons', 'template'])],
            'body'      => ['nullable', 'string', 'max:4000'],
            'image'     => ['nullable', 'file', 'mimetypes:image/jpeg,image/png', 'max:' . WhatsApp::IMAGE_MAX_KB],
            'buttons'   => ['nullable', 'array', 'max:3'],
            'buttons.*' => ['string', 'max:20'],
            'template'  => ['nullable', 'string', 'max:512'],
            'language'  => ['nullable', 'string', 'max:15'],
            'params'    => ['nullable', 'array', 'max:20'],
            'params.*'  => ['nullable', 'string', 'max:500'],
        ]);
        $adminId = (string) Auth::guard('web')->id();
        $contact = WhatsApp::contact($to);

        if ($data['type'] === 'template') {
            if ($contact?->opted_out_at) return response()->json(['error' => 'This person sent STOP. They have to message the shop first.'], 422);
            $list = WhatsApp::templates();
            $tpl = collect($list['templates'] ?? [])->first(fn ($t) => $t['name'] === ($data['template'] ?? '') && $t['language'] === ($data['language'] ?? $t['language']));
            if (! $tpl) return response()->json(['error' => $list['error'] ?? 'That template does not exist on the account.'], 422);
            if (! $tpl['sendable']) return response()->json(['error' => $tpl['status'] !== 'APPROVED' ? 'Meta has not approved that template yet.' : 'That template needs a header or button filled in, which this page cannot do.'], 422);
            $params = array_map(fn ($p) => trim((string) $p), array_values($data['params'] ?? []));
            if (count(array_filter($params, fn ($p) => $p !== '')) < $tpl['variables']) return response()->json(['error' => "Fill in all {$tpl['variables']} blanks of the template."], 422);
            $ok = WhatsApp::templateNamed($to, $tpl['name'], $tpl['language'], array_slice($params, 0, $tpl['variables']), null, WhatsApp::fill($tpl['body'], $params), $adminId);
        } else {
            // Anything that isn't a template only reaches them inside the 24 hours after they wrote.
            if (! WhatsApp::windowOpen($contact)) {
                return response()->json(['error' => 'It has been more than 24 hours since they last wrote, so WhatsApp only allows a template now.', 'needs' => 'template'], 422);
            }
            $ok = match ($data['type']) {
                'text'    => WhatsApp::text($to, (string) ($data['body'] ?? ''), null, $adminId),
                'image'   => $request->hasFile('image') && WhatsApp::image($to, $request->file('image'), (string) ($data['body'] ?? ''), $adminId),
                'buttons' => WhatsApp::buttons($to, (string) ($data['body'] ?? ''), $data['buttons'] ?? [], $adminId),
            };
        }

        $row = DB::table('whatsapp_messages')->where('phone', $to)->where('direction', 'out')->where('admin_id', $adminId)->orderByDesc('id')->first();
        if (! $ok) {
            return response()->json(['error' => ($row && $row->status === 'failed' && $row->error) ? 'WhatsApp refused it: ' . $row->error : 'That could not be sent. Check the message and try again.',
                'message' => $row && $row->status === 'failed' ? self::messageShape($row) : null], 422);
        }
        // A person is in the chat now: LUXE stays out of it until handed back.
        WhatsApp::staffReplied($to);

        return ['message' => self::messageShape($row), 'contact' => self::contactShape(WhatsApp::contact($to))];
    }

    /** PUT /api/admin/whatsapp/chats/{phone} { luxe?: bool, name?, unread?: bool } */
    public function update(Request $request, string $phone)
    {
        $contact = WhatsApp::contact($phone);
        abort_unless($contact, 404);
        $data = $request->validate(['luxe' => ['nullable', 'boolean'], 'name' => ['nullable', 'string', 'max:120'], 'unread' => ['nullable', 'boolean']]);

        $patch = ['updated_at' => now()];
        if (array_key_exists('luxe', $data) && $data['luxe'] !== null) {
            // On: hand the chat back. Off: a person keeps it until someone hands it back.
            $patch += $data['luxe'] ? ['luxe_paused_until' => null, 'needs_human_at' => null] : ['luxe_paused_until' => now()->addYears(5)];
        }
        if (! empty($data['name'])) $patch['name'] = trim($data['name']);
        if (array_key_exists('unread', $data) && $data['unread'] !== null) $patch['unread'] = $data['unread'] ? max(1, (int) $contact->unread) : 0;
        DB::table('whatsapp_contacts')->where('phone', $phone)->update($patch);

        return ['contact' => self::contactShape(WhatsApp::contact($phone)), 'unread_total' => self::unreadTotal()];
    }

    /** GET /api/admin/whatsapp/templates?fresh=1 */
    public function templates(Request $request)
    {
        $r = WhatsApp::templates($request->boolean('fresh'));

        return ['configured' => WhatsApp::configured(), 'templates' => $r['templates'] ?? [], 'error' => $r['ok'] ? null : $r['error']];
    }

    /** GET /api/admin/whatsapp/catalogue — the feed Meta reads, what is in it, and whether product cards are going out. */
    public function catalogue()
    {
        $items = \App\Services\MetaCatalog::items();

        return [
            'feed_url'   => WhatsApp::link('/feeds/meta-catalog.xml'),
            'pieces'     => count(array_filter($items, fn ($i) => $i['kind'] === 'single')),
            'series'     => count(array_filter($items, fn ($i) => $i['kind'] === 'series')),
            'catalog_id' => (string) config('services.whatsapp.catalog_id') !== '',
            'cards'      => WhatsApp::cardsOn(),
            'refused'    => WhatsApp::cardsRefused(),
            'sample'     => array_map(fn ($i) => ['title' => $i['title'], 'price' => '$' . number_format($i['price_cents'] / 100, 2), 'image' => $i['image'], 'kind' => $i['kind'], 'availability' => $i['availability']], array_slice($items, 0, 6)),
        ];
    }

    /** GET /api/admin/whatsapp/follow-up — LUXE's one follow-up before the 24 hours close: the switch and what it has done. */
    public function followUp()
    {
        return \App\Services\LuxeFollowUp::state();
    }

    /** PUT /api/admin/whatsapp/follow-up — the switch, the hours of quiet, the daily limit, the rest between two. */
    public function setFollowUp(Request $request)
    {
        \App\Services\LuxeFollowUp::setConfig($request->only(array_keys(\App\Services\LuxeFollowUp::DEFAULTS)));

        return \App\Services\LuxeFollowUp::state();
    }

    /** POST /api/admin/whatsapp/follow-up/run — a small pass now (two chats: each is a model call inside one request). */
    public function runFollowUp()
    {
        $r = \App\Services\LuxeFollowUp::run(2);

        return ['result' => $r] + \App\Services\LuxeFollowUp::state();
    }

    /** POST /api/admin/whatsapp/templates — goes to Meta for review; nothing is sendable until they approve it. */
    public function createTemplate(Request $request)
    {
        $data = $request->validate([
            'name'       => ['required', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'category'   => ['required', Rule::in(['UTILITY', 'MARKETING'])],
            'language'   => ['required', 'string', 'max:15'],
            'body'       => ['required', 'string', 'max:1024'],
            'footer'     => ['nullable', 'string', 'max:60'],
            'examples'   => ['nullable', 'array', 'max:20'],
            'examples.*' => ['nullable', 'string', 'max:200'],
        ], ['name.regex' => 'Use lowercase letters, numbers and underscores only, e.g. back_in_stock.']);

        preg_match_all('/\{\{(\d+)\}\}/', $data['body'], $m);
        $numbers = array_values(array_unique(array_map('intval', $m[1])));
        sort($numbers);
        if ($numbers !== range(1, count($numbers)) && $numbers !== []) {
            return response()->json(['errors' => ['body' => ['Number the blanks in order with no gaps: {{1}}, {{2}}, {{3}}…']]], 422);
        }
        $examples = array_map(fn ($e) => trim((string) $e), array_slice(array_values($data['examples'] ?? []), 0, count($numbers)));
        if (count(array_filter($examples, fn ($e) => $e !== '')) < count($numbers)) {
            return response()->json(['errors' => ['examples' => ['Give an example for every blank — Meta rejects a template without them.']]], 422);
        }

        $r = WhatsApp::createTemplate($data['name'], $data['category'], $data['language'], trim($data['body']), (string) ($data['footer'] ?? ''), $examples);

        return $r['ok'] ? ['status' => $r['status']] : response()->json(['error' => 'Meta did not accept it: ' . $r['error']], 422);
    }

    /** DELETE /api/admin/whatsapp/templates/{name} */
    public function deleteTemplate(string $name)
    {
        // The two the shop itself sends are not to be deleted from a button.
        if (in_array($name, array_values((array) config('services.whatsapp.templates')), true)) {
            return response()->json(['error' => 'The shop sends this one itself (order and series updates). Remove it in WhatsApp Manager if you really mean to.'], 422);
        }
        $r = WhatsApp::deleteTemplate($name);

        return $r['ok'] ? ['deleted' => true] : response()->json(['error' => $r['error']], 422);
    }

    public static function unreadTotal(): int
    {
        return (int) DB::table('whatsapp_contacts')->where('unread', '>', 0)->count();
    }

    private static function iso(?string $at): ?string
    {
        return $at ? Carbon::parse($at)->toIso8601String() : null;
    }

    private static function contactShape(object $c): array
    {
        $open = WhatsApp::windowOpen($c);

        return [
            'phone' => $c->phone, 'name' => $c->name ?: null,
            'last_message' => $c->last_message, 'last_message_at' => self::iso($c->last_message_at), 'unread' => (int) $c->unread,
            'window_open' => $open, 'window_ends_at' => $open ? Carbon::parse($c->last_inbound_at)->addHours(WhatsApp::WINDOW_HOURS)->toIso8601String() : null,
            'opted_in' => (bool) $c->opted_in_at, 'opted_out' => (bool) $c->opted_out_at,
            'needs_person' => (bool) $c->needs_human_at, 'luxe' => ! WhatsApp::luxePaused($c),
            'customer_id' => $c->customer_id,
        ];
    }

    private static function messageShape(object $m): array
    {
        return [
            'id' => $m->id, 'direction' => $m->direction, 'kind' => $m->kind, 'body' => $m->body, 'template' => $m->template,
            'media_url' => $m->media_url, 'buttons' => $m->meta ? (json_decode((string) $m->meta, true)['buttons'] ?? []) : [],
            'status' => $m->status, 'error' => $m->error,
            // Who said it: the shopper, a member of staff, or the shop itself (LUXE and automatic updates).
            'by' => $m->direction === 'in' ? 'them' : ($m->admin_id ? 'staff' : 'shop'),
            'created_at' => self::iso($m->created_at),
        ];
    }
}
