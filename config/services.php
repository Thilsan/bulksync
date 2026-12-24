<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'shopify' => [
        'domain'       => env('SHOPIFY_DOMAIN'),
        'access_token' => env('SHOPIFY_ACCESS_TOKEN'),
    ],

    'onedrive' => [
        'tenant_id'     => env('ONEDRIVE_TENANT_ID'),
        'client_id'     => env('ONEDRIVE_CLIENT_ID'),
        'client_secret' => env('ONEDRIVE_CLIENT_SECRET'),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),

        // Google retires models for newer keys (2.5-flash now answers 404
        // "no longer available to new users"). GEMINI_MODEL pins one; if the
        // chosen model is reported retired the service moves to the fallback.
        'model'          => env('GEMINI_MODEL') ?: 'gemini-2.5-flash',
        'fallback_model' => env('GEMINI_FALLBACK_MODEL') ?: 'gemini-3.5-flash',

        // Seconds to wait for one answer. 30 was too short for the newer
        // models on a photo: the result check timed out and was skipped.
        'timeout'        => (int) (env('GEMINI_TIMEOUT') ?: 60),

        /*
         * Requests per minute to pace ourselves to. Speed costs nothing — Gemini
         * bills per token, not per request — so this exists only to stay inside
         * the rate limit.
         *
         *   10  = free tier for gemini-2.5-flash (billing not enabled)
         *   300 = paid tier 1 (billing enabled on the key's project)
         *
         * Set GEMINI_RPM=300 once billing is confirmed and generation gets several
         * times faster with no change to the bill.
         */
        'rpm' => (int) env('GEMINI_RPM', 10),
    ],

    'fanar' => [
        'api_key' => env('FANAR_API_KEY'),
    ],

    /*
     * Which queue a folder read goes on: the photo editor's own, so a scan
     * never waits behind uploads, AI content or audits. Edits share it, but
     * queueRun() releases them at the API's own pace, so the ready list stays
     * short and a scan is never far from the front.
     */
    'photo_editor' => [
        'scan_queue' => env('PHOTO_EDITOR_SCAN_QUEUE', \App\Support\Queues::PHOTOS),
    ],

    'barcode_images' => [

        /*
         * How long a grabbed run's files stay on disk. The ZIP is rebuilt from
         * them on demand, so this is only "how long can somebody come back and
         * download it again" — nothing is lost after it but the convenience,
         * and the images are still on the website they came from.
         */
        'retention_days' => (int) env('BARCODE_IMAGES_RETENTION_DAYS', 14),
    ],

    /*
     * OpenAI's image edit endpoint: the second photo-editing engine, chosen
     * per run (or per SKU) on the photo editor's settings screen.
     *
     * gpt-image-2 because it is the model that takes an arbitrary output size
     * (multiples of 16, up to 3840x2160), so the result can keep the photo's own
     * shape instead of being forced into a 1024 square. Quality is the main
     * cost lever. Measured on 25 Nov 2026: high at 1360x2048 used 7,351
     * output tokens, about $0.23 a photo; medium is roughly a quarter of that,
     * which is why it is the default.
     */
    'openai' => [
        'api_key'       => env('OPENAI_API_KEY'),
        'image_model'   => env('OPENAI_IMAGE_MODEL') ?: 'gpt-image-2',
        'image_quality' => env('OPENAI_IMAGE_QUALITY') ?: 'high',     // low | medium | high — medium lost lace and stitching detail
        'image_edge'    => (int) (env('OPENAI_IMAGE_EDGE') ?: 2048), // longest side requested, px
        'timeout'       => (int) (env('OPENAI_IMAGE_TIMEOUT') ?: 240),
        // Every OpenAI result is compared with the original and, on a clear
        // problem, the edit is run again with the problem named.
        'verify'         => filter_var(env('OPENAI_VERIFY', true), FILTER_VALIDATE_BOOLEAN),
        'verify_retries' => (int) (env('OPENAI_VERIFY_RETRIES') ?: 2),
        // Who does that check first: "gemini" (default — on 13 Dec 2026 it caught
        // a redesigned robe that gpt-4o-mini passed) or "openai". The other one
        // stands in when the first gives no answer; if neither does, the photo
        // is flagged. OPENAI_CHECK_MODEL is the OpenAI vision model to ask.
        'checker'        => env('OPENAI_CHECKER') ?: 'gemini',
        'check_model'    => env('OPENAI_CHECK_MODEL') ?: 'gpt-5.5',
        'check_timeout'  => (int) (env('OPENAI_CHECK_TIMEOUT') ?: 90),
        // After the edit, the garment's colour and brightness are matched back
        // to the original photograph (OpenAI brightens and pales what it draws).
        'match_colour'   => filter_var(env('OPENAI_MATCH_COLOUR', true), FILTER_VALIDATE_BOOLEAN),
        // Sharp close-ups of the photo are sent with it so lace and fine
        // texture are copied rather than redrawn (the photo itself reaches the
        // model shrunk). Adds input tokens only.
        'detail_refs'    => filter_var(env('OPENAI_DETAIL_REFS', true), FILTER_VALIDATE_BOOLEAN),
        // The garment's real neck label is pasted back over the one OpenAI
        // draws (it invents the lettering). Needs a Gemini key to find it.
        'restore_label'  => filter_var(env('OPENAI_RESTORE_LABEL', true), FILTER_VALIDATE_BOOLEAN),
    ],

    'photoroom' => [
        /*
         * The two faces the catalogue uses for on-model shots.
         *
         * Photoroom's seventeen stock presets are a bare list of first names.
         * Their reference documents no appearance for any of them — not even
         * gender, which is why MALE_VIRTUAL_MODEL_PRESETS is the operator's
         * read of the names rather than anything measured. A preset is
         * therefore a lottery re-entered on every image, and a catalogue
         * cannot be built on that: the same product line wants the same face
         * twice.
         *
         * A custom image is virtualModel.model.custom.imageUrl — Photoroom's
         * Virtual Try-On, their own feature for exactly this. It overrides the
         * preset entirely.
         *
         * These must be publicly reachable: Photoroom fetches them server-side,
         * so a localhost or staging-only URL silently falls back to a preset.
         * Shopify Files gives a permanent CDN URL and costs nothing.
         *
         * Left empty, nothing changes and the preset pools still apply.
         *
         * Either may be a comma-separated list, and a category with more than
         * one face spreads them across its products — one model per SKU, every
         * shot of that SKU on the same person. Not one per shot: a product page
         * showing the same nightdress on two different women reads as two
         * products, which is the same reasoning that stopped the backdrop
         * changing between shots.
         */
        'model_image_women' => env('PHOTOROOM_MODEL_IMAGE_WOMEN'),
        'model_image_men'   => env('PHOTOROOM_MODEL_IMAGE_MEN'),

        /*
         * Where an on-model shot is standing, when nobody said.
         *
         * Varied at random until it was pointed out that a catalogue wants a
         * plain backdrop, not a different street per photograph. 'studio' is
         * the plainest of Photoroom's scene presets; set
         * PHOTOROOM_MODEL_SCENE=random to get the old roaming behaviour back.
         */
        'model_scene' => env('PHOTOROOM_MODEL_SCENE', 'studio'),

        /*
         * How long a 402 shuts the door for.
         *
         * Photoroom's 402 body names no reset date, so this is a holding
         * period rather than a real one: long enough that the rest of a batch
         * fails in milliseconds instead of uploading itself, short enough that
         * a topped-up plan resumes on its own.
         */
        'quota_closed_seconds' => (int) env('PHOTOROOM_QUOTA_CLOSED_SECONDS', 3600),

        /*
         * How long Photoroom's own usage figure is held before asking again.
         *
         * It is rendered on a page load, and the number does not move between
         * two refreshes a minute apart. Five minutes keeps the screen honest
         * without a round trip per visitor.
         */
        'account_cache_seconds' => (int) env('PHOTOROOM_ACCOUNT_CACHE_SECONDS', 300),

        /*
         * The day of the month the Photoroom allowance resets.
         *
         * Not the 1st. The cycle runs from whenever the plan was last changed
         * — 8 November after the upgrade on 8 October — so a calendar month is
         * the wrong unit for comparing our own count against the plan's. The
         * API does not report the date, so it is set here and read off the
         * Photoroom dashboard when it changes.
         */
        'cycle_day' => (int) env('PHOTOROOM_CYCLE_DAY', 8),

        /*
         * Off: publish a kept redraw with whatever colour Photoroom gave it.
         *
         * It was on for a while. Ghost Mannequin renders under its own neutral
         * light while a plain cutout keeps the studio's cast, so one SKU could
         * show a robe mauve in one frame and grey in the next, and this put the
         * photograph's cast back onto the redraw.
         *
         * Measured, it worked: on a grey satin robe the photograph's garment
         * read +8.2 red-over-blue and the corrected redraw +7.98, against −0.7
         * uncorrected. Turned off anyway, because the person looking at the
         * finished pictures still judged them wrong — and a colour nobody who
         * sells the garment accepts is wrong whatever the measurement says.
         *
         * The code is tested and intact. PHOTOROOM_MATCH_REDRAW_COLOUR=true
         * brings it back, which is worth trying again if cutouts and redraws
         * of one product ever start disagreeing on a page.
         */
        'match_redraw_colour' => (bool) env('PHOTOROOM_MATCH_REDRAW_COLOUR', false),

        /*
         * Off: let Photoroom choose the canvas for a redraw.
         *
         * Measured on the six files Photoroom's own support could not
         * reproduce our failures with. Sending ghostMannequin.size against not
         * sending it, same garments, same prompt:
         *
         *   04065/0_0   55.3% -> 15.8%   a column dress became the gown again
         *   04065/1_0   44.3% -> 52.1%   and the two shots agree with each other
         *   04116/0_0   26.7% -> 23.6%   lace hem and corset lacing came back
         *   04116/1_0   42.7% -> 30.4%   the mannequin's legs went away
         *
         * Dictating a canvas shape to a generative model is asking it how to
         * fill a frame, and a model deciding that is a model deciding how long
         * a skirt is. Photoroom's support sent no size and got clean output,
         * which is the whole reason this was suspected.
         *
         * PHOTOROOM_GHOST_SIZE=true restores it. Final dimensions do not
         * depend on it: frameToStandard puts every image on the preset canvas
         * afterwards, which is what the parameter was originally added for.
         */
        'ghost_size' => env('PHOTOROOM_GHOST_SIZE', false),

        'api_key' => env('PHOTOROOM_API_KEY'),

        /*
         * Photoroom bills per image edited, and a OneDrive link pasted by
         * mistake can point at a folder holding thousands. A run refuses to
         * start above this rather than discovering the bill afterwards.
         *
         * The Plus plan allows 1,000 images a month. At the old ceiling of 300
         * a single mistaken run took a third of the month with it — and items
         * that need a mannequin erased spend two requests, so 300 images could
         * mean 600. 120 keeps any one run recoverable.
         */
        /*
         * The most photographs one run may edit.
         *
         * A backstop against a folder link pasted a level too high, not a
         * limit on ordinary work — which is why it is a thousand rather than
         * the hundred and twenty it used to be, and why it is checked when a
         * run is started rather than when a folder is read. Reading a folder
         * costs nothing and refusing to read one told an operator their batch
         * was too big before they could see what was in it.
         */
        'max_images' => (int) env('PHOTOROOM_MAX_IMAGES', 1000),

        /*
         * Images included in the plan each month. Only used to show how much of
         * the allowance a run would take before it is started.
         *
         * 2,000 is what the Plus plan actually carries, read off Photoroom's
         * own dashboard. Both numbers here were wrong until they were checked
         * against it side by side — this one said 3,000 — and a quota figure
         * that is only ever compared against itself will stay wrong quietly,
         * because nothing in this app can tell it is.
         */
        'monthly_quota' => (int) env('PHOTOROOM_MONTHLY_QUOTA', 2000),

        /*
         * Day of the month the allowance resets. Photoroom bills from the day
         * the plan started, not from the 1st, so a calendar month would report
         * the wrong figure for most of it.
         *
         * The 14th, read off Photoroom's own dashboard. It said the 18th here
         * for months, and that was not only a wrong date on the screen: the
         * usage figure beside it is counted from this app's own edits since
         * the last reset, so four days of them were being left out of the
         * count entirely. Checked against Photoroom the app reported 694
         * against their 1,069 — the window being four days short is most of
         * that gap.
         */
        'quota_resets_on' => (int) env('PHOTOROOM_QUOTA_RESETS_ON', 14),

        /*
         * Requests per minute to pace the whole worker fleet to. Photoroom's
         * ceiling is 60 images/minute and answers a 429 past it; the default
         * leaves headroom so several workers finishing at once cannot cross it.
         *
         * This counts requests, not images — mannequin removal spends a second
         * request on the items that need it, and both are paced.
         */
        'rpm' => (int) env('PHOTOROOM_RPM', 50),

        /*
         * How many of one person's photos may sit in the queue at once.
         *
         * The rest wait in their own lane (App\Support\PhotoLane) and go in as
         * these finish, so two people editing at the same time take turns
         * instead of the second waiting for the first's whole batch. Set it
         * to about the number of workers photos get: lower leaves workers
         * idle when one person is running alone, higher brings back the wait.
         */
        'lane_window' => (int) env('PHOTO_LANE_WINDOW', 3),

        /*
         * Edited images have to sit on disk between editing and review, which
         * is the one part of this feature that grows on its own. Full-size
         * edits are dropped as soon as they reach Shopify; whatever is left is
         * swept after this many days. The disk has filled twice before.
         */
        'retention_days' => (int) env('PHOTOROOM_RETENTION_DAYS', 7),

        /*
         * How long a pushed image keeps its full-size file, so it can be sent
         * to Shopify again.
         *
         * The file used to be deleted the moment Shopify accepted it, which
         * made re-pushing impossible without paying to edit the image a second
         * time. Keeping it costs disk — it is the largest thing this feature
         * writes, and this server's disk has filled twice — so the window is
         * short and separate from the seven-day session retention.
         *
         * Two days covers "we pushed it to the wrong product" and "the buyer
         * looked at it the next morning", which is what re-pushing is for.
         */
        'repush_days' => (int) env('PHOTOROOM_REPUSH_DAYS', 2),

        /*
         * Log the instructions sent with each edit. Off by default — it is a
         * few hundred bytes per image and only useful while something is
         * behaving in a way nobody can explain from the result alone.
         */
        'log_requests' => (bool) env('PHOTOROOM_LOG_REQUESTS', false),
    ],

    /*
     * The cross-platform orders endpoint on the ecommerce server. One shared
     * token unlocks revenue for every storefront, so it is read here and sent
     * from this server — it must never reach the browser.
     */
    'orders_api' => [
        'url'   => env('ORDERS_API_URL', 'https://ecommerce.abuissa.com/ecombackend/dashboard_api/orders_summary.php'),
        'token' => env('ORDERS_API_TOKEN'),

        /*
         * Usually a second or two, but the delivery server's busy hours have
         * taken it past 25 seconds for every range (one store's orders table
         * has no index on the order date). Two requests go out per page
         * load, side by side, so the page waits this long at most; when it
         * runs out, the last figures that worked are shown instead.
         */
        'timeout' => (int) env('ORDERS_API_TIMEOUT', 40),
    ],

    /*
     * Google Analytics, for the visitor and session figures Shopify does not
     * carry. One service-account key covers every property; which property a
     * website's traffic lives in is per-store and kept on the store itself.
     *
     * The key is a credential and stays on disk rather than in the database
     * or the environment — the path is configurable so a deploy can put it
     * wherever it keeps secrets, but it must never sit under public/.
     */
    'ga4' => [
        'credentials' => env('GA4_CREDENTIALS_PATH', storage_path('app/google/analytics.json')),
        'timeout'     => (int) env('GA4_TIMEOUT', 30),
    ],

    // The same service-account key usually serves both, but access is granted
    // separately: Analytics by property, Search Console by site.
    'search_console' => [
        'credentials' => env('SEARCH_CONSOLE_CREDENTIALS_PATH', env('GA4_CREDENTIALS_PATH', storage_path('app/google/analytics.json'))),
        'timeout'     => (int) env('SEARCH_CONSOLE_TIMEOUT', 30),
    ],

    /*
     * Google Ads' own figures (conversions, conversion value), posted by a
     * Google Ads Script to /api/google-ads/ingest with this secret as a
     * bearer token. Unset, the endpoint refuses everything.
     *
     * Rates turn an account's currency into the dashboard's QAR for display.
     * The riyal is pegged to the dollar, so a fixed rate is exact enough; an
     * account in a currency not listed here is shown in its own currency.
     */
    'google_ads' => [
        'ingest_secret' => env('GOOGLE_ADS_INGEST_SECRET'),
        'to_qar'        => ['QAR' => 1.0, 'USD' => 3.64],
    ],

    /*
     * AI SEO Support, run by easybits. The engine, scoring and AI rewrites all
     * live on their side; this app only calls three webhooks and draws the
     * screens. Called from the server rather than the browser: easybits will
     * lock CORS to one domain before go-live, and a server call is unaffected.
     *
     * Each store is named by its Search Console property, exactly as the guide
     * spells it. There is no "list properties" call, so a new store is added
     * here once easybits has been given Search Console access to it.
     *
     * The stores are URL-prefix properties, so the full address with its
     * trailing slash. "sc-domain:goldgourmet.qa" matches no verified property,
     * and the engine answers that with a 200 and an empty body.
     */
    'ai_seo' => [
        'base_url'        => env('AI_SEO_BASE_URL', 'https://bisdev.dev.easybits.tech/webhook'),
        'timeout'         => (int) env('AI_SEO_TIMEOUT', 20),
        // The page analyzer fetches the live page, Search Console and the AI
        // model in turn; the guide says to allow at least 30 seconds.
        'analyze_timeout' => (int) env('AI_SEO_ANALYZE_TIMEOUT', 90),
        'properties'      => [
            'https://goldgourmet.qa/'  => 'Gold Gourmet',
            'https://outoftheblue.qa/' => 'Out of the Blue',
        ],
    ],

];
