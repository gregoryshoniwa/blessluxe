<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Thin wrapper over the Google AI Studio REST API.
 *
 * Two top-level methods cover the surface we use:
 *   - chatWithTools()         — agent turn (system + history + user → text + tool calls)
 *   - generateImage()         — Nano Banana (gemini-2.5-flash-image-preview)
 *   - generateText()          — plain non-tool text generation
 *
 * Tool definitions follow our internal AiTool::definition() shape and get
 * translated into Gemini functionDeclarations on the way out, and Gemini's
 * functionCall parts get translated back into ToolCall arrays for the
 * agent loop.
 */
class GeminiService
{
    private const API_BASE = 'https://generativelanguage.googleapis.com/v1beta';

    /**
     * Cost-ledger context. Feature controllers set this before calling so
     * every Google AI request lands in ai_usage_logs attributed to the right
     * surface + customer (the basis for charging customers later).
     * e.g. GeminiService::$usageContext = ['surface' => 'avatars', 'customer_id' => $c->id];
     */
    public static array $usageContext = [];

    /**
     * What the last generateText() call really cost, from the token counts
     * Google returns: ['in' => tokens, 'out' => tokens, 'cost' => USD].
     *
     * LIST PRICES, per million tokens, read from Google's own price page
     * (aistudio.google.com/docs/pricing) on 2 December 2026:
     *   gemini-3.5-flash-lite   input $0.30 · output $2.50 (thinking included)
     *   gemini-3.1-flash-image  image output $60 (a 1K picture = 1,120 tokens = $0.067)
     * These belong to AiConfig::DEFAULT_MODEL and the Nano Banana model — change
     * them together. For reference the same day: 3.6 / 3.8 Flash $0.75 / $3.75
     * (rising to $1.50 / $7.50 on 1 Jan 2027); Gemini 4 Hydrogen $1.50 / $7.50.
     * Each is overridable in .env.
     */
    public const PRICE_IN_PER_M = 0.30;
    /** Google Search grounding: $14 per 1,000 searches after 5,000 free a month (Google's price page, 4 Dec 2026). We count it at full price. */
    public const SEARCH_PER_QUERY = 0.014;
    public const PRICE_OUT_PER_M = 2.50;
    public const IMAGE_OUT_PER_M = 60.0;

    public static ?array $lastUsage = null;

    /**
     * The dearer text models, for the callers that choose one (the War Room's senior staff):
     * [input, output] per million tokens, read from aistudio.google.com/docs/pricing on
     * 11 December 2026. A model not listed here is priced as the default model. The two
     * Flash models DOUBLE on 1 January 2027 (Google's own notice) — `modelPrice` knows.
     */
    public const MODEL_PRICES = [
        'gemini-3.8-flash'  => [0.75, 3.75],
        'gemini-3.6-flash'  => [0.75, 3.75],
        'gemini-4-hydrogen' => [1.50, 7.50],
        'gemini-4-neon'     => [3.00, 15.00],
        'gemini-4-carbon'   => [4.00, 20.00],
    ];

    /** @return array{0: float, 1: float} what a million tokens in and out cost on this model today */
    public static function modelPrice(?string $model): array
    {
        if ($model && isset(self::MODEL_PRICES[$model])) {
            [$in, $out] = self::MODEL_PRICES[$model];
            if (str_ends_with($model, '-flash') && now()->gte('2027-01-01')) return [$in * 2, $out * 2];

            return [$in, $out];
        }

        return [(float) env('AI_PRICE_IN_PER_M', self::PRICE_IN_PER_M), (float) env('AI_PRICE_OUT_PER_M', self::PRICE_OUT_PER_M)];
    }

    public static function priceTokens(int $in, int $out, ?string $model = null): float
    {
        [$pin, $pout] = self::modelPrice($model);

        return $in / 1e6 * $pin + $out / 1e6 * $pout;
    }

    public function __construct(private ?string $apiKey = null)
    {
        $this->apiKey = $this->apiKey ?: AiConfig::apiKey();
    }

