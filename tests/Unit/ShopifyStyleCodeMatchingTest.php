<?php

namespace Tests\Unit;

use App\Services\ShopifyService;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

/** A folder named "ttys b", "ttysb", "ttyb_b" or "tty-b" must find the same product however the title punctuates it. */
class ShopifyStyleCodeMatchingTest extends TestCase
{
    private function invoke(string $method, ...$args)
    {
        $rc = new ReflectionClass(ShopifyService::class);
        $m  = $rc->getMethod($method);
        $m->setAccessible(true);

        return $m->invoke($rc->newInstanceWithoutConstructor(), ...$args);
    }

    public static function pairs(): array
    {
        return [
            'space in folder, dash in title' => ['TTYS-B Tee Black', 'ttys b', true],
            'no separator, dash in title'    => ['TTYS-B Tee Black', 'ttysb', true],
            'no separator, space in title'   => ['TTYS B Tee Black', 'ttysb', true],
            'underscore'                     => ['TTYB/B Tee', 'ttyb_b', true],
            'dash, joined title'             => ['TTYB-B Tee', 'tty-b', false],
            'dash, split title'              => ['TTY B Tee', 'tty-b', true],
            'set title, later token'         => ['AB1 TTYS-B Set Blue', 'ttys b', true],
            'different code'                 => ['TTYX-B Tee', 'ttysb', false],
            'partial token is not a match'   => ['TTYSBX Tee', 'ttysb', false],
        ];
    }

    #[DataProvider('pairs')]
    public function test_title_matching(string $title, string $folder, bool $expected): void
    {
        $canonical = $this->invoke('canonicalizeStyleCode', $folder);

        $this->assertSame($expected, $this->invoke('titleContainsStyleCode', $title, $canonical));
    }

    public function test_search_prefixes_shrink_from_the_full_code(): void
    {
        $this->assertSame(['TTYSB', 'TTYS', 'TTY'], $this->invoke('styleCodeSearchPrefixes', 'TTYSB'));
    }
}
