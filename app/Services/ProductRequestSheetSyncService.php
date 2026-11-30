<?php

namespace App\Services;

use App\Jobs\ValidateProductRequestSkusJob;
use App\Models\ProductRequest;
use App\Models\ProductRequestSku;
use App\Models\ProductRequestSheetSync;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use App\Support\Queues;

/**
 * Turns rows on the shared "PRODUCT LISTING REQUEST" tracking sheet into real
 * ProductRequest records.
 *
 * Only the master tab is ever scanned for *new* requests. The per-category
 * tabs (Perfumes & Cosmetics, Luggage, ...) are a running historical SKU
 * catalog spanning thousands of already-live products — they are read only
 * to pull the SKUs for a master row that has already been matched, never
 * treated as a source of new requests on their own. See
 * config/product_request_sync.php for the department/website mappings this
 * relies on.
 */
class ProductRequestSheetSyncService
{
    /** Where the last real run leaves the rows it could not bring in — see notSynced(). */
    private const NOT_SYNCED_KEY = 'product-request-sheet-sync:not-synced';

    /**
     * Requests whose department is to be taken from the sheet even though it was
     * never recorded at import: null for none, [] for all, or these references.
     *
     * @var array<int, string>|null
     */
    private ?array $settleCategories = null;

    /**
     * Every (brand, request date) the master tab holds, keyed "brandKey|Y-m-d".
     * A tab date a day off is only taken for a request when no master row of
     * its own already claims it — see tabDateFor().
     *
     * @var array<string, true>
     */
    private array $masterBrandDates = [];

    public function __construct(
        private OneDriveService $drive,
        private ProductRequestWorkflow $workflow,
        private SkuMappingService $mapping,
    ) {}

    /**
     * Let the sheet decide the department of requests imported before it was
     * recorded — the step a person takes once they have read the report and
     * agree with the sheet.
     *
     * @param  array<int, string>  $references  only these; empty for every one
     */
    public function settleCategories(array $references = []): static
    {
        $this->settleCategories = array_map('strtoupper', $references);

        return $this;
    }

    /**
     * Whether this request still carries a brand the old number-only matching
     * gave it from another row. Its department, SKUs and copies are that other
     * row's business until repair-reused-numbers puts it back.
     */
    public static function renamedBySheet(ProductRequest $request): bool
    {
        return $request->activities->contains(function ($activity) use ($request) {
            return $activity->action === 'sheet_updated'
                && preg_match('/brand: "[^"]*" → "([^"]*)"/u', (string) $activity->remarks, $m)
                // Still wearing the name the sheet gave it; once repaired, it is itself again.
                && self::brandKey($m[1]) === self::brandKey((string) $request->brand);
        });
    }

    /**
     * @return array{created: int, unmatched_store: int, unmatched_department: int, unmatched_skus: int, errors: int, skipped_existing: int, log: array<int, string>}
     */
    public function run(bool $commit = false): array
    {
        // Retired. Requests are raised only through the New Request form now,
        // and the ones the sheet created earlier are kept but hidden (see
        // ProductRequest's from_sheet scope). Anything run from here would
        // also miss those hidden requests and create duplicates of them.
        throw new \RuntimeException('The tracking sheet sync is retired — raise requests through the New Request form.');

        // Who owns the requests this creates when the sheet names nobody we know.
        $syncUser = User::where('email', config('product_request_sync.sync_user_email'))->firstOrFail();

        // The sheet is read through its own Azure app and its own sign-in, not
        // through anyone's account here — see OneDriveService::asServiceAccount().
        $this->drive->asServiceAccount();

        $item = $this->drive->resolveShareItem(config('product_request_sync.master_sheet_url'));

        $masterValues = $this->drive->worksheetValues($item['driveId'], $item['itemId'], config('product_request_sync.master_worksheet'));
        $header       = array_map('trim', $masterValues[0] ?? []);
        $rows         = array_slice($masterValues, 1);

        $this->rememberMasterDates($header, $rows);

        $result = [
            'created'               => 0,
            'backfilled'            => 0,
            'skus_added'            => 0,
            'count_mismatch'        => 0,
            'updated'               => 0,
            'conflicts'             => 0,
            'ignored'               => 0,
            'unmatched_store'       => 0,
            'unmatched_department'  => 0,
            'unmatched_skus'        => 0,
            'errors'                => 0,
            'skipped_existing'      => 0,
            'already_listed'        => 0,
            'swapped_dates'         => 0,
            'log'                   => [],
            'not_synced'            => [],
        ];

        $sheetCache = [];
        $entries    = $this->entries($header, $rows, $result);
        $onSheet    = $this->sheetFingerprints($entries);

        foreach ($entries as ['data' => $data, 'numbers' => $numbers]) {
            $requestNo  = $numbers[0];
            $department = trim((string) ($data['Department'] ?? ''));
            $deptConfig = $this->departmentConfigForRow($data);

            $tokens = $this->splitWebsiteTokens((string) ($data['Website'] ?? ''));

            foreach ($tokens as $token) {
                $store       = $deptConfig ? $this->storeForToken($token) : null;
                $fingerprint = $store ? $this->entryFingerprint($store, $data, $deptConfig) : null;
                $existing    = $this->ledgerFor($numbers, $token, $fingerprint, $onSheet, $commit);

                if ($existing && $existing->status === 'created') {
                    // The sheet's Request No is not a stable id: rows get renumbered
                    // and the number ends up on a different product. Matching on
                    // it alone poured Kenneth Cole perfume into a Simone Perele
                    // request and moved its date — and every brand manager on the
                    // old request was mailed about SKUs that were never theirs.
                    if ($reused = $this->reusedNumber($existing->productRequest, $data, $deptConfig, $item, $sheetCache)) {
                        $result['conflicts']++;
                        $result['log'][] = "{$existing->productRequest->reference} — Request No {$requestNo} / {$token}: {$reused}";
                        $this->leftOut($result, $numbers, $token, $data, $reused);
                        continue;
                    }

                    // Requests created before the sheet's Request No / Requested By
                    // were stored have those two columns empty — fill them in on the
                    // next run rather than making the team re-create the request.
                    $fixed = $this->backfillExisting($existing, $data, $commit);

                    // The category tabs are appended to over time: ten SKUs today,
                    // ten more against the same brand and date tomorrow. Without
                    // this the request keeps whatever it had when it was created
                    // and the later ones are never seen by anyone.
                    if ($deptConfig && $existing->productRequest) {
                        $values   = $this->tab($item, $deptConfig['sheet'], $sheetCache);
                        $swapNote = null;

                        $added = $this->addNewSkus(
                            $existing->productRequest,
                            $values === null ? [] : $this->matchSkus($values, $data['Request Date'] ?? null, (string) ($data['Brand'] ?? ''), $swapNote),
                            $commit,
                        );

                        if ($added > 0) {
                            $fixed[] = "{$added} new SKU(s)";
                            $result['skus_added'] += $added;
                        }

                        if ($swapNote && $added > 0) {
                            $result['swapped_dates']++;
                            $result['log'][] = "{$existing->productRequest->reference} — Request No {$requestNo} / {$token} "
                                . "({$data['Brand']}): {$swapNote}";
                        }

                        // Checked on every run, not only at import: a request that
                        // came in short stays short, and the first import is the
                        // one moment nobody is looking at the numbers.
                        $total = $existing->productRequest->skus()->count() + ($commit ? 0 : $added);

                        $edits = $this->applySheetEdits($existing->productRequest, $data, $commit);

                        if ($edits['applied']) {
                            $fixed[] = implode('; ', $edits['applied']);
                            $result['updated']++;
                        }

                        foreach ($edits['conflicts'] as $conflict) {
                            $result['conflicts']++;
                            $result['log'][] = "{$existing->productRequest->reference} — {$conflict}";
                        }

                        if ($values !== null && ($shortfall = $this->countShortfall($data, $total, $values))) {
                            $result['count_mismatch']++;
                            $result['log'][] = "{$existing->productRequest->reference} — Request No {$requestNo} / {$token} "
                                . "({$data['Brand']}): {$shortfall}";
                        }
                    }

                    if ($fixed) {
                        $result['backfilled']++;
                        $result['log'][] = ($commit ? 'Backfilled' : 'Would backfill')
                            . " Request No {$requestNo} / {$token} (" . implode(', ', $fixed) . ')';
                    } else {
                        $result['skipped_existing']++;
                    }
                    continue;
                }

                if ($this->isIgnoredToken($token)) {
                    $result['ignored']++;
                    continue;
                }

                // The number this row is recorded under: the first of its numbers
                // not already naming another request. None, when every one was
                // copied from an older row — the request is then found by its
                // brand and date alone.
                $ledgerNo = $this->freeNumber($numbers, $token);

                // Claim this (request no, website token) before doing any work. The
                // unique index is what makes the claim safe: two runs racing on
                // the same row both read no ledger entry a moment ago, and without
                // this both would create a request and the second would silently
                // repoint the ledger at itself, orphaning the first.
                if ($commit && $ledgerNo !== null
                    && !ProductRequestSheetSync::where('request_no', $ledgerNo)->where('website_token', $token)->exists()) {
                    try {
                        ProductRequestSheetSync::create([
                            'request_no'    => $ledgerNo,
                            'website_token' => $token,
                            'status'        => 'claimed',
                        ]);
                    } catch (\Illuminate\Database\QueryException) {
                        $result['skipped_existing']++;
                        continue;
                    }
                }

                if (!$deptConfig) {
                    $category = trim((string) ($data['Category'] ?? ''));
                    $why      = "department \"{$department}\" and category \"{$category}\" are neither in config/product_request_sync.php";

                    $this->record($ledgerNo, $token, null, null, 'unmatched_department', ucfirst($why));
                    $result['unmatched_department']++;
                    $result['log'][] = "Skipped Request No {$requestNo} / {$token} ({$data['Brand']}): {$why}";
                    $this->leftOut($result, $numbers, $token, $data, $why);
                    continue;
                }

                if (!$store) {
                    $why = "website token \"{$token}\" has no store — add it to config/product_request_sync.php";

                    $this->record($ledgerNo, $token, null, null, 'unmatched_store',
                        "No store mapped for website token \"{$token}\"");
                    $result['unmatched_store']++;
                    $result['log'][] = "Skipped Request No {$requestNo} / {$token} ({$data['Brand']}): {$why}";
                    $this->leftOut($result, $numbers, $token, $data, $why);
                    continue;
                }

                $sheetName = $deptConfig['sheet'];
                $values    = $this->tab($item, $sheetName, $sheetCache);

                if ($values === null) {
                    $why = "the \"{$sheetName}\" tab is not in the workbook — add it, or map this department to another tab in config/product_request_sync.php";

                    $this->record($ledgerNo, $token, $store->id, null, 'unmatched_skus', ucfirst($why));
                    $result['unmatched_skus']++;
                    $result['log'][] = "Skipped Request No {$requestNo} / {$token} ({$data['Brand']}): {$why}";
                    $this->leftOut($result, $numbers, $token, $data, $why);
                    continue;
                }

                $swapNote = null;
                $skus     = $this->matchSkus($values, $data['Request Date'] ?? null, (string) ($data['Brand'] ?? ''), $swapNote);

                // Said out loud every time. A request whose SKUs were found only
                // by guessing at a typo is one somebody should glance at.
                if ($swapNote && $skus) {
                    $result['swapped_dates']++;
                    $result['log'][] = "Request No {$requestNo} / {$token} ({$data['Brand']}): {$swapNote}";
                }

                if (empty($skus)) {
                    $missing = $this->missingColumnsOn($values);
                    $date    = $this->normalizeExcelDate($data['Request Date'] ?? null)?->toDateString()
                        ?? (string) ($data['Request Date'] ?? 'no date');

                    // A tab that cannot be read at all is worth saying plainly:
                    // every request against it will fail until the header is fixed.
                    $rawDate = trim((string) ($data['Request Date'] ?? ''));

                    $why = $missing
                        ? "the \"{$sheetName}\" tab has no " . implode(' or ', $missing) . ' column — its headers are: ' . $this->headersOf($values)
                        : "no row in \"{$sheetName}\" matches date {$date} (cell \"{$rawDate}\") + brand \"{$data['Brand']}\""
                            . $this->mismatchHint($values, (string) ($data['Brand'] ?? ''));

                    $this->record($ledgerNo, $token, $store->id, null, 'unmatched_skus', ucfirst($why));
                    $result['unmatched_skus']++;
                    $result['log'][] = "Skipped Request No {$requestNo} / {$token} ({$data['Brand']}): {$why}";
                    $this->leftOut($result, $numbers, $token, $data, $why);
                    continue;
                }

                // The sheet states how many SKUs it expects. When fewer match, some
                // rows on the category tab disagree with the master row — a wrong
                // date on one line is invisible otherwise, because the request
                // still imports and simply comes in short.
                if ($shortfall = $this->countShortfall($data, count($skus), $values)) {
                    $result['count_mismatch']++;
                    $result['log'][] = "Request No {$requestNo} / {$token} ({$data['Brand']}): {$shortfall}";
                }

                if (!$commit) {
                    // Counted, not just logged. A dry run reporting "Created 0"
                    // while listing rows it would create reads as "nothing to do"
                    // — the one thing a dry run must never get wrong.
                    $result['created']++;
                    $result['log'][] = "Would create: Request No {$requestNo} / {$token} → {$store->name}, "
                        . "category={$deptConfig['category']}, brand={$data['Brand']}, " . count($skus) . ' SKUs';
                    continue;
                }

                try {
                    $productRequest = $this->createRequest($data, $store, $deptConfig['category'], $skus, $syncUser);
                    $this->record($ledgerNo, $token, $store->id, $productRequest->id, 'created', null);

                    // The row's other numbers name the same request, so none of
                    // them is ever read as a product still to import.
                    foreach (array_diff($numbers, [$ledgerNo]) as $other) {
                        if ($this->freeNumber([$other], $token) !== null) {
                            $this->record($other, $token, $store->id, $productRequest->id, 'created', null);
                        }
                    }

                    $result['created']++;
                    $result['log'][] = "Created {$productRequest->reference} for Request No {$requestNo} / {$token}";
                } catch (\Throwable $e) {
                    $this->record($ledgerNo, $token, $store->id, null, 'error', $e->getMessage());
                    $result['errors']++;
                    $result['log'][] = "ERROR on Request No {$requestNo} / {$token}: {$e->getMessage()}";
                    $this->leftOut($result, $numbers, $token, $data, $e->getMessage());
                }
            }
        }

        // Only a real run says what is missing. A dry run leaves out the rows it
        // would create, too, and would name them as never coming in.
        if ($commit) {
            Cache::forever(self::NOT_SYNCED_KEY, ['at' => now()->toIso8601String(), 'rows' => $result['not_synced']]);
        }

        return $result;
    }

