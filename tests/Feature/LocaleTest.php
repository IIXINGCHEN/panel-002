<?php

use App\Http\Middleware\SetLocale;
use App\Models\User;
use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

test('the browser’s language is used, if ServerOS speaks it', function () {
    $this->get('/login', ['Accept-Language' => 'de-DE,de;q=0.9,en;q=0.8'])
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'de')->where('locales.es', 'Español'));

    $this->get('/login', ['Accept-Language' => 'fr-FR,fr;q=0.9'])
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));
});

test('a regional language comes before a later one', function () {
    $this->get('/login', ['Accept-Language' => 'de-DE,en;q=0.9'])
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'de'));
});

test('choosing a language beats the browser’s, and is kept on the account', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/locale', ['locale' => 'es'], ['Accept-Language' => 'de'])
        ->assertRedirect()
        ->assertCookie(SetLocale::COOKIE, 'es', encrypted: false);
    expect($user->fresh()->locale)->toBe('es');

    $workspace = Workspace::factory()->for($user, 'owner')->create();
    $this->actingAs($user->fresh())
        ->get($workspace->url().'/', ['Accept-Language' => 'de'])
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'es'));
});

test('a visitor’s choice is kept in a cookie', function () {
    $this->withUnencryptedCookie(SetLocale::COOKIE, 'de')
        ->get('/login', ['Accept-Language' => 'es'])
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'de'));
});

test('only languages ServerOS speaks can be chosen', function () {
    $this->post('/locale', ['locale' => 'xx'])->assertSessionHasErrors('locale');
});

test('the server’s own messages come in the chosen language', function () {
    $this->withCredentials()
        ->withUnencryptedCookie(SetLocale::COOKIE, 'es')
        ->postJson('/locale', ['locale' => ''])
        ->assertJsonPath('errors.locale.0', fn (string $message) => str_contains($message, 'obligatorio'));
});

test('Hindi is offered, and its messages come in Hindi', function () {
    $this->get('/login', ['Accept-Language' => 'hi-IN,hi;q=0.9,en;q=0.8'])
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'hi')->where('locales.hi', 'हिन्दी'));

    $this->withCredentials()
        ->withUnencryptedCookie(SetLocale::COOKIE, 'hi')
        ->postJson('/locale', ['locale' => ''])
        ->assertJsonPath('errors.locale.0', fn (string $message) => str_contains($message, 'आवश्यक'));
});

test('Korean is offered, and its messages come in Korean', function () {
    $this->get('/login', ['Accept-Language' => 'ko-KR,ko;q=0.9,en;q=0.8'])
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'ko')->where('locales.ko', '한국어'));

    $this->withCredentials()
        ->withUnencryptedCookie(SetLocale::COOKIE, 'ko')
        ->postJson('/locale', ['locale' => ''])
        ->assertJsonPath('errors.locale.0', fn (string $message) => str_contains($message, '필수'));
});

test('no translation has text damaged in its encoding', function () {
    foreach (glob(lang_path('*.json')) ?: [] as $file) {
        $text = (string) file_get_contents($file);
        $name = basename($file);

        expect(mb_check_encoding($text, 'UTF-8'))->toBeTrue("{$name} isn’t valid UTF-8")
            // What's left where a character was cut in half, and a curly quote read as Latin-1.
            ->and(str_contains($text, "\u{FFFD}"))->toBeFalse("{$name} has a replacement character (U+FFFD)")
            ->and(str_contains($text, 'â€'))->toBeFalse("{$name} has a curly quote read as Latin-1");
    }
});

test('every language has the same strings as the others', function () {
    $keys = fn (string $code) => array_keys(json_decode((string) file_get_contents(lang_path("{$code}.json")), true));
    $spanish = $keys('es');

    foreach (array_keys(config('app.locales')) as $code) {
        if ($code !== 'en') {
            expect($keys($code))->toEqualCanonicalizing($spanish);
        }
    }
});

test('Simplified Chinese is offered, and browser Chinese maps to zh-CN', function () {
    $this->get('/login', ['Accept-Language' => 'zh-CN,zh-Hans;q=0.9,zh;q=0.8,en;q=0.7'])
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'zh-CN')->where('locales.zh-CN', '简体中文'));

    $this->get('/login', ['Accept-Language' => 'zh-Hans-CN,zh;q=0.9'])
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'zh-CN'));

    $user = User::factory()->create();
    $this->actingAs($user)
        ->post('/locale', ['locale' => 'zh-CN'])
        ->assertRedirect()
        ->assertCookie(SetLocale::COOKIE, 'zh-CN', encrypted: false);
    expect($user->fresh()->locale)->toBe('zh-CN');

    $this->withCredentials()
        ->withUnencryptedCookie(SetLocale::COOKIE, 'zh-CN')
        ->postJson('/locale', ['locale' => ''])
        ->assertJsonPath('errors.locale.0', fn (string $message) => str_contains($message, '不能为空'));
});

test('Traditional Chinese is not read as Simplified', function (string $tag) {
    $this->get('/login', ['Accept-Language' => $tag])
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));
})->with(['zh-TW', 'zh-HK', 'zh-Hant']);

test('signing in takes the language picked while signed out', function () {
    $user = User::factory()->create(['locale' => 'en']);

    $this->withUnencryptedCookie('locale', 'de')->post('/login', ['email' => $user->email, 'password' => 'password']);

    expect($user->fresh()->locale)->toBe('de');
});
