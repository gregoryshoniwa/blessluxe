<?php

namespace App\Services;

use App\Models\Affiliate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Affiliate KYC — who we are paying, and where.
 *
 * An affiliate tells us how to pay them (a bank account or an EcoCash number), gives
 * an address staff can visit to confirm them, and uploads a copy of their national ID.
 * Staff read it on the affiliate's page in the admin and mark it verified or rejected.
 *
 * Three rules everything here keeps:
 *
 *  1. EVERYTHING IS ENCRYPTED AT REST. The payout details and the address are encrypted
 *     in the row. The ID copy is encrypted BEFORE it is stored: the media bucket is
 *     public and its files are protected only by their random names, so what lands
 *     there is ciphertext, useless without the app's key.
 *  2. AN ID COPY NEVER HAS A LINK. It leaves the server only through the admin's own
 *     download route, decrypted per request. Not even its owner is sent it back — they
 *     see that it was received, and when.
 *  3. A CHANGE IS CHECKED AGAIN. If verified details are changed (a new account number,
 *     a new ID), the status goes back to "submitted" and staff are told — the way a
 *     stolen account redirects a payout is by quietly changing where it goes.
 */
class AffiliateKyc
{
    public const MAX_DOCS = 3;                 // front, back, and one spare
    public const MAX_BYTES = 6 * 1024 * 1024;