    /**
     * The Request Nos the last real run could not bring in, with why — read
     * from what that run saw, not from the ledger. The ledger keeps a row's
     * old failure after its number or website changes on the sheet, or after
     * it is listed by hand, and would go on naming rows nobody can find.
     *
     * Null until a run has finished.
     *
     * @return array{at: Carbon, numbers: array<int, array<int, string>>}|null
     */
    public function notSynced(): ?array
    {
        $saved = Cache::get(self::NOT_SYNCED_KEY);

        if (!is_array($saved)) {
            return null;
        }

        $numbers = [];

        foreach ($saved['rows'] as $row) {
            $reason = trim(implode(' · ', array_filter([$row['website'], $row['brand']])) . ': ' . $row['why'], ': ');

            foreach ($row['numbers'] as $number) {
                $numbers[$number][] = $reason;
            }
        }

        ksort($numbers);

        return ['at' => Carbon::parse($saved['at']), 'numbers' => $numbers];
    }

    /**
     * Keeps a row the run left out for notSynced(). Every number of the row,
     * not only the first: rows merged into one product fail together.
     *
     * @param  array<int, int>  $numbers
     */
    private function leftOut(array &$result, array $numbers, ?string $token, array $data, string $why): void
    {
        $result['not_synced'][] = [
            'numbers' => $numbers,
            'website' => $token,
            'brand'   => trim((string) ($data['Brand'] ?? '')),
            'why'     => $why,
        ];
    }

