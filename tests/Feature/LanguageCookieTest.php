<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The EN|BM toggle writes amanahku-lang from JavaScript, unencrypted. The server must read
 * that plain cookie (it used to be dropped by EncryptCookies, so every server message stayed
 * English), accept only the languages it knows, and keep encrypting every other cookie.
 * Cookies are sent raw through call(), as a browser sends them, never via withCookie(),
 * which would encrypt them first.
 */
class LanguageCookieTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->get('/_test/locale', fn () => response()->json([
            'locale' => app()->getLocale(),
            'other' => request()->cookie('other'),
        ]));
    }

    /** @param  array<string, mixed>  $cookies */
    private function localeWith(array $cookies): array
    {
        return $this->call('GET', '/_test/locale', [], $cookies)->assertOk()->json();
    }

    public function test_a_plain_language_cookie_from_the_browser_sets_the_locale(): void
    {
        $this->assertSame('ms', $this->localeWith(['amanahku-lang' => 'ms'])['locale']);
        $this->assertSame('en', $this->localeWith(['amanahku-lang' => 'en'])['locale']);
    }

    public function test_an_unknown_or_malformed_value_falls_back_to_the_default(): void
    {
        foreach (['fr', 'MS', '', '../../etc/passwd', '<script>alert(1)</script>'] as $value) {
            $this->assertSame('en', $this->localeWith(['amanahku-lang' => $value])['locale'], $value);
        }

        $this->assertSame('en', $this->localeWith(['amanahku-lang' => ['ms']])['locale'], 'An array cookie is ignored, not an error.');
        $this->assertSame('en', $this->localeWith([])['locale']);
    }

    public function test_only_the_language_cookie_is_left_unencrypted(): void
    {
        $this->assertNull($this->localeWith(['amanahku-lang' => 'ms', 'other' => 'plain'])['other'], 'Any other plain cookie is still dropped.');
    }
}