    /** What an ID copy may be, decided from the file's own bytes. */
    public const TYPES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf',
    ];

    public const STATUSES = ['none', 'submitted', 'verified', 'rejected'];

    // ─── Reading ───────────────────────────────────────────────────────────

    private static function row(string $affiliateId): ?object
    {
        return DB::table('affiliate_kyc')->where('affiliate_id', $affiliateId)->first();
    }

    private static function open(?string $cipher): array
    {
        if (! $cipher) return [];
        try {
            return json_decode(Crypt::decryptString($cipher), true) ?: [];
        } catch (\Throwable) {
            return [];   // a rotated key: treated as not given, never a crash
        }
    }

    private static function seal(array $value): ?string
    {
        return $value ? Crypt::encryptString(json_encode($value)) : null;
    }

    /** Status only — for lists, where nothing is decrypted. */
    public static function statuses(array $affiliateIds): array
    {
        return DB::table('affiliate_kyc')->whereIn('affiliate_id', $affiliateIds)->pluck('status', 'affiliate_id')->all();
    }

    /** Staff have checked who this is and where their money goes. Payouts wait for this. */
    public static function verified(string $affiliateId): bool
    {
        return (self::row($affiliateId)->status ?? 'none') === 'verified';
    }

    /** What the affiliate sees of their own: their details, and that a copy was received — never the copy. */
    public static function forOwner(Affiliate $a): array
    {
        return self::shape($a, staff: false);
    }

    /** What staff see: the same, plus who reviewed it. The files are fetched one at a time through file(). */
    public static function forStaff(Affiliate $a): array
    {
        return self::shape($a, staff: true);
    }

    private static function shape(Affiliate $a, bool $staff): array
    {
        $row = self::row($a->id);
        $payout = self::open($row->payout ?? null);
        $address = self::open($row->address ?? null);
        $docs = self::open($row->documents ?? null);

        $out = [
            'status'       => $row->status ?? 'none',
            'method'       => $row->payout_method ?? null,
            'payout'       => $payout ?: null,
            'address'      => $address ?: null,
            'documents'    => array_values(array_map(fn ($d) => [
                'id' => $d['id'], 'name' => $d['name'] ?? 'ID copy', 'mime' => $d['mime'], 'at' => $d['at'] ?? null,
            ], $docs)),
            'missing'      => self::missing($row->payout_method ?? null, $payout, $address, $docs),
            'review_note'  => $row->review_note ?? null,
            'reviewed_at'  => self::iso($row->reviewed_at ?? null),
            'submitted_at' => self::iso($row->submitted_at ?? null),
            'limits'       => ['max_docs' => self::MAX_DOCS, 'max_mb' => (int) (self::maxBytes() / 1048576), 'types' => 'JPG, PNG, WebP or PDF'],
        ];
        if ($staff) $out['reviewed_by'] = $row->reviewed_by ?? null;

        return $out;
    }

    private static function iso($at): ?string
    {
        return $at ? \Illuminate\Support\Carbon::parse($at)->toIso8601String() : null;
    }

    /** Our cap, or PHP's own upload limit when that is lower. */
    public static function maxBytes(): int
    {
        $php = min(self::bytes((string) ini_get('upload_max_filesize')), self::bytes((string) ini_get('post_max_size')));

        return $php > 0 ? min(self::MAX_BYTES, $php) : self::MAX_BYTES;
    }

    private static function bytes(string $ini): int
    {
        $n = (int) $ini;

        return match (strtolower(substr(trim($ini), -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
    }

    /** What is still needed before staff can check it, in the affiliate's words. */
    private static function missing(?string $method, array $payout, array $address, array $docs): array
    {
        $m = [];
        if (! $method || ! $payout) $m[] = 'how you want to be paid';
        if (! $address) $m[] = 'your contact address';
        if (! $docs) $m[] = 'a copy of your national ID';

        return $m;
    }

    // ─── Writing (the affiliate) ───────────────────────────────────────────

    /**
     * Save how to be paid and the contact address. Returns field errors (empty = saved).
     * Input is cleaned here, not trusted from the form.
     */
    public static function save(Affiliate $a, array $in): array
    {
        $errors = [];
        $text = fn ($v, int $max) => Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags((string) $v))), $max, '');

        $method = $in['method'] ?? null;
        $p = (array) ($in['payout'] ?? []);
        $payout = [];
        if ($method === 'bank') {
            $payout = [
                'bank_name'      => $text($p['bank_name'] ?? '', 80),
                'account_name'   => $text($p['account_name'] ?? '', 120),
                'account_number' => preg_replace('/[^0-9A-Za-z]/', '', (string) ($p['account_number'] ?? '')),
                'branch'         => $text($p['branch'] ?? '', 80),
            ];
            if ($payout['bank_name'] === '') $errors['bank_name'] = 'Which bank is the account with?';
            if ($payout['account_name'] === '') $errors['account_name'] = 'Whose name is the account in?';
            if (strlen($payout['account_number']) < 5 || strlen($payout['account_number']) > 34) $errors['account_number'] = 'Check the account number.';
        } elseif ($method === 'ecocash') {
            $number = WhatsApp::phone($p['number'] ?? null);
            $payout = ['number' => $number, 'account_name' => $text($p['account_name'] ?? '', 120)];
            // EcoCash is Econet: 077 or 078.
            if (! $number || ! preg_match('/^2637[78]\d{7}$/', $number)) $errors['number'] = 'Enter the EcoCash number, like 0771 234 567.';
            if ($payout['account_name'] === '') $errors['account_name'] = 'Whose name is the EcoCash number registered in?';
        } else {
            $errors['method'] = 'Choose a bank account or EcoCash.';
        }

        $ad = (array) ($in['address'] ?? []);
        $address = [
            'line1'  => $text($ad['line1'] ?? '', 160),
            'suburb' => $text($ad['suburb'] ?? '', 80),
            'city'   => $text($ad['city'] ?? '', 80),
            'phone'  => WhatsApp::phone($ad['phone'] ?? null),
            'notes'  => $text($ad['notes'] ?? '', 300),
        ];
        if ($address['line1'] === '') $errors['line1'] = 'Where can we find you? A street address or stand number.';
        if ($address['city'] === '') $errors['city'] = 'Which town or city?';
        if (trim((string) ($ad['phone'] ?? '')) !== '' && ! $address['phone']) $errors['phone'] = 'Check the phone number.';

        if ($errors) return $errors;

        self::write($a, ['payout_method' => $method, 'payout' => self::seal($payout), 'address' => self::seal($address)],
            changed: fn ($row) => ($row->payout_method ?? null) !== $method
                || self::open($row->payout ?? null) != $payout
                || self::open($row->address ?? null) != $address);

        return [];
    }

    /** Add one ID copy. Returns an error sentence, or null when it was kept. */
    public static function addDocument(Affiliate $a, UploadedFile $file, ?string $label = null): ?string
    {
        if (! $file->isValid()) return 'That file didn\'t arrive whole. Please try again.';
        if ($file->getSize() > self::maxBytes()) return 'That file is too large — keep it under ' . (int) (self::maxBytes() / 1048576) . ' MB.';

        // From the bytes, never from the name or what the browser said.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: '';
        if (! isset(self::TYPES[$mime])) return 'Upload a photo (JPG, PNG, WebP) or a PDF of your ID.';

        $docs = self::open(self::row($a->id)->documents ?? null);
        if (count($docs) >= self::MAX_DOCS) return 'You can keep up to ' . self::MAX_DOCS . ' files. Remove one first.';

        // Ciphertext is what goes to the bucket.
        $url = Media::put('affiliates/kyc/' . $a->id, 'bin', Crypt::encryptString(file_get_contents($file->getRealPath())));
        $docs[] = [
            'id'   => Str::lower(Str::random(12)),
            'url'  => $url,
            'mime' => $mime,
            'name' => in_array($label, ['Front', 'Back'], true) ? $label : 'ID copy',
            'at'   => now()->toIso8601String(),
        ];
        self::write($a, ['documents' => self::seal($docs)], changed: fn () => true);

        return null;
    }

    public static function removeDocument(Affiliate $a, string $docId): bool
    {
        $docs = self::open(self::row($a->id)->documents ?? null);
        $keep = array_values(array_filter($docs, fn ($d) => $d['id'] !== $docId));
        if (count($keep) === count($docs)) return false;

        foreach ($docs as $d) if ($d['id'] === $docId) Media::delete($d['url']);
        self::write($a, ['documents' => self::seal($keep)], changed: fn () => true);

        return true;
    }

    /**
     * One place that saves, and decides the status that follows: complete → "submitted"
     * (staff are told once, on the way in), incomplete → "none". Saving the same details
     * again changes nothing — a verified affiliate pressing Save stays verified.
     */
    private static function write(Affiliate $a, array $set, \Closure $changed): void
    {
        $tell = null;
        DB::transaction(function () use ($a, $set, $changed, &$tell) {
            $row = DB::table('affiliate_kyc')->where('affiliate_id', $a->id)->lockForUpdate()->first();
            if (! $row) {
                DB::table('affiliate_kyc')->insert(['affiliate_id' => $a->id, 'status' => 'none', 'created_at' => now(), 'updated_at' => now()]);
                $row = DB::table('affiliate_kyc')->where('affiliate_id', $a->id)->first();
            }
            if (! $changed($row)) return;

            $next = (object) array_merge((array) $row, $set);
            $complete = ! self::missing($next->payout_method, self::open($next->payout), self::open($next->address), self::open($next->documents));
            $was = $row->status;
            $set += [
                'status'       => $complete ? 'submitted' : 'none',
                'submitted_at' => $complete ? now() : null,
                'review_note'  => null, 'reviewed_by' => null, 'reviewed_at' => null,
                'updated_at'   => now(),
            ];
            DB::table('affiliate_kyc')->where('affiliate_id', $a->id)->update($set);

            if ($complete && $was !== 'submitted') $tell = $was === 'verified' ? 'changed' : 'new';
            elseif (! $complete && $was === 'verified') $tell = 'changed';
        });

        if ($tell) {
            $who = trim($a->first_name . ' ' . $a->last_name) ?: $a->code;
            Notifications::forAllAdmins(
                'affiliate_kyc',
                $tell === 'changed' ? "$who changed their verified payout details" : "$who sent their payout details and ID",
                $tell === 'changed' ? 'They were verified before. Check the new details before the next payout.' : 'Check them and mark the affiliate verified.',
                '/admin/affiliates/' . $a->id,
            );
        }
    }

    // ─── Staff ─────────────────────────────────────────────────────────────

    /** One ID copy, decrypted: [bytes, mime, filename] — or null when it isn't this affiliate's. */
    public static function file(Affiliate $a, string $docId): ?array
    {
        foreach (self::open(self::row($a->id)->documents ?? null) as $d) {
            if ($d['id'] !== $docId) continue;
            $cipher = Media::get($d['url']);
            if (! $cipher) return null;
            try {
                $bytes = Crypt::decryptString($cipher);
            } catch (\Throwable) {
                return null;
            }

            return [$bytes, $d['mime'], 'id-' . strtolower($a->code) . '-' . $d['id'] . '.' . self::TYPES[$d['mime']]];
        }

        return null;
    }

    /** Staff's decision. Verifying needs everything there; rejecting needs a reason the affiliate will read. */
    public static function review(Affiliate $a, string $status, ?string $note, ?string $by): ?string
    {
        $row = self::row($a->id);
        if (! in_array($status, ['verified', 'rejected'], true)) return 'Choose verified or rejected.';
        $note = trim((string) $note);
        if ($status === 'rejected' && mb_strlen($note) < 3) return 'Say what is wrong, so they can fix it.';
        if ($status === 'verified' && (! $row || self::missing($row->payout_method, self::open($row->payout), self::open($row->address), self::open($row->documents)))) {
            return 'There is nothing complete to verify yet.';
        }
        if (! $row) return 'They have not sent anything yet.';

        DB::table('affiliate_kyc')->where('affiliate_id', $a->id)->update([
            'status' => $status, 'review_note' => $note !== '' ? Str::limit($note, 500, '') : null,
            'reviewed_by' => $by, 'reviewed_at' => now(), 'updated_at' => now(),
        ]);

        if ($a->customer_id) {
            Notifications::forCustomer(
                $a->customer_id,
                'affiliate_kyc',
                $status === 'verified' ? 'Your payout details are verified' : 'Your payout details need another look',
                $status === 'verified' ? 'Payouts will be sent to the details you gave us.' : $note,
                '/affiliate/' . $a->code . '/dashboard?tab=payout',
            );
        }

        return null;
    }

    /** The affiliate is gone: so are their files and details. */
    public static function purge(string $affiliateId): void
    {
        foreach (self::open(self::row($affiliateId)->documents ?? null) as $d) Media::delete($d['url']);
        DB::table('affiliate_kyc')->where('affiliate_id', $affiliateId)->delete();
    }
}