    /**
     * Every master row against what is actually in the system.
     *
     * The sync reports exceptions — what it skipped, what disagreed. That answers
     * "did anything go wrong", not "is all of it here", and those are different
     * questions: a row that imported with half its SKUs is not an exception to
     * anything, it is just quietly short.
     *
     * Read-only. It creates and changes nothing.
     *
     * @return array{rows: array<int, array<string, mixed>>, totals: array<string, int>}
     */
    public function audit(): array
    {
        $this->drive->asServiceAccount();

        $item         = $this->drive->resolveShareItem(config('product_request_sync.master_sheet_url'));
        $masterValues = $this->drive->worksheetValues($item['driveId'], $item['itemId'], config('product_request_sync.master_worksheet'));
        $header       = array_map('trim', $masterValues[0] ?? []);

        $this->rememberMasterDates($header, array_slice($masterValues, 1));

        $sheetCache = [];
        $rows       = [];

        foreach (array_slice($masterValues, 1) as $row) {
            $data      = array_combine($header, array_pad($row, count($header), null));
            $requestNo = (int) ($data['Request No'] ?? 0);

            if (!$requestNo) {
                continue;
            }

            $department = trim((string) ($data['Department'] ?? ''));
            $deptConfig = $this->departmentConfigForRow($data);
            $brand      = trim((string) ($data['Brand'] ?? ''));
            $expected   = (int) preg_replace('/[^0-9]/', '', (string) ($data['SKU Count'] ?? ''));
            $listed     = filled($data['Listed By'] ?? null) || filled($data['Listed Date'] ?? null);

            foreach ($this->splitWebsiteTokens((string) ($data['Website'] ?? '')) as $token) {
                $ledger  = ProductRequestSheetSync::where('request_no', $requestNo)->where('website_token', $token)->first();
                $request = $ledger?->productRequest;

                $onTab = ['rows' => 0, 'distinct' => 0];
                $note  = null;

                if ($deptConfig) {
                    $sheetName = $deptConfig['sheet'];

                    if (!array_key_exists($sheetName, $sheetCache)) {
                        try {
                            $sheetCache[$sheetName] = $this->drive->worksheetValues($item['driveId'], $item['itemId'], $sheetName);
                        } catch (\Throwable $e) {
                            $sheetCache[$sheetName] = [];
                            $note = "tab \"{$sheetName}\" could not be read";
                        }
                    }

                    $onTab = $this->rowsOnDateFor($sheetCache[$sheetName], $data['Request Date'] ?? null, $brand);
                }

                $inSystem = $request?->skus()->count() ?? 0;

                $rows[] = [
                    'request_no'  => $requestNo,
                    'website'     => $token,
                    'brand'       => $brand,
                    'department'  => $department,
                    'category'    => $deptConfig['category'] ?? null,
                    'reference'   => $request?->reference,
                    'status'      => $request?->statusLabel(),
                    'sheet_count' => $expected,
                    'tab_rows'    => $onTab['rows'],
                    'tab_distinct'=> $onTab['distinct'],
                    'in_system'   => $inSystem,
                    'verdict'     => $this->auditVerdict($request, $ledger, $token, $deptConfig, $listed, $expected, $onTab, $inSystem, $note),
                ];
            }
        }

        $totals = [
            'rows'         => count($rows),
            'imported'     => 0,
            'short'        => 0,
            'missing'      => 0,
            'not_imported' => 0,
            'ignored'      => 0,
        ];

        foreach ($rows as $entry) {
            $totals[match (true) {
                str_starts_with($entry['verdict'], 'OK')           => 'imported',
                str_starts_with($entry['verdict'], 'SHORT')        => 'short',
                str_starts_with($entry['verdict'], 'MISSING SKUS') => 'missing',
                str_starts_with($entry['verdict'], 'NOT IMPORTED') => 'not_imported',
                default                                            => 'ignored',
            }]++;
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    /**
     * One line saying where this sheet row stands, prefixed so it can be counted.
     *
     * @param  array{rows: int, distinct: int}  $onTab
     */
    private function auditVerdict(
        ?ProductRequest $request,
        ?ProductRequestSheetSync $ledger,
        string $token,
        ?array $deptConfig,
        bool $listed,
        int $expected,
        array $onTab,
        int $inSystem,
        ?string $note,
    ): string {
        if ($note) {
            return "NOT IMPORTED — {$note}";
        }

        if (!$request) {
            return match (true) {
                $this->isIgnoredToken($token) => "IGNORED — \"{$token}\" is not synced by choice",
                !$deptConfig                  => 'NOT IMPORTED — department not mapped to a category tab',
                !$this->storeForToken($token) => "NOT IMPORTED — no website matches \"{$token}\"",
                $onTab['rows'] === 0          => 'NOT IMPORTED — no rows on the category tab for that date and brand',
                $listed                       => 'IGNORED — already listed by hand, and not marked Completed',
                (bool) $ledger                => 'NOT IMPORTED — ' . ($ledger->note ?: $ledger->status),
                default                       => 'NOT IMPORTED — no reason recorded',
            };
        }

        // The master row counts rows; a request holds distinct SKUs. Where the
        // whole difference is repeats, nothing is missing.
        if ($expected > 0 && $inSystem < $onTab['distinct']) {
            return 'SHORT — ' . ($onTab['distinct'] - $inSystem) . ' SKU(s) on the tab are not on the request';
        }

        if ($expected > $onTab['rows'] && $onTab['rows'] > 0) {
            return 'MISSING SKUS — the master row counts ' . ($expected - $onTab['rows']) . ' more than the tab has';
        }

        return "OK — {$inSystem} SKU(s)";
    }

    /**
     * The sheet is hand-typed and inconsistently written row to row — "LEATHER
     * GOODS" and "Leather Goods", "WOMENS FASHION" and "Women's Fashion" — so
     * it is matched on letters and digits only (see departmentKey()).
     */
    private function departmentConfigFor(string $department): ?array
    {
        $map    = config('product_request_sync.department_map', []);
        $wanted = $this->departmentKey($department);

        if ($wanted === '') {
            return null;
        }

        foreach ($map as $key => $config) {
            if ($this->departmentKey((string) $key) === $wanted) {
                return $config;
            }
        }

        // The sheet often names the department the way this app names the category
        // — "LUGGAGE" rather than "Travel", "BEAUTY" rather than "Perfumes &
        // Cosmetics". Matching on the category as well means the obvious spelling
        // works without another alias every time somebody types the plain word.
        foreach ($map as $config) {
            if ($this->departmentKey($config['category'] ?? '') === $wanted) {
                return $config;
            }
        }

        // Then a known name inside a longer one: "MOSAFER DIVISION", "LINGERIE &
        // NIGHTWEAR". Whole words, so "MENS" is never found inside "WOMENS", and
        // the name with the most words wins. Two tabs fitting equally well —
        // "KIDS FASHION ACCESSORIES" — is a guess, and nothing is returned.
        $words = $this->departmentWords($department);
        $best  = [];
        $most  = 0;

        foreach ($map as $key => $config) {
            foreach ([(string) $key, (string) ($config['category'] ?? '')] as $name) {
                $needed = $this->departmentWords($name);

                if (!$needed || array_diff($needed, $words) || count($needed) < $most) {
                    continue;
                }

                if (count($needed) > $most) {
                    $most = count($needed);
                    $best = [];
                }

                $best[$config['sheet']] = $config;
            }
        }

        return count($best) === 1 ? reset($best) : null;
    }

    /**
     * Which department a master row is, and so which tab holds its SKUs.
     *
     * The Department column decides. When it names nothing known — blank, "N/A",
     * a word nobody mapped — the Category column usually does ("LUGGAGE",
     * "LINGERIE"), so it is asked next. Every reader of a row's department goes
     * through here, so the sync, its fingerprints and the sheet snapshot can
     * never disagree about which one a row is.
     */
    private function departmentConfigForRow(array $data): ?array
    {
        return $this->departmentConfigFor(trim((string) ($data['Department'] ?? '')))
            ?? $this->departmentConfigFor(trim((string) ($data['Category'] ?? '')));
    }

    /** "Women's Fashion", "WOMENS FASHION" and "womens  fashion" → "womensfashion". */
    private function departmentKey(string $department): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($department));
    }

    /** "Women's Fashion" → ["womens", "fashion"]; "MOSAFER DIVISION" → ["mosafer", "division"]. */
    private function departmentWords(string $department): array
    {
        $words = preg_split('/[^a-z0-9]+/', str_replace(["'", '’'], '', strtolower($department)));

        return array_values(array_filter($words ?: [], fn ($word) => $word !== ''));
    }

