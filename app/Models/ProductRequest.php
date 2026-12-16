<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class ProductRequest extends Model
{
    // ── Workflow statuses ────────────────────────────────────────────────────
    public const SUBMITTED            = 'submitted';
    public const WAITING_MAPPING      = 'waiting_for_mapping';
    public const SKU_VERIFIED         = 'sku_verified';
    public const WAITING_IMAGES       = 'waiting_for_images';
    public const PHOTOSHOOT_PENDING   = 'photoshoot_pending';
    public const PHOTOSHOOT_SCHEDULED = 'photoshoot_scheduled';
    public const PHOTOSHOOT_IN_PROGRESS = 'photoshoot_in_progress';
    public const PHOTOSHOOT_COMPLETED = 'photoshoot_completed';
    public const IMAGE_EDITING        = 'image_editing';
    public const AI_CONTENT           = 'ai_content_generation';
    public const QA_REVIEW            = 'qa_review';
    public const INTEGRATION_ISSUE    = 'integration_issue';
    public const READY_FOR_UPLOAD     = 'ready_for_upload';
    public const PUBLISHED            = 'published';
    public const COMPLETED            = 'completed';
    public const CANCELLED            = 'cancelled';

    /** Name of the global scope that leaves out what the tracking sheet created. */
    public const SCOPE_HIDE_SHEET = 'hide_sheet_imports';

    /**
     * Requests are raised only through the New Request form now. The ones the
     * retired tracking-sheet sync created are kept in the database but never
     * shown: every query, relation and route binding leaves them out. Reach
     * them deliberately with withoutGlobalScope(self::SCOPE_HIDE_SHEET).
     */
    protected static function booted(): void
    {
        static::addGlobalScope(self::SCOPE_HIDE_SHEET, function (Builder $query) {
            $query->where($query->qualifyColumn('from_sheet'), false);
        });
    }

    /**
     * Publishing ends a request. There is no separate completion step: the person
     * who writes the content reviews it and puts it live, and once it is live
     * there is nothing left to sign off.
     *
     * COMPLETED and READY_FOR_UPLOAD are retired rather than deleted — requests
     * created under the old flow still hold those statuses and have to keep
     * rendering. See stageApplies().
     */
    public const CLOSED_STATUSES = [self::PUBLISHED, self::COMPLETED, self::CANCELLED];

    /**
     * Why a SKU is in left_out_skus rather than on the request. Set aside: not
     * mapped when the request went ahead with the mapped ones. A follow-up
     * request picks up both of the reasons in FOLLOW_UP_REASONS; "unticked"
     * was left out by choice.
     */
    public const LEFT_SET_ASIDE    = 'set_aside';
    public const FOLLOW_UP_REASONS = [self::LEFT_SET_ASIDE, 'not_mapped'];

    /**
     * Stages no longer part of the flow, kept only so historic requests work.
     *
     * Content and QA joined them because one person runs a request end to end:
     * they write the copy, check it and publish it. Three stages for one person's
     * afternoon is ceremony, not tracking — and a stage nobody moves through
     * makes the pipeline read as stalled when it is simply not used.
     */
    public const RETIRED_STAGES = [
        self::READY_FOR_UPLOAD,
        self::COMPLETED,
        self::QA_REVIEW,
    ];

    /** Ordered pipeline — drives the progress stepper and "is this a step forward?" checks. */
    public const PIPELINE = [
        self::SUBMITTED,
        self::WAITING_MAPPING,
        self::SKU_VERIFIED,
        // Copy is written from the products themselves, so it does not wait on
        // the studio — and putting it after the shoot made a request using the
        // generator look like it had nothing happening for weeks.
        self::AI_CONTENT,
        self::WAITING_IMAGES,
        // Set by hand when the products are in and the shoot still has to be
        // booked. Booking it moves the request on.
        self::PHOTOSHOOT_PENDING,
        self::PHOTOSHOOT_SCHEDULED,
        self::PHOTOSHOOT_IN_PROGRESS,
        self::PHOTOSHOOT_COMPLETED,
        self::IMAGE_EDITING,
        self::QA_REVIEW,
        self::READY_FOR_UPLOAD,
        // Set by hand when Shopify, Cegid or another system will not take the
        // products. It sits just before publishing because that is where an
        // integration problem stops a request.
        self::INTEGRATION_ISSUE,
        self::PUBLISHED,
        self::COMPLETED,
    ];

    public const STATUS_LABELS = [
        self::SUBMITTED            => 'Submitted',
        self::WAITING_MAPPING      => 'Waiting for Mapping',
        self::SKU_VERIFIED         => 'SKU Mapped',
        self::WAITING_IMAGES       => 'Waiting for Images',
        self::PHOTOSHOOT_PENDING   => 'Photoshoot Pending',
        self::PHOTOSHOOT_SCHEDULED => 'Photoshoot Scheduled',
        self::PHOTOSHOOT_IN_PROGRESS => 'Photoshoot In Progress',
        self::PHOTOSHOOT_COMPLETED => 'Photoshoot Completed',
        self::IMAGE_EDITING        => 'Photo Editing',
        self::AI_CONTENT           => 'AI Content Generation',
        self::QA_REVIEW            => 'QA Review',
        self::INTEGRATION_ISSUE    => 'Integration Issue',
        self::READY_FOR_UPLOAD     => 'Ready for Upload',
        self::PUBLISHED            => 'Published',
        self::COMPLETED            => 'Completed',
        self::CANCELLED            => 'Cancelled',
    ];

    /** Tailwind classes per status — one source of truth for every badge in the module. */
    public const STATUS_COLORS = [
        self::SUBMITTED            => 'bg-green-50 text-green-700 border-green-200',
        self::WAITING_MAPPING      => 'bg-amber-50 text-amber-700 border-amber-200',
        self::SKU_VERIFIED         => 'bg-teal-50 text-teal-700 border-teal-200',
        self::WAITING_IMAGES       => 'bg-orange-50 text-orange-700 border-orange-200',
        self::PHOTOSHOOT_PENDING   => 'bg-fuchsia-50 text-fuchsia-700 border-fuchsia-200',
        self::PHOTOSHOOT_SCHEDULED => 'bg-purple-50 text-purple-700 border-purple-200',
        self::PHOTOSHOOT_IN_PROGRESS => 'bg-violet-50 text-violet-700 border-violet-200',
        self::PHOTOSHOOT_COMPLETED => 'bg-purple-50 text-purple-700 border-purple-200',
        self::IMAGE_EDITING        => 'bg-indigo-50 text-indigo-700 border-indigo-200',
        self::AI_CONTENT           => 'bg-orange-50 text-orange-700 border-orange-200',
        self::QA_REVIEW            => 'bg-sky-50 text-sky-700 border-sky-200',
        self::INTEGRATION_ISSUE    => 'bg-red-50 text-red-700 border-red-200',
        self::READY_FOR_UPLOAD     => 'bg-blue-50 text-blue-700 border-blue-200',
        self::PUBLISHED            => 'bg-emerald-50 text-emerald-700 border-emerald-200',
        self::COMPLETED            => 'bg-gray-100 text-gray-700 border-gray-200',
        self::CANCELLED            => 'bg-red-50 text-red-700 border-red-200',
    ];

    /**
     * Plain-English "who does what" for every stage.
     *
     * The workflow is obvious to the people who designed it and opaque to
     * everyone else. This is the single source for the guidance shown on the
     * request page, the stepper tooltips and the dashboard explainer, so the
     * answer to "what am I meant to do?" is never buried in someone's head.
     */
    public const STAGE_GUIDE = [
        self::SUBMITTED => [
            'role'  => 'E-Commerce Team',
            'role_key' => 'ecommerce',
            'field' => 'assigned_to',
            'what'  => 'Review the request, check the SKU validation result, and assign the people who will work on it.',
        ],
        self::WAITING_MAPPING => [
            // Brand Team is retired: E-Commerce owns the Cegid mapping follow-up.
            'role'  => 'E-Commerce Team',
            'role_key' => 'ecommerce',
            'field' => 'assigned_to',
            'what'  => 'Map the outstanding SKUs in Cegid, then record the result on the SKUs tab. The request moves on by itself once every SKU is mapped — nobody needs to re-submit it.',
        ],
        self::SKU_VERIFIED => [
            'role'  => 'E-Commerce Team',
            'role_key' => 'ecommerce',
            'field' => 'assigned_to',
            'what'  => 'Every SKU is mapped. Confirm where the images are coming from — supplier or photoshoot — and move the request to the next stage.',
        ],
        self::WAITING_IMAGES => [
            'role'  => 'Photoshoot Coordinator',
            'role_key' => 'photographer',
            'field' => 'photographer_id',
            'what'  => 'Gather the product images. If a photoshoot is needed, book it and set the shoot date when you move the request on.',
        ],
        self::PHOTOSHOOT_PENDING => [
            'role'  => 'Photoshoot Coordinator',
            'role_key' => 'photographer',
            'field' => 'photographer_id',
            'what'  => 'The products are ready to be photographed but no shoot is booked yet. Book it in the Photoshoot Schedule and the request moves on.',
        ],
        self::PHOTOSHOOT_SCHEDULED => [
            'role'  => 'Photoshoot Coordinator',
            'role_key' => 'photographer',
            'field' => 'photographer_id',
            'what'  => 'Shoot the products on the scheduled date, then mark the photoshoot completed.',
        ],
        self::PHOTOSHOOT_IN_PROGRESS => [
            'role'  => 'Photoshoot Coordinator',
            'role_key' => 'photographer',
            'field' => 'photographer_id',
            'what'  => 'The products are being photographed. Mark the photoshoot completed when the shoot is done.',
        ],
        self::PHOTOSHOOT_COMPLETED => [
            'role'  => 'Photoshoot Coordinator',
            'role_key' => 'photographer',
            'field' => 'photographer_id',
            'what'  => 'Finish the images — edited, cropped and ready for the website — then move the request on to content.',
        ],
        // Set by hand when the photos need editing before they go on the
        // products. Not part of the automatic flow. Owned by whoever runs the
        // request: the photographer slot is hidden on requests with no shoot.
        self::IMAGE_EDITING => [
            'role'  => 'E-Commerce Team',
            'role_key' => 'ecommerce',
            'field' => 'assigned_to',
            'what'  => 'Get the photos edited (retouch, crop, background) so they are ready for the website, then change the status.',
        ],
        self::AI_CONTENT => [
            'role'  => 'E-Commerce Team',
            'role_key' => 'ecommerce',
            'field' => 'assigned_to',
            'what'  => 'Generate the product copy — descriptions, meta titles and meta descriptions — using the AI Content Generator.',
        ],
        self::QA_REVIEW => [
            'role'  => 'E-Commerce Team',
            'role_key' => 'ecommerce',
            'field' => 'assigned_to',
            'what'  => 'Check your own images, copy and product data before it goes live. If something needs rework, move the request back a stage with a remark explaining why.',
        ],
        // Retired stage, kept for requests still sitting on it.
        self::READY_FOR_UPLOAD => [
            'role'  => 'E-Commerce Team',
            'role_key' => 'ecommerce',
            'field' => 'assigned_to',
            'what'  => 'Upload the products so they go live, then mark the request as Published.',
        ],
        self::INTEGRATION_ISSUE => [
            'role'  => 'E-Commerce Team',
            'role_key' => 'ecommerce',
            'field' => 'assigned_to',
            'what'  => 'An integration problem (Shopify, Cegid or another system) is stopping this request. Get it fixed, then move the request on.',
        ],
        self::PUBLISHED => [
            'role'  => 'E-Commerce Team',
            'role_key' => 'ecommerce',
            'field' => 'assigned_to',
            'what'  => 'Products are live on the website. Nothing further is needed — publishing closes the request.',
        ],
        self::COMPLETED => [
            'role'  => null,
            'role_key' => null,
            'field' => null,
            'what'  => 'This request is finished. Nothing further to do.',
        ],
        self::CANCELLED => [
            'role'  => null,
            'role_key' => null,
            'field' => null,
            'what'  => 'This request was cancelled and is no longer being worked on.',
        ],
    ];

    // ── Categories ───────────────────────────────────────────────────────────
    /**
     * The categories the business trades in. Free text let everyone spell the
     * same category their own way ("mens fashion", "Men's Fashion", "Menswear"),
     * which made the queue impossible to group or report on.
     */
    public const CATEGORIES = [
        'Beauty',
        'Food & Beverages',
        'Fashion Accessories',
        'Home',
        'Leather Goods',
        'Lingerie',
        'Linen',
        'Luggage',
        "Men's Fashion",
        "Women's Fashion",
        'Kids',
        'Watches & Jewellery',
        'PG Operations',
    ];

    /**
     * Who handles this category. Each category belongs to one person, set on
     * their user record, so a request lands with its owner without the requester
     * having to know who covers what.
     */
    public function categoryOwner(): ?User
    {
        return User::ownerForCategory($this->category, $this->brand, $this->store_id);
    }

    /** The list, plus whatever this request was raised with before the list existed. */
    public function categoryOptions(): array
    {
        $options = self::CATEGORIES;

        if (filled($this->category) && !in_array($this->category, $options, true)) {
            array_unshift($options, $this->category);
        }

        return $options;
    }

    // ── Where the product images come from ───────────────────────────────────
    public const IMG_SUPPLIER      = 'supplier';
    public const IMG_PHOTOSHOOT    = 'photoshoot';
    public const IMG_BRAND_WEBSITE = 'brand_website';

    /**
     * One answer that decides the whole middle of the workflow.
     *
     * Each source implies a different set of stages, which is why this replaced
     * two booleans that could disagree with each other.
     */
    public const IMAGE_SOURCES = [
        self::IMG_SUPPLIER => [
            'label'  => 'Supplier has sent the images',
            'hint'   => 'Used as they are — no photoshoot and no editing stage.',
        ],
        self::IMG_PHOTOSHOOT => [
            'label'  => 'Photoshoot from Ecommerce',
            'hint'   => 'Waits for samples, then the photoshoot and editing stages apply.',
        ],
        self::IMG_BRAND_WEBSITE => [
            'label'  => 'Take the images from the brand website',
            'hint'   => 'Someone collects them from the brand site, then they are edited for our site.',
        ],
    ];

    /**
     * No longer offered. Kept so a request already set to it keeps its label and
     * its stages, and can be changed away from it — deleting the option outright
     * would leave such a request reading "Not specified".
     */
    public const RETIRED_IMAGE_SOURCES = [self::IMG_BRAND_WEBSITE];

    /** Options offered when raising or editing a request. */
    public static function selectableImageSources(): array
    {
        return collect(self::IMAGE_SOURCES)
            ->reject(fn ($meta, $key) => in_array($key, self::RETIRED_IMAGE_SOURCES, true))
            ->all();
    }

    /** Selectable options, plus whatever this request is already set to. */
    public function imageSourceOptions(): array
    {
        $options = self::selectableImageSources();

        if ($this->image_source && !isset($options[$this->image_source])) {
            $options[$this->image_source] = self::IMAGE_SOURCES[$this->image_source];
        }

        return $options;
    }

    // ── The shoot itself ─────────────────────────────────────────────────────

    public const SHOOT_PENDING     = 'pending';
    // The products have not reached the e-commerce studio, so nothing can be shot yet.
    public const SHOOT_AWAITING_ITEMS = 'awaiting_items';
    public const SHOOT_SCHEDULED   = 'scheduled';
    public const SHOOT_IN_PROGRESS = 'in_progress';
    public const SHOOT_COMPLETED   = 'completed';
    public const SHOOT_CANCELLED   = 'cancelled';

    /**
     * Where a shoot has got to, which is not the same question as where the
     * request has got to — a shoot can be under way, or called off and rebooked,
     * while the request sits at the same stage throughout.
     */
    public const SHOOT_STATUSES = [
        self::SHOOT_PENDING     => 'Pending',
        self::SHOOT_AWAITING_ITEMS => 'Item not yet in the Ecom Studio',
        self::SHOOT_SCHEDULED   => 'Scheduled',
        self::SHOOT_IN_PROGRESS => 'In Progress',
        self::SHOOT_COMPLETED   => 'Completed',
        self::SHOOT_CANCELLED   => 'Cancelled',
    ];

    /** One literal class string per state — Tailwind only sees what is rendered. */
    public const SHOOT_COLORS = [
        self::SHOOT_PENDING     => 'bg-amber-50 text-amber-700 border-amber-200',
        self::SHOOT_AWAITING_ITEMS => 'bg-orange-50 text-orange-700 border-orange-200',
        self::SHOOT_SCHEDULED   => 'bg-blue-50 text-blue-700 border-blue-200',
        self::SHOOT_IN_PROGRESS => 'bg-violet-50 text-violet-700 border-violet-200',
        self::SHOOT_COMPLETED   => 'bg-green-50 text-green-700 border-green-200',
        self::SHOOT_CANCELLED   => 'bg-gray-100 text-gray-500 border-gray-200',
    ];

    /** The solid version, for calendar chips where the day is already busy. */
    public const SHOOT_DOT_COLORS = [
        self::SHOOT_PENDING     => 'bg-amber-400',
        self::SHOOT_AWAITING_ITEMS => 'bg-orange-500',
        self::SHOOT_SCHEDULED   => 'bg-blue-500',
        self::SHOOT_IN_PROGRESS => 'bg-violet-500',
        self::SHOOT_COMPLETED   => 'bg-green-500',
        self::SHOOT_CANCELLED   => 'bg-gray-400',
    ];

    /** States that still need someone to do something. */
    public const SHOOT_OPEN_STATUSES = [self::SHOOT_PENDING, self::SHOOT_AWAITING_ITEMS, self::SHOOT_SCHEDULED, self::SHOOT_IN_PROGRESS];

    public function shootStatusLabel(): string
    {
        return self::SHOOT_STATUSES[$this->photoshoot_status] ?? '—';
    }

    public function shootStatusColor(): string
    {
        return self::SHOOT_COLORS[$this->photoshoot_status] ?? 'bg-gray-100 text-gray-500 border-gray-200';
    }

    public function shootDotColor(): string
    {
        return self::SHOOT_DOT_COLORS[$this->photoshoot_status] ?? 'bg-gray-400';
    }

    /** Booked, but the day has come and gone with nothing marked done. */
    public function isShootOverdue(): bool
    {
        return in_array($this->photoshoot_status, [self::SHOOT_SCHEDULED, self::SHOOT_IN_PROGRESS], true)
            && $this->photoshoot_scheduled_at?->isPast() === true;
    }

    /** Needs a shoot, and it has not happened or been called off. */
    public function shootIsOpen(): bool
    {
        return in_array($this->photoshoot_status, self::SHOOT_OPEN_STATUSES, true);
    }

    /** Requests with a shoot to think about — the Photoshoot Schedule's whole list. */
    /**
     * Requests actually bound for the studio.
     *
     * Only where somebody said a shoot is needed. An undecided request is not a
     * shoot waiting to happen, and treating it as one filled the room with every
     * request in the system.
     */
    public function scopeWithPhotoshoot($query)
    {
        return $query->where('photoshoot_decision', 'yes')->whereNotNull('photoshoot_status');
    }

    /** Nobody has said yet whether these products need photographing. */
    public function needsPhotoshootDecision(): bool
    {
        return $this->photoshoot_decision === null && !$this->isClosed();
    }

    /**
     * No shoot, so the images come from somewhere — has anyone said where?
     *
     * Asked only after a photoshoot is ruled out, because with a shoot booked the
     * question answers itself.
     */
    public function needsImageSourceDecision(): bool
    {
        return $this->photoshoot_decision === 'no'
            && $this->image_request_decision === null
            // "Supplier has sent the images" on the form is that answer already
            // — asking again read as if nobody had filled it in.
            && $this->image_source !== self::IMG_SUPPLIER
            && !$this->isClosed();
    }

    /**
     * A shoot was asked for and the studio has not finished it.
     *
     * The rest of the request can carry on and even be published — the copy and
     * the mapping do not wait on a camera. What cannot be true is that the whole
     * thing is finished while the pictures are still outstanding.
     */
    public function isWaitingOnPhotoshoot(): bool
    {
        return $this->photoshoot_decision === 'yes'
            && $this->photoshoot_status !== self::SHOOT_COMPLETED;
    }

    public const IMAGES_AT_URL = 'url';
    public const IMAGES_AT_PIM = 'pim';

    public const IMAGE_LOCATIONS = [
        self::IMAGES_AT_URL => 'A link to the folder',
        self::IMAGES_AT_PIM => 'Already in the Brand PIM',
    ];

    /** Only supplier images need a location recorded — the rest we produce. */
    public function needsImageLocation(): bool
    {
        return $this->image_source === self::IMG_SUPPLIER;
    }

    /** Where the supplier images are, in words. */
    public function imageLocationLabel(): ?string
    {
        if (!$this->needsImageLocation() || !$this->images_location) {
            return null;
        }

        return $this->images_location === self::IMAGES_AT_PIM
            ? 'Already in the Brand PIM'
            : ($this->images_url ?: 'Link not recorded');
    }

    public function imagesInPim(): bool
    {
        return $this->images_location === self::IMAGES_AT_PIM;
    }

    /** Supplier images were promised but nobody said where they are. */
    public function awaitingImageLocation(): bool
    {
        if (!$this->needsImageLocation() || $this->isClosed()) {
            return false;
        }

        return $this->images_location === null
            || ($this->images_location === self::IMAGES_AT_URL && blank($this->images_url));
    }

    public function imageSourceLabel(): string
    {
        return self::IMAGE_SOURCES[$this->image_source]['label'] ?? 'Not specified';
    }

    /** Only a studio shoot brings the photoshoot stages into play. */
    public function needsPhotoshoot(): bool
    {
        // Somebody answered the question, so that is the answer. image_source is
        // only what the import guessed from the sheet, and a guess must not
        // outrank a person — answering "no photoshoot" has to actually remove the
        // photoshoot from the request, not just from the room.
        if ($this->photoshoot_decision !== null) {
            return $this->photoshoot_decision === 'yes';
        }

        return $this->image_source === self::IMG_PHOTOSHOOT;
    }

    /**
     * Supplier images arrive ready to use. Anything we shoot or pull off the
     * brand's site has to be edited for our own storefront.
     */
    public function needsImageEditing(): bool
    {
        return $this->image_source !== self::IMG_SUPPLIER;
    }

    /**
     * Is anyone still waiting on the pictures?
     *
     * A shoot means yes. No shoot means it depends on the follow-up question: if
     * the brand manager has been asked for them we are waiting, and if the images
     * are already in hand there is nothing to wait for and the whole Product
     * Images phase drops off the request.
     */
    public function needsImagesGathered(): bool
    {
        if ($this->needsPhotoshoot()) {
            return true;
        }

        // Supplier images arrive with the product — there was never anything to
        // wait for, whatever was answered afterwards.
        if ($this->image_source === self::IMG_SUPPLIER) {
            return false;
        }

        if ($this->photoshoot_decision === 'no') {
            return $this->image_request_decision !== 'no';
        }

        return true;
    }

    /**
     * The standing job description for each role.
     *
     * The task is dictated by the workflow, not written by whoever raises the
     * request — so it reads the same on every request and nobody has to invent
     * wording for work the system already understands.
     */
    public const ROLE_TASKS = [
        'brand_manager_id' => 'Supply the product information and samples, answer queries from the teams, and approve the content before launch.',
        'assigned_to'      => 'Own this request end to end: check the SKU validation, move it through each stage, then upload and publish the products for the launch date.',
        'supply_chain_id'  => 'Map the SKUs in Cegid, then record the outcome on the SKUs tab so the request can continue.',
        'photographer_id'  => 'Arrange the shoot once the samples arrive — book the studio, get the products photographed, then hand the images over for editing.',
        // Retired role — the photoshoot delivers finished images.
        'image_editor_id'  => 'Edit, crop and optimise the product images so they are ready for the website.',
        'content_owner_id' => 'Produce the product copy — descriptions, meta titles and meta descriptions — and apply it to the products.',
        'qa_owner_id'      => 'Review the images, copy and product data before anything goes live, and send it back a stage if something needs rework.',
    ];

    /**
     * Which roles to offer for this request.
     *
     * Photography roles are pointless without a shoot, and mapping roles without
     * a mapping step — but a role is always kept when somebody already holds it,
     * or when it owns the stage the request is sitting at, so an assignment can
     * never become stranded and un-editable.
     *
     * @return array<string, string>  field => label
     */
    public function visibleAssignmentRoles(): array
    {
        $currentField = $this->currentGuide()['field'] ?? null;

        return collect(self::ASSIGNMENT_ROLES)
            ->filter(function ($label, $field) use ($currentField) {
                if ($this->ownerFor($field) || $field === $currentField) {
                    return true;
                }

                // Retired roles are never offered fresh.
                if (in_array($field, self::RETIRED_ROLES, true)) {
                    return false;
                }

                return match ($field) {
                    'photographer_id' => $this->needsPhotoshoot(),
                    default           => true,
                };
            })
            ->all();
    }

    /** Roles offered when raising a request — retired ones are not. */
    public static function assignableRoles(): array
    {
        return collect(self::ASSIGNMENT_ROLES)
            ->reject(fn ($label, $field) => in_array($field, self::RETIRED_ROLES, true))
            ->all();
    }

    /** What we are asking of someone in this role. */
    public static function taskForRole(string $field): ?string
    {
        return self::ROLE_TASKS[$field] ?? null;
    }

    /**
     * Roles no longer offered on new requests.
     *
     * QA Review belongs to whoever produced the work — they check their own
     * output — so a separate QA assignee has nothing to own. Content went the
     * same way: one person runs a category end to end, writing the copy as part
     * of owning the request, so a separate Content Team assignee was always the
     * same name twice. Photo Editor went the same way: the people who take the
     * pictures finish them, so the shoot delivers website-ready images and there
     * is nothing left to hand to an editor. Their stages are owned by the
     * E-Commerce Team.
     *
     * Kept in the list rather than deleted so a request that already has one
     * still shows it, and it can be cleared; hiding it outright would strand the
     * assignment.
     */
    /**
     * Roles no longer offered. Kept in ASSIGNMENT_ROLES so requests that still
     * hold one keep rendering and reading correctly — they are simply never
     * proposed again.
     *
     * supply_chain_id joined them because there is no Supply Chain team: the brand
     * manager does the Cegid mapping themselves, which is who the mapping stage
     * now names and who gets asked for it.
     */
    public const RETIRED_ROLES = ['qa_owner_id', 'content_owner_id', 'image_editor_id', 'supply_chain_id', 'brand_manager_id'];

    /** The people a request can be assigned to, and what to call each. */
    public const ASSIGNMENT_ROLES = [
        'brand_manager_id' => 'Brand Team',
        'assigned_to'      => 'E-Commerce Team',
        'supply_chain_id'  => 'Supply Chain',
        'photographer_id'  => 'Photoshoot Coordinator',
        'image_editor_id'  => 'Photo Editor',
        'content_owner_id' => 'Content Team',
        'qa_owner_id'      => 'QA Team',
    ];

    public const PRIORITIES = ['high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];

    public const PRIORITY_COLORS = [
        'high'   => 'bg-red-50 text-red-700 border-red-200',
        'medium' => 'bg-amber-50 text-amber-700 border-amber-200',
        'low'    => 'bg-gray-100 text-gray-600 border-gray-200',
    ];

    // ── SKU mapping states ───────────────────────────────────────────────────
    public const MAP_MAPPED     = 'mapped';
    public const MAP_PENDING    = 'pending';
    public const MAP_NOT_MAPPED = 'not_mapped';

    protected $fillable = [
        'left_out_skus',
        'reference',
        'sheet_request_no',
        'sheet_request_date',
        'sheet_requested_by',
        'sheet_snapshot',
        'from_sheet',
        'name',
        'user_id',
        'store_id',
        'request_type',
        'brand',
        'category',
        'status',
        'priority',
        'store_launch_date',
        'online_launch_date',
        'supplier_images_available',
        'image_source',
        'images_location',
        'images_url',
        'images_quality_confirmed_at',
        'images_problem_note',
        'status_note',
        'images_return_to',
        'photoshoot_required',
        'photoshoot_scheduled_at',
        'photoshoot_status',
        'photoshoot_decision',
        'photoshoot_decided_at',
        'image_request_decision',
        'image_requested_at',
        'photoshoot_studio',
        'photoshoot_notes',
        'use_ai_content',
        'ai_content_session_id',
        'ai_content_decision',
        'ai_content_decided_at',
        'notes',
        'validation_status',
        'total_skus',
        'mapped_skus',
        'pending_skus',
        'not_mapped_skus',
        'validated_at',
        'shopify_verified_at',
        'validation_error',
        'images_check_status',
        'images_checked_at',
        'images_check_error',
        'on_hold',
        'hold_reason',
        'hold_since',
        'hold_by',
        'published_at',
        'completed_at',
        'cancelled_at',
        'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'sheet_snapshot'            => 'array',
            'from_sheet'                => 'boolean',
            'sheet_request_date'        => 'date',
            // [{sku, reason: not_mapped|unticked}] — what the upload asked for but did not go in.
            'left_out_skus'             => 'array',
            'photoshoot_decided_at'     => 'datetime',
            'image_requested_at'        => 'datetime',
            'images_quality_confirmed_at' => 'datetime',
            'store_launch_date'         => 'date',    // expected showroom launch; a day, not a slot
            'online_launch_date'        => 'datetime',
            // A booking, so it carries a time — "Tuesday" is not a slot.
            'photoshoot_scheduled_at'   => 'datetime',
            'supplier_images_available' => 'boolean',
            'photoshoot_required'       => 'boolean',
            'use_ai_content'            => 'boolean',
            'on_hold'                   => 'boolean',
            'hold_since'                => 'datetime',
            'validated_at'              => 'datetime',
            'shopify_verified_at'       => 'datetime',
            'images_checked_at'         => 'datetime',
            'published_at'              => 'datetime',
            'completed_at'              => 'datetime',
            'cancelled_at'              => 'datetime',
        ];
    }

    // ── Relations ────────────────────────────────────────────────────────────

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * Live assignments only. The single answer to "who owns this role" — the
     * owner columns that used to duplicate this are gone.
     */
    /** Shopify draft products staged from the tracking sheet, awaiting review. */
    public function draftProducts(): HasMany
    {
        return $this->hasMany(ProductRequestDraftProduct::class);
    }

    public function currentAssignments(): HasMany
    {
        return $this->hasMany(ProductRequestAssignment::class)->whereNull('ended_at');
    }

    /** Who holds a role right now, if anyone. */
    public function ownerFor(string $role): ?User
    {
        return $this->assignmentFor($role)?->user;
    }

    public function skus(): HasMany
    {
        return $this->hasMany(ProductRequestSku::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(ProductRequestActivity::class)->latest('created_at')->latest('id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ProductRequestAttachment::class);
    }

    /** Shoot folders sent for this request from Photoshoot Upload. */
    public function photoUploads(): HasMany
    {
        return $this->hasMany(PhotoUpload::class);
    }

    /**
     * Requests a shoot folder can be filed against: still open, with a shoot
     * that has not been marked completed or cancelled.
     */
    public function scopeAcceptsShootPhotos($query)
    {
        return $query->where('photoshoot_decision', 'yes')
            ->whereIn('photoshoot_status', self::SHOOT_OPEN_STATUSES)
            ->whereNotIn('status', self::CLOSED_STATUSES);
    }

    /** Can a shoot folder still be uploaded for this request? */
    public function acceptsShootPhotos(): bool
    {
        return $this->photoshoot_decision === 'yes'
            && $this->shootIsOpen()
            && !$this->isClosed();
    }

    /** What the upload form fills in when this request is picked. */
    public function shootUploadDefaults(): array
    {
        $date = $this->photoshoot_scheduled_at && !$this->photoshoot_scheduled_at->isFuture()
            ? $this->photoshoot_scheduled_at
            : now();

        return [
            'id'         => $this->id,
            'label'      => $this->reference . ' · ' . $this->displayName() . ($this->store ? ' · ' . $this->store->name : ''),
            'reference'  => $this->reference,
            'brand'      => User::normalizeBrand($this->brand) ?? '',
            'shootDate'  => $date->toDateString(),
            'categories' => in_array($this->category, self::CATEGORIES, true) ? [$this->category] : [],
            'quantity'   => $this->total_skus ?: '',
            'shootOpen'  => $this->shootIsOpen(),
        ];
    }

    /** The AI Content Generator run this request kicked off, if any. */
    public function aiContentSession(): BelongsTo
    {
        return $this->belongsTo(\App\Models\AiContentSession::class, 'ai_content_session_id');
    }

    /**
     * AI generation needs products that already exist in Shopify — it reads
     * their images. For brand-new products that is only true once they have
     * been uploaded, so the button is offered from the content stage onward and
     * only when something is actually there to work with.
     */
    public function canGenerateAiContent(): bool
    {
        if (!$this->use_ai_content || $this->isClosed()) {
            return false;
        }

        return $this->skus()->where('in_shopify', true)->exists();
    }

    /** Every assignment ever made on this request, current and historic. */
    public function assignments(): HasMany
    {
        return $this->hasMany(ProductRequestAssignment::class);
    }

    /** The live assignment for one role. */
    public function assignmentFor(string $role): ?ProductRequestAssignment
    {
        return $this->currentAssignments->firstWhere('role', $role);
    }

    /** The brief attached to the stage the request is sitting at. */
    public function currentAssignment(): ?ProductRequestAssignment
    {
        $field = $this->currentGuide()['field'];

        return $field ? $this->assignmentFor($field) : null;
    }

    /** Assignments this user holds that are past their own deadline. */
    public function overdueAssignmentsFor(User $user)
    {
        return $this->currentAssignments
            ->where('user_id', $user->id)
            ->filter(fn ($a) => $a->isOverdue());
    }

    /** Mood boards and reference shots supplied with the request. */
    public function referenceImages(): HasMany
    {
        return $this->attachments()->where('kind', ProductRequestAttachment::KIND_REFERENCE);
    }

    /** The brand team's written content, when they aren't using the AI generator. */
    public function contentSheets(): HasMany
    {
        return $this->attachments()->where('kind', ProductRequestAttachment::KIND_CONTENT);
    }

    /** The SKU CSVs as uploaded, at submission and from later "add SKUs". */
    public function skuFiles(): HasMany
    {
        return $this->attachments()->where('kind', ProductRequestAttachment::KIND_SKU_FILE)->latest('id');
    }

    /**
     * Common reasons work stalls, offered as one-click picks so the reason is
     * consistent enough to report on. Free text is always allowed as well.
     */
    public const HOLD_REASONS = [
        'Samples not received at studio',
        'Waiting for product samples from supplier',
        'Studio or photographer unavailable',
        'Waiting on brand team for information',
        'Waiting on supplier images',
        'Launch postponed by the brand',
    ];

    public function isOnHold(): bool
    {
        return (bool) $this->on_hold && !$this->isClosed();
    }

    /** Whole days this request has been stalled — the number worth escalating on. */
    public function heldForDays(): ?int
    {
        if (!$this->isOnHold() || !$this->hold_since) {
            return null;
        }

        return (int) $this->hold_since->startOfDay()->diffInDays(now()->startOfDay());
    }

    public function holdSetter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hold_by');
    }

    public function scopeOnHold($query)
    {
        return $query->where('on_hold', true)
            ->whereNotIn('status', self::CLOSED_STATUSES);
    }

    /**
     * Who is responsible for a stage and what they have to do, adjusted for this
     * request's own settings.
     *
     * @return array{role: ?string, what: ?string, owner: ?User, field: ?string}
     */
    public function guideFor(string $stage): array
    {
        $guide = self::STAGE_GUIDE[$stage] ?? ['role' => null, 'field' => null, 'what' => null];

        // The content stage means something different when the brand team writes
        // the copy themselves.
        if ($stage === self::AI_CONTENT && !$this->use_ai_content) {
            $guide['what'] = $this->awaitingContentSheet()
                ? 'The brand team is providing the copy themselves — chase them for the content sheet, then apply it to the products.'
                : 'Apply the copy from the brand team\'s content sheet to the products.';
        }

        // Waiting for mapping is the one stage that can be blocked on someone
        // outside the request's own assignment list.
        // Gathering images means something different per source.
        if ($stage === self::WAITING_IMAGES) {
            $guide['what'] = match ($this->image_source) {
                self::IMG_PHOTOSHOOT    => 'Get the samples into the studio, then book the shoot and set the date when you move the request on.',
                self::IMG_BRAND_WEBSITE => 'Collect the product images from the brand website, then hand them over for editing.',
                default                 => 'Chase the supplier for the product images, then hand them over for editing.',
            };
        }

        // Supplier images sent back as wrong: the task is the requester's, who
        // pointed at them, not the photoshoot coordinator's.
        if ($stage === self::WAITING_IMAGES && $this->awaitingRightImages()) {
            $count = $this->skusWithImageProblem()->count();

            return [
                'role'     => 'Requester',
                'role_key' => null,
                'what'     => "The images for {$count} " . ($count === 1 ? 'SKU were' : 'SKUs were') . ' wrong or missing. Send the right ones, then click Images received.',
                'field'    => null,
                'owner'    => $this->user,
            ];
        }

        // Where the images come from was answered on the form; asking again
        // here read as if nobody had.
        if ($stage === self::SKU_VERIFIED && $this->image_source) {
            $checked = $this->requiresMapping() ? 'Every SKU is mapped' : 'The SKUs are checked';
            $next    = ($n = $this->suggestedNextStatus()) ? $this->stageLabel($n) : 'the next stage';

            $guide['what'] = match ($this->image_source) {
                self::IMG_PHOTOSHOOT    => "{$checked} and the products are going to the photoshoot. Next: {$next}.",
                self::IMG_BRAND_WEBSITE => "{$checked} and the images come from the brand website. Next: {$next}.",
                default                 => "{$checked} and the supplier has sent the images. Next: {$next}.",
            };
        }

        if ($stage === self::WAITING_MAPPING && $this->total_skus > 0) {
            $outstanding = $this->pending_skus + $this->not_mapped_skus;
            $guide['what'] = "{$outstanding} of {$this->total_skus} SKUs still need mapping. " . $guide['what'];
        }

        return [
            'role'     => $guide['role'],
            'role_key' => $guide['role_key'] ?? null,
            'what'     => $guide['what'],
            'field'    => $guide['field'],
            'owner'    => $guide['field'] ? $this->ownerFor($guide['field']) : null,
        ];
    }

    /** Guidance for the stage the request is sitting in right now. */
    public function currentGuide(): array
    {
        return $this->guideFor($this->status);
    }

    /**
     * How this user relates to the stage the request is sitting in.
     *
     *   'mine'    — they are personally assigned to it
     *   'my_team' — nobody is assigned, but their workflow role owns this stage,
     *               so it IS their team's job even though no name is on it
     *   'other'   — someone else's
     *   'none'    — closed, or the viewer has no stake
     *
     * The 'my_team' case is the one that matters: without it, unassigned work
     * is invisible to the very people who are supposed to pick it up.
     */
    public function ownershipFor(?User $user): string
    {
        if (!$user || $this->isClosed()) {
            return 'none';
        }

        $guide = $this->currentGuide();

        if ($guide['owner'] && (int) $guide['owner']->id === $user->id) {
            return 'mine';
        }

        if (!$guide['owner'] && $guide['role_key'] && $user->pcr_role === $guide['role_key']) {
            return 'my_team';
        }

        return $guide['owner'] ? 'other' : 'none';
    }

    /** Is the logged-in user the person this stage is waiting on? */
    public function isWaitingOn(?User $user): bool
    {
        return $this->ownershipFor($user) === 'mine';
    }

    /**
     * Can this user put their own name on the current stage? Only when the
     * stage has an assignment slot and it is empty — claiming never steals
     * work from someone who already has it.
     */
    public function claimableBy(?User $user): bool
    {
        if (!$user || $this->isClosed()) {
            return false;
        }

        $guide = $this->currentGuide();

        return $guide['field'] !== null && $guide['owner'] === null;
    }

    /** The assignment column the current stage is claimed through. */
    public function claimField(): ?string
    {
        return $this->currentGuide()['field'];
    }

    /** Brand team owes us a content sheet and hasn't sent one yet. */
    public function awaitingContentSheet(): bool
    {
        return !$this->use_ai_content && $this->contentSheets()->doesntExist();
    }

    /**
     * Whether the generator is worth offering instead of waiting for a sheet.
     *
     * "This request is not using the AI Content Generator" was a dead end: the
     * setting says where the copy was meant to come from, not whether the copy
     * exists. If products are live with nothing on them, writing it here is a
     * real option whatever the request was raised with.
     */
    public function couldGenerateInsteadOfSheet(): bool
    {
        return $this->awaitingContentSheet() && $this->needsContentCount() > 0;
    }

    /**
     * Delete this request for good, with everything that hangs off it.
     *
     * The child rows cascade in the database; the files on disk and the
     * notifications do not — notifications carry the request id in their
     * payload rather than a foreign key — so they are cleared here first.
     */
    public function purge(): void
    {
        foreach ($this->attachments as $attachment) {
            $path = storage_path("app/{$attachment->path}");

            if (is_file($path)) {
                @unlink($path);
            }
        }

        @rmdir(storage_path("app/product-requests/{$this->id}"));

        DB::table('notifications')
            ->where('data', 'like', '%"request_id":' . $this->id . ',%')
            ->delete();

        $this->delete();
    }

    // ── Reference generation ─────────────────────────────────────────────────

    /**
     * PCR-001, PCR-002, … — one running number, no year, padded to three
     * digits (it simply grows past PCR-999).
     *
     * The numbering started over at 001 when the tracking sheet was retired.
     * The sheet's own requests keep their PCR-<year>-<n> references, so the
     * two formats never collide on the unique index, and only the new format
     * counts towards the next number.
     *
     * Locks the latest row so two concurrent submissions can't claim the same
     * number — the unique index would reject the loser and lose the user's
     * whole form otherwise.
     */
    public static function nextReference(): string
    {
        return DB::transaction(function () {
            $last = static::withoutGlobalScope(self::SCOPE_HIDE_SHEET)
                ->where('reference', 'like', 'PCR-%')
                ->where('reference', 'not like', 'PCR-%-%')   // not the sheet's PCR-<year>-<n>
                ->lockForUpdate()
                ->orderByDesc('id')
                ->value('reference');

            $seq = $last ? ((int) substr($last, 4)) + 1 : 1;

            return sprintf('PCR-%03d', $seq);
        });
    }

    // ── Workflow helpers ─────────────────────────────────────────────────────

    /**
     * What to call this request in a list. Falls back to brand + category so a
     * request raised before names existed — or one someone left blank — still
     * reads as something, never as an empty cell.
     */
    /**
     * Who asked for this. Sheet-synced requests carry the free-typed name from
     * the tracking sheet's "Requested By" column — that person rarely has a User
     * row, and user_id is then just whoever ran the sync, so the sheet name wins.
     */
    public function requesterName(): string
    {
        return filled($this->sheet_requested_by)
            ? $this->sheet_requested_by
            : ($this->user?->name ?? '—');
    }

    public function displayName(): string
    {
        if (filled($this->name)) {
            return $this->name;
        }

        return collect([$this->brand, $this->category])
            ->filter()
            ->implode(' · ') ?: $this->reference;
    }

    public function statusLabel(): string
    {
        return $this->stageLabel($this->status);
    }

    /**
     * The stage to show in a list's Status column. SKU Mapped is a hand-off
     * point, not somewhere work sits: once it is reached the request is really
     * waiting on the next stage, so that is what the list shows. Every other
     * status shows as itself.
     */
    public function listStage(): string
    {
        // Only a hand-off once every product is actually there.
        if ($this->status === self::SKU_VERIFIED && !$this->hasSkusMissingFromShopify()) {
            return $this->suggestedNextStatus() ?? $this->status;
        }

        return $this->status;
    }

    /**
     * Still at the start with products Shopify does not have — not mapped in
     * Cegid, or not created yet. Nothing after this can happen until they are.
     */
    public function hasSkusMissingFromShopify(): bool
    {
        if (!in_array($this->status, [self::SUBMITTED, self::WAITING_MAPPING, self::SKU_VERIFIED], true)) {
            return false;
        }

        return $this->missingFromShopify ??= $this->skus()->where('in_shopify', false)->exists();
    }

    /** Memo for hasSkusMissingFromShopify(): a list asks it twice per row. */
    protected ?bool $missingFromShopify = null;

    /**
     * How much of the request is actually live on Shopify: every SKU counts, and
     * one is live only when it is on Shopify and published there. 15 of 20 live
     * is 75%. Memoised: a list asks for it per row, more than once.
     *
     * @return array{total:int, live:int, percent:int}
     */
    public function publishProgress(): array
    {
        if ($this->publishProgress === null) {
            $row = $this->skus()->toBase()->selectRaw(
                'count(*) as total, coalesce(sum(case when in_shopify = 1 and shopify_published = 1 then 1 else 0 end), 0) as live'
            )->first();

            $total = (int) ($row->total ?? 0);
            $live  = (int) ($row->live ?? 0);

            $this->publishProgress = [
                'total'   => $total,
                'live'    => $live,
                // Floor, so 199 of 200 never reads as a finished 100%.
                'percent' => $total > 0 ? (int) floor($live / $total * 100) : 0,
            ];
        }

        return $this->publishProgress;
    }

    protected ?array $publishProgress = null;

    /** Some of its products are live on Shopify and some are not, at whatever stage it is. */
    public function isPartiallyPublished(): bool
    {
        if ($this->status === self::CANCELLED) {
            return false;
        }

        $p = $this->publishProgress();

        return $p['live'] > 0 && $p['live'] < $p['total'];
    }

    /** "Partially published · 75%" */
    public function partialPublishLabel(): string
    {
        return 'Partially published · ' . $this->publishProgress()['percent'] . '%';
    }

    /**
     * Live SKUs the image check found with no picture, split by whether they
     * have already been put forward for a shoot.
     */
    public function skusWithoutImages(): HasMany
    {
        return $this->skus()->where('in_shopify', true)->where('has_images', false);
    }

    /**
     * The SKUs the studio has to photograph: every SKU except the ones the
     * image check found already have a picture on Shopify.
     *
     * A request of 50 where 25 are already live with pictures sends the studio
     * 25. Unchecked SKUs (has_images null) and SKUs not in Shopify yet are
     * kept: nothing says they have a picture, and leaving one out of the shoot
     * list is the costlier mistake.
     */
    public function skusToPhotograph(): HasMany
    {
        return $this->skus()->where(fn ($q) => $q->whereNull('has_images')->orWhere('has_images', false));
    }

    /** Messages written before this are treated as read: the badge started counting here. */
    public const CHAT_UNREAD_SINCE = '2026-12-03 00:00:00';

    /**
     * Discussion messages each of these requests holds that this person has not
     * read, written by somebody else. One query for a whole page of rows.
     *
     * @param  list<int>  $ids
     * @return array<int,int>  request id => unread count (requests with none are absent)
     */
    public static function unreadMessageCounts(User $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $activities = (new ProductRequestActivity)->getTable();

        return \Illuminate\Support\Facades\DB::table("{$activities} as a")
            ->leftJoin('product_request_chat_reads as r', fn ($j) => $j
                ->on('r.product_request_id', '=', 'a.product_request_id')
                ->where('r.user_id', $user->id))
            ->whereIn('a.product_request_id', $ids)
            ->where('a.action', 'comment')
            ->where('a.created_at', '>=', self::CHAT_UNREAD_SINCE)
            ->where(fn ($q) => $q->whereNull('a.user_id')->orWhere('a.user_id', '!=', $user->id))
            ->whereRaw('a.id > coalesce(r.last_read_activity_id, 0)')
            ->groupBy('a.product_request_id')
            ->selectRaw('a.product_request_id as id, count(*) as n')
            ->pluck('n', 'id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /** Mark the Discussion read up to its latest message. */
    public function markMessagesReadBy(User $user): void
    {
        $last = (int) $this->activities()->where('action', 'comment')->max('id');

        \Illuminate\Support\Facades\DB::table('product_request_chat_reads')->updateOrInsert(
            ['user_id' => $user->id, 'product_request_id' => $this->id],
            ['last_read_activity_id' => $last, 'updated_at' => now(), 'created_at' => now()],
        );
    }

    /** Sent back because the supplier's images were wrong or missing, and still waiting for the right ones. */
    public function awaitingRightImages(): bool
    {
        return $this->status === self::WAITING_IMAGES && $this->images_return_to !== null;
    }

    /** SKUs whose supplier images were reported wrong or missing and have not been replaced. */
    public function skusWithImageProblem(): HasMany
    {
        return $this->skus()->whereNotNull('images_problem_at');
    }

    /**
     * No picture, and not waiting on a shoot that is still to happen.
     *
     * A shoot request only holds while that shoot is open. Once it is
     * completed or called off, a product that still has no picture was not
     * covered by it (often only some of the products get shot and edited) and
     * is the balance, ready to be sent for another shoot.
     */
    public function skusNeedingShoot(): HasMany
    {
        return $this->shootIsOpen()
            ? $this->skusWithoutImages()->whereNull('photoshoot_requested_at')
            : $this->skusWithoutImages();
    }

    /**
     * When the last shoot was marked completed or cancelled, or null when the
     * trail does not say (older requests, or no shoot yet).
     */
    public function shootFinishedAt(): ?\Illuminate\Support\Carbon
    {
        $at = $this->activities()
            ->where('action', 'photoshoot')
            ->whereIn('description', [
                'Photoshoot ' . strtolower(self::SHOOT_STATUSES[self::SHOOT_COMPLETED]),
                'Photoshoot ' . strtolower(self::SHOOT_STATUSES[self::SHOOT_CANCELLED]),
            ])
            ->max('created_at');

        return $at ? \Illuminate\Support\Carbon::parse($at) : null;
    }

    /**
     * Have the pictures been checked since the shoot finished?
     *
     * Before that, "no picture" is what Shopify said before the edited photos
     * went up, and sending those products to the studio again would reshoot
     * work already done.
     */
    public function imagesCheckedSinceShoot(): bool
    {
        if ($this->shootIsOpen()) {
            return true;
        }

        $finished = $this->shootFinishedAt();

        return $finished === null
            || ($this->images_checked_at !== null && $this->images_checked_at->gte($finished));
    }

    public function imageCheckSummary(): array
    {
        $row = $this->skus()->toBase()->where('in_shopify', true)->selectRaw(
            'count(*) as live, '
            . 'coalesce(sum(case when has_images = 1 then 1 else 0 end),0) as with_images, '
            . 'coalesce(sum(case when has_images = 0 then 1 else 0 end),0) as without_images, '
            . 'coalesce(sum(case when has_images = 0 and photoshoot_requested_at is not null then 1 else 0 end),0) as requested'
        )->first();

        $requested = (int) ($row->requested ?? 0);
        $open      = $this->shootIsOpen();

        return [
            'live'      => (int) ($row->live ?? 0),
            'with'      => (int) ($row->with_images ?? 0),
            'without'   => (int) ($row->without_images ?? 0),
            // Waiting on the shoot that is still to happen.
            'requested' => $open ? $requested : 0,
            // Were in a shoot that is now over, and still have no picture.
            'balance'   => $open ? 0 : $requested,
            // Safe to send the balance: checked since the shoot finished.
            'fresh'     => $this->imagesCheckedSinceShoot(),
        ];
    }

    public function listStatusLabel(): string
    {
        // Once closed as Published the status itself says so; earlier stages keep
        // their own label and show the progress beside it.
        if ($this->status === self::PUBLISHED && $this->isPartiallyPublished()) {
            return $this->partialPublishLabel();
        }

        return $this->hasSkusMissingFromShopify() ? 'SKU Not Mapped' : $this->stageLabel($this->listStage());
    }

    public function listStatusColor(): string
    {
        if ($this->status === self::PUBLISHED && $this->isPartiallyPublished()) {
            return 'bg-amber-50 text-amber-700 border-amber-200';
        }

        return $this->hasSkusMissingFromShopify()
            ? 'bg-red-50 text-red-700 border-red-200'
            : (self::STATUS_COLORS[$this->listStage()] ?? 'bg-gray-100 text-gray-700 border-gray-200');
    }

    /**
     * Stage name as it applies to THIS request. "AI Content Generation" is a lie
     * when the brand team is writing the copy themselves, and the content team
     * needs to know which it is at a glance.
     */
    public function stageLabel(string $stage): string
    {
        if ($stage === self::AI_CONTENT && !$this->use_ai_content) {
            return 'Content from Brand Team';
        }

        // "Mapped" is only true where Cegid maps SKUs. Elsewhere the check just
        // confirms the list was received — the products may not exist yet.
        if ($stage === self::SKU_VERIFIED && $this->store_id && !$this->requiresMapping()) {
            return 'SKUs Checked';
        }

        return self::STATUS_LABELS[$stage] ?? $stage;
    }

    public function statusColor(): string
    {
        return self::STATUS_COLORS[$this->status] ?? 'bg-gray-100 text-gray-700 border-gray-200';
    }

    public function priorityLabel(): string
    {
        return self::PRIORITIES[$this->priority] ?? $this->priority;
    }

    public function priorityColor(): string
    {
        return self::PRIORITY_COLORS[$this->priority] ?? 'bg-gray-100 text-gray-600 border-gray-200';
    }

    public function stageIndex(): int
    {
        $i = array_search($this->status, $this->pipeline(), true);
        return $i === false ? -1 : $i;
    }

    public function isClosed(): bool
    {
        return in_array($this->status, self::CLOSED_STATUSES, true);
    }

    public function isBlockedOnMapping(): bool
    {
        return $this->status === self::WAITING_MAPPING;
    }

    /**
     * Whether this request's website goes through Cegid mapping at all.
     * Only websites flagged in Stores (Blue Salon) do — everywhere else there is
     * no mapping step, so the request must not wait on anybody to map it.
     */
    public function requiresMapping(): bool
    {
        return (bool) $this->store?->requires_sku_mapping;
    }

    /** Every SKU mapped — the gate for leaving "Waiting for Mapping". */
    public function isFullyMapped(): bool
    {
        // No mapping step for this website, so there is nothing to wait for.
        if (!$this->requiresMapping()) {
            return true;
        }

        return $this->total_skus > 0 && $this->mapped_skus === $this->total_skus;
    }

    // ── The balance: SKUs still waiting on Cegid ─────────────────────────────

    /**
     * SKUs nobody has mapped yet.
     *
     * Only meaningful on a Cegid website — everywhere else a SKU that isn't in
     * Shopify is simply a product nobody has uploaded yet, which is the normal
     * state of a new brand.
     */
    public function balanceSkus(): int
    {
        if (!$this->requiresMapping()) {
            return 0;
        }

        return max(0, $this->total_skus - $this->mapped_skus);
    }

    /**
     * SKUs not in Shopify yet — mapping step or no mapping step.
     *
     * Deliberately not balanceSkus(), which answers a different question: how
     * many SKUs are holding up the Cegid gate, and so is nought on a website
     * that has no gate. That was read as "nothing is outstanding" and told a
     * brand manager to finish a request with 21 of its 40 SKUs still missing.
     *
     * A SKU counts as mapped once it is found in Shopify, and the SKU check
     * works that out the same way for every website — so this is a real number
     * everywhere, which is what a progress figure has to be.
     */
    public function unmappedSkus(): int
    {
        return max(0, $this->total_skus - $this->mapped_skus);
    }

    // ── Copy: which SKUs already have a description ──────────────────────────

    /**
     * SKUs live in Shopify with no copy on them.
     *
     * The point of counting them separately: on a website with no Cegid step, a
     * request of twenty SKUs where ten already read well only needs content for
     * the other ten — and regenerating over the ten that are written is worse
     * than doing nothing.
     */
    public function skusMissingDescription(): HasMany
    {
        return $this->skus()->where('in_shopify', true)->where('has_description', false);
    }

    /**
     * SKUs still waiting on copy: live in Shopify, no description there, none in
     * the uploaded file, and nobody has either started writing or decided to
     * leave them.
     *
     * Per SKU rather than per request, because the two are not the same question.
     * Thirty SKUs where twenty-eight were mapped first, generated for, and the
     * last two mapped afterwards leaves exactly those two here — which is what
     * gets offered, not the twenty-eight again and not nothing at all.
     */
    /** Live on Shopify as a draft: the only products AI content is written for. */
    public function draftSkusOnShopify(): HasMany
    {
        return $this->skus()->where('in_shopify', true)
            ->where(fn ($q) => $q->whereNull('shopify_published')->orWhere('shopify_published', false));
    }

    public function skusNeedingContent(): HasMany
    {
        return $this->skus()
            ->where('in_shopify', true)                  // the generator reads live images
            // Drafts only: a product already published has live copy a customer is
            // reading, and writing over it is not what this button is for.
            ->where(fn ($q) => $q->whereNull('shopify_published')->orWhere('shopify_published', false))
            // An uploaded file that carried a description for it is copy on its way.
            ->where(fn ($q) => $q->whereNull('sheet_has_description')->orWhere('sheet_has_description', false))
            ->where('has_description', false)            // and there is none in Shopify to overwrite
            ->whereNull('content_started_at')
            ->whereNull('content_skipped_at');
    }

    /** SKUs the sheet does carry copy for — theirs to apply, not ours to write. */
    public function sheetSuppliedCount(): int
    {
        return $this->skus()->where('sheet_has_description', true)->count();
    }

    /**
     * Live SKUs the check has not read a description back for.
     *
     * Null is not "has no copy" — it means nobody has looked. Generating over a
     * description somebody wrote is worse than waiting, so these are counted
     * apart and reported as needing a check rather than needing copy.
     */
    public function descriptionsUncheckedCount(): int
    {
        return $this->skus()->where('in_shopify', true)->whereNull('has_description')->count();
    }

    public function missingDescriptionCount(): int
    {
        return $this->skusMissingDescription()->count();
    }

    public function needsContentCount(): int
    {
        return $this->skusNeedingContent()->count();
    }

    public function describedCount(): int
    {
        return $this->skus()->where('in_shopify', true)->where('has_description', true)->count();
    }

    /** Live SKUs whose copy is written, being written, or deliberately left. */
    public function contentHandledCount(): int
    {
        return $this->skus()->where('in_shopify', true)->count() - $this->needsContentCount();
    }

    /**
     * Whether to offer content for the SKUs that have none.
     *
     * The offer comes back whenever new SKUs arrive without copy — a SKU mapped
     * today is a fresh question, even if the same request was asked last week.
     * What does not come back is a SKU already answered for.
     */
    public function canOfferContentForMissing(): bool
    {
        return !$this->isClosed() && $this->needsContentCount() > 0;
    }

    /**
     * What is going live incomplete, in words.
     *
     * A request can be published with SKUs still unmapped and with no copy
     * written — both are legitimate calls, and both are invisible afterwards
     * unless somebody writes them down at the moment it is published.
     *
     * @return array<int, string>
     */
    public function publishGaps(): array
    {
        $gaps = [];

        if ($balance = $this->balanceSkus()) {
            $gaps[] = "{$balance} of {$this->total_skus} SKU(s) never mapped in Cegid";
        }

        if ($this->not_mapped_skus > 0) {
            $gaps[] = "{$this->not_mapped_skus} SKU(s) marked as not mappable";
        }

        if ($this->ai_content_decision === 'skip') {
            $gaps[] = 'AI content skipped — copy supplied by the brand team';
        } elseif ($this->use_ai_content && !$this->ai_content_session_id) {
            $gaps[] = 'AI content was never generated';
        }

        if ($blank = $this->skus()->where('in_shopify', true)->where('has_description', false)->count()) {
            $gaps[] = "{$blank} SKU(s) live in Shopify with no description";
        }

        if ($this->isWaitingOnPhotoshoot()) {
            $gaps[] = 'the photoshoot is not finished — '
                . strtolower(self::SHOOT_STATUSES[$this->photoshoot_status] ?? 'not started');
        }

        return $gaps;
    }

    public function hasSkuBalance(): bool
    {
        return $this->balanceSkus() > 0;
    }

    /**
     * SKUs set aside when the request went ahead with the mapped ones, and not
     * yet moved on to a request of their own. Each carries what the last
     * Check SKUs said of it — 'mapped' true or false — once one has looked.
     *
     * @return list<array{sku: string, reason: string, mapped?: bool}>
     */
    public function setAsideRows(): array
    {
        return collect($this->left_out_skus ?? [])
            ->filter(fn ($row) => ($row['reason'] ?? null) === self::LEFT_SET_ASIDE && empty($row['moved_to']))
            ->values()->all();
    }

    /** @return list<string> */
    public function setAsideSkus(): array
    {
        return array_column($this->setAsideRows(), 'sku');
    }

    /**
     * Set-aside SKUs still not mapped, as far as the last check knows.
     *
     * @return list<string>
     */
    public function setAsideUnmappedSkus(): array
    {
        return array_column(array_filter($this->setAsideRows(), fn ($row) => empty($row['mapped'])), 'sku');
    }

    /**
     * What a follow-up request would pick up once this one is done: the SKUs
     * set aside, those left out at submission as not mapped, and any still on
     * it unmapped from before set-aside existed.
     *
     * @return list<string>
     */
    public function followUpSkus(): array
    {
        $left = collect($this->left_out_skus ?? [])
            ->filter(fn ($row) => in_array($row['reason'] ?? null, self::FOLLOW_UP_REASONS, true) && empty($row['moved_to']))
            ->pluck('sku');

        $onIt = $this->requiresMapping()
            ? $this->skus()->where('mapping_status', '!=', self::MAP_MAPPED)->orderBy('id')->pluck('sku')
            : collect();

        return $left->merge($onIt)->unique()->values()->all();
    }

    /** Published with SKUs that never went live: time to offer a new request for them. */
    public function offersFollowUp(): bool
    {
        return in_array($this->status, [self::PUBLISHED, self::COMPLETED], true) && $this->followUpSkus() !== [];
    }

    /**
     * The requests this one's leftover SKUs went on to, by reference.
     *
     * @return list<string>
     */
    public function followUpReferences(): array
    {
        return collect($this->left_out_skus ?? [])->pluck('moved_to')->filter()->unique()->values()->all();
    }

    /**
     * How much of the request can actually go live — mapped SKUs as a share of
     * the whole. This is the number to quote at the end: "18 of 20 (90%)" says
     * far more about where a launch stands than the stage name does.
     */
    public function skuCompletionPercent(): int
    {
        if ($this->total_skus < 1) {
            return 0;
        }

        return (int) round($this->mapped_skus / $this->total_skus * 100);
    }

    /**
     * How the team refers to this request on the sheet: its number and its date.
     *
     * The pair is what they search by, and the date is also half of what ties the
     * request to its SKU rows on the category tab — so showing it saves opening
     * the sheet to look it up.
     */
    /**
     * Published from here, onto Shopify: a Bluesalon request created inside
     * the system (uploaded product list). Requests synced from the SharePoint
     * tracking sheet keep the plain publish, and go live the way they always have.
     */
    public function publishesToShopify(): bool
    {
        return $this->requiresMapping() && $this->sheet_request_no === null;
    }

    public function sheetLabel(): ?string
    {
        if (!$this->sheet_request_no) {
            return null;
        }

        return 'Sheet #' . $this->sheet_request_no
            . ($this->sheet_request_date ? ' · ' . $this->sheet_request_date->format('d M Y') : '');
    }

    /**
     * Whether this request has ever been parked at Waiting for Mapping.
     *
     * Separates a request that was waved straight past the mapping stage
     * (submitted → SKU verified, because the website's Cegid tick was off) from
     * one the team dealt with — finished, or deliberately carried on with the
     * mapped half. Only the first kind may be pulled back when the tick changes.
     */
    public function hasBeenToMapping(): bool
    {
        return $this->activities()
            ->whereIn('action', ['status_changed', 'created'])
            ->where('to_status', self::WAITING_MAPPING)
            ->exists();
    }

    /**
     * Enough mapped to get on with, but not all of it.
     *
     * The condition for carrying on with part of a request rather than holding
     * ten good SKUs hostage to ten nobody has mapped yet.
     */
    public function canContinueWithMapped(): bool
    {
        // SKU Mapped too: a request carried on with before set-aside existed
        // is sitting there with its balance still on it.
        return in_array($this->status, [self::WAITING_MAPPING, self::SKU_VERIFIED], true)
            && $this->requiresMapping()
            && $this->mapped_skus > 0
            && $this->hasSkuBalance()
            && !$this->isClosed();
    }

    /**
     * The pipeline grouped into the four things people actually talk about.
     * Twelve stages in one strip is unreadable — and it hides the fact that
     * Photoshoot and Content are separate pieces of work owned by different
     * teams. Grouping keeps the same stages while making that obvious.
     */
    public const PHASES = [
        'intake' => [
            'label'  => 'Intake & Verification',
            'stages' => [self::SUBMITTED, self::WAITING_MAPPING, self::SKU_VERIFIED],
        ],
        'content' => [
            'label'  => 'Content Creation',
            'stages' => [self::AI_CONTENT],
        ],
        'photoshoot' => [
            'label'  => 'Photoshoot',
            // IMAGE_EDITING (Photo Editing) is set by hand only. It belongs
            // here rather than with the copy: editing is what the people who
            // took the pictures do to them.
            'stages' => [
                self::WAITING_IMAGES, self::PHOTOSHOOT_PENDING, self::PHOTOSHOOT_SCHEDULED, self::PHOTOSHOOT_IN_PROGRESS,
                self::PHOTOSHOOT_COMPLETED, self::IMAGE_EDITING,
            ],
        ],
        'launch' => [
            'label'  => 'Review & Launch',
            'stages' => [self::QA_REVIEW, self::READY_FOR_UPLOAD, self::INTEGRATION_ISSUE, self::PUBLISHED, self::COMPLETED],
        ],
    ];

    /**
     * Does this stage exist for this request at all?
     *
     * The stage the request is currently sitting in always counts, whatever the
     * flags say — a request can be parked somewhere and then have the flag that
     * created that stage switched off, and a stepper missing the live status
     * would render as no progress at all.
     */
    public function stageApplies(string $stage): bool
    {
        if ($stage === $this->status) {
            return true;
        }

        return match ($stage) {
            self::WAITING_MAPPING => $this->requiresMapping(),

            // Supplier images are already in hand; anything else must be gathered.
            self::WAITING_IMAGES => $this->needsImagesGathered(),

            self::PHOTOSHOOT_SCHEDULED, self::PHOTOSHOOT_IN_PROGRESS,
            self::PHOTOSHOOT_COMPLETED => $this->needsPhotoshoot(),

            // Set by hand only, so they show in the stepper only while the
            // request is on them (the check above).
            self::INTEGRATION_ISSUE, self::PHOTOSHOOT_PENDING => false,

            // Retired stages. Editing is part of the photoshoot — the people who
            // take the pictures finish them — so there is no separate editing
            // step to wait on; publishing is the end, so there is no upload
            // hand-off and no separate completion. Any of these still shows on a
            // request that is sitting on it from before the change, because the
            // check above returns early for the current stage.
            // Photo Editing is no longer retired, but it is still set by hand
            // only, so the same rule applies to it.
            self::IMAGE_EDITING, self::READY_FOR_UPLOAD, self::COMPLETED,
            self::QA_REVIEW => false,

            // Not retired, just conditional: a request whose copy comes from the
            // brand team has no generation step, and one that uses the generator
            // should be able to see it in the stepper rather than watching a
            // banner with no place in the workflow.
            self::AI_CONTENT => (bool) $this->use_ai_content,

            default => true,
        };
    }

    /** Phases that apply to this request, each with its state for the stepper. */
    public function phaseProgress(): array
    {
        $current = $this->displayStageIndex();
        $offset  = 0;
        $out     = [];

        $phases = self::PHASES;

        // With a shoot, the photoshoot is step 2 and the descriptions step 3.
        if ($this->imagesComeFirst()) {
            $phases = ['intake' => $phases['intake'], 'photoshoot' => $phases['photoshoot'], 'content' => $phases['content'], 'launch' => $phases['launch']];
        }

        foreach ($phases as $key => $phase) {
            $stages = array_values(array_filter($phase['stages'], fn ($s) => $this->stageApplies($s)));

            if (empty($stages)) {
                continue; // e.g. no photoshoot on this request
            }

            $end = $offset + count($stages) - 1;

            // Without a shoot this phase is just "we're waiting on images" —
            // calling it Photoshoot would be misleading.
            $label = ($key === 'photoshoot' && !$this->needsPhotoshoot())
                ? 'Product Images'
                : $phase['label'];

            $out[] = [
                'key'    => $key,
                'label'  => $label,
                'stages' => $stages,
                'start'  => $offset,
                'state'  => match (true) {
                    $current < 0        => 'upcoming',
                    $current > $end     => 'done',
                    // Sitting on the final stage of a closed request means the
                    // phase is finished, not still running — otherwise a
                    // published request reads "In Progress" at 100%.
                    $current >= $offset => $this->isClosed() ? 'done' : 'current',
                    default             => 'upcoming',
                },
            ];

            $offset += count($stages);
        }

        return $out;
    }

    /**
     * The stage order for this request.
     *
     * Normally the copy is written while the images are being sorted out. A
     * request with a photoshoot works in the order the team expects instead:
     * the shoot first (step 2), then the descriptions (step 3), then review and
     * publish (step 4).
     */
    public function pipeline(): array
    {
        if (!$this->imagesComeFirst()) {
            return self::PIPELINE;
        }

        $rest = array_values(array_diff(self::PIPELINE, [self::AI_CONTENT]));
        array_splice($rest, array_search(self::IMAGE_EDITING, $rest, true) + 1, 0, [self::AI_CONTENT]);

        return $rest;
    }

    /** The images are step 2 and the descriptions step 3: a shoot, or supplier images sent back as wrong. */
    public function imagesComeFirst(): bool
    {
        return $this->needsPhotoshoot() || $this->awaitingRightImages();
    }

    /** The stages this particular request actually passes through, in order. */
    public function displayStages(): array
    {
        return array_values(array_filter($this->pipeline(), fn ($s) => $this->stageApplies($s)));
    }

    /**
     * Stages offered in the Move to next stage dialog.
     *
     * Everything allowed, less the two the Photoshoot Schedule owns: booking and
     * finishing a shoot happen there, where the date and studio are set at the
     * same time. They stay *allowed* — the room performs exactly these moves — but
     * offering them here too gives two ways to do one thing, and the way without
     * the calendar wins by being closer to hand.
     */
    public function manualTransitions(): array
    {
        return array_values(array_diff(
            $this->allowedTransitions(),
            [self::PHOTOSHOOT_SCHEDULED, self::PHOTOSHOOT_IN_PROGRESS, self::PHOTOSHOOT_COMPLETED],
        ));
    }

    /**
     * Every status a user can set by hand, whatever the workflow rules say.
     *
     * The rules above cover the usual path. Real work does not always follow
     * it: an integration breaks, a shoot runs over, a published request has to
     * be reopened. Anyone working on the request can put it where it actually
     * is. Retired stages are left out; the current one is too, because moving
     * to it would change nothing.
     *
     * @return array<string, string>  status => label for this request
     */
    public function manualStatusOptions(): array
    {
        $hidden = [self::READY_FOR_UPLOAD, self::COMPLETED, self::QA_REVIEW, $this->status];

        $out = [];

        foreach (array_merge($this->pipeline(), [self::CANCELLED]) as $status) {
            if (!in_array($status, $hidden, true)) {
                $out[$status] = $this->stageLabel($status);
            }
        }

        return $out;
    }

    /** Position within displayStages() — drives the stepper and the progress bar. */
    public function displayStageIndex(): int
    {
        $i = array_search($this->status, $this->displayStages(), true);

        return $i === false ? -1 : $i;
    }

    /**
     * How far along the request is.
     *
     *   5%   products not on Shopify yet (not mapped, or not created)
     *   20%  intake still running, products on Shopify
     *   then an equal share per step of the stepper, counted when the step is
     *   done — with four steps, finishing intake is 25%, and so on
     *   95%  only going live is left (every description done)
     *   100% published
     */
    public function progressPercent(): int
    {
        if ($this->status === self::CANCELLED) {
            return 0;
        }

        if ($this->isClosed()) {
            return 100;
        }

        // Nothing left but going live — supplier images with every description
        // done, or brand-supplied copy with no shoot — is as far as a request
        // gets before publishing.
        $onlyLiveLeft = $this->suggestedNextStatus() === self::PUBLISHED;

        // Intake still running keeps its own small milestones.
        $phases = $this->phaseProgress();

        if (($phases[0]['state'] ?? null) !== 'done') {
            return $this->hasSkusMissingFromShopify() ? 5 : 20;
        }

        if ($onlyLiveLeft && $this->contentIsSettled()) {
            return 95;
        }

        // Each step of the stepper is an equal share, counted once it is done:
        // with four steps, finishing intake is 25%.
        $done = count(array_filter($phases, fn ($p) => $p['state'] === 'done'));

        return max(20, (int) round(100 * $done / max(1, count($phases))));
    }

    /**
     * The stage that naturally follows the current one for THIS request.
     *
     * Read off displayStages() rather than hard-coded per status, so a request
     * that skips the photoshoot leg is never pointed at a stage it does not
     * have. Only the mapping gate needs special handling, because a fully
     * mapped request jumps straight past Waiting for Mapping.
     */
    public function suggestedNextStatus(): ?string
    {
        if ($this->status === self::SUBMITTED) {
            return $this->isFullyMapped() ? self::SKU_VERIFIED : self::WAITING_MAPPING;
        }

        if ($this->status === self::WAITING_MAPPING) {
            // Part-mapped still points forward: the mapped SKUs are ready to work
            // on even while the balance is still unmapped.
            return $this->isFullyMapped() || $this->mapped_skus > 0 ? self::SKU_VERIFIED : null;
        }

        $stages = $this->displayStages();
        $index  = $this->displayStageIndex();

        return $index >= 0 ? ($stages[$index + 1] ?? null) : null;
    }

    /**
     * Statuses a user may move this request to. The suggested next stage plus
     * any later stage (skipping is legitimate — e.g. no photoshoot needed) and
     * one step back, so a QA rejection can bounce the request without an admin.
     */
    public function allowedTransitions(): array
    {
        if ($this->isClosed()) {
            return [];
        }

        // Work off the stages that apply to THIS request, so a request with no
        // photoshoot is never offered a photoshoot stage — forward or backward.
        $stages = $this->displayStages();
        $i      = $this->displayStageIndex();

        if ($i < 0) {
            return [];
        }

        // Waiting for Mapping with nothing mapped is a genuine dead stop — there
        // is no product to work on. With some of it mapped the request may carry
        // on with that part, and the balance follows once Cegid catches up.
        if ($this->status === self::WAITING_MAPPING && !$this->isFullyMapped() && $this->mapped_skus < 1) {
            return [self::CANCELLED];
        }

        $allowed = array_slice($stages, $i + 1);

        // One applicable step back for rework (QA bounce, re-shoot).
        if ($i > 0) {
            array_unshift($allowed, $stages[$i - 1]);
        }

        // A request that asked for a photoshoot is not finished until the
        // photoshoot is. Publishing means the products are live with their
        // pictures, so it waits for the studio — the room's status is what
        // releases it, not somebody moving past it here.
        if ($this->isWaitingOnPhotoshoot()) {
            $allowed = array_values(array_diff($allowed, [self::PUBLISHED, self::COMPLETED]));
        }

        $allowed[] = self::CANCELLED;

        return $allowed;
    }

    /**
     * Why this request cannot be published yet, or null when it can.
     *
     * One sentence, written for whoever is looking at the button — the block is
     * only useful if it says what would unblock it.
     */
    public function publishBlockedBecause(): ?string
    {
        if (!$this->isWaitingOnPhotoshoot()) {
            return null;
        }

        return 'The photoshoot is not finished ('
            . strtolower(self::SHOOT_STATUSES[$this->photoshoot_status] ?? 'not started')
            . '). The Photoshoot Schedule releases this request when the shoot is marked completed.';
    }

    /**
     * Whether this request is published only because the sheet said so.
     *
     * The sheet is allowed to take back a Completed it never meant, but only
     * its own claim: a request somebody published here did real work, and a
     * cleared cell must not undo it. Sheet-driven publishes are the ones with
     * no actor and a remark naming the sheet — both the import and the later
     * sync write them that way.
     */
    /**
     * Shopify was really asked, and none of these products are there.
     *
     * The evidence a request is not published in any sense that matters. Held
     * to the stamp rather than the SKU rows because a failed lookup reads
     * identically to an absent product, and reopening a finished request on the
     * strength of an API timeout is worse than leaving a wrong one published.
     */
    public function nothingLiveInShopify(): bool
    {
        return $this->shopify_verified_at !== null
            && $this->total_skus > 0
            && !$this->skus()->where('in_shopify', true)->exists();
    }

    public function publishedFromSheet(): bool
    {
        // Somebody publishing it here takes it back off the sheet, whatever the
        // sheet said before. Only a person's status change counts — the sync
        // never sets an actor.
        $publishedByHand = $this->activities()
            ->where('action', 'status_changed')
            ->where('to_status', self::PUBLISHED)
            ->whereNotNull('user_id')
            ->exists();

        if ($publishedByHand) {
            return false;
        }

        // Matched on the remark rather than to_status: the column was cleared on
        // historic rows by 2026_09_29_140000, which ran before it learned to
        // spare the 'created' row. The remark is what both sheet-driven publishes
        // have always written — the import's and the later sync's.
        return $this->activities()
            ->whereNull('user_id')
            ->whereIn('action', ['created', 'status_changed'])
            ->where('remarks', 'like', '%sheet marks this Completed%')
            ->exists();
    }

    /**
     * Every product has its copy one way or another: supplied, already in
     * Shopify, generated and pushed, or deliberately left. Nothing unknown.
     */
    public function contentIsSettled(): bool
    {
        // Any SKU whose copy nobody has accounted for yet — including ones not
        // on Shopify, which cannot be written for until they are.
        $open = $this->skus()
            // A published product is not waiting on this step, whatever its copy says.
            ->where(fn ($q) => $q->whereNull('shopify_published')->orWhere('shopify_published', false))
            ->where(fn ($q) => $q->whereNull('sheet_has_description')->orWhere('sheet_has_description', false))
            ->where(fn ($q) => $q->whereNull('has_description')->orWhere('has_description', false))
            ->whereNull('content_started_at')
            ->whereNull('content_skipped_at')
            ->exists();

        if ($open) {
            return false;
        }

        // A run in progress is not settled until it is live on Shopify.
        $session = $this->aiContentSession;

        return $session === null || $session->status === 'done';
    }

    /** Every SKU is on Shopify and published there — what "Published" means. */
    public function isLiveOnShopify(): bool
    {
        // There have to be products to be live: none at all is not "all live".
        return $this->skus()->exists()
            && !$this->skus()->where(fn ($q) => $q->where('in_shopify', false)
                ->orWhereNull('shopify_published')->orWhere('shopify_published', false))->exists();
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, $this->allowedTransitions(), true);
    }

    public function daysToOnlineLaunch(): ?int
    {
        if (!$this->online_launch_date) return null;

        return (int) now()->startOfDay()->diffInDays($this->online_launch_date->startOfDay(), false);
    }

    public function isOverdue(): bool
    {
        if (!$this->online_launch_date) {
            return false;
        }

        // Compares the actual moment now that launches carry a time: a 09:00
        // launch is late by lunchtime, not at midnight.
        return $this->online_launch_date->isPast()
            && !in_array($this->status, self::CLOSED_STATUSES, true);
    }

    /** The launch moment, for display. */
    public function launchLabel(string $format = 'd M Y, H:i'): ?string
    {
        return $this->online_launch_date?->format($format);
    }

    // ── Scopes ───────────────────────────────────────────────────────────────

    public function scopeVisibleTo($query, User $user)
    {
        // Who may OPEN a request — not what fills their dashboard; see onMyDesk().
        //
        // Anyone with a workflow role can reach any request, because they have to:
        // Mappings are recorded on requests the person holds nothing on, a team
        // has to be able to pick up unclaimed work, and every stage email links
        // to a request. The accounts copied on everything need it for the same
        // reason. Without a role, you get what you raised, hold, or brand-manage.
        if ($user->is_super_admin || $user->pcr_role || $user->pcr_notify_all) {
            return $query;
        }

        // Ownership lives in the assignments table — the owner columns these
        // checks used to read were dropped with it.
        $followed = $user->brandManagedCategories();

        return $query->where(function ($q) use ($user, $followed) {
            $q->where('user_id', $user->id)
              ->orWhereHas('assignments', fn ($a) => $a->current()->where('user_id', $user->id));

            // A brand manager gets emailed about their categories, so they have
            // to be able to open what those emails link to — including the ones
            // they follow on one website only.
            if ($followed) {
                $q->orWhereIn('category', $followed);
            }

            $q->orInBrandStoreCategories($user);
        });
    }

    /**
     * What belongs on this person's own dashboard and list.
     *
     * Being able to open any request is not a reason to be shown all of them. A
     * brand manager's dashboard read as the whole company's pipeline — six
     * requests, one of them theirs — which made the numbers meaningless. This is
     * the narrower question: what did I raise, what do I hold, and which
     * categories am I brand manager for.
     *
     * Super admins, and the accounts copied on every request, still see the lot:
     * that oversight is their job.
     */
    public function scopeOnMyDesk($query, User $user)
    {
        if ($user->is_super_admin || $user->pcr_notify_all) {
            return $query;
        }

        $managed = $user->brandManagedCategories();

        return $query->where(function ($q) use ($user, $managed) {
            $q->where('user_id', $user->id)
              ->orWhereHas('assignments', fn ($a) => $a->current()->where('user_id', $user->id));

            if ($managed) {
                $q->orWhereIn('category', $managed);
            }

            $q->orInBrandStoreCategories($user);
        });
    }

    /**
     * What this request is waiting on the brand manager for, or null.
     *
     * Their job is narrow: map the SKUs in Cegid, and send the pictures when the
     * team has asked for them. Everything else on a request belongs to somebody
     * else, so listing it on their desk only buries the two things that do not.
     */
    public function brandManagerTask(): ?string
    {
        if ($this->isClosed() || $this->on_hold) {
            return null;
        }

        if ($this->status === self::WAITING_MAPPING) {
            return "Map {$this->balanceSkus()} SKU(s) in Cegid";
        }

        // Carried on with the mapped half: the rest is still theirs to finish,
        // even though the request has moved past Waiting for Mapping.
        if ($this->requiresMapping() && $this->hasSkuBalance()) {
            return "Map the remaining {$this->balanceSkus()} SKU(s) in Cegid";
        }

        if ($this->image_request_decision === 'yes' && $this->status === self::WAITING_IMAGES) {
            return 'Send the product images';
        }

        return null;
    }

    /**
     * Requests actually waiting on this brand manager.
     *
     * Deliberately not "every request I hold a role on": a brand manager holds
     * the Brand Manager slot from the moment a request is raised until it is
     * published, so that list is their whole category and tells them nothing
     * about what to do next.
     */
    public function scopeNeedingBrandManager($query, User $user)
    {
        return $query
            ->whereNotIn('status', self::CLOSED_STATUSES)
            ->where('on_hold', false)
            ->where(fn ($q) => $q->brandManagerReach($user))
            ->where(fn ($q) => $q
                ->where('status', self::WAITING_MAPPING)
                ->orWhere(fn ($balance) => $balance
                    ->whereIn('status', [self::SKU_VERIFIED, self::AI_CONTENT])
                    ->whereColumn('mapped_skus', '<', 'total_skus'))
                ->orWhere(fn ($images) => $images
                    ->where('status', self::WAITING_IMAGES)
                    ->where('image_request_decision', 'yes')));
    }

    /** Requests a brand manager is following: their categories and their brands. */
    public function scopeInBrandCategories($query, User $user)
    {
        return $query->where(fn ($q) => $q->brandManagerReach($user));
    }

    /**
     * Everything a brand manager can see: the slot on a request, their whole
     * categories, and any single brand named to them inside somebody else's
     * category — Cole Haan in Leather Goods.
     */
    public function scopeBrandManagerReach($query, User $user)
    {
        $categories = $user->brandManagedCategories();
        $brands     = $user->managedBrands();

        return $query->where(function ($q) use ($user, $categories, $brands) {
            $q->whereHas('currentAssignments', fn ($a) => $a
                ->where('role', 'brand_manager_id')->where('user_id', $user->id));

            if ($categories) {
                $q->orWhereIn('category', $categories);
            }

            $q->orInBrandStoreCategories($user);

            // Compared normalised, because the sheet writes "COLE HAAN " and
            // "Cole Haan" for the same brand.
            if ($brands) {
                $q->orWhereIn(DB::raw('UPPER(TRIM(brand))'), $brands);
            }
        });
    }

    /**
     * The categories a brand manager follows on one website only.
     *
     * Widens whatever it is given: it is only ever called inside an existing
     * where(), because on its own an OR over nothing would match everything for
     * the people who have no pairings at all.
     */
    public function scopeOrInBrandStoreCategories($query, User $user)
    {
        foreach ($user->brandStoreCategories() as $storeId => $categories) {
            $query->orWhere(fn ($q) => $q
                ->where('store_id', $storeId)
                ->whereIn('category', $categories));
        }

        return $query;
    }

    /**
     * Every brand we have a request for, uppercased and de-duplicated.
     *
     * There is no brand table — brands arrive on the requests themselves, from
     * the tracking sheet. This is the list somebody picks from when a single
     * brand needs handling apart from its category.
     *
     * @return array<int, string>
     */
    public static function knownBrands(): array
    {
        $brands = static::query()
            ->whereNotNull('brand')
            ->distinct()
            ->orderBy('brand')
            ->pluck('brand')
            ->map(fn ($brand) => User::normalizeBrand($brand))
            ->filter()
            ->unique()
            ->values()
            ->all();

        sort($brands);

        return $brands;
    }

    /** Requests this user currently holds a role on. */
    /**
     * Requests this person currently holds a role on.
     *
     * @param  array<int, string>  $except  roles that do not count as "assigned to
     *         me" — the photoshoot is run from the Photoshoot Schedule, so listing it
     *         here as well makes the same job look like two.
     */
    public function scopeAssignedTo($query, User $user, array $except = [])
    {
        return $query->whereHas('currentAssignments', function ($q) use ($user, $except) {
            $q->where('user_id', $user->id);

            if ($except) {
                $q->whereNotIn('role', $except);
            }
        });
    }

    /**
     * Roles whose work lives on a screen of its own, so it is not repeated on My
     * Tasks. Only the photoshoot, which the Photoshoot Schedule owns end to end.
     */
    public const ROLES_ELSEWHERE = ['photographer_id'];

    /** Which hats this user is wearing on this request, e.g. ["Photographer"]. */
    public function rolesFor(User $user): array
    {
        return $this->currentAssignments
            ->where('user_id', $user->id)
            ->map(fn ($a) => $a->roleLabel())
            ->values()
            ->all();
    }

    /**
     * How long each person held each role on this request — the history the old
     * owner columns could not keep, since a handover simply overwrote them.
     *
     * @return \Illuminate\Support\Collection<int, array{role: string, user: ?string, days: int, current: bool}>
     */
    public function ownershipHistory()
    {
        return $this->assignments
            ->sortBy('created_at')
            ->map(fn (ProductRequestAssignment $a) => [
                'role'    => $a->roleLabel(),
                'user'    => $a->user?->name,
                'days'    => $a->heldForDays(),
                'current' => $a->isCurrent(),
            ])
            ->values();
    }

    /** "In Progress" for the dashboard tile — everything actively being worked. */
    public function scopeInProgress($query)
    {
        return $query->whereIn('status', [
            self::WAITING_IMAGES,
            self::PHOTOSHOOT_PENDING,
            self::PHOTOSHOOT_SCHEDULED,
            self::PHOTOSHOOT_IN_PROGRESS,
            self::PHOTOSHOOT_COMPLETED,
            self::IMAGE_EDITING,
            self::AI_CONTENT,
            self::QA_REVIEW,
            self::INTEGRATION_ISSUE,
        ]);
    }

    /** "Pending" for the dashboard tile — not yet picked up, or waiting to move past SKU verification. */
    public function scopePending($query)
    {
        return $query->whereIn('status', [
            self::SUBMITTED,
            self::SKU_VERIFIED,
        ]);
    }
}
