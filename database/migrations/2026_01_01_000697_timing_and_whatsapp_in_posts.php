<?php

use App\Services\ShopInfo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1. A tutorial video remembers where its two parts are joined (a scene boundary,
 *    chosen so no spoken line is split across the join).
 * 2. The shop's WhatsApp number, given by the owner (Dec 2026), is filled in where none
 *    is set yet — never over one staff typed at /admin/content.
 * 3. Drafts not yet posted get the shop's WhatsApp line the Writer now adds to
 *    every post — once (skipped where a wa.me link is already there), and only
 *    when a number is set at /admin/content.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tutorial_videos', 'first')) {
            Schema::table('tutorial_videos', fn (Blueprint $t) => $t->unsignedTinyInteger('first')->nullable());
        }

        if (! app()->runningUnitTests() && ShopInfo::all()['whatsapp'] === '') ShopInfo::setConfig(['whatsapp' => '+263 78 666 4412']);

        $wa = ShopInfo::whatsappLink();
        if (! $wa) return;
        $short = preg_replace('~^https://~', '', $wa);
        DB::table('content_items')->whereIn('status', ['planned', 'review', 'flagged', 'approved'])->orderBy('id')->each(function ($row) use ($short) {
            $variants = json_decode((string) $row->variants, true);
            if (! is_array($variants)) return;
            $title = (string) ((json_decode((string) $row->facts, true) ?: [])['title'] ?? 'this piece');
            $ask = ShopInfo::whatsappLink("Hi BLESSLUXE, I'm interested in: {$title}");
            $changed = false;
            foreach ($variants as $platform => $text) {
                if (! is_string($text) || str_contains($text, 'wa.me/')) continue;
                $line = "\n\n💬 Questions? WhatsApp us: " . (in_array($platform, ['facebook', 'whatsapp'], true) ? $ask : $short);
                // Before the hashtags / AI line on Instagram and TikTok; at the end elsewhere.
                $variants[$platform] = in_array($platform, ['instagram', 'tiktok'], true) && preg_match('/\n\n(?:#|Image styled with AI|\S+ is BLESSLUXE\'s AI stylist)/u', $text, $m, PREG_OFFSET_CAPTURE)
                    ? substr($text, 0, $m[0][1]) . $line . substr($text, $m[0][1])
                    : rtrim($text) . $line;
                $changed = true;
            }
            if ($changed) DB::table('content_items')->where('id', $row->id)->update(['variants' => json_encode($variants, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('tutorial_videos', 'first')) Schema::table('tutorial_videos', fn (Blueprint $t) => $t->dropColumn('first'));
    }
};