    /** Tokens this app is told not to sync — a decision, not a missing store. */
    private function isIgnoredToken(string $token): bool
    {
        foreach (config('product_request_sync.ignored_website_tokens', []) as $ignored) {
            if (strcasecmp($ignored, $token) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The store a website token means.
     *
     * Mapped domains first, then the store names in Settings — so a token the
     * config has never heard of still resolves once somebody creates a store
     * called that, without a deploy.
     */
    private function storeForToken(string $token): ?Store
    {
        // "BS website" is BS: the sheet adds the word the store names carry.
        $bare = trim((string) preg_replace('/\s*website$/i', '', trim($token)));

        foreach (config('product_request_sync.website_store_map', []) as $key => $domain) {
            if (strcasecmp($key, $token) === 0 || ($bare !== '' && strcasecmp($key, $bare) === 0)) {
                return Store::where('shopify_domain', $domain)->first();
            }
        }

        // Store names and the sheet disagree on both the "Website" suffix and the
        // spacing: "Gold Gourmet" has to find "Gold Gourmet Website", and
        // "American Tourister website" has to find "Americantourister".
        $wanted = $this->storeNameKey($token);

        if ($wanted === '') {
            return null;
        }

        $store = Store::all()->first(fn (Store $store) => $this->storeNameKey((string) $store->name) === $wanted);

        // "SN ONLY" says the row is for SN and no other site; the store is SN's.
        if (!$store && preg_match('/^(.+?)\s+only$/i', trim($token), $m)) {
            return $this->storeForToken($m[1]);
        }

        return $store;
    }

    /** "American Tourister website" and "Americantourister" → "americantourister". */
    private function storeNameKey(string $name): string
    {
        $letters = preg_replace('/[^a-z0-9]/', '', strtolower($name));

        return preg_replace('/website$/', '', (string) $letters);
    }

    /** "BS - PG-SN" / "BS & Samsonite" / "BS and Gold Gourmet" → ["BS", "PG", "SN"] etc. */
    private function splitWebsiteTokens(string $raw): array
    {
        $normalized = preg_replace('/\s+and\s+/i', ' & ', trim($raw));
        $parts      = preg_split('/\s*[-&\/,]\s*/', (string) $normalized);

        return array_values(array_unique(array_filter(array_map('trim', $parts ?: []))));
    }

    /**
     * A category tab's rows, or null when the workbook has no such tab.
     *
     * The config can name a tab nobody has made yet ("Home"), and one row
     * pointing at it must not stop the sync for every other row — on 11 Nov one
     * did, and nothing at all was imported until it was found. Anything else
     * going wrong (sign-in, throttling) still stops the run: every tab would
     * fail the same way, and skipping them all would only bury that.
     */
    private function tab(array $item, string $sheet, array &$sheetCache): ?array
    {
        if (!array_key_exists($sheet, $sheetCache)) {
            try {
                $sheetCache[$sheet] = $this->drive->worksheetValues($item['driveId'], $item['itemId'], $sheet);
            } catch (\Throwable $e) {
                if ($e->getCode() !== 404) {
                    throw $e;
                }

                $sheetCache[$sheet]          = null;
                $this->unreadableTabs[$sheet] = 'no such tab in the workbook';
            }
        }

        return $sheetCache[$sheet];
    }

    /**
     * The columns that link a category tab back to a master row — date, brand,
     * SKU — and the names each goes by. A tab missing any of them can never
     * match anything, which is a different problem from a row simply not being
     * there yet — see missingColumnsOn().
     *
     * The tabs are made by different people: Womens Fashion heads them "Brand"
     * and "SKU" where the rest say "Brand Name" and "Item SKU", and ten requests
     * sat unsynced over it. The first name wins when a tab has both.
     */
    private const TAB_COLUMNS = [
        ['Date'],
        ['Brand Name', 'Brand'],
        ['Item SKU', 'SKU'],
    ];

    /**
     * Where a tab keeps its date, brand and SKU, false for any it lacks.
     * Matched on letters only, so "ITEM SKU" and "Brand  Name" count too.
     *
     * @return array{0: int|false, 1: int|false, 2: int|false}
     */
    private function tabColumns(array $sheetValues): array
    {
        $flatten = fn ($name) => (string) preg_replace('/[^a-z0-9]/', '', strtolower((string) $name));
        $header  = array_map($flatten, $sheetValues[0] ?? []);
        $found   = [];

        foreach (self::TAB_COLUMNS as $names) {
            $at = false;

            foreach ($names as $name) {
                if (($at = array_search($flatten($name), $header, true)) !== false) {
                    break;
                }
            }

            $found[] = $at;
        }

        return $found;
    }

    /**
     * Which of the linking columns a tab does not have, each with the names it
     * was looked for under: '"Item SKU" (or "SKU")'.
     *
     * Without this a mis-headed tab looks exactly like a tab whose rows have not
     * been filled in — every request against it is reported as "no row matched",
     * and the person reading that goes looking for the rows rather than at the
     * header.
     *
     * @return array<int, string>
     */
    private function missingColumnsOn(array $sheetValues): array
    {
        $missing = [];

        foreach ($this->tabColumns($sheetValues) as $i => $at) {
            if ($at === false) {
                $names     = self::TAB_COLUMNS[$i];
                $missing[] = "\"{$names[0]}\"" . (count($names) > 1 ? ' (or "' . implode('" or "', array_slice($names, 1)) . '")' : '');
            }
        }

        return $missing;
    }

    /** A tab's headers as a short list — what to rename when none of them is the one wanted. */
    private function headersOf(array $sheetValues): string
    {
        $names = array_values(array_filter(array_map(fn ($h) => trim((string) $h), $sheetValues[0] ?? []), fn ($h) => $h !== ''));

        return implode(', ', array_slice($names, 0, 12)) . (count($names) > 12 ? ', …' : '');
    }

    /**
     * Why a row did not match, in the only terms that let somebody fix it.
     *
     * "No row matched date + brand" is true but useless: the brand may be absent
     * from the tab entirely, or present under different dates, or spelled another
     * way — three different jobs. Saying which turns a puzzle into an edit.
     */
    private function mismatchHint(array $sheetValues, string $brand): string
    {
        [$dateCol, $brandCol] = $this->tabColumns($sheetValues);

        if ($dateCol === false || $brandCol === false) {
            return '';
        }

        $wanted = strtolower(trim($brand));
        $dates  = [];
        $near   = [];

        foreach (array_slice($sheetValues, 1) as $row) {
            $rowBrand = trim((string) ($row[$brandCol] ?? ''));

            if ($rowBrand === '') {
                continue;
            }

            if ($this->keyOf($rowBrand) === $this->keyOf($brand)) {
                $raw = trim((string) ($row[$dateCol] ?? ''));
                $on  = $this->normalizeExcelDate($row[$dateCol] ?? null)?->toDateString();

                if ($on) {
                    $dates[$raw] = $on;
                }

                continue;
            }

            // One name containing the other is the usual near miss — "CERRUTI"
            // against "CERRUTI 1881", or a brand with a suffix on one tab only.
            $other = strtolower($rowBrand);

            if ($wanted !== '' && (str_contains($other, $wanted) || str_contains($wanted, $other))) {
                $near[$rowBrand] = true;
            }
        }

        if ($dates) {
            $shown = array_slice($dates, 0, 4, preserve_keys: true);

            // The raw cell alongside the parsed date: a day/month swap looks like a
            // disagreement between the tabs when it is really this app reading one
            // of them the wrong way round, and only the raw text tells them apart.
            return ' — that brand is on the tab, dated '
                . implode(', ', array_map(
                    fn ($raw, $parsed) => $parsed . ' (cell "' . $raw . '")',
                    array_keys($shown),
                    $shown,
                ))
                . (count($dates) > count($shown) ? ' and others' : '');
        }

        if ($near) {
            return ' — the tab has no such brand, but does have ' . implode(', ', array_slice(array_keys($near), 0, 3));
        }

        return ' — that brand does not appear on the tab at all';
    }

    /** Rows in a category sheet whose Date + Brand Name match this request — the only link between the two tabs. */
    private function matchSkus(array $sheetValues, mixed $requestDateRaw, string $brand, ?string &$note = null): array
    {
        [$dateCol, $brandCol, $skuCol] = $this->tabColumns($sheetValues);

        if ($dateCol === false || $skuCol === false || $brandCol === false) {
            return [];
        }

        $brandNote = null;
        $brand     = $this->tabBrandFor($sheetValues, $requestDateRaw, $brand, $brandNote);

        [$targetDate, $correction] = $this->tabDateFor($sheetValues, $requestDateRaw, $brand);

        if (!$targetDate) {
            return [];
        }

        $dateNote = match ($correction) {
            'swapped' => "matched on {$targetDate} — day and month are swapped on the tab",
            'day_off' => "matched on {$targetDate} — the tab dates these rows a day from the request date",
            default   => null,
        };

        $note = implode('; ', array_filter([$brandNote, $dateNote])) ?: null;

        $skus = [];

        foreach (array_slice($sheetValues, 1) as $row) {
            $rowDate  = $this->normalizeExcelDate($row[$dateCol] ?? null)?->toDateString();
            $rowBrand = trim((string) ($row[$brandCol] ?? ''));

            if ($rowDate === $targetDate && $this->keyOf($rowBrand) === $this->keyOf($brand)) {
                $sku = trim((string) ($row[$skuCol] ?? ''));
                if ($sku !== '') {
                    $skus[] = $sku;
                }
            }
        }

        return array_values(array_unique($skus));
    }

    /**
     * Which date on a category tab holds this request's rows.
     *
     * Normally the master row's date, verbatim. But the tabs are filled in by
     * people using different date settings, so a request dated 9 August is
     * written on the tab as 8 September — the same day typed with the parts
     * transposed. Roughly a third of the unmatched rows are exactly this, and
     * skipping them loses real work over a locale.
     *
     * Guessing is only safe when there is nothing to guess between: the swap is
     * accepted only when that brand appears on exactly one date on the tab and
     * that date is the transposition. A brand spread over several dates is
     * ambiguous and stays skipped, which is why RAGO (5 Aug and 17 Aug) is left
     * for a person to sort out.
     *
     * The other slip is a day: the master row is filed the day after the SKUs
     * went on the tab (the October perfume batch is 21 October on the master,
     * 20 October on the tab, for every brand in it). That is taken when exactly
     * one of the brand's dates is a day either side and no master row of its
     * own is dated that day — those rows are that row's, not this one's.
     *
     * @return array{0: ?string, 1: ?string}  the date to match on, and 'swapped' / 'day_off' when it is not the master's own
     */
    private function tabDateFor(array $sheetValues, mixed $requestDateRaw, string $brand): array
    {
        $target = $this->normalizeExcelDate($requestDateRaw)?->toDateString();

        if (!$target) {
            return [null, null];
        }

        $dates = $this->brandDates($sheetValues, $brand);

        if (in_array($target, $dates, true)) {
            return [$target, null];
        }

        $swapped = $this->swapDayAndMonth($target);

        if ($swapped !== null && $dates === [$swapped]) {
            return [$swapped, 'swapped'];
        }

        $day    = Carbon::parse($target);
        $either = [$day->copy()->subDay()->toDateString(), $day->copy()->addDay()->toDateString()];
        $near   = array_values(array_intersect($dates, $either));

        if (count($near) === 1 && !isset($this->masterBrandDates[self::brandKey($brand) . '|' . $near[0]])) {
            return [$near[0], 'day_off'];
        }

        return [$target, null];
    }

    /** Which brand is requested on which day, across the whole master tab. */
    private function rememberMasterDates(array $header, array $rows): void
    {
        $this->masterBrandDates = [];

        $brandCol = array_search('Brand', $header, true);
        $dateCol  = array_search('Request Date', $header, true);

        if ($brandCol === false || $dateCol === false) {
            return;
        }

        foreach ($rows as $row) {
            $brand = trim((string) ($row[$brandCol] ?? ''));
            $date  = $this->normalizeExcelDate($row[$dateCol] ?? null)?->toDateString();

            if ($brand !== '' && $date) {
                $this->masterBrandDates[self::brandKey($brand) . '|' . $date] = true;
            }
        }
    }

    /**
     * The distinct dates a brand's SKU rows carry on a tab.
     *
     * @return array<int, string>
     */
    private function brandDates(array $sheetValues, string $brand): array
    {
        [$dateCol, $brandCol, $skuCol] = $this->tabColumns($sheetValues);

        if ($dateCol === false || $brandCol === false || $skuCol === false) {
            return [];
        }

        $dates = [];

        foreach (array_slice($sheetValues, 1) as $row) {
            if (trim((string) ($row[$skuCol] ?? '')) === ''
                || $this->keyOf((string) ($row[$brandCol] ?? '')) !== $this->keyOf($brand)) {
                continue;
            }

            if ($date = $this->normalizeExcelDate($row[$dateCol] ?? null)?->toDateString()) {
                $dates[$date] = true;
            }
        }

        $dates = array_keys($dates);
        sort($dates);

        return $dates;
    }

    /**
     * The name a category tab files this request's rows under.
     *
     * Normally the master row's own. But the two tabs are typed by different
     * people, so "JUST CAVALLI" on the master is "JUST CAVALLI KIDS" on the tab,
     * or the other way round. One name inside the other is accepted only when
     * nothing else could be meant: on the request's own date, exactly one brand
     * on the tab fits, and no other master row that day fits it too. "CAVALLI"
     * against both JUST CAVALLI and ROBERTO CAVALLI on one day is a guess, and
     * a wrong guess puts another brand's SKUs in this request — so it stays
     * skipped for a person.
     */
    private function tabBrandFor(array $sheetValues, mixed $requestDateRaw, string $brand, ?string &$note = null): string
    {
        [$dateCol, $brandCol, $skuCol] = $this->tabColumns($sheetValues);
        $wanted   = $this->keyOf($brand);
        $date     = $this->normalizeExcelDate($requestDateRaw)?->toDateString();

        if ($dateCol === false || $brandCol === false || $skuCol === false || $wanted === '' || !$date) {
            return $brand;
        }

        // Its own name finds rows — on the date, or on the one tabDateFor()
        // corrects it to. Nothing to look for.
        [$onDate, ] = $this->tabDateFor($sheetValues, $requestDateRaw, $brand);

        if (in_array($onDate, $this->brandDates($sheetValues, $brand), true)) {
            return $brand;
        }

        $fits = [];

        foreach (array_slice($sheetValues, 1) as $row) {
            $rowBrand = trim((string) ($row[$brandCol] ?? ''));
            $key      = $this->keyOf($rowBrand);

            if (isset($fits[$key]) || !$this->brandKeysFit($key, $wanted)
                || trim((string) ($row[$skuCol] ?? '')) === ''
                || $this->normalizeExcelDate($row[$dateCol] ?? null)?->toDateString() !== $date) {
                continue;
            }

            $fits[$key] = $rowBrand;
        }

        if (count($fits) !== 1) {
            return $brand;
        }

        $found = (string) reset($fits);
        $key   = (string) key($fits);

        // Another row on the master that day whose brand fits as well — or IS
        // this name — has as good a claim on these rows as this one.
        foreach (array_keys($this->masterBrandDates) as $claim) {
            [$other, $on] = explode('|', $claim, 2);

            if ($on === $date && $other !== $wanted && $this->brandKeysFit($other, $key)) {
                return $brand;
            }
        }

        $note = "matched the tab's \"{$found}\" rows to \"{$brand}\"";

        return $found;
    }

    /**
     * One brand key inside the other: "JUSTCAVALLI" and "JUSTCAVALLIKIDS".
     * Never on a name shorter than four letters, which fits inside far too much.
     */
    private function brandKeysFit(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        return min(strlen($a), strlen($b)) >= 4 && (str_contains($a, $b) || str_contains($b, $a));
    }

    /** @var array<string, string> */
    private array $brandKeys = [];

    /** brandKey(), remembered: the tabs run to thousands of rows, read once per request. */
    private function keyOf(string $brand): string
    {
        return $this->brandKeys[$brand] ??= self::brandKey($brand);
    }

    /** 2026-08-09 → 2026-09-08. Null when the day is past 12 and cannot be a month. */
    private function swapDayAndMonth(string $date): ?string
    {
        [$year, $month, $day] = array_map('intval', explode('-', $date));

        if ($day > 12 || $day < 1 || $month === $day) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $day, $month);
    }

    /** The sheet stores dates as Excel serials in most tabs, but as three different string formats in others. */
    private function normalizeExcelDate(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return Carbon::create(1899, 12, 30)->addDays((int) $value);
        }

        $value = trim((string) $value);

        // d/m/y before d/m/Y: Y takes "26" as the year 26, and "21/10/26" became
        // 21 Oct 0026 — seven October requests never matched their own rows. y
        // refuses a four-digit year, so "21/10/2026" still falls through to Y.
        foreach (['d-m-y', 'd/m/y', 'd/m/Y', 'M j,Y', 'd-M-y'] as $format) {
            try {
                return Carbon::createFromFormat($format, $value);
            } catch (\Throwable) {
                // try the next format
            }
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function createRequest(array $data, Store $store, string $category, array $skus, User $syncUser): ProductRequest
    {
        // "Requested By" is hand-typed on the sheet ("KAYCEE", "Nada Rezeg") and
        // usually names someone with no account here, so it is kept verbatim for
        // display; user_id only decides who owns/gets notified about the request.
        $requestedBy = trim((string) ($data['Requested By'] ?? ''));
        $requester   = ($requestedBy !== '' ? User::where('name', $requestedBy)->first() : null) ?? $syncUser;

        $imagesReady = strcasecmp(trim((string) ($data['Images Ready'] ?? '')), 'yes') === 0;
        $published   = $this->sheetSaysPublished($data);
        $priority    = strtolower(trim((string) ($data['Priority'] ?? '')));

        // sub_category/department/collection no longer exist on product_requests
        // (2026_08_10_000008 dropped them as rarely-filled-in) — the sheet's
        // equivalents are kept in notes instead of silently discarded.
        $sheetContext = array_filter([
            'Category'          => trim((string) ($data['Category'] ?? '')),
            'Collection/Season' => trim((string) ($data['Collection/Season'] ?? '')),
        ]);
        $contextLine = collect($sheetContext)->map(fn ($v, $k) => "{$k}: {$v}")->implode(' | ');
        $notes       = trim((string) ($data['Remarks / Notes'] ?? ''));
        $notes       = trim(implode("\n", array_filter([$contextLine, $notes])));

        $productRequest = ProductRequest::create([
            'reference'                 => ProductRequest::nextReference(),
            'sheet_request_no'          => (int) ($data['Request No'] ?? 0) ?: null,
            'sheet_request_date'        => $this->normalizeExcelDate($data['Request Date'] ?? null)?->toDateString(),
            'sheet_requested_by'        => $requestedBy ?: null,
            'user_id'                   => $requester->id,
            'store_id'                  => $store->id,
            'request_type'              => 'new_brand',
            'brand'                     => trim((string) ($data['Brand'] ?? '')),
            'category'                  => $category,
            // The sheet already calls this one done, so it comes in finished
            // rather than starting a workflow for work that has happened.
            'status'                    => $published ? ProductRequest::PUBLISHED : ProductRequest::SUBMITTED,
            'published_at'              => $published ? now() : null,
            'completed_at'              => $published ? now() : null,
            'priority'                  => in_array($priority, ['high', 'medium', 'low'], true) ? $priority : 'medium',
            'online_launch_date'        => $this->normalizeExcelDate($data['Requested Website Go-Live Date'] ?? null)?->toDateString(),
            'image_source'              => $imagesReady ? ProductRequest::IMG_SUPPLIER : ProductRequest::IMG_PHOTOSHOOT,
            'supplier_images_available' => $imagesReady,
            // Left undecided rather than assumed. The sheet not saying the images
            // are ready is not the same as saying a shoot is needed, and treating
            // it as one put every imported request in the Photoshoot Schedule.
            'photoshoot_required'       => false,
            'photoshoot_status'         => null,
            'use_ai_content'            => false,
            'notes'                     => $notes ?: null,
            'validation_status'         => 'pending',
            'total_skus'                => count($skus),
            // What the sheet said now, so a later edit can be told apart from
            // somebody changing the request here.
            'sheet_snapshot'            => $this->sheetValues($data),
            'from_sheet'                => true,
        ]);

        $this->mapping->syncSkus($productRequest, $skus);

        $this->workflow->log(
            request:     $productRequest,
            action:      'created',
            description: 'Product request created automatically from the SharePoint tracking sheet',
            toStatus:    $published ? ProductRequest::PUBLISHED : ProductRequest::SUBMITTED,
            remarks:     count($skus) . ' SKUs imported'
                         . ($published ? ' — the sheet marks this Completed, so it is recorded as published' : ''),
        );

        // Same staffing as a request raised by hand: the category's owner takes
        // it, its brand manager holds the brand-side task, and a shoot goes to
        // the photoshoot coordinator. The sheet names nobody, so without this
        // every imported request lands on "nobody assigned yet".
        $this->workflow->staffFromCategory($productRequest, $syncUser, notify: false);

        ValidateProductRequestSkusJob::dispatch($productRequest->id, $requester->id, reconcile: !$published)
            ->onQueue(Queues::PRODUCT_REQUESTS);

        return $productRequest;
    }

    /**
     * The sheet's own word on where a row stands: "Completed" means e-commerce
     * has it live. Anything else — "Missing images", "Product images are not
     * available", blank — is not completion and is left to the workflow.
     *
     * Matched loosely on the header because the column is typed by hand and has
     * appeared as "e-com Status" and "E-Com Status"; matched exactly on the
     * value, so no free-text remark is ever read as finished.
     */
    private function sheetSaysPublished(array $data): bool
    {
        foreach ($data as $header => $value) {
            if (preg_replace('/[^a-z]/', '', strtolower((string) $header)) !== 'ecomstatus') {
                continue;
            }

            return strcasecmp(trim((string) $value), 'completed') === 0;
        }

        return false;
    }

    /**
     * The fields the sheet is allowed to change on a request that already exists.
     *
     * Deliberately short. Notes are left out because the team writes in them.
     * Category is in: the department decides which tab the SKUs come from and
     * who works on it, and a request left under the old one collects SKUs from
     * the new tab while the old category's people are mailed about them.
     */
    private const SHEET_OWNED = ['brand', 'priority', 'online_launch_date', 'category'];

    /**
     * What the sheet currently says, in the request's own terms.
     *
     * @return array<string, string|null>
     */
    private function sheetValues(array $data): array
    {
        $priority = strtolower(trim((string) ($data['Priority'] ?? '')));

        return [
            'brand'              => trim((string) ($data['Brand'] ?? '')) ?: null,
            'priority'           => in_array($priority, ['high', 'medium', 'low'], true) ? $priority : null,
            'online_launch_date' => $this->normalizeExcelDate($data['Requested Website Go-Live Date'] ?? null)?->toDateString(),
            'category'           => $this->departmentConfigForRow($data)['category'] ?? null,
        ];
    }

    /**
     * The same fields as sheetValues(), read off the request instead.
     *
     * @return array<string, string|null>
     */
    private function requestValues(ProductRequest $request): array
    {
        return [
            'brand'              => trim((string) $request->brand) ?: null,
            'priority'           => $request->priority,
            'online_launch_date' => $request->online_launch_date?->toDateString(),
            'category'           => trim((string) $request->category) ?: null,
        ];
    }

    /**
     * Bring a request into line with an edited sheet row.
     *
     * Three-way, against the snapshot taken when the sheet was last read: where
     * the request still holds what the sheet last said, the sheet's new value is
     * applied. Where somebody has changed it here since, theirs wins and the
     * disagreement is reported — a spreadsheet edit must not quietly undo it.
     *
     * A request with no snapshot yet (everything imported before this existed)
     * gets one recorded and nothing changed, so the first run after this is
     * always safe.
     *
     * @return array{applied: array<int, string>, conflicts: array<int, string>}
     */
    private function applySheetEdits(ProductRequest $request, array $data, bool $commit): array
    {
        $sheet    = $this->sheetValues($data);
        $snapshot = $request->sheet_snapshot;

        // Nothing to compare against yet. The snapshot records what the REQUEST
        // holds, not what the sheet says: taking the sheet's values would declare
        // any difference a local edit and then refuse to ever apply it. Assuming
        // the two were in step means the next sheet change is seen as a change.
        if ($snapshot === null) {
            $values = $this->requestValues($request);

            // Except a category that disagrees: the reused numbers left requests
            // filed under a department that was never theirs, and assuming those
            // were in step would move them the next time the sheet is read.
            if ($sheet['category'] !== null && $sheet['category'] !== $values['category']) {
                unset($values['category']);
            }

            if ($commit) {
                $request->update(['sheet_snapshot' => $values]);
            }

            return ['applied' => [], 'conflicts' => []];
        }

        $applied   = [];
        $conflicts = [];
        $updates   = [];
        $unsettled = [];

        foreach (self::SHEET_OWNED as $field) {
            $now  = $sheet[$field] ?? null;
            $then = $snapshot[$field] ?? null;

            $mine = $field === 'online_launch_date'
                ? $request->online_launch_date?->toDateString()
                : (string) $request->$field;

            // Imported before this field was remembered. A difference now could
            // be the sheet's edit or somebody's correction here, and nothing says
            // which — so it is reported every run until a person settles it, and
            // only then remembered.
            if (!array_key_exists($field, $snapshot)) {
                if ($now === null || $now === $mine) {
                    continue;
                }

                $renamed = self::renamedBySheet($request);

                if (!$renamed && $this->settleCategories !== null
                    && ($this->settleCategories === [] || in_array(strtoupper($request->reference), $this->settleCategories, true))) {
                    $updates[$field] = $now;
                    $applied[]       = "{$field}: \"{$mine}\" → \"{$now}\" (settled from the sheet)";

                    continue;
                }

                $unsettled[] = $field;
                $conflicts[] = "{$request->brand}: the sheet files it under \"{$now}\" but the request is {$field} \"{$mine}\" here — "
                    . ($renamed
                        ? 'it still carries a brand the sheet gave it from another row; run product-requests:repair-reused-numbers first'
                        : 'imported before the sheet\'s value was recorded; if the sheet is right, run product-requests:sync-sheet --settle-categories --commit');

                continue;
            }

            if ($now === null || $now === $then) {
                continue;   // the sheet has not changed this
            }

            if ($mine !== null && $then !== null && $mine !== $then) {
                $conflicts[] = "{$field} is \"{$mine}\" here but the sheet now says \"{$now}\" — left as it is";
                continue;
            }

            $updates[$field] = $now;
            $applied[]       = "{$field}: \"{$then}\" → \"{$now}\"";
        }

        // An unsettled field stays out of the snapshot, so it is asked about again.
        $remember = array_diff_key($sheet, array_flip($unsettled));

        if ($commit && ($updates || $snapshot !== $remember)) {
            $request->update($updates + ['sheet_snapshot' => $remember]);

            // A new category is new people. Only the roles the app filled in move;
            // anybody chosen by hand keeps the work.
            if (isset($updates['category'])) {
                foreach ($this->workflow->restaffFromCategory($request, null, notify: true) as $role => $change) {
                    $applied[] = "{$role}: {$change['from']} → {$change['to']}";
                }
            }

            if ($applied) {
                $this->workflow->log(
                    request:     $request,
                    action:      'sheet_updated',
                    description: 'Updated from the tracking sheet',
                    remarks:     implode('; ', $applied),
                );
            }
        }

        return ['applied' => $applied, 'conflicts' => $conflicts];
    }

    /**
     * How far short of the sheet's own SKU Count the matched rows fall.
     *
     * The master row states the number, so a disagreement is the sheet telling us
     * some of its category rows do not line up — almost always one line carrying a
     * different date from the rest. Without this the request imports quietly short
     * and nobody notices until the SKUs are counted by hand.
     */
    private function countShortfall(array $data, int $matched, array $sheetValues): ?string
    {
        $expected = (int) preg_replace('/[^0-9]/', '', (string) ($data['SKU Count'] ?? ''));

        if ($expected < 1 || $expected === $matched) {
            return null;
        }

        $brand = $this->tabBrandFor($sheetValues, $data['Request Date'] ?? null, (string) ($data['Brand'] ?? ''));
        $rows  = $this->rowsOnDateFor($sheetValues, $data['Request Date'] ?? null, $brand);

        // The master row counts ROWS; a request holds distinct SKUs. Where the
        // difference is entirely repeats, nothing is missing and saying otherwise
        // trains people to ignore the warning.
        $repeats = $rows['rows'] - $rows['distinct'];
        $absent  = $expected - $rows['rows'];

        if ($absent <= 0 && $repeats > 0) {
            return null;
        }

        if ($absent > 0) {
            return "the sheet says {$expected} SKU(s) but the tab only has {$rows['rows']} row(s) for that date"
                . ($repeats > 0 ? " ({$repeats} of them repeating a SKU, so {$matched} distinct)" : '')
                . ' — ' . $absent . ' row(s) the master row counts are not on the tab'
                . $this->brandBreakdown($sheetValues, $brand);
        }

        if ($rows['rows'] > $expected) {
            return "the sheet says {$expected} SKU(s) but the tab has {$rows['rows']} row(s) for that date"
                . " ({$matched} distinct) — the master row's count is behind the tab";
        }

        return null;
    }

    /**
     * Rows on a category tab for one date and brand, and how many distinct SKUs
     * they amount to.
     *
     * The two are not the same number and the gap is the usual explanation for a
     * request looking short: the same Item SKU listed on several rows becomes one
     * SKU on the request, because that is what a SKU is.
     *
     * @return array{rows: int, distinct: int}
     */
    private function rowsOnDateFor(array $sheetValues, mixed $requestDateRaw, string $brand): array
    {
        [$dateCol, $brandCol, $skuCol] = $this->tabColumns($sheetValues);

        if ($dateCol === false || $brandCol === false || $skuCol === false) {
            return ['rows' => 0, 'distinct' => 0];
        }

        $brand      = $this->tabBrandFor($sheetValues, $requestDateRaw, $brand);
        [$target, ] = $this->tabDateFor($sheetValues, $requestDateRaw, $brand);
        $rows       = 0;
        $seen       = [];

        foreach (array_slice($sheetValues, 1) as $row) {
            $sku = trim((string) ($row[$skuCol] ?? ''));

            if ($sku === '' || $this->keyOf((string) ($row[$brandCol] ?? '')) !== $this->keyOf($brand)) {
                continue;
            }

            if ($this->normalizeExcelDate($row[$dateCol] ?? null)?->toDateString() !== $target) {
                continue;
            }

            $rows++;
            $seen[strtoupper($sku)] = true;
        }

        return ['rows' => $rows, 'distinct' => count($seen)];
    }

    /**
     * How many rows the tab holds for a brand, per date.
     *
     * @return string  a readable tail, or '' when there is nothing to add
     */
    private function brandBreakdown(array $sheetValues, string $brand): string
    {
        [$dateCol, $brandCol, $skuCol] = $this->tabColumns($sheetValues);

        if ($dateCol === false || $brandCol === false || $skuCol === false) {
            return '';
        }

        $perDate = [];
        $blank   = 0;

        foreach (array_slice($sheetValues, 1) as $row) {
            if ($this->keyOf((string) ($row[$brandCol] ?? '')) !== $this->keyOf($brand)) {
                continue;
            }

            // A row with no SKU cannot become one, and counting it explains part
            // of the gap on its own.
            if (trim((string) ($row[$skuCol] ?? '')) === '') {
                $blank++;
                continue;
            }

            $on            = $this->normalizeExcelDate($row[$dateCol] ?? null)?->toDateString() ?? 'no date';
            $perDate[$on]  = ($perDate[$on] ?? 0) + 1;
        }

        if (!$perDate && !$blank) {
            return '';
        }

        arsort($perDate);
        $shown = array_slice($perDate, 0, 5, preserve_keys: true);

        $parts = [];

        foreach ($shown as $date => $count) {
            $parts[] = "{$date} ({$count})";
        }

        if (count($perDate) > count($shown)) {
            $parts[] = 'and ' . (count($perDate) - count($shown)) . ' more date(s)';
        }

        return ' — that brand has ' . array_sum($perDate) . ' row(s) with a SKU on the tab'
            . ($blank ? " plus {$blank} with none" : '')
            . ', dated: ' . implode(', ', $parts);
    }

    /**
     * Adds SKUs the sheet has gained since this request was created.
     *
     * Additive only, deliberately. A SKU on the request but not on the sheet may
     * have been added by hand, or had its mapping recorded by the brand manager —
     * removing it would throw that away over a spreadsheet edit. So the sheet can
     * grow a request but never shrink one.
     *
     * @return int how many were added
     */
    /** @var array{driveId: string, itemId: string}|null */
    private ?array $tabItem = null;

    /** @var array<string, array<string, array<int, string>>> */
    private array $tabIndex = [];

    /** @var array<string, string>  tab => why it could not be read */
    public array $unreadableTabs = [];

    /**
     * Every SKU a category's tab lists, by brand, across all dates.
     *
     * The tab is the one record of which SKUs are whose — the master tab's
     * numbers are not to be trusted, and neither is anything built on them.
     * Brands are keyed by letters and digits only (see brandKey()).
     *
     * @return array<string, array<int, string>>|null  null when the category has no tab
     */
    public function tabSkusByBrand(string $category): ?array
    {
        $sheet = collect(config('product_request_sync.department_map', []))
            ->first(fn ($config) => ($config['category'] ?? null) === $category)['sheet'] ?? null;

        if (!$sheet) {
            return null;
        }

        if (!array_key_exists($sheet, $this->tabIndex)) {
            if (!$this->tabItem) {
                $this->drive->asServiceAccount();
                $this->tabItem = $this->drive->resolveShareItem(config('product_request_sync.master_sheet_url'));
            }

            // A tab named in the config but missing from the workbook ("Home")
            // knows nothing, rather than stopping everything that reads tabs.
            try {
                $values = $this->drive->worksheetValues($this->tabItem['driveId'], $this->tabItem['itemId'], $sheet);
            } catch (\Throwable $e) {
                $this->unreadableTabs[$sheet] = $e->getCode() === 404 ? 'no such tab in the workbook' : $e->getMessage();
                $values = [];
            }

            [, $brandCol, $skuCol] = $this->tabColumns($values);
            $index                 = [];

            if ($values && ($skuCol === false || $brandCol === false)) {
                // Only brand and SKU matter here; a missing date does not.
                $missing = array_values(array_filter(
                    $this->missingColumnsOn($values),
                    fn ($column) => !str_starts_with($column, '"Date"'),
                ));

                $this->unreadableTabs[$sheet] = 'no ' . implode(' or ', $missing) . ' header';
            }

            if ($skuCol !== false && $brandCol !== false) {
                foreach (array_slice($values, 1) as $row) {
                    $sku = strtoupper(trim((string) ($row[$skuCol] ?? '')));

                    if ($sku !== '') {
                        $index[self::brandKey((string) ($row[$brandCol] ?? ''))][] = $sku;
                    }
                }
            }

            $this->tabIndex[$sheet] = array_map(fn ($skus) => array_values(array_unique($skus)), $index);
        }

        return $this->tabIndex[$sheet];
    }

    /**
     * Whose each SKU is, across every category tab: SKU => [brand key, ...].
     *
     * A sheet row's SKUs come from its own department's tab, so a neighbour's
     * SKUs can sit in a request filed under a different category entirely.
     *
     * @return array<string, array<int, string>>
     */
    public function tabBrandsBySku(): array
    {
        $owners = [];

        foreach (array_unique(array_column(config('product_request_sync.department_map', []), 'category')) as $category) {
            foreach ($this->tabSkusByBrand($category) ?? [] as $brand => $skus) {
                foreach ($skus as $sku) {
                    $owners[$sku][] = $brand;
                }
            }
        }

        return $owners;
    }

    /** "Bevery Hills Polo Club " and "BEVERY HILLS POLO CLUB" are one key. */
    public static function brandKey(string $brand): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($brand));
    }

    /** "Armani" and "ARMANI BEAUTY" are one brand corrected; "Azzaro" and "RYA COLLECTION" are not. */
    public static function sameBrand(string $a, string $b): bool
    {
        $a = self::brandKey($a);
        $b = self::brandKey($b);

        return $a === $b || ($a !== '' && $b !== '' && (str_contains($a, $b) || str_contains($b, $a)));
    }

    /**
     * The master rows as the products they describe.
     *
     * A product is a brand on a date for a website. The category tabs carry no
     * Request No, so two master rows for TRIUMPH on 13 Oct cannot be told apart
     * there — each one matched all 4,651 SKUs of all three and became a request
     * of its own holding every one of them. Rows like that are one request here,
     * with the counts added up so the shortfall check still has a number.
     *
     * A row that repeats the number or the SKU Count of one already in the group
     * is the same row typed in twice and counts once.
     *
     * @return array<int, array{data: array<string, mixed>, numbers: array<int, int>}>
     */
    private function entries(array $header, array $rows, array &$result): array
    {
        $shared    = $this->sharedNumbers($header, $rows);
        $statusKey = collect($header)->first(fn ($h) => preg_replace('/[^a-z]/', '', strtolower((string) $h)) === 'ecomstatus');
        $groups    = [];

        foreach ($rows as $index => $row) {
            $data = array_combine($header, array_pad($row, count($header), null));

            $requestNo = (int) ($data['Request No'] ?? 0);
            if (!$requestNo) {
                continue;
            }

            // Two products under one number cannot both be the request it names.
            // Read in turn, each one renamed it — four brands in a single run.
            if (isset($shared[$requestNo])) {
                $why = 'the sheet has it on ' . count($shared[$requestNo]) . ' rows, for ' . implode(', ', $shared[$requestNo])
                    . ' — give each row a Request No of its own.';

                $result['conflicts']++;
                $result['log'][] = "Skipped Request No {$requestNo} ({$data['Brand']}): {$why}";
                $this->leftOut($result, [$requestNo], null, $data, $why);
                continue;
            }

            // Listed By / Listed Date mean e-commerce already handled this row by
            // hand, before the automation existed — there is no work left in it.
            //
            // Unless the sheet calls it Completed. Then it is a product that went
            // live and has no record here at all, which is the one thing worth
            // importing: it comes in published rather than as work to do.
            if (filled($data['Listed By'] ?? null) || filled($data['Listed Date'] ?? null)) {
                if (!$this->sheetSaysPublished($data)) {
                    $result['already_listed']++;
                    continue;
                }
            }

            $brand = self::brandKey((string) ($data['Brand'] ?? ''));
            $date  = $this->normalizeExcelDate($data['Request Date'] ?? null)?->toDateString();
            $key   = $brand !== '' && $date
                ? implode('|', [
                    $brand,
                    $date,
                    preg_replace('/[^a-z]/', '', strtolower((string) ($data['Department'] ?? ''))),
                    strtoupper(preg_replace('/\s+/', '', (string) ($data['Website'] ?? ''))),
                ])
                : "row {$index}";

            $count = (int) preg_replace('/[^0-9]/', '', (string) ($data['SKU Count'] ?? ''));
            $body  = json_encode(array_map(fn ($v) => trim((string) $v), array_diff_key($data, ['Request No' => true])));

            if (!isset($groups[$key])) {
                $groups[$key] = ['data' => $data, 'numbers' => [$requestNo], 'counts' => [$count], 'bodies' => [$body], 'rows' => 1];
                continue;
            }

            $group = &$groups[$key];
            $group['rows']++;

            // Two batches of one brand on one day are possible; two rows equal in
            // every cell but the number are the same row typed in twice.
            $copy = in_array($requestNo, $group['numbers'], true) || in_array($body, $group['bodies'], true);
            $group['bodies'][] = $body;

            if (!in_array($requestNo, $group['numbers'], true)) {
                $group['numbers'][] = $requestNo;
            }

            if (!$copy) {
                $group['counts'][] = $count;
            }

            // Completed only when every row of it is: one batch still open means
            // the request still has work in it.
            if ($statusKey && !$this->sheetSaysPublished($data)) {
                $group['data'][$statusKey] = $data[$statusKey];
            }

            unset($group);
        }

        $entries = [];

        foreach ($groups as $group) {
            $data = $group['data'];

            if ($group['rows'] > 1) {
                $data['SKU Count'] = (string) array_sum($group['counts']);

                $date = $this->normalizeExcelDate($data['Request Date'] ?? null)?->toDateString();
                $result['log'][] = 'Request No ' . implode(', ', array_map(fn ($n) => "#{$n}", $group['numbers']))
                    . " ({$data['Brand']}, {$date}, {$data['Website']}): one brand on one date, imported as one request"
                    . (count($group['counts']) < $group['rows'] ? ' — some of these rows look typed in twice' : '')
                    . '. The category tab cannot tell their SKUs apart.';
            }

            $entries[] = ['data' => $data, 'numbers' => $group['numbers']];
        }

        return $entries;
    }

    /**
     * What a sheet row is, independent of its Request No: website, brand, date
     * and category. Null when the row does not say enough to know.
     */
    private function entryFingerprint(Store $store, array $data, array $deptConfig): ?string
    {
        return $this->fingerprint(
            $store->id,
            (string) ($data['Brand'] ?? ''),
            $this->normalizeExcelDate($data['Request Date'] ?? null)?->toDateString(),
            (string) $deptConfig['category'],
        );
    }

    /** The same, read off a request. */
    public static function fingerprintOf(ProductRequest $request): ?string
    {
        return self::fingerprint(
            (int) $request->store_id,
            (string) $request->brand,
            $request->sheet_request_date?->toDateString(),
            (string) $request->category,
        );
    }

    private static function fingerprint(int $storeId, string $brand, ?string $date, string $category): ?string
    {
        $brand = self::brandKey($brand);

        return $brand === '' || !$date ? null : implode('|', [$storeId, $brand, $date, strtolower(trim($category))]);
    }

    /** @return array<string, true> the fingerprint of every product on the sheet right now */
    private function sheetFingerprints(array $entries): array
    {
        $onSheet = [];

        foreach ($entries as ['data' => $data]) {
            $deptConfig = $this->departmentConfigForRow($data);

            if (!$deptConfig) {
                continue;
            }

            foreach ($this->splitWebsiteTokens((string) ($data['Website'] ?? '')) as $token) {
                if (($store = $this->storeForToken($token)) && ($fp = $this->entryFingerprint($store, $data, $deptConfig))) {
                    $onSheet[$fp] = true;
                }
            }
        }

        return $onSheet;
    }

    /**
     * The ledger row of the request a sheet row already became, or null when it
     * is new.
     *
     * The Request No alone cannot answer this: rows get renumbered (TRIUMPH was
     * #436 one week and #269 the next, and came in twice) and numbers get copied
     * onto new rows. So a number is believed only while the request it names is
     * still this product — or is no longer anywhere on the sheet, which is a
     * corrected brand or date rather than a different product. Failing that, the
     * product is looked for by what it is.
     */
    private function ledgerFor(array $numbers, string $token, ?string $fingerprint, array $onSheet, bool $commit): ?ProductRequestSheetSync
    {
        $rows = ProductRequestSheetSync::whereIn('request_no', $numbers)
            ->where('website_token', $token)
            ->where('status', 'created')
            ->with('productRequest')
            ->orderBy('product_request_id')
            ->get();

        foreach ($rows->filter(fn ($row) => $row->productRequest) as $row) {
            $theirs = self::fingerprintOf($row->productRequest);

            if ($fingerprint === null || $theirs === null || $theirs === $fingerprint || !isset($onSheet[$theirs])) {
                return $row;
            }
        }

        if ($fingerprint && ($request = $this->requestWithFingerprint($fingerprint))) {
            $free = $this->freeNumber($numbers, $token);

            if ($free !== null && $commit) {
                $this->record($free, $token, $request->store_id, $request->id, 'created', 'Matched by brand and date — the row was renumbered');

                return ProductRequestSheetSync::where('request_no', $free)->where('website_token', $token)->first();
            }

            $row = new ProductRequestSheetSync([
                'request_no'         => $free ?? $numbers[0],
                'website_token'      => $token,
                'store_id'           => $request->store_id,
                'product_request_id' => $request->id,
                'status'             => 'created',
            ]);

            return $row->setRelation('productRequest', $request);
        }

        // A request deleted on purpose leaves its ledger row behind, and that row
        // is what keeps the sync from bringing it back.
        return $rows->first(fn ($row) => !$row->productRequest);
    }

    /** The first of these numbers not already naming a request, or null. */
    private function freeNumber(array $numbers, string $token): ?int
    {
        $taken = ProductRequestSheetSync::whereIn('request_no', $numbers)
            ->where('website_token', $token)
            ->where('status', 'created')
            ->pluck('request_no')
            ->all();

        foreach ($numbers as $number) {
            if (!in_array($number, $taken)) {
                return $number;
            }
        }

        return null;
    }

    /** The request already here for this product, preferring one still open. */
    private function requestWithFingerprint(string $fingerprint): ?ProductRequest
    {
        [$storeId, , $date, $category] = explode('|', $fingerprint, 4);

        return ProductRequest::where('store_id', $storeId)
            ->whereDate('sheet_request_date', $date)
            ->get()
            ->filter(fn ($request) => self::fingerprintOf($request) === $fingerprint)
            ->sortBy(fn ($request) => [$request->status === ProductRequest::CANCELLED ? 1 : 0, $request->id])
            ->first();
    }

    /**
     * Request Nos the sheet gives to more than one brand: number => the brands.
     *
     * The same brand twice is a row typed in twice, and reads the same either way.
     *
     * @return array<int, array<int, string>>
     */
    private function sharedNumbers(array $header, array $rows): array
    {
        $brands = [];

        foreach ($rows as $row) {
            $data = array_combine($header, array_pad($row, count($header), null));
            $no   = (int) ($data['Request No'] ?? 0);

            if ($no && ($brand = User::normalizeBrand($data['Brand'] ?? null))) {
                $brands[$no][$brand] = trim((string) $data['Brand']);
            }
        }

        return array_map('array_values', array_filter($brands, fn ($b) => count($b) > 1));
    }

    /**
     * Why this row is not the one the request was imported from, or null.
     *
     * A brand on the sheet may be corrected — that is an edit, and its SKUs are
     * still the ones the request has. A different brand whose SKUs share nothing
     * with the request is a different product that has inherited the number.
     */
    private function reusedNumber(?ProductRequest $request, array $data, ?array $deptConfig, array $item, array &$sheetCache): ?string
    {
        if (!$request) {
            return null;
        }

        $was = User::normalizeBrand($request->sheet_snapshot['brand'] ?? $request->brand);
        $now = User::normalizeBrand($data['Brand'] ?? null);

        if ($was === null || $now === null || $was === $now) {
            return null;
        }

        $why = "the sheet now has \"{$data['Brand']}\" under this number, but the request was imported for \"{$request->brand}\""
            . ' — left alone. Give that row a Request No of its own.';

        if (!$deptConfig) {
            return $why;
        }

        $values = $this->tab($item, $deptConfig['sheet'], $sheetCache);

        $onRow = $values === null ? [] : array_map(fn ($sku) => strtoupper(trim($sku)),
            $this->matchSkus($values, $data['Request Date'] ?? null, (string) $data['Brand']));

        // Nothing on the tab to compare. Only a respelling of the same name is a
        // correction then: reading "no evidence" as one renamed twenty-one
        // repaired requests straight back, BIKKEMBERG to BYE BRA among them.
        if (!$onRow) {
            return self::sameBrand($was, $now) ? null : $why;
        }

        $have = $request->skus()->pluck('sku')->map(fn ($sku) => strtoupper(trim($sku)))->all();

        return array_intersect($onRow, $have) ? null : $why;
    }

    private function addNewSkus(ProductRequest $request, array $sheetSkus, bool $commit): int
    {
        if (empty($sheetSkus)) {
            return 0;
        }

        $have = $request->skus()->pluck('sku')
            ->map(fn ($sku) => strtoupper(trim($sku)))
            ->all();

        $new = array_values(array_filter(
            $sheetSkus,
            fn ($sku) => !in_array(strtoupper(trim($sku)), $have, true),
        ));

        if (empty($new) || !$commit) {
            return count($new);
        }

        foreach (array_chunk($new, 500) as $chunk) {
            ProductRequestSku::insert(array_map(fn ($sku) => [
                'product_request_id' => $request->id,
                'sku'                => $sku,
                'mapping_status'     => ProductRequest::MAP_PENDING,
                'in_shopify'         => false,
                'created_at'         => now(),
                'updated_at'         => now(),
            ], $chunk));
        }

        $this->mapping->rollUp($request);

        $this->workflow->log(
            request:     $request,
            action:      'skus_added',
            description: count($new) . ' SKU(s) added from the tracking sheet',
            remarks:     'Now ' . $request->fresh()->total_skus . ' in total',
        );

        // The new ones have never been looked for in Shopify, and the stage this
        // request sits at depends on whether they are there.
        ValidateProductRequestSkusJob::dispatch($request->id, null)->onQueue(Queues::PRODUCT_REQUESTS);

        return count($new);
    }

    /**
     * Brings an already-synced request up to date with what the sync knows how to
     * do now: the two sheet-origin columns, and the category staffing that the
     * first version of this importer never applied.
     *
     * Only ever fills what is empty — a column edited in the app, or a role given
     * to someone by hand, is the team's and is left alone.
     *
     * @return array<int, string> what was fixed, empty when there was nothing to do
     */
    private function backfillExisting(ProductRequestSheetSync $existing, array $data, bool $commit): array
    {
        $productRequest = $existing->productRequest;

        if (!$productRequest) {
            return [];
        }

        $fixed   = [];
        $updates = [];

        if (!$productRequest->sheet_request_no) {
            $updates['sheet_request_no'] = $existing->request_no;
            $fixed[] = 'request no';
        }

        $requestedBy = trim((string) ($data['Requested By'] ?? ''));
        if (!filled($productRequest->sheet_requested_by) && $requestedBy !== '') {
            $updates['sheet_requested_by'] = $requestedBy;
            $fixed[] = 'requested by';
        }

        // A mirror of the sheet rather than something anybody edits here, so it
        // follows the sheet whenever it changes — which is exactly what happens
        // when a wrong Request Date is corrected.
        $onSheet = $this->normalizeExcelDate($data['Request Date'] ?? null)?->toDateString();

        if ($onSheet && $productRequest->sheet_request_date?->toDateString() !== $onSheet) {
            $updates['sheet_request_date'] = $onSheet;
            $fixed[] = 'request date';
        }

        // The sheet is where e-commerce records that a request is done, so a row
        // marked Completed after the request was imported has to reach it. Only
        // forwards: a request already published has nothing to change, and one
        // that was cancelled here is a decision the sheet does not overrule.
        if ($this->sheetSaysPublished($data) && !$productRequest->isClosed()) {
            if ($commit) {
                $this->workflow->transition(
                    request: $productRequest,
                    to:      ProductRequest::PUBLISHED,
                    remarks: 'The tracking sheet marks this Completed',
                    force:   true,
                    notify:  false,
                );
            }

            $fixed[] = 'published (Completed on the sheet)';
        }

        // And the way back. A Completed typed by mistake is taken back on the
        // sheet, and until this existed the request stayed published for good —
        // publishing closes it, so allowedTransitions() offers nothing and there
        // was no way to correct it short of editing the database.
        //
        // Only a publish the sheet itself caused is reversed. Somebody who
        // published here did the work, and an empty cell is not an instruction
        // to undo it.
        // The cleared cell is necessary but not sufficient. Most requests the
        // sheet published really are live — a dry run over the real sheet found
        // two of three candidates with every SKU in Shopify — so the catalogue
        // has the last word: nothing live, or nothing changes.
        if (!$this->sheetSaysPublished($data)
            && $productRequest->status === ProductRequest::PUBLISHED
            && $productRequest->publishedFromSheet()
            && $productRequest->nothingLiveInShopify()) {

            if ($commit) {
                $this->workflow->transition(
                    request: $productRequest,
                    to:      ProductRequest::SKU_VERIFIED,
                    remarks: 'The tracking sheet no longer marks this Completed',
                    force:   true,
                    notify:  false,
                );

                // transition() stamps milestones but never clears them, and a
                // request that is no longer published must not keep the date it
                // supposedly went live — the dashboards count on it.
                $productRequest->update(['published_at' => null, 'completed_at' => null]);
            }

            $fixed[] = 'reopened (Completed cleared on the sheet)';
        }

        // staffFromCategory already skips any role that has someone on it, so an
        // untouched request gets staffed and a half-staffed one keeps its people.
        $unstaffed = $productRequest->currentAssignments()->count() === 0;

        if ($updates && $commit) {
            $productRequest->update($updates);
        }

        if ($unstaffed) {
            // A dry run reports staffing only where there is actually someone to
            // staff it with, so "would backfill (assignments)" never promises a
            // move that --commit cannot make.
            $staffed = $commit
                ? $this->workflow->staffFromCategory($productRequest, null, notify: false)
                : array_filter([$productRequest->categoryOwner()]);

            if ($staffed) {
                $fixed[] = 'assignments';
            }
        }

        return $fixed;
    }

    private function record(?int $requestNo, string $token, ?int $storeId, ?int $productRequestId, string $status, ?string $note): void
    {
        // Every number on the row already names another request; there is no
        // row of the ledger this one can be written to.
        if ($requestNo === null) {
            return;
        }

        ProductRequestSheetSync::updateOrCreate(
            ['request_no' => $requestNo, 'website_token' => $token],
            ['store_id' => $storeId, 'product_request_id' => $productRequestId, 'status' => $status, 'note' => $note],
        );
    }
}