    /**
     * Every call to Google goes through here. The key travels in a HEADER, never
     * in the address: a URL ends up in exception messages and log lines (a
     * dropped connection once printed the whole key), a header does not.
     */
    /**
     * What Google's refusal means, in words a person can act on, followed by Google's
     * own reason. "Gemini API error: 402" on a draft told the owner nothing (Dec 2026):
     * a 402 is the BILLING of the account the API key belongs to, and it stops every
     * AI feature at once — LUXE included — until it is fixed in Google AI Studio.
     */
    public static function failure(\Illuminate\Http\Client\Response $res): string
    {
        $status = $res->status();
        $google = trim((string) ($res->json('error.message') ?? ''));
        $plain = match (true) {
            $status === 402 => 'Google refused because of billing (402): the Google AI account behind GOOGLE_AI_API_KEY is out of prepaid credit or its payment needs attention. Add credit or fix billing at aistudio.google.com → Billing, then press Try again. Every AI feature (LUXE too) is stopped until then; nothing was charged here.',
            $status === 429 => 'Google is limiting how fast we can ask (429): too many requests or a quota reached. Wait a minute and try again; if it keeps happening, raise the quota or the billing tier in Google AI Studio.',
            in_array($status, [401, 403], true) => "Google did not accept the API key ({$status}). Check GOOGLE_AI_API_KEY on the server.",
            $status === 404 => 'Google says this model is not available to this API key (404) — Google retires models for new keys first.',
            $status >= 500 => "Google's service had a problem ({$status}). Try again in a few minutes.",
            default => "Google refused the request ({$status}).",
        };

        return $plain . ($google !== '' ? ' Google says: ' . Str::limit($google, 300) : '');
    }

