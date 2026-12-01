<?php

namespace App\Console\Commands;

use App\Models\PhotoUpload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Connect Photoshoot Upload to its bucket, from the server's shell.
 *
 * Asks for the bucket's details, writes them into .env, then proves the
 * connection end to end: a test file written and deleted, a listing (the
 * upload check needs it), and the CORS rule browsers need before they may PUT
 * photos straight into the bucket.
 *
 * The secret is asked for hidden, so it never appears on screen or in shell
 * history. Run it again to swap in a new key; press Enter on any question to
 * keep what is there.
 *
 *   php artisan photoshoot:setup            ask, write .env, check
 *   php artisan photoshoot:setup --check    only check what is configured
 */
class PhotoshootSetup extends Command
{
    protected $signature = 'photoshoot:setup
        {--check : Only test the bucket that is already configured}
        {--no-check : Write .env without testing the bucket}
        {--key= : Access key ID}
        {--bucket= : Bucket name}
        {--endpoint= : S3 endpoint URL (for Cloudflare R2: https://<account id>.r2.cloudflarestorage.com)}
        {--region= : Region (Cloudflare R2 uses "auto")}
        {--path-style= : true or false (true for Cloudflare R2)}
        {--origin= : Site address allowed to upload (defaults to APP_URL)}';

    protected $description = 'Connect Photoshoot Upload to its S3 / Cloudflare R2 bucket and set the CORS rule';

    private const ENV = [
        'key'        => 'PHOTOSHOOT_S3_KEY',
        'secret'     => 'PHOTOSHOOT_S3_SECRET',
        'bucket'     => 'PHOTOSHOOT_S3_BUCKET',
        'endpoint'   => 'PHOTOSHOOT_S3_ENDPOINT',
        'region'     => 'PHOTOSHOOT_S3_REGION',
        'path_style' => 'PHOTOSHOOT_S3_PATH_STYLE',
    ];

    public function handle(): int
    {
        if (!$this->option('check')) {
            $values = $this->askForValues();

            if ($values === null) {
                return self::FAILURE;
            }

            $this->writeEnv($values);
            $this->info('Saved to .env.');

            $this->call('config:clear');
            $this->useNow($values);
        }

        if ($this->option('no-check')) {
            return self::SUCCESS;
        }

        return $this->checkBucket() ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string, string>|null */
    private function askForValues(): ?array
    {
        $current = config('filesystems.disks.' . PhotoUpload::DISK);

        $key = $this->option('key') ?? $this->ask('Access key ID', $current['key'] ?: null);

        // Hidden. Enter keeps the secret already in .env.
        $secret = $this->secret('Secret access key' . ($current['secret'] ? ' (press Enter to keep the current one)' : ''))
            ?: $current['secret'];

        $bucket   = $this->option('bucket')   ?? $this->ask('Bucket name', $current['bucket'] ?: null);
        $endpoint = $this->option('endpoint') ?? $this->ask('Endpoint URL (https://…)', $current['endpoint'] ?: null);

        $isR2   = str_contains((string) $endpoint, 'r2.cloudflarestorage.com');
        $region = $this->option('region') ?? $this->ask('Region', $isR2 ? 'auto' : ($current['region'] ?: 'us-east-1'));

        $pathStyle = $this->option('path-style') !== null
            ? filter_var($this->option('path-style'), FILTER_VALIDATE_BOOL)
            : ($isR2 || (bool) $current['use_path_style_endpoint']);

        $values = [
            'key'        => $this->clean($key),
            'secret'     => $this->clean($secret),
            'bucket'     => $this->clean($bucket),
            'endpoint'   => rtrim($this->clean($endpoint), '/'),
            'region'     => $this->clean($region),
            'path_style' => $pathStyle ? 'true' : 'false',
        ];

        foreach ($values as $name => $value) {
            if ($value === '') {
                $this->error("No {$name} given — nothing was saved.");

                return null;
            }
        }

        if (!str_starts_with($values['endpoint'], 'https://')) {
            $this->error('The endpoint must start with https:// — nothing was saved.');

            return null;
        }

        // R2 keys are plain hex. A paste into a hidden prompt can bring along a
        // space, a quote or an invisible character nobody can see to remove,
        // so for R2 everything that is not hex is dropped before measuring.
        if ($isR2) {
            $values['key']    = preg_replace('/[^0-9a-f]/i', '', $values['key']);
            $values['secret'] = preg_replace('/[^0-9a-f]/i', '', $values['secret']);
        }

        // The secret is typed blind, so say what arrived: a paste that went in
        // twice is otherwise only discovered as "Access Denied" from the bucket.
        $this->line('Secret received: ' . strlen($values['secret']) . ' characters.');

        // Cloudflare R2 keys have fixed lengths, so a wrong one can be caught here.
        if ($isR2 && (strlen($values['key']) !== 32 || strlen($values['secret']) !== 64)) {
            $this->error('A Cloudflare R2 access key is 32 characters and its secret 64 — got '
                . strlen($values['key']) . ' and ' . strlen($values['secret'])
                . '. Paste each once, without quotes. Nothing was saved.');

            return null;
        }

        return $values;
    }

    /** Trimmed, and without the quotes a value copied out of an .env file carries. */
    private function clean(mixed $value): string
    {
        return trim(trim((string) $value), "\"' ");
    }

    /** Replace each line if it is there, add it at the end if not. Everything else in .env is left alone. */
    private function writeEnv(array $values): void
    {
        $path = app()->environmentFilePath();
        $env  = is_file($path) ? (string) file_get_contents($path) : '';

        $added = [];
        foreach (self::ENV as $name => $var) {
            $line = $var . '=' . $values[$name];
            $pattern = '/^' . preg_quote($var, '/') . '=.*$/m';

            if (preg_match($pattern, $env)) {
                $env = preg_replace_callback($pattern, fn () => $line, $env);
            } else {
                $added[] = $line;
            }
        }

        if ($added) {
            $env = rtrim($env, "\n") . "\n\n# Photoshoot Upload bucket\n" . implode("\n", $added) . "\n";
        }

        file_put_contents($path, $env);
    }

    /** The values just written, for the check that follows in this same run. */
    private function useNow(array $values): void
    {
        config(['filesystems.disks.' . PhotoUpload::DISK => array_merge(config('filesystems.disks.' . PhotoUpload::DISK), [
            'key'                     => $values['key'],
            'secret'                  => $values['secret'],
            'bucket'                  => $values['bucket'],
            'endpoint'                => $values['endpoint'],
            'region'                  => $values['region'],
            'use_path_style_endpoint' => $values['path_style'] === 'true',
        ])]);

        Storage::forgetDisk(PhotoUpload::DISK);
    }

    private function checkBucket(): bool
    {
        $config = config('filesystems.disks.' . PhotoUpload::DISK);
        $origin = rtrim((string) ($this->option('origin') ?: config('app.url')), '/');

        $this->newLine();
        $this->line("Bucket <info>{$config['bucket']}</info> at <info>{$config['endpoint']}</info>, uploads allowed from <info>{$origin}</info>");

        if (!$config['bucket'] || !$config['key'] || !$config['secret']) {
            $this->error('The PHOTOSHOOT_S3_* settings are not filled in. Run: php artisan photoshoot:setup');

            return false;
        }

        if (!str_starts_with($origin, 'https://')) {
            $this->warn("The site address ({$origin}) is not https — set APP_URL in .env to the real site, or pass --origin=https://…");
        }

        $disk = Storage::disk(PhotoUpload::DISK);
        $test = PhotoUpload::ROOT . '/_connection-test.txt';

        try {
            $disk->put($test, 'ok');
            $this->info('✓ Write');
            iterator_to_array($disk->listContents(PhotoUpload::ROOT, false));
            $this->info('✓ List');
            $disk->delete($test);
            $this->info('✓ Delete');
        } catch (\Throwable $e) {
            $this->error('✗ Could not use the bucket: ' . $e->getMessage());
            $this->line('Check the key, secret, bucket name and endpoint, and that the key can read and write this bucket.');

            return false;
        }

        $rule = [
            'AllowedOrigins' => [$origin],
            'AllowedMethods' => ['PUT', 'GET', 'HEAD'],
            'AllowedHeaders' => ['content-type'],
            'MaxAgeSeconds'  => 3000,
        ];

        // Try to set the rule. A key that may touch files but not bucket
        // settings (a Cloudflare R2 "Object Read & Write" token) is refused
        // here, and that is fine if someone has set the rule by hand.
        try {
            $disk->getClient()->putBucketCors(['Bucket' => $config['bucket'], 'CORSConfiguration' => ['CORSRules' => [$rule]]]);
            $this->line('CORS rule written with this key.');
        } catch (\Throwable) {
            $this->line('This key cannot change bucket settings (normal for an Object Read & Write key) — checking for a rule set by hand.');
        }

        // Whoever set it, ask the bucket what a browser on the site would ask
        // before uploading. This is the answer that decides whether uploads work.
        if ($this->browserMayUpload($disk, $test, $origin)) {
            $this->info("✓ CORS — browsers on {$origin} may upload");

            return true;
        }

        $this->error("✗ CORS — the bucket refuses uploads from {$origin}. Browser uploads will fail until this is fixed.");
        $this->line('Set it in Cloudflare: R2 → ' . $config['bucket'] . ' → Settings → CORS Policy — with:');
        $this->line(json_encode([$rule], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return false;
    }

    /** The browser's preflight: may this site PUT a photo with a Content-Type? */
    private function browserMayUpload($disk, string $path, string $origin): bool
    {
        try {
            // The signed link's address, so the check hits the same host and
            // path style the browser will.
            $url = strtok($disk->temporaryUploadUrl($path, now()->addMinutes(5))['url'], '?');

            $response = Http::timeout(20)->withHeaders([
                'Origin'                         => $origin,
                'Access-Control-Request-Method'  => 'PUT',
                'Access-Control-Request-Headers' => 'content-type',
            ])->send('OPTIONS', $url);

            $allowed = $response->header('Access-Control-Allow-Origin');

            return $response->successful() && ($allowed === $origin || $allowed === '*');
        } catch (\Throwable $e) {
            $this->line('Could not run the browser check: ' . strtok($e->getMessage(), "\n"));

            return false;
        }
    }
}
