<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The second photo-editing engine: OpenAI's image edit endpoint.
 *
 * Photoroom takes a list of switches. OpenAI takes one instruction in plain
 * words. So this class reads the same edit settings the run already stores
 * (background, ghost mannequin, ironing, price tag) and writes them out as a
 * prompt. Everything before and after the edit — fetching, rotating, cropping,
 * framing onto the canvas, the JPEG — is still done by EditPhotoItemJob exactly
 * as it is for Photoroom.
 *
 * What OpenAI cannot do here is Photoroom's virtual models, so a photo set to
 * go on a model is still sent to Photoroom (see EditPhotoItemJob).
 *
 * It regenerates the whole image rather than cutting it out, so fine print and
 * small text on a product can drift. The prompt asks it not to; compare on a
 * few products before running a large folder through it.
 */
class OpenAiImageService
{
    private const ENDPOINT = 'https://api.openai.com/v1/images/edits';

    public const ENGINE_PHOTOROOM = 'photoroom';
    public const ENGINE_OPENAI    = 'openai';

    /** What the settings screen offers. */
    public const ENGINES = [
        self::ENGINE_PHOTOROOM => 'Photoroom',
        self::ENGINE_OPENAI    => 'OpenAI (GPT Image)',
    ];

    /** Which engine a set of edits asks for; anything unrecognised is Photoroom. */
    public static function engineFor(array $edits): string
    {
        return ($edits['engine'] ?? null) === self::ENGINE_OPENAI
            ? self::ENGINE_OPENAI
            : self::ENGINE_PHOTOROOM;
    }

    public function isConfigured(): bool
    {
        return filled(config('services.openai.api_key'));
    }

    public function model(): string
    {
        return (string) config('services.openai.image_model', 'gpt-image-2');
    }