    private function http(int $timeout): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withHeaders(['x-goog-api-key' => (string) $this->apiKey])->timeout($timeout);
    }

    public function isConfigured(): bool
    {
        return ! empty($this->apiKey);
    }

    /**
     * @param array<int, array{role: string, content?: string, tool_calls?: array, tool_results?: array}> $messages
     * @param array<int, array> $toolDefs each shaped like the AiTool::definition()
     * @return array{content: string, tool_calls: array<int, array{id: string, name: string, arguments: array}>}
     */
    public function chatWithTools(array $messages, array $toolDefs = [], array $opts = []): array
    {
        $this->requireKey();
        $functionDeclarations = $this->toolDefsToFunctionDeclarations($toolDefs);
        $payload = $this->buildPayload($messages, $functionDeclarations);

        // LUXE runs on the shop's default model; a caller that chooses its own (the War Room) is priced by it.
        $model = $opts['model'] ?? AiConfig::model();
        // A caller inside a web request passes a shorter wait, so a slow model can't run past the host's limit.
        $res = $this->http((int) ($opts['timeout'] ?? 45))->post(
            self::API_BASE . "/models/{$model}:generateContent",
            $payload,
        );
        if (! $res->ok()) {
            Log::warning('[gemini chat] '.$res->status().' '.Str::limit($res->body(), 500));
            throw new RuntimeException(self::failure($res));
        }
        $data = $res->json();
        // What the turn really cost, from Google's own token counts. A LUXE turn
        // carries the whole prompt and every tool definition, so a flat per-call
        // guess was wrong by several times — and one reply can be several calls.
        $u = $data['usageMetadata'] ?? null;
        $cost = $u
            ? self::priceTokens((int) ($u['promptTokenCount'] ?? 0), (int) ($u['candidatesTokenCount'] ?? 0) + (int) ($u['thoughtsTokenCount'] ?? 0), $opts['model'] ?? null)
            : (float) env('AI_COST_TEXT_CALL', 0.002);
        self::$lastUsage = ['in' => (int) ($u['promptTokenCount'] ?? 0), 'out' => (int) ($u['candidatesTokenCount'] ?? 0), 'cost' => $cost];
        $this->logUsage('text', $model, 1, $cost);

        if (! empty($data['error']['message'])) {
            throw new RuntimeException($data['error']['message']);
        }

        $candidate = $data['candidates'][0] ?? null;
        $parts = $candidate['content']['parts'] ?? [];

        $text = '';
        $toolCalls = [];
        foreach ($parts as $p) {
            // A "thought" part is the model's working, not its answer.
            if (! empty($p['text']) && empty($p['thought'])) $text .= $p['text'];
            if (! empty($p['functionCall']['name'])) {
                $toolCalls[] = [
                    // Google's own id when it sends one — the answer to this call must carry it back.
                    'id'        => $p['functionCall']['id'] ?? ('call_' . substr(bin2hex(random_bytes(6)), 0, 9)),
                    'name'      => $p['functionCall']['name'],
                    'arguments' => $p['functionCall']['args'] ?? [],
                ];
            }
        }
        return [
            'content'    => trim($text),
            'tool_calls' => $toolCalls,
            // The model's turn exactly as it came. Gemini 3.x signs each tool call
            // (`thoughtSignature`) and refuses the follow-up request — HTTP 400,
            // "missing a thought_signature" — unless the call is sent back
            // untouched. So the turn is replayed from this, never rebuilt.
            'raw_parts'  => $parts,
        ];
    }

    /** Plain text generation — used for advisor + product description gen. */
    public function generateText(string $systemPrompt, string $userText, array $opts = []): string
    {
        $this->requireKey();
        $model = $opts['model'] ?? AiConfig::model();
        $payload = [
            'system_instruction' => ['parts' => [['text' => $systemPrompt]]],
            'contents' => [[
                'role'  => 'user',
                // Pictures to read go before the question (`images` => [{base64, mime}]).
                'parts' => [
                    ...array_map(fn ($i) => ['inlineData' => ['mimeType' => $i['mime'], 'data' => $i['base64']]], $opts['images'] ?? []),
                    ['text' => $userText],
                ],
            ]],
            'generationConfig' => [
                'temperature' => $opts['temperature'] ?? 0.6,
                'maxOutputTokens' => $opts['max_output_tokens'] ?? 2048,
            ],
        ];
        if (! empty($opts['json_mode'])) {
            $payload['generationConfig']['responseMimeType'] = 'application/json';
        }
        // `search` lets the model look things up on Google first (what is in
        // fashion this month). Billed per search on top of the tokens — see
        // SEARCH_PER_QUERY. Don't combine it with json_mode: ask for plain text.
        if (! empty($opts['search'])) {
            $payload['tools'] = [['google_search' => (object) []]];
        }
        $res = $this->http(empty($opts['images']) && empty($opts['search']) ? 45 : 90)->post(
            self::API_BASE . "/models/{$model}:generateContent",
            $payload,
        );
        if (! $res->ok()) {
            Log::warning('[gemini text] '.$res->status().' '.Str::limit($res->body(), 500));
            throw new RuntimeException(self::failure($res));
        }
        $data = $res->json();
        // The real price of this call when Google says how many tokens it used; the flat guess otherwise.
        $u = $data['usageMetadata'] ?? null;
        if ($u) {
            $in = (int) ($u['promptTokenCount'] ?? 0);
            $out = (int) ($u['candidatesTokenCount'] ?? 0) + (int) ($u['thoughtsTokenCount'] ?? 0);
            self::$lastUsage = ['in' => $in, 'out' => $out, 'cost' => self::priceTokens($in, $out, $model)];
            // Searches the model really ran. Google's list is not its billing count
            // (it bills every query, cited or not), so this is our best figure.
            $searches = count($data['candidates'][0]['groundingMetadata']['webSearchQueries'] ?? []);
            if ($searches) {
                self::$lastUsage['searches'] = $searches;
                self::$lastUsage['cost'] += $searches * (float) env('AI_SEARCH_PER_QUERY', self::SEARCH_PER_QUERY);
            }
        } else {
            self::$lastUsage = ['in' => 0, 'out' => 0, 'cost' => (float) env('AI_COST_TEXT_CALL', 0.002)];
        }
        $this->logUsage('text', $model, 1, self::$lastUsage['cost']);
        if (! empty($data['error']['message'])) throw new RuntimeException($data['error']['message']);
        $parts = $data['candidates'][0]['content']['parts'] ?? [];
        $text = '';
        foreach ($parts as $p) {
            if (! empty($p['text'])) $text .= $p['text'];
        }
        return trim($text);
    }

    /**
     * Nano Banana image generation. Returns base64 data + mime.
     * Returns null when the model produced no image (caller decides what to do).
     */
    public function generateImage(string $prompt, array $referenceImages = [], ?string $aspectRatio = null, ?string $size = null): ?array
    {
        $this->requireKey();
        // Image renders with several reference photos routinely outlast PHP's
        // default 30s max_execution_time — give the request room to finish.
        set_time_limit(180);
        // Nano Banana 2 — supports up to 14 reference images with character
        // consistency (the 2.5 preview model is now marked legacy by Google).
        $model = env('GOOGLE_NANO_BANANA_MODEL', 'gemini-3.1-flash-image');
        $parts = [['text' => $prompt]];
        foreach ($referenceImages as $ref) {
            if (! empty($ref['base64']) && ! empty($ref['mime'])) {
                $parts[] = ['inlineData' => ['mimeType' => $ref['mime'], 'data' => $ref['base64']]];
            }
        }
        $payload = [
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => ['responseModalities' => ['TEXT', 'IMAGE']],
        ];
        // e.g. '16:9' for a hero banner. Without it the model picks its own
        // shape — usually square — which a wide hero then crops to nothing.
        if ($aspectRatio) {
            $payload['generationConfig']['imageConfig'] = ['aspectRatio' => $aspectRatio];
        }
        // '2K' / '4K' for a picture whose small details matter (a character sheet's faces). Dearer per image.
        if ($size) $payload['generationConfig']['imageConfig']['imageSize'] = $size;
        $res = $this->http(120)->post(
            self::API_BASE . "/models/{$model}:generateContent",
            $payload,
        );
        if (! $res->ok()) {
            Log::warning('[gemini image] '.$res->status().' '.Str::limit($res->body(), 500));
            throw new RuntimeException('Gemini image API error: '.$res->status());
        }
        $data = $res->json();
        // Priced from the tokens Google reports when it reports them (image output
        // tokens bill at the image rate); the flat per-image figure otherwise.
        $u = $data['usageMetadata'] ?? null;
        if ($u && ! empty($u['candidatesTokenCount'])) {
            $in = (int) ($u['promptTokenCount'] ?? 0);
            $out = (int) $u['candidatesTokenCount'] + (int) ($u['thoughtsTokenCount'] ?? 0);
            $cost = $in / 1e6 * (float) env('AI_PRICE_IN_PER_M', self::PRICE_IN_PER_M) + $out / 1e6 * (float) env('AI_IMAGE_OUT_PER_M', self::IMAGE_OUT_PER_M);
            self::$lastUsage = ['in' => $in, 'out' => $out, 'cost' => $cost];
        } else {
            self::$lastUsage = ['in' => 0, 'out' => 0, 'cost' => (float) env('AI_COST_IMAGE', 0.067)];
        }
        $this->logUsage('image', $model, 1, self::$lastUsage['cost']);
        $candidates = $data['candidates'] ?? [];
        foreach ($candidates as $c) {
            foreach ($c['content']['parts'] ?? [] as $p) {
                $inline = $p['inlineData'] ?? $p['inline_data'] ?? null;
                if (! empty($inline['data'])) {
                    return [
                        'base64' => $inline['data'],
                        'mime'   => $inline['mimeType'] ?? $inline['mime_type'] ?? 'image/png',
                    ];
                }
            }
        }
        return null;
    }

    /**
     * Start a Gemini Omni Flash image→video interaction. Returns the raw
     * interaction JSON ({id, status, steps, ...}). Omni is asynchronous:
     * the response may come back already `completed` with the video, or
     * `processing` — in which case poll getInteraction() until done.
     */
    public function startVideoInteraction(array $image, string $prompt, string $aspectRatio = '9:16'): array
    {
        $this->requireKey();
        set_time_limit(300);
        $model = env('GEMINI_OMNI_MODEL', 'gemini-omni-flash-preview');
        $payload = [
            'model' => $model,
            'input' => [
                ['type' => 'image', 'data' => $image['base64'], 'mime_type' => $image['mime']],
                ['type' => 'text',  'text' => $prompt],
            ],
            // uri delivery: videos routinely exceed the 4MB inline cap.
            'response_format'   => ['type' => 'video', 'aspect_ratio' => $aspectRatio, 'delivery' => 'uri'],
            'generation_config' => ['video_config' => ['task' => 'image_to_video']],
        ];
        $res = $this->http(300)->post(self::API_BASE . '/interactions', $payload);
        if (! $res->ok()) {
            Log::warning('[gemini omni start] '.$res->status().' '.Str::limit($res->body(), 500));
            throw new RuntimeException(self::failure($res));
        }
        // Omni bills per output second; clips are currently ~10s.
        $seconds = (float) env('AI_VIDEO_EST_SECONDS', 10);
        $this->logUsage('video', $model, $seconds, $seconds * (float) env('AI_COST_VIDEO_PER_SEC', 0.10));
        return $res->json() ?? [];
    }

    /** Poll a previously started interaction. */
    public function getInteraction(string $id): array
    {
        $this->requireKey();
        $res = $this->http(30)->get(self::API_BASE . "/interactions/{$id}");
        if (! $res->ok()) {
            Log::warning('[gemini omni poll] '.$res->status().' '.Str::limit($res->body(), 500));
            throw new RuntimeException('Gemini Omni poll error: '.$res->status());
        }
        return $res->json() ?? [];
    }

    /**
     * Pull the video part out of an interaction response.
     * @return array{uri: ?string, data: ?string, mime: string}|null
     */
    public function extractVideoPart(array $interaction): ?array
    {
        foreach (($interaction['steps'] ?? []) as $step) {
            if (($step['type'] ?? '') !== 'model_output') continue;
            foreach (($step['content'] ?? []) as $c) {
                if (($c['type'] ?? '') === 'video') {
                    return [
                        'uri'  => $c['uri']  ?? null,
                        'data' => $c['data'] ?? null,
                        'mime' => $c['mime_type'] ?? 'video/mp4',
                    ];
                }
            }
        }
        if (! empty($interaction['output_video'])) {
            $v = $interaction['output_video'];
            return ['uri' => $v['uri'] ?? null, 'data' => $v['data'] ?? null, 'mime' => $v['mime_type'] ?? 'video/mp4'];
        }
        return null;
    }

    /** Download a Google-hosted file (Omni uri delivery). */
    public function downloadFile(string $uri): ?array
    {
        $this->requireKey();
        set_time_limit(180);
        $res = $this->http(150)->get($uri);
        if (! $res->ok()) {
            Log::warning('[gemini file download] '.$res->status().' '.Str::limit($res->body(), 300));
            return null;
        }
        return ['bytes' => $res->body(), 'mime' => $res->header('Content-Type') ?: 'video/mp4'];
    }

    // ─── Video (Gemini Omni Flash), in the background ──────────────────────

    /**
     * LIST PRICES for gemini-omni-1.2-flash, per million tokens, from Google's
     * price page on 3 December 2026: input $1.50, video output $12.00 (720p is
     * 5,792 tokens a second ≈ $0.07/s), text/thought output $9.00. Measured the
     * same day: a 6-second 720p clip was 34,752 video tokens = $0.43.
     */
    public const OMNI_IN_PER_M = 1.50;
    public const VIDEO_OUT_PER_M = 12.0;
    public const OMNI_TEXT_OUT_PER_M = 9.0;

    /** What a clip of this length is expected to cost at 720p — for showing before the button is pressed. */
    public static function videoEstimate(int $seconds): float
    {
        return round($seconds * 5792 / 1e6 * (float) env('AI_VIDEO_OUT_PER_M', self::VIDEO_OUT_PER_M) + 0.01, 2);
    }

    /**
     * Start a clip from one or more pictures and return Google's job id at once.
     * A clip takes about a minute — longer than a web request should wait — so
     * it is made in the background and collected with videoStatus().
     *
     * @param  array<int, array{base64: string, mime: string}>  $images  the first is the opening frame
     */
    public function startVideo(array $images, string $prompt, int $seconds = 8, string $aspectRatio = '9:16', string $resolution = '720p'): string
    {
        $this->requireKey();
        $input = array_map(fn ($i) => ['type' => 'image', 'data' => $i['base64'], 'mime_type' => $i['mime']], $images);
        $input[] = ['type' => 'text', 'text' => $prompt];
        $res = $this->http(120)->post(self::API_BASE . '/interactions', [
            'model' => env('GEMINI_VIDEO_MODEL', 'gemini-omni-1.2-flash'),
            'input' => $input,
            'response_format' => ['type' => 'video', 'aspect_ratio' => $aspectRatio, 'resolution' => $resolution, 'duration' => max(3, min(15, $seconds)) . 's'],
            'background' => true, 'store' => true,
        ]);
        if (! $res->ok() || ! $res->json('id')) {
            Log::warning('[gemini video start] ' . $res->status() . ' ' . Str::limit($res->body(), 500));
            throw new RuntimeException((string) ($res->json('error.message') ?: 'The video could not be started (' . $res->status() . ').'));
        }

        return (string) $res->json('id');
    }

    /**
     * Ask after a clip. While it is being made: ['status' => 'making']. When it
     * is done the bytes come back once, with what it really cost — and the cost
     * is written to the ledger at that moment, from Google's own token counts.
     *
     * @return array{status: string, bytes?: string, mime?: string, cost?: float, error?: string}
     */
    /**
     * Make a clip LONGER: continue a clip this service made (by its interaction id) by
     * 3–10 seconds. Google returns the whole, longer clip. Background like startVideo.
     */
    public function extendVideo(string $previousId, string $prompt, int $seconds, array $images = [], string $resolution = '720p', string $aspectRatio = '9:16'): string
    {
        $this->requireKey();
        $input = array_map(fn ($i) => ['type' => 'image', 'data' => $i['base64'], 'mime_type' => $i['mime']], $images);
        $input[] = ['type' => 'text', 'text' => $prompt];
        $res = $this->http(120)->post(self::API_BASE . '/interactions', [
            'model' => env('GEMINI_VIDEO_MODEL', 'gemini-omni-1.2-flash'),
            'previous_interaction_id' => $previousId,
            'input' => $input,
            'response_format' => ['type' => 'video', 'aspect_ratio' => $aspectRatio, 'resolution' => $resolution, 'duration' => max(3, min(10, $seconds)) . 's'],
            'background' => true, 'store' => true,
        ]);
        if (! $res->ok() || ! $res->json('id')) {
            Log::warning('[gemini video extend] ' . $res->status() . ' ' . Str::limit($res->body(), 500));
            throw new RuntimeException((string) ($res->json('error.message') ?: 'The longer part could not be started (' . $res->status() . ').'));
        }

        return (string) $res->json('id');
    }

    public function videoStatus(string $jobId): array
    {
        $this->requireKey();
        set_time_limit(180);
        $res = $this->http(150)->get(self::API_BASE . "/interactions/{$jobId}");
        if (! $res->ok()) {
            Log::warning('[gemini video poll] ' . $res->status() . ' ' . Str::limit($res->body(), 300));
            return ['status' => $res->status() === 404 ? 'failed' : 'making', 'error' => 'Google no longer has that clip.'];
        }
        $j = $res->json() ?? [];
        $state = (string) ($j['status'] ?? '');
        if (in_array($state, ['in_progress', 'queued', 'processing', 'requires_action'], true)) return ['status' => 'making'];
        if ($state !== 'completed') return ['status' => 'failed', 'error' => (string) ($j['error']['message'] ?? "Google ended it as \"{$state}\".")];

        $u = $j['usage'] ?? [];
        $out = collect($u['output_tokens_by_modality'] ?? []);
        $video = (int) ($out->firstWhere('modality', 'video')['tokens'] ?? ($u['total_output_tokens'] ?? 0));
        $cost = ((int) ($u['total_input_tokens'] ?? 0)) / 1e6 * (float) env('AI_OMNI_IN_PER_M', self::OMNI_IN_PER_M)
            + $video / 1e6 * (float) env('AI_VIDEO_OUT_PER_M', self::VIDEO_OUT_PER_M)
            + ((int) ($u['total_thought_tokens'] ?? 0)) / 1e6 * self::OMNI_TEXT_OUT_PER_M;

        foreach (($j['steps'] ?? []) as $step) {
            if (($step['type'] ?? '') !== 'model_output') continue;
            foreach (($step['content'] ?? []) as $c) {
                if (($c['type'] ?? '') !== 'video') continue;
                $bytes = ! empty($c['data']) ? base64_decode($c['data']) : (! empty($c['uri']) ? ($this->downloadFile($c['uri'])['bytes'] ?? '') : '');
                if ($bytes !== '') {
                    self::$lastUsage = ['in' => (int) ($u['total_input_tokens'] ?? 0), 'out' => $video, 'cost' => $cost];
                    $this->logUsage('video', (string) ($j['model'] ?? 'gemini-omni'), round($video / 5792, 1), $cost);

                    return ['status' => 'ready', 'bytes' => $bytes, 'mime' => (string) ($c['mime_type'] ?? 'video/mp4'), 'cost' => $cost];
                }
            }
        }

        return ['status' => 'failed', 'error' => 'Google finished without returning a video — it may have declined the picture.'];
    }

    /** Append a row to the ai_usage_logs cost ledger. Never blocks the call. */
    private function logUsage(string $kind, ?string $model, float $units, float $cost): void
    {
        try {
            \App\Models\AiUsageLog::create([
                'customer_id' => self::$usageContext['customer_id'] ?? null,
                'surface'     => self::$usageContext['surface'] ?? 'other',
                'kind'        => $kind,
                'model'       => $model,
                'units'       => $units,
                'cost'        => $cost,
                // Who inside the surface spent it (the War Room's staff member), when the caller says.
                'meta'        => self::$usageContext['meta'] ?? null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[ai usage log] '.$e->getMessage());
        }
    }

    private function requireKey(): void
    {
        if (empty($this->apiKey)) {
            throw new RuntimeException('GOOGLE_AI_API_KEY is not set.');
        }
    }

    /**
     * Convert our tool definitions (which use OpenAPI-ish `parameters` blocks)
     * into Gemini functionDeclarations.
     */
    private function toolDefsToFunctionDeclarations(array $toolDefs): array
    {
        return array_map(function (array $def) {
            return [
                'name'        => $def['name'],
                'description' => $def['description'] ?? '',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => $def['parameters']['properties'] ?? new \stdClass(),
                    'required'   => $def['parameters']['required'] ?? [],
                ],
            ];
        }, $toolDefs);
    }

    /**
     * Translate our internal message log into the contents[] format Gemini
     * expects. System messages get merged into system_instruction.
     */
    /**
     * A tool call with no arguments arrives as `"args": {}`, which PHP reads as
     * an empty array and would send back as `[]` — a different value, and a
     * rejected request. Put the object back.
     */
    private static function keepObjects(array $part): array
    {
        if (isset($part['functionCall']) && ($part['functionCall']['args'] ?? null) === []) {
            $part['functionCall']['args'] = new \stdClass();
        }

        return $part;
    }

    private function buildPayload(array $messages, array $functionDeclarations): array
    {
        $systemChunks = [];
        $contents = [];
        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';
            if ($role === 'system') {
                $systemChunks[] = $m['content'] ?? '';
                continue;
            }
            if ($role === 'user') {
                $contents[] = ['role' => 'user', 'parts' => [['text' => (string) ($m['content'] ?? '')]]];
                continue;
            }
            if ($role === 'assistant' && ! empty($m['raw_parts'])) {
                // This turn's own tool calls: back to Google byte for byte (see chatWithTools).
                $contents[] = ['role' => 'model', 'parts' => array_map(fn ($p) => self::keepObjects($p), $m['raw_parts'])];
                continue;
            }
            if ($role === 'assistant') {
                $parts = [];
                if (! empty($m['content'])) $parts[] = ['text' => $m['content']];
                foreach ($m['tool_calls'] ?? [] as $tc) {
                    $parts[] = ['functionCall' => [
                        'name' => $tc['name'],
                        'args' => $tc['arguments'] ?? new \stdClass(),
                    ]];
                }
                if (count($parts)) $contents[] = ['role' => 'model', 'parts' => $parts];
                continue;
            }
            if ($role === 'tool' && ! empty($m['tool_results'])) {
                $parts = [];
                foreach ($m['tool_results'] as $tr) {
                    $parts[] = ['functionResponse' => array_filter(['id' => $tr['id'] ?? null]) + [
                        'name'     => $tr['name'],
                        'response' => $this->slimToolResult($tr['result'] ?? [], $tr['name'] ?? ''),
                    ]];
                }
                $contents[] = ['role' => 'user', 'parts' => $parts];
            }
        }

        $payload = [
            'system_instruction' => ['parts' => [['text' => implode("\n\n", array_filter($systemChunks))]]],
            'contents'           => $contents,
            'generationConfig'   => [
                'temperature'     => 0.75,
                'topP'            => 0.95,
                'maxOutputTokens' => 8192,
            ],
        ];
        if (count($functionDeclarations)) {
            $payload['tools'] = [['functionDeclarations' => $functionDeclarations]];
            $payload['toolConfig'] = ['functionCallingConfig' => ['mode' => 'AUTO']];
        }
        return $payload;
    }

    /**
     * Big product payloads break Gemini follow-up turns. Trim the tool
     * response payload to a small subset that keeps the model context
     * useful. Mirrors the Next.js trimToolResultForGemini().
     */
    private function slimToolResult(array $result, string $toolName): array
    {
        if (empty($result['success'])) return $result;
        $data = $result['data'] ?? [];
        $slim = function (array $p) {
            return [
                'id'        => $p['id'] ?? null,
                'handle'    => $p['handle'] ?? null,
                'title'     => $p['title'] ?? null,
                'price'     => $p['price'] ?? null,
                'price_label' => $p['price_label'] ?? null,
                'inStock'   => $p['inStock'] ?? null,
                'thumbnail' => isset($p['thumbnail']) ? substr((string) $p['thumbnail'], 0, 240) : null,
            ];
        };
        if (in_array($toolName, ['search_products', 'get_recommendations'], true)) {
            $key = array_key_exists('products', $data) ? 'products' : 'recommendations';
            $arr = $data[$key] ?? [];
            $slimArr = array_map($slim, array_slice($arr, 0, 12));
            $data[$key] = $slimArr;
            $data['_agent_note'] = "Showing ".count($slimArr).' of '.count($arr).' items (truncated for the model).';
            $result['data'] = $data;
        }
        if ($toolName === 'view_product' && ! empty($data['product'])) {
            $data['product'] = $slim($data['product']);
            $result['data'] = $data;
        }
        return $result;
    }
}
