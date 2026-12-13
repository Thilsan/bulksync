<?php

namespace Tests\Feature;

use App\Services\GeminiService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Google retires models for newer keys: gemini-2.5-flash answers 404 "no longer
 * available to new users", and every Gemini feature in the app went quiet.
 * The service moves to a fallback the first time it hears that.
 */
class GeminiRetiredModelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gemini.api_key'        => 'k',
            'services.gemini.rpm'            => 6000,
            'services.gemini.model'          => 'gemini-2.5-flash',
            'services.gemini.fallback_model' => 'gemini-3.5-flash',
        ]);

        $this->resetModel();
    }

    protected function tearDown(): void
    {
        $this->resetModel();
        parent::tearDown();
    }

    private function resetModel(): void
    {
        $p = new \ReflectionProperty(GeminiService::class, 'model');
        $p->setValue(null, null);
    }

    public function test_a_retired_model_switches_to_the_fallback_and_the_call_succeeds(): void
    {
        $urls = [];

        Http::fake(function (Request $request) use (&$urls) {
            $urls[] = $request->url();

            return str_contains($request->url(), 'gemini-2.5-flash')
                ? Http::response(['error' => ['message' => 'This model models/gemini-2.5-flash is no longer available to new users.']], 404)
                : Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"same_garment": true}']]]]]]);
        });

        $this->assertTrue(app(GeminiService::class)->confirmSameGarment($this->png(), $this->png()));

        $this->assertCount(2, $urls);
        $this->assertStringContainsString('gemini-2.5-flash:', $urls[0]);
        $this->assertStringContainsString('gemini-3.5-flash:', $urls[1]);
    }

    public function test_later_calls_go_straight_to_the_fallback(): void
    {
        $urls = [];

        Http::fake(function (Request $request) use (&$urls) {
            $urls[] = $request->url();

            return str_contains($request->url(), 'gemini-2.5-flash')
                ? Http::response(['error' => ['message' => 'no longer available to new users']], 404)
                : Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"same_garment": true}']]]]]]);
        });

        app(GeminiService::class)->confirmSameGarment($this->png(), $this->png());
        $urls = [];
        app(GeminiService::class)->confirmSameGarment($this->png(), $this->png());

        $this->assertCount(1, $urls);
        $this->assertStringContainsString('gemini-3.5-flash:', $urls[0]);
    }

    public function test_an_ordinary_404_is_not_mistaken_for_a_retired_model(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Not found']], 404)]);

        $this->assertNull(app(GeminiService::class)->confirmSameGarment($this->png(), $this->png()));

        Http::assertSentCount(2); // the one normal retry, and no model switch
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(20, 20);
        ob_start();
        imagepng($im);

        return ob_get_clean();
    }
}
