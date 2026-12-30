<?php

use App\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

test('the tags migration preserves distinct full legacy labels and their references', function () {
    $since = DB::table('migrations')->where('migration', '>=', '2027_01_01_000000_create_tags')->count();
    $this->artisan('migrate:rollback', ['--step' => $since])->assertSuccessful();

    // Models know the newest tables only, so nothing that listens to them runs on these.
    $workspace = Model::withoutEvents(fn () => Workspace::factory()->create());
    $key = str_repeat('k', 40);
    $values = [str_repeat('v', 99).'a', str_repeat('v', 99).'b'];
    $machines = $policies = $enrolments = [];
    foreach ($values as $i => $value) {
        $machines[] = DB::table('machines')->insertGetId([
            'workspace_id' => $workspace->id, 'name' => 'legacy-'.$i, 'ip_address' => '203.0.113.'.($i + 1),
            'provider' => 'Other', 'environment' => 'production', 'labels' => json_encode([$key => $value]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $policies[] = DB::table('machine_policies')->insertGetId([
            'workspace_id' => $workspace->id, 'name' => 'Legacy '.$i, 'is_default' => false,
            'applies_to' => json_encode([['field' => 'label:'.$key, 'value' => $value]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $enrolments[] = DB::table('daemon_enrolments')->insertGetId([
            'workspace_id' => $workspace->id, 'token_hash' => str_repeat((string) $i, 64), 'expires_at' => now()->addHour(),
            'metadata' => json_encode(['labels' => [$key => $value]]), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $this->artisan('migrate')->assertSuccessful();
    expect(DB::table('tags')->where('workspace_id', $workspace->id)->count())->toBe(2);
    foreach ($values as $i => $value) {
        $name = $key.':'.$value;
        $tag = DB::table('tags')->where('workspace_id', $workspace->id)->where('key', $name)->first();
        expect($tag)->not->toBeNull()
            ->and($tag->name)->toBe($name)
            ->and(DB::table('taggables')->where('taggable_type', 'machine')->where('taggable_id', $machines[$i])->pluck('tag_id')->all())->toBe([$tag->id])
            ->and(json_decode(DB::table('machine_policies')->where('id', $policies[$i])->value('applies_to'), true))->toBe([['field' => 'tag', 'value' => (string) $tag->id]])
            ->and(json_decode(DB::table('daemon_enrolments')->where('id', $enrolments[$i])->value('metadata'), true))->toBe(['tags' => [$tag->id]]);
    }

    // Rollback must also retain each complete value, including its distinct suffix.
    $this->artisan('migrate:rollback', ['--step' => $since])->assertSuccessful();
    foreach ($values as $i => $value) {
        expect(json_decode(DB::table('machines')->where('id', $machines[$i])->value('labels'), true))->toBe([$key => $value])
            ->and(json_decode(DB::table('machine_policies')->where('id', $policies[$i])->value('applies_to'), true))->toBe([['field' => 'label:'.$key, 'value' => $value]])
            ->and(json_decode(DB::table('daemon_enrolments')->where('id', $enrolments[$i])->value('metadata'), true))->toBe(['labels' => [$key => $value]]);
    }
    $this->artisan('migrate')->assertSuccessful();
});

test('a migrated long tag can keep its name while changing color and description', function () {
    $workspace = Workspace::factory()->create();
    $name = str_repeat('k', 40).':'.str_repeat('v', 100);
    $tag = $workspace->tags()->create(['name' => $name, 'key' => $name, 'color' => 'gray']);
    $url = $workspace->url().'/tags/'.$tag->id;

    $this->actingAs($workspace->owner)->patch($url, ['name' => $name, 'color' => 'blue', 'description' => 'Preserved legacy label'])->assertSessionHasNoErrors();
    expect($tag->fresh())->name->toBe($name)->color->toBe('blue')->description->toBe('Preserved legacy label');
    $this->patch($url, ['name' => str_repeat('x', 101)])->assertSessionHasErrors('name');
    $this->patch($url, ['name' => str_repeat('k', 40).':'.str_repeat('v', 99).'b'])->assertSessionHasErrors('name');
    $this->patch($url, ['name' => 'Shorter name'])->assertSessionHasNoErrors();
    expect($tag->fresh()->name)->toBe('Shorter name');
});
