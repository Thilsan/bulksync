<?php

namespace App\Services;

use App\Exceptions\GeminiQuotaException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiService
{
    private string $apiKey = '';

    /**
     * The model in use, shared by every instance in the process.
     *
     * Google retires models for new accounts without warning — gemini-2.5-flash
     * answers 404 "no longer available to new users" on a recent key — and every
     * Gemini feature here went quiet with it. So the name is configuration
     * (GEMINI_MODEL), and a retired model switches itself to the fallback
     * (GEMINI_FALLBACK_MODEL) the first time Google says so.
     */
    private static ?string $model = null;

    private function model(): string
    {
        return self::$model ??= (string) config('services.gemini.model', 'gemini-2.5-flash');
    }

    private function endpoint(): string
    {
        return 'https://generativelanguage.googleapis.com/v1beta/models/' . $this->model() . ':generateContent';
    }

    /** True, after switching, when the response says the model has been retired. */
    private function switchedFromRetiredModel(\Illuminate\Http\Client\Response $response): bool
    {
        if ($response->status() !== 404 || !str_contains($response->body(), 'no longer available')) {
            return false;
        }

        $fallback = (string) config('services.gemini.fallback_model', 'gemini-3.5-flash');

        if ($fallback === '' || $fallback === $this->model()) {
            return false;
        }

        Log::warning('Gemini model retired for this key; switching', ['from' => $this->model(), 'to' => $fallback]);
        self::$model = $fallback;

        return true;
    }

    /**
     * When the last request went out, as a float timestamp. Static so the pacing
     * holds across every instance in one queue worker — the throttle is about the
     * API's limit, not about one object's lifetime.
     */
    private static float $lastRequestAt = 0.0;

    public function __construct(private readonly ImageProcessingService $imageProcessor)
    {
        $this->apiKey = config('services.gemini.api_key') ?? '';
    }

    /**
     * Download image from URL and generate product content using Gemini Vision.
     *
     * @return array{description: string, meta_title: string, meta_description: string, alt_text: string}|null
     */
    public function generateFromImageUrl(string $imageUrl, string $productTitle = '', string $vendor = '', string $productType = '', array $tags = [], array $collections = [], string $sku = '', string $storeName = '', string $existingDescription = '', string $existingMaterial = '', array $existingFeatures = [], array $searchQueries = []): ?array
    {
        try {
            $imageContent = $this->downloadImage($imageUrl);
            if (!$imageContent) return null;

            return $this->generateFromImageBytes($imageContent, $productTitle, $vendor, $productType, $tags, $collections, $sku, $storeName, $existingDescription, $existingMaterial, $existingFeatures, $searchQueries);
        } catch (GeminiQuotaException $e) {
            // Not this image's problem — the account is out. Let it stop the run.
            throw $e;
        } catch (\Throwable $e) {
            Log::error('GeminiService::generateFromImageUrl failed', ['url' => $imageUrl, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Generate product content from raw image bytes.
     *
     * @return array{description: string, meta_title: string, meta_description: string, alt_text: string}|null
     */
    public function generateFromImageBytes(string $imageBytes, string $productTitle = '', string $vendor = '', string $productType = '', array $tags = [], array $collections = [], string $sku = '', string $storeName = '', string $existingDescription = '', string $existingMaterial = '', array $existingFeatures = [], array $searchQueries = []): ?array
    {
        $imageBytes = $this->shrinkForApi($imageBytes);
        $mimeType   = $this->detectMimeType($imageBytes);
        $base64     = base64_encode($imageBytes);

        $context = [];
        if ($productTitle)   $context[] = "Product title: \"{$productTitle}\"";
        if ($sku)            $context[] = "SKU: \"{$sku}\"";
        if ($vendor)         $context[] = "Brand/vendor: \"{$vendor}\"";
        if ($productType)    $context[] = "Product type/category: \"{$productType}\"";
        if ($storeName)      $context[] = "Store name: \"{$storeName}\" (based in Qatar)";
        if (!empty($tags))        $context[] = "Tags on this product (context only — never list tags in your output): " . implode(', ', $tags);
        if (!empty($collections)) $context[] = "Collections this product ALREADY belongs to (do not repeat these as new suggestions): " . implode(', ', $collections);
        if ($existingMaterial)    $context[] = "CONFIRMED material (from store data, not a guess): \"{$existingMaterial}\" — use this exact material, do not visually guess a different one.";
        if (!empty($existingFeatures)) $context[] = "CONFIRMED features already on file (from store data): " . implode(', ', $existingFeatures);
        // What people actually typed to reach this page, straight from Search
        // Console. Without it the model writes a description of a photograph;
        // with it, it writes an answer to something somebody searched for.
        if (!empty($searchQueries)) $context[] = "REAL search terms people already use to find this exact product page, most-used first (from Google Search Console — these are facts about demand, not descriptions of the product): " . implode(', ', $searchQueries);
        if ($existingDescription) {
            $plainExisting = trim(strip_tags($existingDescription));
            if ($plainExisting) $context[] = "Existing product description already on the store (for reference only — may be outdated or inaccurate, do not copy blindly, but stay consistent with any facts here that you can also visually confirm):\n\"{$plainExisting}\"";
        }
        $contextBlock = $context ? implode("\n", $context) . "\n\n" : '';

        $prompt = "Look carefully at this image and describe ONLY the product itself — not the photo.

{$contextBlock}Product-only focus rules (critical):
- This image may show the product on a model, mannequin, or in a lifestyle setting. Describe ONLY the product (the garment/item itself) — completely ignore and never mention the model/person, their pose, face, expression, hairstyle, body, skin, or any body part.
- Ignore and never mention the background, setting, studio backdrop, lighting, or photo composition.
- Ignore and never mention any other item in the photo that is not the product itself (e.g. if this is a top or shorts, do not mention shoes, socks, jewelry, or other garments the model happens to be wearing, unless they are explicitly part of the same product/set being sold).
- Write as if describing the product laid flat or on a hanger, purely from a product-catalog perspective.

Writing style rules (apply to every field below):
- Use British English spelling throughout (e.g. colour, favourite, personalise, grey, fibre, moisturiser) — never American spelling.
- Do NOT use generic marketing clichés or vague filler phrases such as \"a true embodiment of\", \"timeless sophistication\", \"perfect for every occasion\", \"elevate your style\", \"must-have\", \"effortlessly chic\", \"the epitome of\", or similar stock phrases. Every sentence must state a specific, concrete visual fact about the product instead of a vague compliment.
- Vary how paragraphs open — do not default to \"This product...\" or \"These [item]...\" every time. Use different natural sentence structures.
- NEVER reference the image, photo, or picture itself (e.g. never write \"as shown in the image\", \"this photo displays\", \"pictured here\"). Write as a direct product description, not as a description of a photograph.
- NEVER use HTML entities (e.g. \"&nbsp;\", \"&amp;\", \"&#39;\"). Use plain characters only (a normal space, the word \"and\", a normal apostrophe). Only HTML tags allowed are <p>, <strong>, <ul>, <li>.

Search terms rule (only applies if REAL search terms were listed above):
- Those terms are what people actually type. Where a term names something the product genuinely is, prefer that wording over a synonym — write \"cabin suitcase\" rather than \"compact travel case\" if that is what people search for.
- Work them in naturally, and only where they fit the sentence. Never list them, never repeat one to force it in, and never bend a sentence around a term. Two or three used well beats all of them crammed in.
- They never override the accuracy rules. If a term describes something this product is NOT, ignore it completely — a search term is evidence of what people want, not evidence about this product.
- They never override the color-neutral rule either: a search term naming a color must not put that color into \"description\", \"meta_title\", \"meta_description\" or \"title\".

Color-neutral rule (critical — this product likely comes in multiple color options, and this photo shows only one of them):
- The \"description\", \"meta_title\", \"meta_description\", and \"title\" fields below are shared across EVERY color variant of this product, not just the one shown in this photo. NEVER name or imply a specific color in those four fields (no \"red\", \"navy\", \"the elegant white...\", etc.) — describe silhouette, pattern, finish, texture, and material instead.
- The ONLY exception is \"alt_text\": that field describes this exact photo for accessibility, so it SHOULD name the actual color visible in this image.

Strict accuracy rules:
- Base every statement strictly on visible evidence of the product: shape, visible material/texture, visible parts (e.g. wheels, straps, zippers, handles, buttons, stitching, pockets, logos, patterns) — never its color, per the color-neutral rule above.
- Do NOT invent specifications, materials, capacity, technology, or features that cannot be visually confirmed (e.g. don't say \"waterproof\" or \"lightweight\" unless it's visibly obvious).
- The Brand/vendor, Product title, tags, and collections above (if given) are confirmed real data from the store — use them to determine facts like Gender or Category, but do not invent a brand, gender, or category that isn't supported by that context or clearly visible.
- If a CONFIRMED material is given above, use that exact material in the description and specifications — do NOT visually guess a different material, even if the photo looks like it could be something else. If NO CONFIRMED material was given above, visually identify the material yourself from the photo instead (e.g. \"Cotton\", \"Leather\", \"Denim\", \"Knit Fabric\") based strictly on visible texture, weave, or sheen — only state it if reasonably confident, otherwise omit it rather than guessing. If a CONFIRMED features list is given above, treat those as real facts already established — you can restate them and may add more visible features on top, but never contradict them.
- This store does NOT sell genuine/solid precious metals. Many products merely have a gold-, silver-, or rose-gold-toned finish or plating over a base metal. NEVER describe a product as \"solid gold\", \"pure gold\", \"genuine gold\", or similar — even if it looks shiny and gold-colored in the photo. If the CONFIRMED material or product title says something like \"18K Gold Finished\" or \"Gold-Plated\", use that exact wording (it means a finish/plating, not solid metal). If no material is confirmed and the item merely looks gold-coloured, describe it as \"gold-toned\" or \"gold-finished\" — never imply it is the solid precious metal itself.
- If an existing product description was given above, treat it only as a hint, never as ground truth — it may be outdated, generic, or wrong. Write your own fresh description grounded in the image, but don't contradict a fact from it that you can also visually confirm.
- If unsure about a detail, omit it rather than guessing.
- Do not repeat the same claim in different words to pad length.

Return a JSON object with exactly these fields:

- \"description\": HTML content structured EXACTLY like this. Remember: describe the PRODUCT only — never the model, pose, background, or unrelated items in the photo.
  HARD LIMIT: the entire description, including all HTML tags, must not exceed 1000 characters total. Prioritize the most distinctive, important details and keep sentences concise so it fits — but the HTML must always be well-formed and complete (never cut off a tag or sentence mid-way to hit the limit; shorten the content itself instead).
  1. 2-3 concise narrative paragraphs (<p> tags) in flowing marketing prose, each focused on a different visual aspect of the product:
     - Paragraph 1: overall silhouette, shape, and first impression of the product's style.
     - Paragraph 2: finish and visible material/texture of the product (e.g. sheen, grain, weave) — do not name the specific color, per the color-neutral rule above.
     - Paragraph 3 (only if space allows within the 1000-character limit): distinctive visible design details of the product — hardware, stitching, embellishments, patterns, closures, trims, logos, or construction techniques you can actually see on it.
     Every claim must stay strictly grounded in what's visible on the product or in the confirmed context above — never invent a detail you cannot see, and never describe the model/background/other items.
  2. A heading: <p><strong>SPECIFICATIONS</strong></p>
  3. A bullet list <ul><li>...</li></ul> containing:
     - \"Brand: {{vendor}}\" as the first bullet, only if brand/vendor was given above.
     - \"Material: {{material}}\" as the next bullet: if a CONFIRMED material was given above, use that exact value verbatim, never a visually-guessed one. If no CONFIRMED material was given, include this bullet only if you can visually identify the material with reasonable confidence from the photo (e.g. \"Cotton\", \"Leather\", \"Knit Fabric\") — omit the bullet entirely if it cannot be confidently determined visually. Never include a percentage composition breakdown either way — state the material name(s) only.
     - \"Gender: {{Women/Men/Unisex/Kids}}\" as the next bullet, only if clearly indicated by the product title, type, tags, or collections above (e.g. a tag or collection name containing \"Women\", \"Men\", \"Kids\") — omit entirely if not determinable.
     - 3-5 more bullets, each a short factual highlight restating a visible detail or craftsmanship point already covered in the paragraphs above (construction technique, notable visible feature, finish — plus any CONFIRMED features given above; never a color, per the color-neutral rule above). Do not introduce new unverified facts in the bullets.
  Stay within the 1000-character total limit — trim paragraph count, sentence length, or bullet count as needed to fit, always keeping valid, complete HTML.
- \"meta_title\": An SEO page title (max 60 characters) that accurately reflects the product type and its main visible style/design attribute (e.g. silhouette, pattern, material) — no mention of model/background, and never a specific color, per the color-neutral rule above.
- \"meta_description\": An SEO meta description (max 160 characters) summarizing only the product's visible/confirmed attributes — no mention of model/background, and never a specific color, per the color-neutral rule above. If a store name was given above, naturally work the store name and \"Qatar\" into the sentence (e.g. \"...available at {{store name}} in Qatar.\") while staying within 160 characters — shorten the product details if needed to fit both in.
- \"alt_text\": A concise, literal description of the PRODUCT itself for accessibility (max 125 characters) — e.g. \"Light blue relaxed-fit shorts with side pockets and elasticated waistband\". Unlike the fields above, this one SHOULD name the actual color shown in THIS photo, since it describes this specific image, not the whole product across all its color variants. Do NOT describe a person/model wearing it, their pose, or the background — describe the garment/item as if on its own. If the product has two or more similar parts (e.g. two ends of a bracelet, a pair of earrings), do NOT assume they look the same — describe only what THIS specific image actually shows, which may be a back/reverse angle where the parts genuinely differ.
- \"title\": A clear, accurate SEO-friendly product title (max 80 characters) reflecting brand, product type, and main visible style/design attribute — grounded in the same accuracy rules as everything else, and never a specific color, per the color-neutral rule above. This is a SUGGESTION for the merchant to review, not automatically applied.

Return only valid JSON. No markdown, no code blocks, no extra text.";

        $payload = [
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => ['mime_type' => $mimeType, 'data' => $base64]],
                ],
            ]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature'      => 0.15,
            ],
        ];

        $response = $this->postWithRetry($payload);
        if (!$response) return null;

        $text = $response->json('candidates.0.content.parts.0.text') ?? '';
        if (!$text) return null;

        $data = json_decode($text, true);
        if (!is_array($data)) return null;

        return [
            'description'      => trim($data['description'] ?? ''),
            'meta_title'       => mb_substr(trim($data['meta_title'] ?? ''), 0, 60),
            'meta_description' => mb_substr(trim($data['meta_description'] ?? ''), 0, 160),
            'alt_text'         => mb_substr(trim($data['alt_text'] ?? ''), 0, 125),
            'title'            => mb_substr(trim($data['title'] ?? ''), 0, 80),
        ];
    }

    /**
     * Write the SEO content for a collection page.
     *
     * A collection has no photograph, so the evidence is what it contains: the
     * titles of the products inside it say what the page is about far more
     * reliably than its own name, which is often a single word.
     *
     * Collection pages are also a different job from product pages. A product
     * page competes for a model name; a collection page competes for the
     * category term somebody actually types — "cabin luggage qatar" — so the
     * copy here is deliberately broader.
     *
     * @param  list<array{title: string, type: string, vendor: string}>  $products
     * @return array{description: string, meta_title: string, meta_description: string}|null
     */
    public function generateForCollection(
        string $collectionTitle,
        string $existingDescription = '',
        array $products = [],
        string $storeName = '',
        array $searchQueries = [],
    ): ?array {
        if (trim($collectionTitle) === '') {
            return null;
        }

        $context = ["Collection name: \"{$collectionTitle}\""];

        if ($storeName) {
            $context[] = "Store name: \"{$storeName}\" (based in Qatar)";
        }

        if (!empty($products)) {
            $titles = array_slice(array_values(array_filter(array_column($products, 'title'))), 0, 12);
            if ($titles) {
                $context[] = "Products actually in this collection (this is the evidence of what the page is about — there is no photograph):\n- " . implode("\n- ", $titles);
            }

            $types = array_values(array_unique(array_filter(array_column($products, 'type'))));
            if ($types) {
                $context[] = "Product types present: " . implode(', ', array_slice($types, 0, 10));
            }

            $vendors = array_values(array_unique(array_filter(array_column($products, 'vendor'))));
            if ($vendors) {
                $context[] = "Brands present: " . implode(', ', array_slice($vendors, 0, 10));
            }
        }

        if ($searchQueries) {
            $context[] = "REAL search terms people already use to reach this collection page, most-used first (from Google Search Console — facts about demand, not about the products): " . implode(', ', $searchQueries);
        }

        $plainExisting = trim(strip_tags($existingDescription));
        if ($plainExisting !== '') {
            $context[] = "Existing collection description already on the store (draw on its facts, but rephrase and improve rather than copy verbatim):\n\"{$plainExisting}\"";
        }

        $contextBlock = implode("\n", $context) . "\n\n";

        $prompt = "Write the on-page SEO content for an e-commerce COLLECTION page (a category listing page, not a single product).

{$contextBlock}What a collection page is for:
- It lists many products of one kind. Somebody reaching it typed a category, not a model name — \"cabin luggage\", \"women's watches\", \"travel accessories\" — so the copy must describe the CATEGORY and what the shopper will find here.
- Never describe one individual product, never name a single product, and never write as though there is a photograph.

Writing style rules:
- Use British English spelling throughout (e.g. colour, favourite, personalise, grey, fibre) — never American spelling.
- Do NOT use generic marketing clichés or vague filler such as \"a true embodiment of\", \"timeless sophistication\", \"perfect for every occasion\", \"elevate your style\", \"must-have\", \"curated selection of\", \"the epitome of\".
- NEVER use HTML entities (e.g. \"&nbsp;\", \"&amp;\"). Use plain characters only. The only HTML tags allowed are <p>, <strong>, <ul>, <li>.

Search terms rule (only applies if REAL search terms were listed above):
- Those terms are what people actually type. Where a term names the category this page genuinely is, prefer that wording over a synonym.
- Work them in naturally, and only where they fit. Never list them, never repeat one to force it in. Two or three used well beats all of them crammed in.
- If a term describes something this collection does NOT contain, ignore it completely.

Strict accuracy rules:
- Base every statement on the collection name and the products listed above. Do NOT invent product types, brands, materials, price points, or claims about stock, delivery, returns, warranty or exclusivity.
- Do not state how many products the collection holds — the number changes and the copy does not.
- If the evidence is thin, write something honest and general rather than inventing specifics.

Return a JSON object with exactly these fields:

- \"description\": HTML content for the collection page, MAXIMUM 700 characters including all tags.
  1. Two short paragraphs (<p> tags): what this collection covers, and what distinguishes the range within it (styles, formats, use cases, brands present) — all grounded in the products listed above.
  2. Nothing else. No specifications block and no bullet list — a collection page has no single set of specifications.
  Keep the HTML valid and complete; shorten the content itself rather than cutting a tag.
- \"meta_title\": An SEO page title, MAXIMUM 60 characters, built around the CATEGORY term a shopper would type. Include the category and, where it fits, the country or store — e.g. \"Cabin Luggage and Carry-On Suitcases in Qatar\". Never a single bare word.
- \"meta_description\": An SEO meta description, MAXIMUM 160 characters, saying what the shopper will find on this page. If a store name was given above, naturally work the store name and \"Qatar\" in while staying within 160 characters.

Return only valid JSON. No markdown, no code blocks, no extra text.";

        $payload = [
            'contents' => [[
                'parts' => [['text' => $prompt]],
            ]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature'      => 0.15,
            ],
        ];

        $response = $this->postWithRetry($payload);
        if (!$response) return null;

        $text = $response->json('candidates.0.content.parts.0.text') ?? '';
        if (!$text) return null;

        $data = json_decode($text, true);
        if (!is_array($data)) return null;

        return [
            'description'      => trim($data['description'] ?? ''),
            'meta_title'       => mb_substr(trim($data['meta_title'] ?? ''), 0, 60),
            'meta_description' => mb_substr(trim($data['meta_description'] ?? ''), 0, 160),
        ];
    }

    /**
     * Generate description/meta content with NO image at all — used when a
     * product has zero images in Shopify. Grounded strictly in confirmed store
     * data (title, vendor, type, tags, collections, existing description);
     * never invents visual details since there's nothing to look at. No alt
     * text is produced here — alt text belongs to an image, and there isn't one.
     *
     * @return array{description: string, meta_title: string, meta_description: string}|null
     */
    public function generateFromTextOnly(string $productTitle = '', string $vendor = '', string $productType = '', array $tags = [], array $collections = [], string $sku = '', string $storeName = '', string $existingDescription = '', string $existingMaterial = '', array $existingFeatures = [], array $searchQueries = []): ?array
    {
        $context = [];
        if ($productTitle)   $context[] = "Product title: \"{$productTitle}\"";
        if ($sku)            $context[] = "SKU: \"{$sku}\"";
        if ($vendor)         $context[] = "Brand/vendor: \"{$vendor}\"";
        if ($productType)    $context[] = "Product type/category: \"{$productType}\"";
        if ($storeName)      $context[] = "Store name: \"{$storeName}\" (based in Qatar)";
        if (!empty($tags))        $context[] = "Tags on this product (context only — never list tags in your output): " . implode(', ', $tags);
        if (!empty($collections)) $context[] = "Collections this product ALREADY belongs to (do not repeat these as new suggestions): " . implode(', ', $collections);
        if ($existingMaterial)    $context[] = "CONFIRMED material (from store data): \"{$existingMaterial}\"";
        if (!empty($existingFeatures)) $context[] = "CONFIRMED features already on file (from store data): " . implode(', ', $existingFeatures);
        // What people actually typed to reach this page, straight from Search
        // Console. Without it the model writes a description of a photograph;
        // with it, it writes an answer to something somebody searched for.
        if (!empty($searchQueries)) $context[] = "REAL search terms people already use to find this exact product page, most-used first (from Google Search Console — these are facts about demand, not descriptions of the product): " . implode(', ', $searchQueries);
        if ($existingDescription) {
            $plainExisting = trim(strip_tags($existingDescription));
            if ($plainExisting) $context[] = "Existing product description already on the store (you may draw on its facts, but rephrase and improve rather than copy verbatim):\n\"{$plainExisting}\"";
        }

        if (empty($context)) return null; // nothing at all to work with

        $contextBlock = implode("\n", $context) . "\n\n";

        $prompt = "No product image is available for this item. Write e-commerce content based ONLY on the confirmed store data below.

{$contextBlock}Writing style rules (apply to every field below):
- Use British English spelling throughout (e.g. colour, favourite, personalise, grey, fibre, moisturiser) — never American spelling.
- Do NOT use generic marketing clichés or vague filler phrases such as \"a true embodiment of\", \"timeless sophistication\", \"perfect for every occasion\", \"elevate your style\", \"must-have\", \"effortlessly chic\", \"the epitome of\", or similar stock phrases.
- Vary how paragraphs open — do not default to \"This product...\" or \"These [item]...\" every time.
- NEVER reference an image, photo, or picture (there isn't one for this product) — write as a direct product description.
- NEVER use HTML entities (e.g. \"&nbsp;\", \"&amp;\", \"&#39;\"). Use plain characters only. Only HTML tags allowed are <p>, <strong>, <ul>, <li>.

Search terms rule (only applies if REAL search terms were listed above):
- Those terms are what people actually type. Where a term names something the product genuinely is, prefer that wording over a synonym — write \"cabin suitcase\" rather than \"compact travel case\" if that is what people search for.
- Work them in naturally, and only where they fit the sentence. Never list them, never repeat one to force it in, and never bend a sentence around a term. Two or three used well beats all of them crammed in.
- They never override the accuracy rules. If a term describes something this product is NOT, ignore it completely — a search term is evidence of what people want, not evidence about this product.
- They never override the color-neutral rule either: a search term naming a color must not put that color into \"description\", \"meta_title\", \"meta_description\" or \"title\".

Color-neutral rule (critical — this product likely comes in multiple color options, and none is confirmed here): the \"description\", \"meta_title\", \"meta_description\", and \"title\" fields are shared across EVERY color variant of this product. Do not name or invent any color, even one that seems implied by the title or existing description, unless it is the product's own name for a finish (e.g. \"Gold-Plated\" as a material, not a color) — describe silhouette, material, and category instead.

Strict accuracy rules (critical — there is no image, so extra caution applies):
- Base every statement ONLY on the confirmed data given above (title, brand, product type, tags, collections, existing description). Do NOT invent colour, material, texture, pattern, shape, or any other visual specific you have no evidence for — you cannot see this product.
- If the title or existing description implies a fact (e.g. the title says \"Leather Jacket\", so material is leather), you may state it, but do not add further unverified detail on top of it.
- This store does NOT sell genuine/solid precious metals. NEVER describe a product as \"solid gold\", \"pure gold\", \"genuine gold\", or similar. If the CONFIRMED material or product title says something like \"18K Gold Finished\" or \"Gold-Plated\", use that exact wording (it means a finish/plating, not solid metal) — never upgrade it to imply solid precious metal.
- If there is not enough information to write something concrete, keep that sentence general rather than guessing specifics.

Return a JSON object with exactly these fields:

- \"description\": HTML content structured EXACTLY like this:
  HARD LIMIT: the entire description, including all HTML tags, must not exceed 1000 characters total.
  1. 2-3 concise narrative paragraphs (<p> tags) — general, honest copy grounded only in the confirmed data above, never claiming specific visual details you don't have evidence for.
  2. A heading: <p><strong>SPECIFICATIONS</strong></p>
  3. A bullet list <ul><li>...</li></ul> containing:
     - \"Brand: {{vendor}}\" as the first bullet, only if brand/vendor was given above.
     - \"Material: {{material}}\" as the next bullet, only if a CONFIRMED material was given above.
     - \"Gender: {{Women/Men/Unisex/Kids}}\" as the next bullet, only if clearly indicated by the product title, type, tags, or collections above — omit entirely if not determinable.
     - Additional bullets only for facts clearly supported by the confirmed data above (e.g. product type, category, CONFIRMED features) — do not invent visual specifics as bullets.
  Always keep valid, complete HTML.
- \"meta_title\": An SEO page title (max 60 characters) based on the confirmed product title/type/brand.
- \"meta_description\": An SEO meta description (max 160 characters) summarizing only the confirmed attributes. If a store name was given above, naturally work the store name and \"Qatar\" into the sentence while staying within 160 characters.
- \"title\": A clear, accurate SEO-friendly product title (max 80 characters) based only on the confirmed data above. This is a SUGGESTION for the merchant to review, not automatically applied.

Return only valid JSON. No markdown, no code blocks, no extra text.";

        $payload = [
            'contents' => [[
                'parts' => [['text' => $prompt]],
            ]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature'      => 0.15,
            ],
        ];

        $response = $this->postWithRetry($payload);
        if (!$response) return null;

        $text = $response->json('candidates.0.content.parts.0.text') ?? '';
        if (!$text) return null;

        $data = json_decode($text, true);
        if (!is_array($data)) return null;

        return [
            'description'      => trim($data['description'] ?? ''),
            'meta_title'       => mb_substr(trim($data['meta_title'] ?? ''), 0, 60),
            'meta_description' => mb_substr(trim($data['meta_description'] ?? ''), 0, 160),
            'title'            => mb_substr(trim($data['title'] ?? ''), 0, 80),
        ];
    }

    /**
     * Lightweight alt-text-only generation for additional gallery images
     * (used when a product has more than one image — the hero image's alt
     * text already comes from generateFromImageBytes/Url).
     */
    public function generateAltTextFromUrl(string $imageUrl, string $productTitle = ''): ?string
    {
        try {
            $imageContent = $this->downloadImage($imageUrl);
            if (!$imageContent) return null;

            return $this->generateAltTextFromBytes($imageContent, $productTitle);
        } catch (GeminiQuotaException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('GeminiService::generateAltTextFromUrl failed', ['url' => $imageUrl, 'error' => $e->getMessage()]);
            return null;
        }
    }

    public function generateAltTextFromBytes(string $imageBytes, string $productTitle = ''): ?string
    {
        $imageBytes = $this->shrinkForApi($imageBytes);
        $mimeType   = $this->detectMimeType($imageBytes);
        $base64     = base64_encode($imageBytes);

        $titleHint = $productTitle ? " Product title for context: \"{$productTitle}\"." : '';

        $prompt = "Look at this image and write a concise, literal accessibility alt text describing ONLY the product itself (max 125 characters).{$titleHint}
This image may show the product on a model, mannequin, or lifestyle setting — describe ONLY the product/garment (its color, style, visible material, and design details). Do NOT mention the model/person, their pose, face, body, or the background/setting. Do not invent details that aren't visible on the product. Never reference the image/photo itself (e.g. never write \"shown in the image\" or \"pictured\") — describe the product directly.
If the product has two or more similar parts (e.g. two ends of a bracelet, a pair of earrings, two straps), do NOT assume they look the same — describe each part only as it actually appears in THIS photo. This image may show a different angle (e.g. a back/reverse view) where the parts genuinely look different from other photos of the same product — describe what you actually see here, not what would be typical or symmetric.
This store does NOT sell genuine/solid precious metals — if something looks gold/silver/rose-gold coloured, describe it as \"gold-toned\" or \"gold-finished\", never as \"gold\", \"solid gold\", or \"genuine gold\".
Return a JSON object: {\"alt_text\": \"...\"}. No markdown, no code blocks, no extra text.";

        $payload = [
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => ['mime_type' => $mimeType, 'data' => $base64]],
                ],
            ]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature'      => 0.15,
            ],
        ];

        $response = $this->postWithRetry($payload);
        if (!$response) return null;

        $text = $response->json('candidates.0.content.parts.0.text') ?? '';
        if (!$text) return null;

        $data = json_decode($text, true);
        if (!is_array($data)) return null;

        return mb_substr(trim($data['alt_text'] ?? ''), 0, 125);
    }

    /**
     * Look at the original photograph and a Ghost Mannequin redraw side by
     * side, and say whether the redraw still shows the same garment — same
     * design, cut and pattern, allowed to differ only in the way a stand
     * coming out from underneath it would naturally change some folds — or
     * whether it has turned into a different garment wearing the right
     * silhouette.
     *
     * Exists because GhostCompositeService's mask_coverage check, the
     * pixel-difference measurement behind the 'redrawn' verdict, cannot tell
     * those two apart on a heavily draped or sheer fabric. A ruffled chiffon
     * dress, photographed from the front and the back, was measured at 72.0%
     * and 74.6% different from its own original and refused both times —
     * not because the redraw had reinvented the dress, but because loose,
     * translucent, multi-layered fabric moves and re-drapes by a large
     * margin even when faithfully redrawn, in a way a plain jersey dress
     * does not. A blind percentage does not know the difference between
     * that and the actual failure it was built to catch — a smocked blouse
     * measured at 87.8% because the redraw had reworked its pattern outright.
     * Only a look at what the garment actually is can tell those apart, which
     * is what this asks for instead of trusting the number alone.
     *
     * Used only where the operator has already opted in to keeping a recut
     * redraw for this run — never on 'moved', which stays refused however
     * this answers, since keeping the photograph's own position was the one
     * thing the redraw prompt promised in exchange for being allowed to run
     * at all.
     *
     * @return bool|null true if the same garment, false if a different one,
     *                    null if Gemini could not be asked or would not say
     *                    — treated by the caller as "cannot confirm", the
     *                    same as false, since a refusal it cannot explain is
     *                    the safe default here.
     */
    public function confirmSameGarment(string $originalBytes, string $redrawBytes): ?bool
    {
        $originalBytes = $this->shrinkForApi($originalBytes);
        $redrawBytes   = $this->shrinkForApi($redrawBytes);

        $prompt = "You will see two photographs of a garment. The FIRST image is the original photograph, showing the garment on a mannequin, dress form, hanger or stand. The SECOND image is a redraw of the same photograph with that stand digitally removed.

Decide whether the SECOND image still shows the same garment as the FIRST — same design, cut, silhouette, pattern, trim and construction — or whether it has become a noticeably different garment.

Judge it the way a shopper comparing the listing photo to the item that arrived would: ordinary differences in how loose or sheer fabric happens to drape, fold or fall once a stand is no longer holding it in place are expected and NOT a reason to say \"different\" — a full skirt, a ruffle, a sheer layer or a train can look substantially reshaped in outline while still being the exact same dress. Only say \"different\" if the actual garment has changed: a different neckline, sleeve, length, pattern, trim, layering or overall design than the first photo shows.

Return a JSON object with exactly one field:
- \"same_garment\": true if the second image is the same garment as the first, false if it has become a different garment.

Return only valid JSON. No markdown, no code blocks, no extra text.";

        $payload = [
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => [
                        'mime_type' => $this->detectMimeType($originalBytes),
                        'data'      => base64_encode($originalBytes),
                    ]],
                    ['inline_data' => [
                        'mime_type' => $this->detectMimeType($redrawBytes),
                        'data'      => base64_encode($redrawBytes),
                    ]],
                ],
            ]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature'      => 0.1,
            ],
        ];

        $response = $this->postWithRetry($payload);
        if (!$response) return null;

        $text = $response->json('candidates.0.content.parts.0.text') ?? '';
        if (!$text) return null;

        $data = json_decode($text, true);
        if (!is_array($data) || !array_key_exists('same_garment', $data)) return null;

        return (bool) $data['same_garment'];
    }

    /**
     * Compare an OpenAI-edited product photo with the photograph it came from,
     * and say whether it can be trusted.
     *
     * OpenAI redraws the whole picture, so it can hand back something that
     * looks clean and is wrong: straps grown from a mannequin's shoulders, a
     * hem that lost its lace, a colour a shade off, a mannequin's shoulder
     * left standing. Nothing else in the pipeline looks at the result, and
     * every edit is paid for, so this is the one look before a person does.
     *
     * One call for all of it, rather than one per question: the images are
     * the cost, not the questions.
     *
     * @return array{ok: bool, problems: list<string>}|null  null when Gemini
     *         could not be asked or would not say — the caller then keeps the
     *         result unchecked rather than guessing either way.
     */
    public function checkOpenAiEdit(string $originalBytes, string $editedBytes, bool $mannequinShouldBeGone): ?array
    {
        $originalBytes = $this->shrinkForApi($originalBytes);
        $editedBytes   = $this->shrinkForApi($editedBytes);

        $prompt = self::editCheckPrompt($mannequinShouldBeGone);

        $payload = [
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => [
                        'mime_type' => $this->detectMimeType($originalBytes),
                        'data'      => base64_encode($originalBytes),
                    ]],
                    ['inline_data' => [
                        'mime_type' => $this->detectMimeType($editedBytes),
                        'data'      => base64_encode($editedBytes),
                    ]],
                ],
            ]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature'      => 0.1,
            ],
        ];

        $response = $this->postWithRetry($payload);
        if (!$response) return null;

        $text = $response->json('candidates.0.content.parts.0.text') ?? '';
        if (!$text) return null;

        return self::readEditCheck((string) $text, $mannequinShouldBeGone);
    }

    /**
     * The result check's instruction, shared by both checkers (Gemini and
     * OpenAI) so they judge an edit by the same rules.
     */
    public static function editCheckPrompt(bool $mannequinShouldBeGone): string
    {
        $stand = $mannequinShouldBeGone
            ? 'The edit was also meant to remove every trace of the mannequin, dress form, hanger or stand. '
            : 'The mannequin or stand, if there was one, was not meant to change.';

        $prompt = "You will see two photographs for an online store catalogue. The FIRST is the original product photograph. The SECOND is the result of an AI edit that was only meant to put the product on a clean white background. {$stand}

The edit must NOT have changed the product itself. Compare the two and report only CLEAR problems:

- \"invented_parts\": true if the second image shows a part the product in the first image does not have — for example straps, sleeves, a collar, a bodice or extra panels made out of a mannequin's shoulders or torso, extra trims, or a closure, pocket or logo that is not in the original.
- \"missing_or_changed\": true if the product has lost or changed something it has in the first image — lace, trims, seams, print, logo, label, hardware, text — or its shape, length or proportions are clearly different.
  Also count it as missing_or_changed if a label, brand name or any lettering on the product reads differently in the second image (different letters, a different brand, new words), or if lace or a pattern has been redrawn into a visibly different design.
- \"colour_changed\": true if the product's colour is clearly different (lighter, paler, a different shade or tint) from the first image. Be strict here: a garment that looks noticeably lighter, paler, brighter or flatter than in the first image (for example mid-grey satin turned pale silver) is a colour change.
- \"stand_visible\": true if any part of a mannequin, dress form, hanger, stand, neck, shoulder piece, torso, arm or leg that is not the product is still visible in the second image. Judge this only if the edit was meant to remove the stand; otherwise answer false.
- \"cropped\": true if part of the product is cut off by the edge of the second image.

Ordinary differences are expected and are NOT problems: slightly different lighting, a cleaner white background, soft re-rendering of fabric texture, small changes in how fabric hangs once a stand is gone, and the product being centred or resized. When the mannequin was to be removed, the garment's own inside (its inner back, lining or the inside of a collar) showing through the neckline, armholes or an open front where the mannequin used to be is expected and is NOT an invented part or a leftover mannequin; count it only if it forms a new garment piece with its own edges or neckline (a camisole, slip, bodice or panel the original does not have). Be strict about the five problems above and relaxed about everything else.

Return a JSON object with exactly these fields: invented_parts, missing_or_changed, colour_changed, stand_visible, cropped (all booleans) and reason (a short plain sentence naming what is wrong, or an empty string if nothing is). Return only valid JSON. No markdown, no code blocks, no extra text.";


        return $prompt;
    }

    /**
     * A checker's JSON answer as ['ok' => bool, 'problems' => [...]], or null
     * when it is not a usable answer.
     */
    public static function readEditCheck(string $text, bool $mannequinShouldBeGone): ?array
    {
        $data = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $text)), true);
        if (!is_array($data) || !array_key_exists('invented_parts', $data)) return null;

        $labels = [
            'invented_parts'     => 'it added a part the product does not have (such as straps, sleeves or a collar)',
            'missing_or_changed' => 'it lost or changed a detail or the shape of the product',
            'colour_changed'     => 'the product\'s colour changed',
            'stand_visible'      => 'part of the mannequin or stand is still visible',
            'cropped'            => 'part of the product is cut off',
        ];

        $problems = [];
        foreach ($labels as $key => $label) {
            if ($key === 'stand_visible' && !$mannequinShouldBeGone) {
                continue;
            }
            if (!empty($data[$key])) {
                $problems[] = $label;
            }
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($problems !== [] && $reason !== '') {
            $problems[] = $reason;
        }

        return ['ok' => $problems === [], 'problems' => $problems];
    }

    /**
     * Look at one finished image and say whether any part of a mannequin,
     * dress form, hanger or stand is still visible in it — checked against
     * the delivered result itself, not trusted from whatever the
     * classification decided before any editing ran.
     *
     * Built because confirmSameGarment() answers a different question and
     * missed exactly this on a real batch: a back-view gown that passed it
     * cleanly — correctly, it genuinely was the same garment — still had a
     * pale sliver of the mannequin's shoulder showing above the neckline,
     * because nothing had ever asked "is the stand actually gone," only
     * "is this still the same garment." The two are not the same question;
     * a redraw or an erase pass can hold the garment's identity perfectly
     * and still leave a piece of the thing it was supposed to remove.
     *
     * Run independently of whatever the pre-edit classification said,
     * because that classification is the other half of the same batch's
     * failure: a front-view gown, plainly on a full dress form in the
     * original photo, was read as having no mannequin visible at all, so
     * removal was never attempted and the finished image kept the entire
     * stand. Trusting that same classification a second time here would
     * have waved the same photo through twice.
     *
     * @return bool|null true if confirmed clean, false if a stand is seen,
     *                    null if Gemini could not be asked or would not
     *                    say — the caller treats both the same way this
     *                    file's other verification does: a refusal it
     *                    cannot explain still counts as a refusal.
     */
    public function confirmNoStandVisible(string $imageBytes): ?bool
    {
        $imageBytes = $this->shrinkForApi($imageBytes);

        $prompt = "Look at this product photograph of a garment.

Decide whether any part of a mannequin, dress form, headless body, hanger, hook, clothes rail or other stand is still visible anywhere in the image — including a small piece showing through a neckline, above a shoulder, through a sleeve opening, or at any edge of the garment. A faint or partial sliver still counts as visible.

Return a JSON object with exactly one field:
- \"stand_visible\": true if any part of a mannequin, dress form or stand can be seen anywhere in the image, false if the garment is fully clear of one.

Return only valid JSON. No markdown, no code blocks, no extra text.";

        $payload = [
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => [
                        'mime_type' => $this->detectMimeType($imageBytes),
                        'data'      => base64_encode($imageBytes),
                    ]],
                ],
            ]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature'      => 0.1,
            ],
        ];

        $response = $this->postWithRetry($payload);
        if (!$response) return null;

        $text = $response->json('candidates.0.content.parts.0.text') ?? '';
        if (!$text) return null;

        $data = json_decode($text, true);
        if (!is_array($data) || !array_key_exists('stand_visible', $data)) return null;

        return !$data['stand_visible'];
    }

    /**
     * Look at a product photo and say which side of the garment is showing,
     * so the caller can decide whether a generative apparel mode (which only
     * knows how to build a front view) is appropriate for this specific shot.
     *
     * Never returns null — an unreadable response degrades to the same
     * 'unknown'/false sentinel as a low-confidence read, so a Gemini hiccup
     * fails open (caller keeps its original behaviour) instead of failing
     * the whole item edit.
     *
     * @return array{view_type: string, mannequin_visible: bool}
     */
    public function classifyGarmentView(string $imageBytes): array
    {
        $fallback = ['view_type' => 'unknown', 'mannequin_visible' => false];

        $imageBytes = $this->shrinkForApi($imageBytes);
        $mimeType   = $this->detectMimeType($imageBytes);
        $base64     = base64_encode($imageBytes);

        $prompt = "Look at this product photo and classify which side of the garment/item is facing the camera.

Return a JSON object with exactly these fields:
- \"view_type\": one of \"front\", \"back\", \"side\", \"flat_lay\", \"unknown\".
  - \"front\": the front of the garment is visible (buttons, collar front, logo placement, the side you'd normally photograph for a catalog).
  - \"back\": the reverse/back of the garment is visible (back of collar, no buttons/placket, back seams).
  - \"side\": a profile or three-quarter angle — neither clearly front nor back.
  - \"flat_lay\": the item is laid flat or hung against a plain background with nothing holding it up in frame at all.
  - \"unknown\": you cannot confidently tell from this image.
- \"mannequin_visible\": true if ANY support the item is displayed on is visible in the frame — a mannequin, dress form, bust, headless body, clothes rail, garment rack, hanger, hook, or stand. False only when the item is alone in the frame.
- \"product\": the garment itself in two or three plain words, beginning with \"the\" — \"the scarf\", \"the poncho\", \"the cami top\", \"the suitcase\". Name what the thing IS, as a shopper would say it, not what it is made of, what colour it is, or how it is displayed. Never name the mannequin, the hanger or the background.
- \"support\": what is holding the item up, in two or three plain words beginning with \"the\" — \"the mannequin\", \"the dress form\", \"the hanger\", \"the clothes rail\", \"the stand\". Null when nothing is holding it. Name only the support itself, never the product on it.
- \"support_type\": \"worn\" if the item is worn ON the support so that the support is inside or underneath it — a mannequin, dress form, bust or body the garment is dressed onto. \"held\" if the support only holds the item up from outside — a hanger, hook, rail, or a stand the product rests on or leans against. Null when there is no support.

Return only valid JSON. No markdown, no code blocks, no extra text.";

        $payload = [
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => ['mime_type' => $mimeType, 'data' => $base64]],
                ],
            ]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature'      => 0.1,
            ],
        ];

        $response = $this->postWithRetry($payload);
        if (!$response) return $fallback;

        $text = $response->json('candidates.0.content.parts.0.text') ?? '';
        if (!$text) return $fallback;

        $data = json_decode($text, true);
        if (!is_array($data)) return $fallback;

        $viewType = $data['view_type'] ?? 'unknown';

        return [
            'view_type'         => in_array($viewType, ['front', 'back', 'side', 'flat_lay', 'unknown'], true) ? $viewType : 'unknown',
            'mannequin_visible' => (bool) ($data['mannequin_visible'] ?? false),

            /*
             * What the thing is, for the cutout to be told.
             *
             * Asked for here rather than in a call of its own because this one
             * is already made, already paid for, and already looking at the
             * photograph that has the answer in it.
             *
             * It is wanted because a category is a folder, not a description. A
             * scarf worn as a cape, filed under tops because that is how it is
             * merchandised, was described to the cutout as "the top" — and a
             * text-guided segmentation given a word that matches nothing selects
             * nothing, so the mannequin and the studio floor came back with it.
             * This names the garment in front of the camera instead.
             *
             * Trimmed and length-capped: it is going into an API field, and a
             * model that decides to explain itself must not be able to send a
             * paragraph.
             */
            'product' => $this->cleanProductNoun($data['product'] ?? null),

            /*
             * And what is holding it up, so the cutout can be told what to drop
             * as well as what to keep.
             *
             * Naming the product alone was not enough on a garment draped over a
             * dress form: the cutout took the background off and kept the form,
             * because nothing had said the form was not part of the product.
             * Seen rather than assumed, because "the mannequin" is wrong for a
             * garment on a hanger and a negative prompt naming the wrong thing
             * is worse than none.
             */
            'support' => $this->cleanProductNoun($data['support'] ?? null),

            /*
             * And whether the support can be cut away at all.
             *
             * A hanger holds a garment from outside: it can be cut out of the
             * real photograph, leaving every pixel of the product. A dress form
             * is inside the garment and shows through it — cutting it away leaves
             * a hole where the product's own inside should be, so the only way to
             * remove one is to redraw the garment around where it stood.
             *
             * Which is a genuine choice between two losses, and the routing needs
             * to know which one it is looking at before it can offer either.
             */
            'support_type' => in_array($data['support_type'] ?? null, ['worn', 'held'], true)
                ? $data['support_type']
                : null,
        ];
    }

    /**
     * A product name fit to hand to a segmentation prompt.
     *
     * Null unless it is short, plain and actually a noun phrase. Anything else
     * is a model having a conversation, and the caller falls back to the
     * category's own word — which is a guess, but a short predictable one.
     */
    private function cleanProductNoun(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $noun = trim(preg_replace('/\s+/', ' ', $value));

        // Three or four words at most. "the sequinned brown poncho scarf worn
        // over a mannequin" is a description of the photograph, not the subject.
        if ($noun === '' || mb_strlen($noun) > 40 || str_word_count($noun) > 4) {
            return null;
        }

        // Letters, spaces and hyphens only: no punctuation to confuse a prompt,
        // and nothing that could carry an instruction into the request.
        return preg_match('/^[\p{L}\s\-]+$/u', $noun) ? mb_strtolower($noun) : null;
    }

    private function downloadImage(string $url): ?string
    {
        try {
            $response = Http::timeout(20)->get($url);
            if (!$response->successful()) return null;
            $body = $response->body();
            return strlen($body) > 1000 ? $body : null;
        } catch (\Throwable $e) {
            Log::warning('GeminiService: image download failed', ['url' => $url, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Where the garment's sewn-in neck label is, as fractions of the picture
     * ['x0','y0','x1','y1'] (0–1); false when there is none; null when Gemini
     * could not be asked or gave an answer that makes no sense. Used to put the real label back after an AI redraw, which writes
     * its own letters on a label too small for it to copy.
     */
    public function locateNeckLabel(string $imageBytes): array|false|null
    {
        $imageBytes = $this->shrinkForApi($imageBytes);

        $prompt = 'This is a garment photograph for an online store. Find the garment\'s sewn-in brand label at '
            . 'the neck (the woven or printed tag inside the back of the collar, with any small size or care tag '
            . 'attached directly under it). Return a JSON object with "found" (boolean) and "box_2d": '
            . '[ymin, xmin, ymax, xmax] on a 0–1000 scale, a tight box round that label (and its attached size '
            . 'tag) only. If there is no sewn-in label visible, or it is only a paper hang tag, return '
            . '{"found": false}. Return only valid JSON.';

        $response = $this->postWithRetry([
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => ['mime_type' => $this->detectMimeType($imageBytes), 'data' => base64_encode($imageBytes)]],
                ],
            ]],
            'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.0],
        ]);

        if (!$response) {
            return null;
        }

        $data = json_decode((string) ($response->json('candidates.0.content.parts.0.text') ?? ''), true);

        if (is_array($data) && isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        }

        if (!is_array($data) || !array_key_exists('found', $data)) {
            return null;
        }

        if (!$data['found']) {
            return false;
        }

        $box = $data['box_2d'] ?? null;

        if (!is_array($box) || count($box) !== 4) {
            return null;
        }

        [$y0, $x0, $y1, $x1] = array_map('floatval', array_values($box));

        if ($x1 <= $x0 || $y1 <= $y0 || min($x0, $y0) < 0 || max($x1, $y1) > 1000) {
            return null;
        }

        return ['x0' => $x0 / 1000, 'y0' => $y0 / 1000, 'x1' => $x1 / 1000, 'y1' => $y1 / 1000];
    }

    /**
     * In a close-up of a garment's neck, each separate sewn-in label (brand
     * label, size tag, care label), top to bottom, as fractions of the
     * close-up ['x0','y0','x1','y1'] (0–1). Empty when there are none; null
     * when Gemini could not be asked or answered nonsense.
     *
     * Asked on a close-up because a box on the whole photo is only good to a
     * per cent or so of the picture, and on a robe that cut the first letter
     * off the brand name.
     *
     * @return list<array{x0: float, y0: float, x1: float, y1: float}>|null
     */
    public function locateLabelPieces(string $closeUpBytes): ?array
    {
        $closeUpBytes = $this->shrinkForApi($closeUpBytes);

        $prompt = 'This is a close-up of the inside back of a garment\'s neck. Find each separate sewn-in label: '
            . 'the brand label, and any size tag or care label sewn next to it. Each separate piece of label '
            . 'cloth is one entry. Return a JSON list, top to bottom, of {"label": "brand"|"size"|"care"|"other", '
            . '"box_2d": [ymin, xmin, ymax, xmax]} on a 0–1000 scale. Each box must enclose that whole piece of '
            . 'label cloth exactly, to its outer edges, with every letter inside it, and nothing of the garment '
            . 'round it. Return [] if there is no sewn-in label. Return only valid JSON.';

        $response = $this->postWithRetry([
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => ['mime_type' => $this->detectMimeType($closeUpBytes), 'data' => base64_encode($closeUpBytes)]],
                ],
            ]],
            'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.0],
        ]);

        if (!$response) {
            return null;
        }

        $data = json_decode((string) ($response->json('candidates.0.content.parts.0.text') ?? ''), true);

        if (!is_array($data)) {
            return null;
        }

        $pieces = [];
        foreach ($data as $entry) {
            $box = is_array($entry) ? ($entry['box_2d'] ?? null) : null;
            if (!is_array($box) || count($box) !== 4) {
                return null;
            }
            [$y0, $x0, $y1, $x1] = array_map('floatval', array_values($box));
            if ($x1 <= $x0 || $y1 <= $y0 || min($x0, $y0) < 0 || max($x1, $y1) > 1000) {
                return null;
            }
            $pieces[] = ['x0' => $x0 / 1000, 'y0' => $y0 / 1000, 'x1' => $x1 / 1000, 'y1' => $y1 / 1000];
        }

        usort($pieces, fn ($a, $b) => $a['y0'] <=> $b['y0']);

        return $pieces;
    }

    private function detectMimeType(string $bytes): string
    {
        $header = substr($bytes, 0, 4);
        if (str_starts_with($header, "\xFF\xD8")) return 'image/jpeg';
        if (str_starts_with($header, "\x89PNG"))  return 'image/png';
        if (str_starts_with($header, 'GIF8'))     return 'image/gif';
        if (str_starts_with($header, 'RIFF'))     return 'image/webp';
        return 'image/jpeg';
    }

    /**
     * Shrink the image before sending to Gemini — vision models don't need full
     * resolution to identify colors/textures/details, and a smaller image means
     * fewer tokens and a faster upload. Only affects the copy sent to the API;
     * never touches the original Shopify image.
     */
    private function shrinkForApi(string $imageBytes): string
    {
        try {
            return $this->imageProcessor->scaleDownForAnalysis($imageBytes);
        } catch (\Throwable $e) {
            Log::warning('GeminiService: image resize failed, sending original', ['error' => $e->getMessage()]);
            return $imageBytes;
        }
    }

    /**
     * POST to Gemini with one automatic retry on failure (network error, 429,
     * or 5xx) — a single transient hiccup shouldn't permanently fail an item.
     */
    private function postWithRetry(array $payload, int $retries = 1, int $retryDelaySeconds = 3)
    {
        $attempt = 0;

        do {
            $attempt++;

            $this->throttle();

            try {
                // The key goes in a header, not the query string. As a query
                // param it ended up inside every Guzzle exception message and
                // from there into the log, in plain text, on every timeout.
                $response = Http::timeout((int) config('services.gemini.timeout', 60))
                    ->withHeaders(['x-goog-api-key' => $this->apiKey])
                    ->post($this->endpoint(), $payload);

                if ($response->successful()) {
                    return $response;
                }

                Log::warning('Gemini API error', ['attempt' => $attempt, 'status' => $response->status(), 'body' => self::scrub($response->body())]);

                // A retired model is not an outage: move to the fallback and go
                // again straight away, without spending one of the retries.
                if ($this->switchedFromRetiredModel($response)) {
                    $retries = max($retries, $attempt + 1);
                    continue;
                }

                // A 429 carries two very different meanings. "Slow down" is
                // worth waiting out; "your balance is empty" is not, and
                // retrying it only spends the session's time to be told the
                // same thing again.
                if ($response->status() === 429 && GeminiQuotaException::matches($response->body())) {
                    throw GeminiQuotaException::fromResponseBody($response->body());
                }

                // Over the rate limit. Google says how long to wait; if it does
                // not, back off further each time. Worth more attempts than a
                // normal error — the request was fine, we were just early.
                if ($response->status() === 429) {
                    $wait = (int) ($response->header('Retry-After') ?: $retryDelaySeconds * $attempt * 2);
                    sleep(min($wait, 60));
                    $retries = max($retries, 3);
                    continue;
                }
            } catch (GeminiQuotaException $e) {
                throw $e;
            } catch (\Throwable $e) {
                Log::warning('Gemini API exception', ['attempt' => $attempt, 'error' => self::scrub($e->getMessage())]);
            }

            if ($attempt <= $retries) {
                sleep($retryDelaySeconds);
            }
        } while ($attempt <= $retries);

        return null;
    }

    /**
     * Wait only as long as the rate limit actually requires.
     *
     * The job used to sleep a flat 4 seconds after every call, on top of however
     * long the call itself took — so a 3-second generation became 7, and the real
     * rate sat well under even the free tier's allowance. This measures from the
     * last request instead: the API's own latency counts towards the interval, and
     * nothing is spent waiting that does not have to be.
     */
    private function throttle(): void
    {
        $rpm = max(1, (int) config('services.gemini.rpm', 10));
        $gap = 60 / $rpm;

        $since = microtime(true) - self::$lastRequestAt;

        if (self::$lastRequestAt > 0.0 && $since < $gap) {
            usleep((int) (($gap - $since) * 1_000_000));
        }

        self::$lastRequestAt = microtime(true);
    }

    /**
     * Belt and braces: never let a key reach the log even if some other call
     * still puts one in a URL. A leaked key is not recoverable by editing the
     * log afterwards — it has to be rotated.
     */
    private static function scrub(string $message): string
    {
        return (string) preg_replace('/([?&](?:key|api_key)=)[^&\s"\']+/i', '$1[redacted]', $message);
    }

    /**
     * Can this server actually generate with Gemini right now?
     *
     * Two different things can stop a session before it starts, and this has to
     * catch both. Outbound access to Google being blocked makes every call die on
     * a 30-second timeout, so a whole session grinds to the worker's kill. An
     * empty prepaid balance is worse: the request goes through fine and comes
     * back 429 RESOURCE_EXHAUSTED, which the retry ladder then spends ~38 seconds
     * per SKU rediscovering.
     *
     * This deliberately calls generateContent rather than listing models. Listing
     * models works perfectly well with a depleted balance, so it reported "the key
     * works" while every real call was being refused — a false all-clear that let
     * a doomed session burn an hour. Only a call that actually spends can prove
     * the account can spend.
     *
     * @return array{ok: bool, message: string}
     */
    public function ping(): array
    {
        if ($this->apiKey === '') {
            return ['ok' => false, 'message' => 'No Gemini API key is configured.'];
        }

        try {
            // The smallest generation that still bills: a one-token reply. Cheap
            // enough to run before every session, real enough to prove spend.
            $response = Http::timeout(15)
                ->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->post($this->endpoint(), [
                    'contents'         => [['parts' => [['text' => 'hi']]]],
                    'generationConfig' => ['maxOutputTokens' => 1],
                ]);

            if ($response->successful()) {
                return ['ok' => true, 'message' => 'Gemini is reachable and the account can generate.'];
            }

            // An exhausted balance or daily cap will not clear by waiting, so say
            // so in the words the operator needs rather than a raw status code.
            if ($response->status() === 429 && GeminiQuotaException::matches($response->body())) {
                return ['ok' => false, 'message' => GeminiQuotaException::fromResponseBody($response->body())->getMessage()];
            }

            return [
                'ok'      => false,
                'message' => 'Google answered ' . $response->status() . ': ' . self::scrub(\Illuminate\Support\Str::limit($response->body(), 200)),
            ];
        } catch (\Throwable $e) {
            return [
                'ok'      => false,
                'message' => 'Could not reach generativelanguage.googleapis.com — ' . self::scrub($e->getMessage())
                           . ' This is outbound network access from the server, not the key.',
            ];
        }
    }
}
