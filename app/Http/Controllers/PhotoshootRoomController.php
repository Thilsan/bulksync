<?php

namespace App\Http\Controllers;

use App\Mail\PhotoshootScheduledMail;
use App\Models\ProductRequest;
use App\Models\User;
use App\Notifications\ProductRequestItSupportMapping;
use App\Notifications\ProductRequestPhotoshoot;
use App\Services\MailConfigurator;
use App\Services\ProductRequestWorkflow;
use App\Support\PhotoshootEmailSettings;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The Photoshoot Schedule: every request that needs a shoot, on one calendar.
 *
 * Scheduling used to live inside each request, which meant nobody could answer
 * "what are we shooting next week" without opening them one at a time. The room
 * is that answer — and it is deliberately read-only for everyone except the
 * photoshoot coordinator, so a calendar the whole company can see is still a
 * calendar only one person changes.
 */
class PhotoshootRoomController extends Controller implements HasMiddleware
{
    public function __construct(private ProductRequestWorkflow $workflow) {}

    public static function middleware(): array
    {
        return [
            new Middleware(function (Request $request, \Closure $next) {
                abort_unless($request->user()?->hasFeature('product_request'), 403, 'You do not have access to Product Creation Requests.');
                return $next($request);
            }),
        ];
    }

    public function index(Request $request, #[CurrentUser] User $user): View
    {
        // Month being viewed. Anything unparseable falls back to this month
        // rather than erroring on a hand-edited URL.
        $month = rescue(
            fn () => Carbon::createFromFormat('Y-m', (string) $request->query('month', ''))->startOfMonth(),
            now()->startOfMonth(),
            report: false,
        );

        $shoots = ProductRequest::query()
            ->withPhotoshoot()
            ->with(['store', 'currentAssignments.user'])
            ->withCount([
                'skus',
                'photoUploads',
                // What the attached SKU list holds: the ones already pictured are left off.
                'skus as shoot_skus_count' => fn ($q) => $q->where(fn ($w) => $w->whereNull('has_images')->orWhere('has_images', false)),
            ])
            ->withSum('photoUploads', 'uploaded_count')
            ->orderByRaw('photoshoot_scheduled_at is null')      // undated first: they need a date
            ->orderBy('photoshoot_scheduled_at')
            ->get();

        $filter = (string) $request->query('status', '');

        return view('product-requests.photoshoot-room', [
            'month'      => $month,
            'weeks'      => $this->calendar($month, $shoots),
            // Every shoot: the list's status tabs filter on the page, so moving
            // between Pending, Scheduled and Completed needs no reload.
            'shoots'     => $shoots,
            'filter'     => isset(ProductRequest::SHOOT_STATUSES[$filter]) ? $filter : '',
            'stats'      => $this->stats($shoots),
            'canEdit'    => $this->canEdit($user),
            'canUpload'  => $user->hasFeature('photo_upload'),
            'coordinator' => User::photoshootCoordinator(),
            'emailSettings' => PhotoshootEmailSettings::load(),
            'emailTokens'   => PhotoshootEmailSettings::TOKENS,
        ]);
    }

    /** The per-category recipients and message wording used to pre-fill the shoot email. */
    public function updateEmailSettings(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($this->canEdit($user), 403, 'Only the photoshoot coordinator can change the email setup.');

        $error = PhotoshootEmailSettings::save($request->validate([
            'subject'                    => 'nullable|string|max:255',
            'body'                       => 'nullable|string|max:5000',
            'categories'                 => 'nullable|array',
            'categories.*.to'            => 'nullable|string|max:500',
            'categories.*.cc'            => 'nullable|string|max:500',
            'categories.*.subject'       => 'nullable|string|max:255',
            'categories.*.body'          => 'nullable|string|max:5000',
        ]));

        return $error
            ? back()->withInput()->withErrors(['email_setup' => $error])
            : back()->with('success', 'Photoshoot email setup saved.');
    }

    /**
     * The coordinator's edit: when it happens, where, and where it has got to.
     *
     * Marking a shoot scheduled or completed moves the request itself as well —
     * one action, so the calendar and the workflow can't tell different stories.
     */
    public function update(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($this->canEdit($user), 403, 'Only the photoshoot coordinator can change the calendar.');
        abort_if($productRequest->photoshoot_status === null, 404, 'This request does not need a photoshoot.');

        $data = $request->validate([
            'photoshoot_status'       => ['required', Rule::in(array_keys(ProductRequest::SHOOT_STATUSES))],
            'photoshoot_scheduled_at' => 'nullable|date',
            'photoshoot_studio'       => 'nullable|string|max:255',
            'photoshoot_notes'        => 'nullable|string|max:2000',
            // The optional email to the team, written (and edited) in the drawer.
            'shoot_email_send'        => 'nullable|boolean',
            'shoot_email_skus'        => 'nullable|boolean',
            'shoot_email_to'          => 'nullable|string|max:500',
            'shoot_email_cc'          => 'nullable|string|max:500',
            'shoot_email_subject'     => 'nullable|string|max:255',
            'shoot_email_body'        => 'nullable|string|max:5000',
        ]);

        // Checked before anything is saved, so a mistyped address does not
        // leave the shoot booked with the email silently missing.
        $email = null;

        if ($request->boolean('shoot_email_send')) {
            $email = $this->validatedEmail($data);

            if ($email instanceof RedirectResponse) {
                return $email;
            }
        }

        // A pending shoot that has been given a date is booked: nobody should
        // have to also remember to flip the status.
        if ($data['photoshoot_status'] === ProductRequest::SHOOT_PENDING && filled($data['photoshoot_scheduled_at'] ?? null)) {
            $data['photoshoot_status'] = ProductRequest::SHOOT_SCHEDULED;
        }

        // A booking with no date is not a booking.
        if (in_array($data['photoshoot_status'], [ProductRequest::SHOOT_SCHEDULED, ProductRequest::SHOOT_IN_PROGRESS], true)
            && blank($data['photoshoot_scheduled_at'] ?? null)) {
            return back()->withErrors([
                'photoshoot_scheduled_at' => 'Give the shoot a date and time before marking it '
                    . strtolower(ProductRequest::SHOOT_STATUSES[$data['photoshoot_status']]) . '.',
            ]);
        }

        $was     = $productRequest->photoshoot_status;
        $wasDate = $productRequest->photoshoot_scheduled_at;

        $productRequest->update([
            'photoshoot_status'       => $data['photoshoot_status'],
            'photoshoot_scheduled_at' => ($data['photoshoot_scheduled_at'] ?? null) ?: null,
            'photoshoot_studio'       => ($data['photoshoot_studio'] ?? null) ?: null,
            'photoshoot_notes'        => ($data['photoshoot_notes'] ?? null) ?: null,
        ]);

        $this->workflow->log(
            request:     $productRequest,
            action:      'photoshoot',
            description: $was === $data['photoshoot_status']
                ? 'Photoshoot details updated'
                : 'Photoshoot ' . strtolower(ProductRequest::SHOOT_STATUSES[$data['photoshoot_status']]),
            actor:       $user,
            remarks:     $this->changeRemark($wasDate, $productRequest->photoshoot_scheduled_at, $data['photoshoot_studio'] ?? null),
        );

        if ($email) {
            Mail::send(new PhotoshootScheduledMail(
                recipients:  $email['to'],
                copied:      $email['cc'],
                mailSubject: $email['subject'],
                body:        $email['body'],
                senderName:  $user->name,
                senderEmail: $user->email,
                reference:   $productRequest->reference,
                skus:        $request->boolean('shoot_email_skus')
                    ? $productRequest->skusToPhotograph()->orderBy('id')->pluck('sku')->all()
                    : [],
            ));

            $this->workflow->log(
                request:     $productRequest,
                action:      'photoshoot_emailed',
                description: 'Emailed ' . implode(', ', $email['to'])
                    . ($email['cc'] ? ' (cc ' . implode(', ', $email['cc']) . ')' : '') . ' about the photoshoot'
                    . ($request->boolean('shoot_email_skus') ? ', SKU list attached' : ''),
                actor:       $user,
                remarks:     $email['subject'],
            );
        }

        // Booked, or moved to a new day: tell the people on the request when,
        // in-app, so the requester is not left asking.
        $bookedNow = $data['photoshoot_status'] === ProductRequest::SHOOT_SCHEDULED
            && $productRequest->photoshoot_scheduled_at
            && (!$wasDate || !$wasDate->equalTo($productRequest->photoshoot_scheduled_at) || $was !== $data['photoshoot_status']);

        if ($bookedNow) {
            try {
                $people = $this->workflow->recipients($productRequest->fresh())->reject(fn ($u) => $u->id === $user->id);

                if ($people->isNotEmpty()) {
                    \Illuminate\Support\Facades\Notification::send($people, ProductRequestPhotoshoot::scheduled($productRequest->fresh(), $user->name));
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // Keep the request's own stage in step, but only inside the photoshoot
        // band — a request sitting at QA has moved past this and must not be
        // dragged back by a calendar tidy-up.
        $moved = $this->workflow->autoAdvance($productRequest, $user) > 0;

        return back()->with('success', "Photoshoot for {$productRequest->reference} is now "
            . strtolower(ProductRequest::SHOOT_STATUSES[$data['photoshoot_status']]) . '.'
            . ($email ? ' Email sent to ' . implode(', ', $email['to']) . '.' : '')
            . ($moved ? " The request moved to {$productRequest->fresh()->statusLabel()}." : ''));
    }

    /**
     * Mark the shoot done and nothing else — the one-click answer to "Mark the
     * shoot completed?" after its photos are uploaded. Unlike update(), it
     * leaves the date, studio and notes exactly as they are.
     */
    public function complete(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): JsonResponse|RedirectResponse
    {
        abort_unless(self::canEdit($user), 403, 'Only the photoshoot coordinator can mark a shoot completed.');
        abort_unless($productRequest->shootIsOpen(), 422, 'This shoot is not open, so there is nothing to complete.');

        $productRequest->update(['photoshoot_status' => ProductRequest::SHOOT_COMPLETED]);

        $this->workflow->log(
            request:     $productRequest,
            action:      'photoshoot',
            description: 'Photoshoot ' . strtolower(ProductRequest::SHOOT_STATUSES[ProductRequest::SHOOT_COMPLETED]),
            actor:       $user,
            remarks:     'Marked completed after the photos were uploaded',
        );

        $this->workflow->autoAdvance($productRequest, $user);

        $message = "Photoshoot for {$productRequest->reference} is now completed. The request is at {$productRequest->fresh()->statusLabel()}.";

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }

    /**
     * The email's recipients and text, or the redirect that says what is wrong.
     *
     * @return array{to: list<string>, cc: list<string>, subject: string, body: string}|RedirectResponse
     */
    private function validatedEmail(array $data): array|RedirectResponse
    {
        $fail = fn (string $field, string $message) => back()->withInput()->withErrors([$field => $message]);

        $to = ProductRequestItSupportMapping::addresses($data['shoot_email_to'] ?? null);

        if (!$to) {
            return $fail('shoot_email_to', 'Enter at least one valid email address to send to. Several can be separated by commas.');
        }

        $cc = [];

        if (filled($data['shoot_email_cc'] ?? null)) {
            $cc = ProductRequestItSupportMapping::addresses($data['shoot_email_cc']);

            if ($cc === null) {
                return $fail('shoot_email_cc', 'One of the CC addresses is not a valid email address.');
            }
        }

        if (blank($data['shoot_email_subject'] ?? null) || blank($data['shoot_email_body'] ?? null)) {
            return $fail('shoot_email_body', 'The email needs a subject and a message.');
        }

        // With the log mailer the email would only land in a log file while the
        // page said it had gone.
        if (!MailConfigurator::effective()['sending']) {
            return $fail('shoot_email_to', 'Email is not set up on this server, so nothing was sent. An admin can turn it on in Settings → Mail.');
        }

        return [
            'to'      => $to,
            'cc'      => array_values(array_diff($cc, $to)),   // never in both lists
            'subject' => $data['shoot_email_subject'],
            'body'    => $data['shoot_email_body'],
        ];
    }

    /** Only the coordinator books shoots; everyone else is reading the calendar. */
    public static function canEdit(User $user): bool
    {
        return $user->is_super_admin || $user->hasPcrRole('photographer');
    }

    /**
     * Weeks of the month, each day carrying its shoots.
     *
     * Monday-first and always six full weeks, so the grid never reflows between
     * months — a calendar that changes height as you page through it is hard to
     * scan.
     *
     * @return array<int, array<int, array{date: Carbon, inMonth: bool, shoots: \Illuminate\Support\Collection}>>
     */
    private function calendar(Carbon $month, $shoots): array
    {
        $byDay = $shoots
            ->filter(fn ($r) => $r->photoshoot_scheduled_at !== null)
            ->groupBy(fn ($r) => $r->photoshoot_scheduled_at->toDateString());

        $cursor = $month->copy()->startOfMonth()->startOfWeek(Carbon::MONDAY);
        $weeks  = [];

        for ($week = 0; $week < 6; $week++) {
            $days = [];

            for ($day = 0; $day < 7; $day++) {
                $days[] = [
                    'date'    => $cursor->copy(),
                    'inMonth' => $cursor->isSameMonth($month),
                    'shoots'  => $byDay->get($cursor->toDateString(), collect()),
                ];

                $cursor->addDay();
            }

            $weeks[] = $days;
        }

        return $weeks;
    }

    /** @return array<string, int> */
    private function stats($shoots): array
    {
        return [
            'pending'     => $shoots->where('photoshoot_status', ProductRequest::SHOOT_PENDING)->count(),
            'awaiting_items' => $shoots->where('photoshoot_status', ProductRequest::SHOOT_AWAITING_ITEMS)->count(),
            'scheduled'   => $shoots->where('photoshoot_status', ProductRequest::SHOOT_SCHEDULED)->count(),
            'in_progress' => $shoots->where('photoshoot_status', ProductRequest::SHOOT_IN_PROGRESS)->count(),
            'completed'   => $shoots->where('photoshoot_status', ProductRequest::SHOOT_COMPLETED)->count(),
            'cancelled'   => $shoots->where('photoshoot_status', ProductRequest::SHOOT_CANCELLED)->count(),
            // The two numbers worth acting on today.
            'this_week'   => $shoots->filter(fn ($r) => $r->shootIsOpen()
                && $r->photoshoot_scheduled_at?->between(now()->startOfWeek(), now()->endOfWeek()))->count(),
            'overdue'     => $shoots->filter(fn ($r) => $r->isShootOverdue())->count(),
            // Not shot yet and the launch is close or already gone, told apart:
            // "within a week" read as time left on products already late.
            'launch_missed' => $shoots->filter(fn ($r) => $r->shootIsOpen()
                && $r->online_launch_date?->lt(today()))->count(),
            'launch_soon'   => $shoots->filter(fn ($r) => $r->shootIsOpen()
                && $r->online_launch_date?->between(today(), today()->addDays(7)))->count(),
        ];
    }

    private function changeRemark(?Carbon $from, ?Carbon $to, ?string $studio): ?string
    {
        $parts = [];

        if ((string) $from?->toDateTimeString() !== (string) $to?->toDateTimeString()) {
            $parts[] = $to
                ? ($from ? "Moved from {$from->format('d M Y H:i')} to {$to->format('d M Y H:i')}"
                         : 'Booked for ' . $to->format('d M Y H:i'))
                : 'Date cleared';
        }

        if (filled($studio)) {
            $parts[] = "At {$studio}";
        }

        return $parts ? implode(' · ', $parts) : null;
    }
}
