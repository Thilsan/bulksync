<?php

namespace App\Http\Controllers;

use App\Jobs\DeletePhotoUploadObjectsJob;
use App\Jobs\MakePhotoUploadThumbsJob;
use App\Models\PhotoUpload;
use App\Models\PhotoUploadFile;
use App\Models\ProductRequest;
use App\Models\User;
use App\Support\Queues;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Photoshoot Upload: the photographer sends a whole folder from a shoot to the
 * Cloudways bucket, tagged with the shoot date and its categories.
 *
 * The files never touch this server. The page asks here for a signed PUT link
 * per file and the browser sends each one straight to the bucket — a 4 GB
 * server with a disk that has filled before is no place to stage a shoot.
 * That needs one thing set up on the bucket: a CORS rule allowing PUT from
 * this app's URL. Without it every upload fails in the browser with a CORS
 * error, and nothing on this side can tell you why.
 *
 *   1. store()  — the form and the folder's file list; makes the rows.
 *   2. sign()   — signed links for a batch of those files.
 *   3. verify() — lists the bucket and records what actually arrived.
 */
class PhotoUploadController extends Controller implements HasMiddleware
{
    /** How long a signed link lasts. Checked when the PUT starts, not when it ends. */
    private const LINK_MINUTES = 60;

    /** Links per request, so a 3,000-file folder isn't signed in one go. */
    private const SIGN_BATCH = 100;

    public static function middleware(): array
    {
        return [
            // The editors see the shoots too — they are the ones who pick a
            // shoot up and edit it — but only the photographer sends files.
            new Middleware(function (Request $request, \Closure $next) {
                abort_unless(self::canView($request->user()), 403, 'You do not have access to Photoshoot Upload.');
                return $next($request);
            }),
            new Middleware(function (Request $request, \Closure $next) {
                abort_unless($request->user()?->hasFeature('photo_upload'), 403, 'Only the photographer can upload shoots.');
                return $next($request);
            }, only: ['store', 'sign']),
        ];
    }

    public static function canView(?User $user): bool
    {
        return (bool) $user && ($user->hasFeature('photo_upload') || $user->hasFeature('photo_editor'));
    }

    public static function configured(): bool
    {
        return filled(config('filesystems.disks.' . PhotoUpload::DISK . '.bucket'))
            && filled(config('filesystems.disks.' . PhotoUpload::DISK . '.key'));
    }

    /** How many of the latest shoots the upload page shows under the form. */
    private const RECENT = 10;

    public function index(Request $request): View
    {
        // Requests the folder can be filed against: open shoots only. Completed
        // and cancelled shoots, and closed requests, are left out.
        $linkable = ProductRequest::query()->acceptsShootPhotos()->with('store:id,name')
            ->orderByRaw('photoshoot_scheduled_at is null')->orderByDesc('photoshoot_scheduled_at')
            ->limit(200)->get();

        // Arriving from "Upload photos" on the schedule or a request page.
        $chosen = $request->filled('request')
            ? $linkable->firstWhere('id', (int) $request->query('request'))
            : null;

        return view('photo-uploads.index', [
            // The newest few, so a folder just sent shows up beneath the form.
            // Everything else, with filters, is on the All Uploads page.
            'uploads'    => PhotoUpload::query()->with(['user:id,name', 'liveStatusUser:id,name', 'productRequest:id,reference'])->withEditStatus()
                ->latest()->limit(self::RECENT)->get(),
            'linkable'   => $linkable->map->shootUploadDefaults()->values(),
            // Suggestions for the brand box: every brand on a request or a shoot.
            'brands'     => collect(ProductRequest::knownBrands())
                ->merge(PhotoUpload::query()->whereNotNull('brand')->where('brand', '!=', '')->distinct()->pluck('brand'))
                ->map(fn ($b) => User::normalizeBrand($b))->filter()->unique()->sort()->values(),
            'chosenId'   => $chosen?->id,
            'total'      => PhotoUpload::count(),
            'categories' => ProductRequest::CATEGORIES,
            'extensions' => array_keys(PhotoUpload::EXTENSIONS),
            'configured' => self::configured(),
            'canUpload'  => $request->user()->hasFeature('photo_upload'),
        ]);
    }