    /**
     * Edit one product photograph and return the image bytes (PNG).
     *
     * @throws \RuntimeException with OpenAI's own message when it refuses.
     */
    public function edit(string $imageContent, array $edits, string $filename = 'image.jpg'): string
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('OpenAI is not set up — OPENAI_API_KEY is missing from .env.');
        }

        $info = @getimagesizefromstring($imageContent);
        $mime = $info['mime'] ?? 'image/jpeg';
        $ext  = match ($mime) {
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => 'jpg',
        };

        $transparent = $this->wantsTransparency($edits);

        /*
         * The model sees the photo shrunk to about 1,500 image tokens, so lace
         * reaches it as a blur and it draws a lace of its own: a fine, open
         * chantilly came back as heavy guipure. Sharp close-ups of the same
         * photo, sent alongside it, let it copy the real lace instead.
         */
        $details = config('services.openai.detail_refs', true) ? $this->detailCrops($imageContent) : [];
        $prompt  = $this->buildPrompt($edits);

        if ($details !== []) {
            $prompt .= "\n\nThe first image is the photo to edit. The other images are sharp close-ups of the same photo "
                . '(its top, middle and bottom), sent only so you can see the fine detail. Copy the lace, embroidery, '
                . 'trims and fabric texture from these close-ups exactly: the same lace motifs, the same fineness and '
                . 'openness of the pattern, the same scalloped edges, in the same places. Do not replace the lace with '
                . 'a bolder or different lace. Output one image: the edited first photo.';
        }

        $fields = [
            'model'         => $this->model(),
            'prompt'        => $prompt,
            'size'          => $this->outputSize((int) ($info[0] ?? 0), (int) ($info[1] ?? 0)),
            'quality'       => (string) config('services.openai.image_quality', 'high'),
            'output_format' => 'png',
            'background'    => $transparent ? 'transparent' : 'opaque',
            'n'             => '1',
        ];

        $request = Http::withToken((string) config('services.openai.api_key'))
            ->timeout((int) config('services.openai.timeout', 240))
            ->attach('image[]', $imageContent, pathinfo($filename, PATHINFO_FILENAME) . '.' . $ext, [
                'Content-Type' => $mime,
            ]);

        foreach ($details as $i => $detail) {
            $request = $request->attach('image[]', $detail, 'detail-' . ($i + 1) . '.jpg', ['Content-Type' => 'image/jpeg']);
        }

        $response = $request->post(self::ENDPOINT, $fields);

        if (!$response->successful()) {
            $message = (string) ($response->json('error.message') ?? $response->body());

            Log::warning('OpenAI image edit refused', [
                'status' => $response->status(),
                'model'  => $fields['model'],
                'error'  => $message,
            ]);

            throw new \RuntimeException('OpenAI refused the edit (HTTP ' . $response->status() . '): ' . $message);
        }

        $b64 = $response->json('data.0.b64_json');

        if (!is_string($b64) || $b64 === '') {
            throw new \RuntimeException('OpenAI answered but sent no image back.');
        }

        $image = base64_decode($b64, true);

        if ($image === false || @getimagesizefromstring($image) === false) {
            throw new \RuntimeException('OpenAI sent back something that is not an image.');
        }

        Log::info('OpenAI image edit', [
            'model' => $fields['model'],
            'size'  => $fields['size'],
            'usage' => $response->json('usage'),
        ]);

        return $image;
    }

    /**
     * Three overlapping bands of the photo (top, middle, bottom), each at up to
     * 1536 px, as JPEGs. Empty when the photo is too small to gain anything
     * from a close-up, or cannot be read.
     *
     * @return list<string>
     */
    private function detailCrops(string $imageContent): array
    {
        $src = @imagecreatefromstring($imageContent);

        if (!$src || max(imagesx($src), imagesy($src)) < 2000) {
            return [];
        }

        $W     = imagesx($src);
        $H     = imagesy($src);
        $crops = [];

        foreach ([[0.0, 0.40], [0.30, 0.70], [0.60, 1.0]] as [$from, $to]) {
            $y     = (int) round($H * $from);
            $h     = (int) round($H * ($to - $from));
            $scale = min(1.0, 1536 / max($W, $h));
            $band  = imagecreatetruecolor(max(1, (int) round($W * $scale)), max(1, (int) round($h * $scale)));
            imagecopyresampled($band, $src, 0, 0, 0, $y, imagesx($band), imagesy($band), $W, $h);

            ob_start();
            imagejpeg($band, null, 92);
            $crops[] = (string) ob_get_clean();
        }

        return $crops;
    }

    /**
     * OpenAI's own look at an edit: the original and the result side by side,
     * judged by the same rules as Gemini's check (GeminiService::editCheckPrompt).
     * ['ok' => bool, 'problems' => [...]], or null when it gave no usable answer.
     */
    public function checkEdit(string $originalBytes, string $editedBytes, bool $mannequinShouldBeGone): ?array
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $images = app(ImageProcessingService::class);
        $parts  = [['type' => 'text', 'text' => GeminiService::editCheckPrompt($mannequinShouldBeGone)]];

        foreach ([$originalBytes, $editedBytes] as $bytes) {
            try {
                $bytes = $images->scaleDownForAnalysis($bytes);
            } catch (\Throwable) {
                // send it as it is
            }
            $mime    = (@getimagesizefromstring($bytes))['mime'] ?? 'image/png';
            $parts[] = ['type' => 'image_url', 'image_url' => [
                'url'    => 'data:' . $mime . ';base64,' . base64_encode($bytes),
                'detail' => 'high',
            ]];
        }

        $model = (string) config('services.openai.check_model', 'gpt-5.5');
        $body  = [
            'model'           => $model,
            'messages'        => [['role' => 'user', 'content' => $parts]],
            'response_format' => ['type' => 'json_object'],
        ];

        // The gpt-5 family refuses any temperature but its default.
        if (str_starts_with($model, 'gpt-4')) {
            $body['temperature'] = 0.1;
        }

        try {
            $response = Http::withToken((string) config('services.openai.api_key'))
                ->timeout((int) config('services.openai.check_timeout', 90))
                ->retry(2, 3000, throw: false)
                ->post('https://api.openai.com/v1/chat/completions', $body);
        } catch (\Throwable $e) {
            Log::warning('OpenAI result check failed', ['error' => $e->getMessage()]);

            return null;
        }

        if (!$response->successful()) {
            Log::warning('OpenAI result check refused', [
                'status' => $response->status(),
                'error'  => $response->json('error.message') ?? $response->body(),
            ]);

            return null;
        }

        return GeminiService::readEditCheck((string) $response->json('choices.0.message.content'), $mannequinShouldBeGone);
    }

    /**
     * The edit settings, written out as an instruction.
     *
     * The first paragraph is the one that matters most and is always sent:
     * the product is the thing being sold, so it must come back as it was
     * photographed, not as the model imagines it.
     */
    public function buildPrompt(array $edits): string
    {
        /*
         * Which side, first, and said twice for a back. Back shots came back
         * as fronts even with the instruction lower down: a plain back of a
         * t-shirt or a jumper looks to the model like a front it should
         * complete, so it drew a front neckline on it. The opening line is
         * the one it weighs most.
         */
        $back  = !empty($edits['back_view']);
        $lines = [];

        if ($back) {
            $lines[] = 'BACK VIEW. This photo shows the BACK of the garment, and the result must show the back '
                . 'of the garment too. Do not turn it into a front view: no front neckline or front collar '
                . 'opening, and no buttons, zips, pockets, logos or labels that are not visible in this photo.';
        }

        $ghost = !empty($edits['ghost_mannequin']);

        if ($ghost) {
            /*
             * The task first and in plain words, the way it was asked of Codex,
             * which returned clean results on the very photos this engine
             * fumbled. The earlier opener was a long list of things not to
             * change, ending "add or remove any part of it", and the mannequin's
             * shoulders were read as part of the garment — kept, or grown into
             * straps. Saying what to remove first, and that the mannequin is
             * not the product, leaves nothing to be read that way.
             */
            $lines[] = 'Remove the mannequin from this garment photo and put the garment on a clean background, '
                . 'for an online store catalogue. Remove everything that is not the garment: the mannequin '
                . '(shoulders, neck, torso, arms, legs, base), the stand, hanger and any clamps. Show the garment '
                . 'as if worn by an invisible body (a ghost mannequin shot), keeping its natural worn shape. '
                . 'Keep the garment itself exactly as photographed: the same side facing the camera, the same '
                . 'angle, design, shape, proportions, colours, fabric texture, lace, stitching, trims, zips, '
                . 'prints, logos, labels and any text on it. The garment has only the parts its own fabric shows '
                . 'in the photo: nothing of the mannequin is kept or recoloured into garment, so no straps, '
                . 'sleeves, collar or bodice are added, and the garment ends where its own fabric ends. '
                . 'Show the whole garment, uncropped, centred, with clear space on every side.';

            /*
             * Without this the model treats the photo as a sketch to improve
             * on: a closed lace robe came back opened up, with its centre lace
             * moved to the front edges and a new neckline. The garment is the
             * product, so its design is copied, not redrawn.
             */
            $lines[] = 'Do not redesign the garment. Copy it from the photo: the same cut, neckline, collar, '
                . 'closure and how far it is open, the same lace and pattern in the same places, the same seams, '
                . 'belt and knot, the same length and drape. Only the parts the mannequin covered or showed through '
                . 'are filled in; every part of the garment that is visible stays as it is.';
        } else {
            $lines[] = 'Edit this product photograph for an online store catalogue. Keep the product exactly as '
                . 'photographed: the same side facing the camera, the same angle, shape, proportions, colours, '
                . 'materials, texture, stitching, trims, prints, logos, labels and any text on it. Do not turn it '
                . 'around, flip or mirror it, and do not redraw, restyle, recolour, add or remove any part of the product itself. '
                . 'Show the whole product, uncropped, centred, with clear space on every side.';
        }

        $noun = trim((string) ($edits['segmentation_prompt'] ?? ''));
        if ($noun !== '') {
            $lines[] = "The product is: {$noun}.";
        }

        if ($ghost) {
            $lines[] = $back
                ? 'If, and only if, the garment itself has a collar or neckline that is visible in this photo, '
                    . 'show it from behind where the mannequin\'s neck was. A garment with no collar, neckline, '
                    . 'straps or sleeves in the photo (shorts, briefs, a waist cincher, a skirt) has nothing there: '
                    . 'its top is simply its top edge, and the mannequin\'s neck and shoulders leave no trace.'
                : 'Where the neck or openings show the inside, show the garment\'s own inside fabric there. '
                    . 'Anything printed, drawn or stitched onto the mannequin itself (neckline guide lines, seam '
                    . 'lines, markings on its torso) is not part of the garment and must not become a panel, '
                    . 'camisole, bodice or neckline. Where the mannequin showed through an opening or sheer '
                    . 'fabric, show the garment\'s own inside or the plain background there, without making '
                    . 'the opening any bigger or smaller.';
        } elseif (!empty($edits['flat_lay'])) {
            $lines[] = 'Remove any hanger or mannequin and present the garment as a neat flat lay, seen from '
                . 'directly above.';
        }

        if (!empty($edits['ironing'])) {
            /*
             * Smoothing only. This used to ask for a collar that "sits flat and
             * round" and sides that "hang symmetrically", and the model took
             * that as leave to reshape the garment: necklines, collars and lace
             * came back redesigned.
             */
            $lines[] = 'Make the garment look freshly steamed and pressed: smooth out wrinkles, creases and '
                . 'crumples in the fabric. This is smoothing only: do not change the garment\'s shape, cut, '
                . 'neckline, collar or drape to do it. Keep the fabric\'s own texture and sheen, so it still '
                . 'looks like real cloth, not plastic, and keep every seam, print, trim, label and button '
                . 'exactly where it is.';
        }

        if (!empty($edits['remove_price_tag'])) {
            $lines[] = 'Remove any paper price tag, barcode ticket or swing tag and the string or plastic loop '
                . 'holding it. Keep labels that are sewn or printed onto the product.';
        }

        /*
         * Left alone, the model relights the garment to a "catalogue" look: a
         * mid-grey satin robe came back about a third brighter and paler. The
         * colour has to be held to the photo, not to what looks like a
         * studio shot.
         */
        $lines[] = 'Keep the garment\'s colour, brightness and contrast exactly as in the photo. Do not lighten, '
            . 'brighten, bleach, desaturate or "clean up" the fabric colour; shadows, folds and the sheen of '
            . 'satin or silk keep the same tones as photographed. Only the background becomes clean.';

        /*
         * A sewn-in brand label is tiny, and the model fills it with plausible
         * letters of its own — a robe by one house came back reading another's
         * name. Say so, and give it a way out that is not inventing text.
         */
        $lines[] = 'Any sewn-in or printed label, brand name or other lettering on the product must stay exactly as '
            . 'in the photo, letter for letter, in the same place and size. Never write, change or invent '
            . 'lettering. If a label is too small to read, keep it as a small unreadable label of the same '
            . 'colour and shape rather than writing new letters.';

        /*
         * Set by the job on a second attempt: what was wrong with the first,
         * in the checker's words. A bare retry of the same instruction tends to
         * make the same mistake; being told what it was does not.
         */
        $fix = trim((string) ($edits['retry_problems'] ?? ''));
        if ($fix !== '') {
            $lines[] = 'A previous attempt at this edit was rejected: ' . $fix . '. Correct exactly that. '
                . 'Change nothing else about the product, and add nothing to it.';
        }

        $lines[] = $this->backgroundInstruction($edits);

        if ($back) {
            $lines[] = 'Remember: this is the back of the garment. Show the back.';
        }

        return implode("\n\n", $lines);
    }

    /**
     * The run's Shadow setting, as Photoroom gets it. "None" is the default and
     * means none: the instruction used to allow a contact shadow regardless,
     * and OpenAI took it, under a run set to no shadow.
     */
    private function shadowInstruction(array $edits): string
    {
        return match ((string) ($edits['shadow'] ?? '')) {
            'ai.soft', 'ai.auto-with-overrides' => 'Add a soft, natural shadow under the product.',
            'ai.hard'     => 'Add a crisp, defined shadow under the product.',
            'ai.floating' => 'Add a soft shadow below the product, as if it is floating just above the ground.',
            default       => 'No shadow of any kind: no drop shadow, contact shadow, floor shadow or reflection.',
        };
    }

    private function backgroundInstruction(array $edits): string
    {
        if (array_key_exists('remove_background', $edits) && empty($edits['remove_background'])
            && ($edits['background_mode'] ?? null) !== 'blur') {
            return 'Keep the original background and lighting unchanged.';
        }

        return match ($edits['background_mode'] ?? 'white') {
            'transparent' => 'Remove the background completely, leaving only the product on a transparent '
                . 'background, with no shadow.',
            'custom'      => 'Replace the background with a flat, even, solid colour #'
                . ltrim((string) ($edits['background_color'] ?? 'FFFFFF'), '#')
                . ', with no props, gradient or texture. ' . $this->shadowInstruction($edits),
            'blur'        => 'Keep the original scene behind the product but blur it softly so the product '
                . 'stands out.',
            default       => 'Replace the background with pure, even studio white (#FFFFFF), with no props, '
                . 'gradient or texture. ' . $this->shadowInstruction($edits),
        };
    }

    private function wantsTransparency(array $edits): bool
    {
        return !empty($edits['remove_background'])
            && ($edits['background_mode'] ?? null) === 'transparent';
    }

    /**
     * The size to ask for: the photo's own shape, its longest side at the
     * configured edge.
     *
     * gpt-image-2 accepts any size whose sides are multiples of 16 with an
     * aspect between 1:3 and 3:1. Asking for the photo's own shape means the
     * product is not squeezed into a square and then framed back out of it —
     * the canvas and margins are applied locally afterwards, as with Photoroom.
     */
    public function outputSize(int $width, int $height): string
    {
        $edge = max(1024, min(3840, (int) config('services.openai.image_edge', 2048)));

        if ($width <= 0 || $height <= 0) {
            return "{$edge}x{$edge}";
        }

        $ratio = max(1 / 3, min(3, $width / $height));

        [$w, $h] = $ratio >= 1
            ? [$edge, $edge / $ratio]
            : [$edge * $ratio, $edge];

        // The model's pixel-count range: 655,360 to 8,294,400 (3840x2160).
        $pixels = $w * $h;
        if ($pixels > 8_000_000 || $pixels < 700_000) {
            $scale = sqrt(($pixels > 8_000_000 ? 8_000_000 : 700_000) / $pixels);
            [$w, $h] = [$w * $scale, $h * $scale];
        }

        $snap = fn (float $v) => max(16, (int) (round($v / 16) * 16));

        return $snap($w) . 'x' . $snap($h);
    }
}
