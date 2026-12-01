<?php

namespace Tests\Feature;

use App\Models\PhotoUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** `php artisan photoshoot:setup` — the bucket keys go into .env without hand-editing it. */
class PhotoshootSetupCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/photoshoot-setup-' . uniqid();
        mkdir($this->dir);
        file_put_contents("{$this->dir}/.env", "APP_NAME=Studio\nPHOTOSHOOT_S3_KEY=old-key\nAPP_URL=https://studio.test\n");
        $this->app->useEnvironmentPath($this->dir);
    }

    protected function tearDown(): void
    {
        @unlink("{$this->dir}/.env");
        @rmdir($this->dir);

        parent::tearDown();
    }

    public function test_it_writes_the_bucket_settings_into_env_and_keeps_everything_else(): void
    {
        $this->artisan('photoshoot:setup', [
            '--no-check' => true,
            '--key'      => '"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"',          // quotes, as copied from an .env file
            '--bucket'   => 'aistudio',
            '--endpoint' => 'https://abc123.r2.cloudflarestorage.com/',
        ])
            ->expectsQuestion('Secret access key', '"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb" ' . "\u{200B}")
            ->expectsQuestion('Region', 'auto')
            ->expectsOutput('Secret received: 64 characters.')
            ->expectsOutput('Saved to .env.')
            ->assertSuccessful();

        $env = file_get_contents("{$this->dir}/.env");

        $this->assertStringContainsString("APP_NAME=Studio\nPHOTOSHOOT_S3_KEY=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\nAPP_URL=https://studio.test\n", $env);
        $this->assertSame(1, substr_count($env, 'PHOTOSHOOT_S3_KEY='));
        $this->assertStringContainsString("PHOTOSHOOT_S3_SECRET=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\n", $env);
        $this->assertStringContainsString('PHOTOSHOOT_S3_BUCKET=aistudio', $env);
        $this->assertStringContainsString('PHOTOSHOOT_S3_ENDPOINT=https://abc123.r2.cloudflarestorage.com' . "\n", $env);
        $this->assertStringContainsString('PHOTOSHOOT_S3_REGION=auto', $env);
        $this->assertStringContainsString('PHOTOSHOOT_S3_PATH_STYLE=true', $env);   // an R2 endpoint
    }

    public function test_it_refuses_an_endpoint_that_is_not_https_and_saves_nothing(): void
    {
        $this->artisan('photoshoot:setup', [
            '--no-check' => true, '--key' => 'k', '--bucket' => 'b', '--endpoint' => 'abc.r2.cloudflarestorage.com', '--region' => 'auto',
        ])
            ->expectsQuestion('Secret access key', 's')
            ->assertFailed();

        $this->assertStringNotContainsString('PHOTOSHOOT_S3_SECRET', file_get_contents("{$this->dir}/.env"));
    }

    public function test_a_secret_pasted_twice_is_caught_before_it_reaches_env(): void
    {
        $this->artisan('photoshoot:setup', [
            '--no-check' => true, '--key' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', '--bucket' => 'aistudio',
            '--endpoint' => 'https://abc123.r2.cloudflarestorage.com', '--region' => 'auto',
        ])
            ->expectsQuestion('Secret access key', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb')
            ->expectsOutput('Secret received: 128 characters.')
            ->expectsOutputToContain('got 32 and 128')
            ->assertFailed();

        $this->assertStringNotContainsString('PHOTOSHOOT_S3_SECRET', file_get_contents("{$this->dir}/.env"));
    }

    private function configuredFakeBucket(): void
    {
        config([
            'filesystems.disks.photoshoots.key'    => 'k',
            'filesystems.disks.photoshoots.secret' => 's',
            'filesystems.disks.photoshoots.bucket' => 'aistudio',
            'app.url'                              => 'https://studio.test',
        ]);

        // A local disk: no S3 client, so the rule cannot be written with this
        // "key" — the same position as an Object Read & Write R2 token.
        Storage::fake(PhotoUpload::DISK)->buildTemporaryUploadUrlsUsing(
            fn ($path) => ['url' => "https://bucket.test/aistudio/{$path}?X-Amz-Signature=x", 'headers' => []],
        );
    }

    public function test_check_fails_and_gives_the_rule_when_the_bucket_refuses_the_site(): void
    {
        $this->configuredFakeBucket();
        Http::fake(['bucket.test/*' => Http::response('', 403)]);

        $this->artisan('photoshoot:setup', ['--check' => true])
            ->expectsOutput('✓ Write')
            ->expectsOutput('✓ List')
            ->expectsOutput('✓ Delete')
            ->expectsOutputToContain('✗ CORS')
            ->expectsOutputToContain('Settings → CORS Policy')
            ->expectsOutputToContain('"https://studio.test"')
            ->assertFailed();

        Storage::disk(PhotoUpload::DISK)->assertMissing('photoshoots/_connection-test.txt');

        // Asked the way a browser asks, at the signed link's address without its signature.
        Http::assertSent(fn ($r) => $r->method() === 'OPTIONS'
            && $r->url() === 'https://bucket.test/aistudio/photoshoots/_connection-test.txt'
            && $r->header('Origin') === ['https://studio.test']
            && $r->header('Access-Control-Request-Method') === ['PUT']);
    }

    public function test_check_passes_when_a_rule_set_by_hand_lets_the_site_upload(): void
    {
        $this->configuredFakeBucket();
        Http::fake(['bucket.test/*' => Http::response('', 200, ['Access-Control-Allow-Origin' => 'https://studio.test'])]);

        $this->artisan('photoshoot:setup', ['--check' => true])
            ->expectsOutputToContain('checking for a rule set by hand')
            ->expectsOutput('✓ CORS — browsers on https://studio.test may upload')
            ->assertSuccessful();
    }

    public function test_check_fails_when_nothing_is_configured(): void
    {
        config(['filesystems.disks.photoshoots.bucket' => null, 'filesystems.disks.photoshoots.key' => null]);

        $this->artisan('photoshoot:setup', ['--check' => true])->assertFailed();
    }
}