    /** Every shoot, filtered and paged. */
    public function history(Request $request): View
    {
        $filters = $request->validate([
            'q'           => ['nullable', 'string', 'max:100'],
            'brand'       => ['nullable', 'string', 'max:100'],
            'category'    => ['nullable', Rule::in(ProductRequest::CATEGORIES)],
            'status'      => ['nullable', Rule::in([PhotoUpload::UPLOADING, PhotoUpload::COMPLETED, PhotoUpload::INCOMPLETE])],
            'edit_status' => ['nullable', Rule::in(array_keys(PhotoUpload::EDIT_STATUSES))],
            'live_status' => ['nullable', Rule::in([...array_keys(PhotoUpload::LIVE_STATUSES), 'none'])],
            'user'        => ['nullable', 'integer'],
            'request'     => ['nullable', 'integer'],
            'from'        => ['nullable', 'date_format:Y-m-d'],
            'to'          => ['nullable', 'date_format:Y-m-d'],
        ]);

        $uploads = PhotoUpload::query()
            ->with(['user:id,name', 'liveStatusUser:id,name', 'productRequest:id,reference'])
            ->withEditStatus()
            ->when($filters['request'] ?? null, fn ($q, $id) => $q->where('product_request_id', $id))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($w) => $w
                ->where('folder_name', 'like', "%{$term}%")
                ->orWhere('brand', 'like', '%' . User::normalizeBrand($term) . '%')))
            ->when($filters['brand'] ?? null, fn ($q, $brand) => $q->where('brand', User::normalizeBrand($brand)))
            ->when($filters['category'] ?? null, fn ($q, $category) => $q->whereJsonContains('categories', $category))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['edit_status'] ?? null, fn ($q, $status) => $q->whereEditStatus($status))
            ->when($filters['live_status'] ?? null, fn ($q, $status) => $status === 'none'
                ? $q->whereNull('live_status')
                : $q->where('live_status', $status))
            ->when($filters['user'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->whereDate('shoot_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->whereDate('shoot_date', '<=', $to))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('photo-uploads.history', [
            'uploads'    => $uploads,
            'filters'    => $filters,
            'forRequest' => ($filters['request'] ?? null) ? ProductRequest::find($filters['request']) : null,
            'categories' => ProductRequest::CATEGORIES,
            // Brands on the shoots sent so far; the filter hides while there are none.
            'brands'     => PhotoUpload::query()->whereNotNull('brand')->where('brand', '!=', '')
                ->distinct()->orderBy('brand')->pluck('brand'),
            'uploaders'  => User::whereIn('id', PhotoUpload::query()->select('user_id')->distinct())
                ->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** The shoot details and the folder's file list. Nothing is uploaded yet. */
    public function store(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        abort_unless(self::configured(), 503, 'The photoshoot bucket is not set up yet — ask IT to add the PHOTOSHOOT_S3_* settings.');

        $data = $request->validate([
            'shoot_date'   => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'categories'   => ['required', 'array', 'min:1', 'max:' . count(ProductRequest::CATEGORIES)],
            'categories.*' => ['required', 'distinct', Rule::in(ProductRequest::CATEGORIES)],
            'quantity'     => ['required', 'integer', 'min:1', 'max:100000'],
            'brand'        => ['required', 'string', 'max:100'],
            'folder_name'  => ['required', 'string', 'max:200'],
            // Optional: reshoots and catalogue work belong to no request.
            'product_request_id' => ['nullable', 'integer', Rule::exists('product_requests', 'id')
                ->where('photoshoot_decision', 'yes')->where('from_sheet', 0)
                ->whereIn('photoshoot_status', ProductRequest::SHOOT_OPEN_STATUSES)
                ->whereNotIn('status', ProductRequest::CLOSED_STATUSES)],
            'files'        => ['required', 'array', 'min:1', 'max:' . PhotoUpload::MAX_FILES],
            'files.*.path' => ['required', 'string', 'max:900'],
            'files.*.size' => ['required', 'integer', 'min:1', 'max:' . PhotoUpload::MAX_FILE_BYTES],
        ], [
            'shoot_date.before_or_equal' => 'The shoot date cannot be in the future.',
            'quantity.required'          => 'Enter how many products were shot (Qty).',
            'brand.required'             => 'Enter the brand that was shot.',
            'categories.required'        => 'Choose at least one category.',
            'categories.*.in'            => 'One of the categories is not on the list.',
            'product_request_id.exists'  => 'That request has no open photoshoot, so photos cannot be filed against it.',
            'files.max'                  => 'A folder can hold at most ' . number_format(PhotoUpload::MAX_FILES) . ' images — split it into smaller folders.',
            'files.*.size.max'           => 'One of the files is larger than ' . (PhotoUpload::MAX_FILE_BYTES / 1024 / 1024) . ' MB.',
        ]);

        // In the list's order, whatever order they were ticked in.
        $categories = array_values(array_intersect(ProductRequest::CATEGORIES, $data['categories']));
        $prefix     = PhotoUpload::prefixFor($data['shoot_date'], $categories, $data['folder_name']);

        // Work out every key before writing anything, so a bad file refuses the
        // whole folder rather than leaving half an upload behind.
        $rows = [];
        $seen = [];
        foreach ($data['files'] as $i => $file) {
            $type  = PhotoUpload::contentTypeFor($file['path']);
            $clean = PhotoUpload::cleanRelativePath($file['path']);

            if (!$type || !$clean) {
                throw ValidationException::withMessages(["files.$i.path" => "“{$file['path']}” is not an image this upload accepts."]);
            }

            // "IMG 1.jpg" and "IMG-1.jpg" clean to the same key; keep both.
            $key = "$prefix/$clean";
            for ($n = 2; isset($seen[$key]); $n++) {
                $info = pathinfo($clean);
                $dir  = ($info['dirname'] ?? '.') === '.' ? '' : $info['dirname'] . '/';
                $key  = "$prefix/{$dir}{$info['filename']}-$n." . ($info['extension'] ?? '');
            }
            $seen[$key] = true;

            $rows[] = [
                'relative_path' => mb_substr($file['path'], 0, 1000),
                'object_key'    => $key,
                'size'          => (int) $file['size'],
                'content_type'  => $type,
            ];
        }

        $upload = DB::transaction(function () use ($user, $data, $categories, $prefix, $rows) {
            $upload = PhotoUpload::create([
                'user_id'     => $user->id,
                'product_request_id' => $data['product_request_id'] ?? null,
                // Shown and filtered on; the bucket path stays brand-free.
                'brand'       => User::normalizeBrand($data['brand']),
                'shoot_date'  => $data['shoot_date'],
                'categories'  => $categories,
                'quantity'    => (int) $data['quantity'],
                'folder_name' => mb_substr($data['folder_name'], 0, 200),
                'folders'     => PhotoUpload::foldersFor(array_column($rows, 'relative_path')),
                'prefix'      => $prefix,
                'status'      => PhotoUpload::UPLOADING,
                'file_count'  => count($rows),
                'total_bytes' => array_sum(array_column($rows, 'size')),
            ]);

            $now = now();
            foreach (array_chunk($rows, 500) as $chunk) {
                PhotoUploadFile::insert(array_map(fn ($r) => $r + [
                    'photo_upload_id' => $upload->id,
                    'status'          => PhotoUploadFile::PENDING,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ], $chunk));
            }

            return $upload;
        });

        // Inserted in order on one connection, so ids rise in the order the
        // files were sent: the n-th id is the n-th file in the browser's list.
        $ids = $upload->files()->orderBy('id')->pluck('id');

        return response()->json([
            'id'         => $upload->id,
            'prefix'     => $prefix,
            'file_ids'   => $ids,
            'sign_url'   => route('photo-uploads.sign', $upload),
            'verify_url' => route('photo-uploads.verify', $upload),
            'show_url'   => route('photo-uploads.show', $upload),
        ], 201);
    }

    /** Signed PUT links for some of this upload's files. */
    public function sign(Request $request, PhotoUpload $upload, #[CurrentUser] User $user): JsonResponse
    {
        $this->authorizeOwner($upload, $user);

        $data = $request->validate([
            'file_ids'   => ['required', 'array', 'min:1', 'max:' . self::SIGN_BATCH],
            'file_ids.*' => ['integer'],
        ]);

        $disk    = Storage::disk(PhotoUpload::DISK);
        $expires = now()->addMinutes(self::LINK_MINUTES);

        $links = $upload->files()
            ->whereIn('id', $data['file_ids'])
            ->where('status', PhotoUploadFile::PENDING)
            ->get()
            ->map(function (PhotoUploadFile $file) use ($disk, $expires) {
                $signed = $disk->temporaryUploadUrl($file->object_key, $expires, ['ContentType' => $file->content_type]);

                // Browsers set Host themselves and refuse to be told it. The
                // signature does not cover Content-Type, so it is sent alongside:
                // otherwise a .CR3 is stored as whatever the browser guesses.
                $headers = collect($signed['headers'])
                    ->reject(fn ($v, $name) => strtolower($name) === 'host')
                    ->map(fn ($v) => is_array($v) ? implode(', ', $v) : $v)
                    ->put('Content-Type', $file->content_type);

                return ['id' => $file->id, 'url' => $signed['url'], 'headers' => $headers];
            });

        return response()->json(['links' => $links->values()]);
    }

    /** Check the bucket and record what is really there. */
    public function verify(Request $request, PhotoUpload $upload, #[CurrentUser] User $user): JsonResponse|RedirectResponse
    {
        $wasFinished = $upload->isFinished();

        try {
            $upload->verify();
        } catch (\Throwable $e) {
            Log::warning('Photoshoot upload: bucket check failed', ['upload' => $upload->id, 'error' => $e->getMessage()]);

            $message = 'Could not reach the photoshoot bucket to check the files. Try again in a minute.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 502)
                : back()->with('error', $message);
        }

        MakePhotoUploadThumbsJob::queueFor($upload);

        $shoot = $upload->productRequest;

        // Recorded on the request once, the first time every file is in.
        if ($shoot && !$wasFinished && $upload->isFinished()) {
            app(\App\Services\ProductRequestWorkflow::class)->log(
                request:     $shoot,
                action:      'photos_uploaded',
                description: 'Shoot photos uploaded: ' . number_format($upload->file_count) . ' in “' . $upload->folder_name . '”',
                actor:       $user,
            );
        }

        if ($request->expectsJson()) {
            return response()->json([
                'status'         => $upload->status,
                'uploaded_count' => $upload->uploaded_count,
                'file_count'     => $upload->file_count,
                // Not done automatically: a shoot can run over several days and
                // folders, so the coordinator is asked instead.
                'complete_shoot' => $shoot && $shoot->shootIsOpen() && $upload->isFinished()
                    && PhotoshootRoomController::canEdit($user)
                    ? ['reference' => $shoot->reference, 'url' => route('product-requests.photoshoot-room.complete', $shoot)]
                    : null,
            ]);
        }

        return back()->with('success', $upload->isFinished()
            ? 'All ' . number_format($upload->file_count) . ' files are in the bucket.'
            : number_format($upload->file_count - $upload->uploaded_count) . ' files are still missing from the bucket.');
    }

    public function show(PhotoUpload $upload): View
    {
        $upload->load(['user:id,name', 'liveStatusUser:id,name', 'productRequest'])->loadMissing(['editSessions' => fn ($q) => $q
            ->with('user:id,name')
            ->withCount(['items as pushing_count' => fn ($i) => $i->where('status', 'pushing')]),
        ]);

        // Laid out the way the photographer's folder was: one block per
        // sub-folder (mannequin / no mannequin, or one per SKU), each with
        // its own edit. A shoot is at most a few thousand rows.
        $runs    = $upload->folderRuns();
        $folders = $upload->files()->orderBy('relative_path')->get()
            ->groupBy(fn (PhotoUploadFile $f) => PhotoUpload::folderOf($f->relative_path))
            ->map(function ($files, $name) use ($runs) {
                $name = (string) $name;
                $run  = $runs[$name] ?? null;

                return (object) [
                    'name'     => $name,
                    'files'    => $files,
                    'bytes'    => $files->sum('size'),
                    'missing'  => $files->where('status', PhotoUploadFile::PENDING)->count(),
                    'editable' => $files->filter(fn ($f) => $f->status === PhotoUploadFile::UPLOADED
                        && \App\Jobs\ScanPhotoUploadJob::isEditable($f->relative_path))->count(),
                    'run'      => $run,
                    'status'   => PhotoUpload::statusOfRun($run),
                ];
            })
            // Natural order, loose photos last.
            ->sort(fn ($a, $b) => [$a->name === '', strnatcasecmp($a->name, $b->name)] <=> [$b->name === '', 0])
            ->values();

        // Not built until the bucket is set up: the page still shows the shoot without it.
        $disk = self::configured() ? Storage::disk(PhotoUpload::DISK) : null;

        // Shoots from before previews existed, and photos that arrived on a re-check.
        if ($disk) {
            MakePhotoUploadThumbsJob::queueFor($upload);
        }

        return view('photo-uploads.show', [
            'upload'     => $upload,
            'editable'   => $folders->sum('editable'),
            'folders'    => $folders,
            // Signing is local maths — no request to the bucket per row.
            'linkFor'    => fn (PhotoUploadFile $f) => $disk && $f->status === PhotoUploadFile::UPLOADED
                ? $disk->temporaryUrl($f->object_key, now()->addMinutes(30))
                : null,
            'thumbFor'   => fn (PhotoUploadFile $f) => $disk && $f->thumb_key
                ? $disk->temporaryUrl($f->thumb_key, now()->addMinutes(30))
                : null,
        ]);
    }

    /**
     * Previews made since the page loaded: {file id: link}. The shoot page asks
     * every few seconds while some are still being made.
     */
    public function thumbs(Request $request, PhotoUpload $upload): JsonResponse
    {
        abort_unless(self::configured(), 503, 'The photoshoot bucket is not set up yet.');

        $ids  = array_slice(array_filter(array_map('intval', explode(',', (string) $request->query('ids')))), 0, 500);
        $disk = Storage::disk(PhotoUpload::DISK);

        $files = $upload->files()->whereIn('id', $ids)
            ->where(fn ($q) => $q->whereNotNull('thumb_key')->orWhereNotNull('thumb_failed_at'))
            ->get(['id', 'thumb_key']);

        return response()->json([
            // null: no preview can be made — the page stops waiting for it.
            'thumbs' => $files->mapWithKeys(fn ($f) => [
                $f->id => $f->thumb_key ? $disk->temporaryUrl($f->thumb_key, now()->addMinutes(30)) : null,
            ]),
            'waiting' => $upload->files()->needingThumb()->count(),
        ]);
    }

    /** How long a download link lasts. A big shoot on a slow line takes a while to reach its last file. */
    private const DOWNLOAD_HOURS = 12;

    /**
     * Signed GET links for the photos in the bucket — the whole shoot, or one
     * folder. The browser fetches them straight from the bucket and zips them
     * itself: a ZIP of several gigabytes built here would fill the disk.
     */
    public function downloadLinks(Request $request, PhotoUpload $upload): JsonResponse
    {
        abort_unless(self::configured(), 503, 'The photoshoot bucket is not set up yet.');

        $folder  = $request->filled('folder') ? (string) $request->query('folder') : null;
        $disk    = Storage::disk(PhotoUpload::DISK);
        $expires = now()->addHours(self::DOWNLOAD_HOURS);

        $files = $upload->files()
            ->where('status', PhotoUploadFile::UPLOADED)
            ->orderBy('relative_path')
            ->get()
            ->filter(fn (PhotoUploadFile $f) => $folder === null || PhotoUpload::folderOf($f->relative_path) === $folder)
            ->map(fn (PhotoUploadFile $f) => [
                'path' => $upload->zipPathFor($f),
                'size' => (int) $f->size,
                'url'  => $disk->temporaryUrl($f->object_key, $expires),
            ])
            ->values();

        return response()->json([
            'name'  => $upload->downloadName($folder),
            'files' => $files,
            'total' => $files->sum('size'),
        ]);
    }

    /**
     * Super admins only. The shoot goes at once; its photos leave the bucket
     * in the background, a few thousand deletes being too slow for a request.
     * Edit runs made from it are kept — their edited photos live elsewhere.
     */
    public function destroy(Request $request, PhotoUpload $upload, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($user->is_super_admin, 403, 'Only a super admin can delete a shoot.');

        $files = $upload->files()->get(['object_key', 'thumb_key']);
        $keys  = $files->pluck('object_key')->all();
        $label = $upload->title();

        DB::transaction(fn () => $upload->delete());       // file rows cascade

        if ($keys && self::configured()) {
            DeletePhotoUploadObjectsJob::dispatch([...$keys, ...$files->pluck('thumb_key')->filter()->all()])
                ->onQueue(Queues::MAINTENANCE);
        }

        Log::info('Photoshoot deleted', ['upload' => $upload->id, 'by' => $user->id, 'files' => count($keys)]);

        // Not back to the shoot's own page — it is gone.
        $back = url()->previous();
        $to   = rtrim(strtok($back, '?#'), '/') === route('photo-uploads.show', $upload) ? route('photo-uploads.history') : $back;

        return redirect($to)->with('success', "Deleted {$label}. Its " . number_format(count($keys))
            . ' ' . \Illuminate\Support\Str::plural('file', count($keys)) . ' are being removed from the bucket.');
    }

    /**
     * Rename one of the shoot's sub-folders — usually to correct the SKU the
     * folder is named after, which is what the Photo Editor reads.
     *
     * Only the names here change. The photos stay where they are in the
     * bucket: moving them would mean copying every file, and nothing reads
     * the bucket path back as a name. A ZIP download uses the new name.
     */
    public function renameFolder(Request $request, PhotoUpload $upload, #[CurrentUser] User $user): RedirectResponse
    {
        $data = $request->validate([
            'from' => ['required', 'string', 'max:500'],
            'to'   => ['required', 'string', 'max:200'],
        ]);

        $from = (string) $data['from'];
        $to   = trim(preg_replace('/\s+/u', ' ', (string) $data['to']));

        $error = match (true) {
            $to === '' || $to === '.' || $to === '..' => 'Enter a folder name.',
            str_contains($to, '/') || str_contains($to, '\\') => 'A folder name cannot contain / or \\.',
            default => null,
        };
        if ($error) {
            return back()->with('error', $error);
        }

        $files  = $upload->files()->get(['id', 'relative_path']);
        $inside = $files->filter(fn ($f) => $from !== '' && PhotoUpload::folderOf($f->relative_path) === $from);

        if ($inside->isEmpty()) {
            return back()->with('error', 'That folder is not in this shoot any more — reload the page.');
        }
        if ($to === $from) {
            return back();
        }

        $taken = $files->map(fn ($f) => mb_strtolower(PhotoUpload::folderOf($f->relative_path)))
            ->reject(fn ($name) => $name === mb_strtolower($from))
            ->contains(mb_strtolower($to));
        if ($taken) {
            return back()->with('error', "There is already a folder called “{$to}” in this shoot.");
        }

        DB::transaction(function () use ($upload, $inside, $files, $from, $to) {
            $renamed = [];
            foreach ($inside as $file) {
                $path = $to . substr(str_replace('\\', '/', $file->relative_path), strlen($from));
                PhotoUploadFile::whereKey($file->id)->update(['relative_path' => mb_substr($path, 0, 1000)]);
                $renamed[$file->id] = $path;
            }

            $upload->update([
                'folders' => PhotoUpload::foldersFor($files->map(fn ($f) => $renamed[$f->id] ?? $f->relative_path)),
            ]);

            // Edits of this folder follow it, and a run named after it (" · old") is renamed with it.
            $upload->editSessions()->where('photo_upload_folder', $from)->get()
                ->each(fn ($run) => $run->update([
                    'photo_upload_folder' => $to,
                    'name' => str_ends_with($run->name, " · {$from}")
                        ? substr($run->name, 0, -strlen($from)) . $to
                        : $run->name,
                ]));
        });

        Log::info('Photoshoot folder renamed', ['upload' => $upload->id, 'from' => $from, 'to' => $to, 'by' => $user->id]);

        return back()->with('success', "Renamed “{$from}” to “{$to}”.");
    }

    /**
     * Start AI Content for the SKUs this shoot's photos were pushed to, once
     * the shoot is Shopify Ready: the products have their new pictures, which
     * is what the copy is written from. Runs for the store the shoot was
     * edited for, not whichever store the person has picked.
     */
    public function aiContent(PhotoUpload $upload, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($user->hasFeature('ai_content'), 403, 'You do not have access to AI Content.');

        $upload->load('editSessions');

        if ($upload->editStatus() !== PhotoUpload::EDIT_SHOPIFY) {
            return back()->with('error', 'AI content can be started once the shoot is Shopify Ready.');
        }

        $skus = collect($upload->photoSkus())->map(fn ($s) => mb_strtoupper($s))->unique()->values();

        if ($skus->isEmpty()) {
            return back()->with('error', "No SKUs were found in {$upload->title()}'s photos.");
        }

        $session = \App\Models\AiContentSession::create([
            'user_id'     => $user->id,
            'store_id'    => $upload->shopifyStore()?->id,
            'input_type'  => 'sku_list',
            'sku_raw'     => $skus->implode("\n"),
            'skus_json'   => json_encode($skus->all()),
            'status'      => 'pending',
            'total_items' => $skus->count(),
        ]);

        $upload->update(['ai_content_session_id' => $session->id]);

        \App\Jobs\GenerateAiContentJob::dispatch($session->id)->onQueue(Queues::AI);

        return redirect()->route('ai-content.show', $session)
            ->with('success', "AI content started for {$skus->count()} SKU(s) from {$upload->title()}.");
    }

    /** Set by hand after the edit: is the shoot's product actually live on the store? */
    /**
     * Check one shoot against Shopify now instead of waiting for the
     * six-hourly job: live status, publisher and the image count.
     */
    public function refreshShopify(PhotoUpload $upload, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($user->hasFeature('photo_editor'), 403, 'Only the Photo Editor team can refresh from Shopify.');

        if (!in_array($upload->editStatus(), PhotoUpload::EDIT_DONE, true)) {
            return back()->with('error', 'There is nothing to check on Shopify until the edit is done.');
        }

        try {
            $result = $upload->refreshFromShopify();
        } catch (\Throwable $e) {
            Log::warning("Shopify refresh of upload {$upload->id} failed: " . $e->getMessage());

            return back()->with('error', "Shopify didn't answer. Try again in a minute.");
        }

        if ($result === null) {
            return back()->with('error', 'No Shopify store is connected for this shoot.');
        }

        $upload->refresh();
        $parts = [];
        if ($upload->shop_total_skus) {
            $parts[] = "{$upload->shop_live_skus} of {$upload->shop_total_skus} SKUs live";
        }
        if ($upload->shop_image_count !== null && $upload->shop_images_checked_at?->gt(now()->subMinute())) {
            $parts[] = number_format($upload->shop_image_count) . ' images on Shopify';
        }

        return back()->with('success', "{$upload->title()} checked on Shopify" . ($parts ? ': ' . implode(', ', $parts) : '') . '.');
    }

    public function liveStatus(Request $request, PhotoUpload $upload, #[CurrentUser] User $user): JsonResponse|RedirectResponse
    {
        abort_unless($user->hasFeature('photo_editor'), 403, 'Only the Photo Editor team can set the live status.');

        $data = $request->validate([
            'live_status' => ['nullable', Rule::in(array_keys(PhotoUpload::LIVE_STATUSES))],
        ]);

        $status = $data['live_status'] ?? null;

        if ($status !== null && !$upload->liveStatusOpen()) {
            $message = 'The live status can be set once the edit is completed.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->with('error', $message);
        }

        $upload->update([
            'live_status'    => $status,
            'live_status_by' => $status ? $user->id : null,
            'live_status_at' => $status ? now() : null,
        ]);

        if ($request->expectsJson()) {
            return response()->json(['live_status' => $upload->live_status]);
        }

        return back()->with('success', $status
            ? "{$upload->title()} marked " . PhotoUpload::LIVE_STATUSES[$status][0] . '.'
            : "Live status cleared for {$upload->title()}.");
    }

    private function authorizeOwner(PhotoUpload $upload, User $user): void
    {
        abort_unless($upload->user_id === $user->id || $user->is_super_admin, 403, 'Only the person who started this upload can send its files.');
    }
}
