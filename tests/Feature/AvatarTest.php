<?php

use App\Models\AccountEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Support\AvatarIcons;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

test('users can upload a profile picture', function () {
    Storage::fake('public');
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('me.jpg', 400, 400)])
        ->assertSessionHasNoErrors();

    $user->refresh();
    Storage::disk('public')->assertExists($user->avatar_path);
    expect($user->avatar)->toEndWith($user->avatar_path)
        ->and($user->toArray())->toHaveKey('avatar')->not->toHaveKey('avatar_path');
});

test('uploading again replaces the old picture', function () {
    Storage::fake('public');
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('one.jpg')]);
    $first = $user->refresh()->avatar_path;

    $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('two.jpg')]);

    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($user->refresh()->avatar_path);
});

test('users can remove their profile picture', function () {
    Storage::fake('public');
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('me.jpg')]);
    $path = $user->refresh()->avatar_path;

    $this->actingAs($user)->delete(route('profile.avatar.destroy'));

    Storage::disk('public')->assertMissing($path);
    expect($user->refresh()->avatar)->toContain('/images/avatars/');
});

test('profile pictures must be small images', function () {
    Storage::fake('public');

    $this->actingAs(User::factory()->create())
        ->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('huge.jpg')->size(6000)])
        ->assertSessionHasErrors('avatar');
});

test('users can pick an icon as their profile picture', function (string $icon) {
    Storage::fake('public');
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('profile.avatar.update'), ['icon' => $icon])
        ->assertSessionHasNoErrors();

    $path = $user->refresh()->avatar_path;
    expect(AvatarIcons::picked($path))->toBe($icon)
        ->and(Storage::disk('public')->get($path))->toBe(file_get_contents(public_path("images/avatars/{$icon}.png")))
        ->and(AccountEvent::query()->where('user_id', $user->id)->pluck('event')->all())->toBe(['avatar.changed']);
})->with(AvatarIcons::NAMES);

test('picking an icon replaces an uploaded picture, and an upload replaces the icon', function () {
    Storage::fake('public');
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('me.jpg')]);
    $upload = $user->refresh()->avatar_path;
    expect(AvatarIcons::picked($upload))->toBeNull();

    $this->actingAs($user)->post(route('profile.avatar.update'), ['icon' => 'helmet']);
    $icon = $user->refresh()->avatar_path;
    Storage::disk('public')->assertMissing($upload);
    Storage::disk('public')->assertExists($icon);

    $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('me.jpg')]);
    Storage::disk('public')->assertMissing($icon);
});

test('only our own icons can be picked', function (mixed $icon) {
    Storage::fake('public');
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('profile.avatar.update'), ['icon' => $icon])
        ->assertSessionHasErrors();

    expect($user->refresh()->avatar_path)->toBeNull();
})->with(['unknown' => 'nope', 'a path' => '../../../.env', 'a list' => [['helmet']], 'empty' => '']);

test('a workspace can pick an icon as its logo, and an upload replaces it', function () {
    Storage::fake('public');
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner);

    $this->post($workspace->url('settings/logo'), ['icon' => 'chip'])->assertSessionHasNoErrors();
    $icon = $workspace->refresh()->logo_path;
    expect(AvatarIcons::picked($icon))->toBe('chip')
        ->and(Storage::disk('public')->get($icon))->toBe(file_get_contents(public_path('images/avatars/chip.png')));
    $this->get($workspace->url('settings/general'))
        ->assertInertia(fn ($page) => $page->where('logoIcon', 'chip')->where('logoIcons', AvatarIcons::NAMES));

    $this->post($workspace->url('settings/logo'), ['logo' => UploadedFile::fake()->image('logo.png')])->assertSessionHasNoErrors();
    Storage::disk('public')->assertMissing($icon);
    expect(AvatarIcons::picked($workspace->refresh()->logo_path))->toBeNull();

    $this->post($workspace->url('settings/logo'), ['icon' => '../../../.env'])->assertSessionHasErrors('icon');
    $this->post($workspace->url('settings/logo'), [])->assertSessionHasErrors('logo');
});

test('someone without a picture gets one of our robots, and keeps the same one', function () {
    Storage::fake('public');
    $user = User::factory()->create();
    $robot = $user->avatar;

    expect($robot)->toBe(asset('images/avatars/'.AvatarIcons::robotFor($user->id).'.png'))
        ->and($user->fresh()->avatar)->toBe($robot)
        ->and($user->avatar_path)->toBeNull();

    $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('me.png')]);
    expect($user->refresh()->avatar)->toEndWith($user->avatar_path);

    $this->actingAs($user)->delete(route('profile.avatar.destroy'));
    expect($user->refresh()->avatar)->toBe($robot);
});

test('every robot is handed out, and each has a picture', function () {
    $given = collect(range(1, 300))->map(fn (int $id) => AvatarIcons::robotFor($id))->countBy();

    expect($given->keys()->sort()->values()->all())->toBe(collect(AvatarIcons::ROBOTS)->sort()->values()->all())
        ->and($given->min())->toBe(30)
        ->and(collect(range(1, 10))->map(fn (int $id) => AvatarIcons::robotFor($id))->unique())->toHaveCount(10);
    foreach (AvatarIcons::ROBOTS as $robot) {
        expect(public_path("images/avatars/{$robot}.png"))->toBeFile();
    }
});

test('the profile page knows a robot from a picture of their own', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get($workspace->url('settings/profile'))
        ->assertInertia(fn ($page) => $page->where('hasOwnAvatar', false));
    $workspace->owner->forceFill(['avatar_path' => 'avatars/me.png'])->save();
    $this->get($workspace->url('settings/profile'))
        ->assertInertia(fn ($page) => $page->where('hasOwnAvatar', true));
});
