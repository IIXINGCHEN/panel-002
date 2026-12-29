<?php

use App\Models\Machine;
use App\Support\Deploys\AppEdits;
use App\Support\Deploys\BuildSettings;
use App\Support\ServiceTemplates\RepositoryDetector;
use App\Support\ServiceTemplates\Runtimes;
use App\Support\ServiceTemplates\ServiceTemplateCatalog;
use App\Support\ServiceTemplates\TemplateDeployment;
use Illuminate\Validation\ValidationException;

/** @param array<string, mixed> $input */
function runtimeDeploy(string $slug, array $input = [], ?Machine $machine = null): array
{
    return (new TemplateDeployment(
        app(ServiceTemplateCatalog::class)->find($slug),
        $machine ?? Machine::factory()->create(['daemon_version' => '99.0.0']),
        ['service' => 'shop', 'repo' => 'https://github.com/acme/shop.git', 'commit' => str_repeat('a', 40), ...$input],
    ))->job();
}

test('every template builds on the default version of its languages', function () {
    foreach (app(ServiceTemplateCatalog::class)->all() as $template) {
        if (! $template->isApp()) {
            continue;
        }
        foreach (Runtimes::in($template->files) as $key => $version) {
            expect($version)->toBe(Runtimes::default($key), "{$template->slug} {$key}");
        }
    }
});

test('Laravel deploys on the PHP and Node picked', function () {
    $template = app(ServiceTemplateCatalog::class)->find('laravel')->toPageProps();
    expect(array_column($template['runtimes'], 'version', 'key'))->toBe(['php' => '8.5', 'node' => '24']);

    $file = ((array) runtimeDeploy('laravel', ['build' => ['versions' => ['php' => '8.6', 'node' => '20']]])['files'])['.serveros/Dockerfile'];
    expect($file)->toContain('FROM serversideup/php:8.6-fpm-nginx')->toContain('FROM node:20-alpine AS assets')
        ->toContain('FROM composer:2 AS vendor');
});

test('a version for a language the template doesn’t build on changes nothing', function () {
    $machine = Machine::factory()->create(['daemon_version' => '99.0.0']);

    expect(((array) runtimeDeploy('express', ['build' => ['versions' => ['php' => '8.1']]], $machine)['files']))
        ->toEqual((array) runtimeDeploy('express', [], $machine)['files']);
});

test('Java 25 builds with a Gradle that runs on it', function () {
    $file = ((array) runtimeDeploy('java-gradle', ['build' => ['versions' => ['java' => '25']]])['files'])['.serveros/Dockerfile'];
    expect($file)->toContain('FROM gradle:9-jdk25 AS build')->toContain('FROM eclipse-temurin:25-jre');

    $file = ((array) runtimeDeploy('java-maven', ['build' => ['versions' => ['java' => '17']]])['files'])['.serveros/Dockerfile'];
    expect($file)->toContain('FROM maven:3.9-eclipse-temurin-17 AS build')->toContain('FROM eclipse-temurin:17-jre');
});

test('Railpack gets a picked version as a setting only its build reads', function () {
    $machine = Machine::factory()->create(['daemon_version' => '99.0.0']);
    $job = runtimeDeploy('auto-build', ['build' => ['versions' => ['node' => '22']]], $machine);

    expect($job['build']['args'])->toHaveKey('RAILPACK_NODE_VERSION', '22')
        ->and((array) $job['env'])->not->toHaveKey('RAILPACK_NODE_VERSION')
        ->and(runtimeDeploy('auto-build', [], $machine)['build']['args'] ?? [])->not->toHaveKey('RAILPACK_NODE_VERSION');
});

test('an app already running can move to another version, and keeps it for later deploys', function () {
    $machine = Machine::factory()->create(['daemon_version' => '99.0.0']);
    $spec = runtimeDeploy('laravel', ['build' => ['versions' => ['php' => '8.3']]], $machine);
    expect(BuildSettings::fromSpec($spec)->versions)->toBe(['php' => '8.3', 'node' => '24'])
        ->and(AppEdits::build($machine, 'shop', $spec, ['lfs' => true])['changed'])->toBe([]);

    $edit = AppEdits::build($machine, 'shop', $spec, ['versions' => ['php' => '8.5']]);
    expect($edit['changed'])->toBe(['versions'])
        ->and($edit['spec']['files']['.serveros/Dockerfile'])->toContain('serversideup/php:8.5-fpm-nginx')->toContain('node:24-alpine');
});

test('only versions there are images for can be picked', function () {
    $rules = BuildSettings::rules('build.');
    $check = fn (array $versions) => validator(['build' => ['versions' => $versions]], $rules, BuildSettings::messages('build.'))->validate();

    expect($check(['php' => '8.5', 'node' => '22']))->toBeArray();
    expect(fn () => $check(['php' => '5.6']))->toThrow(ValidationException::class, 'Pick PHP 8.6');
    expect(fn () => $check(['cobol' => '85']))->toThrow(ValidationException::class);
});

test('the versions come from what the repository pins', function (array $contents, array $versions) {
    expect(RepositoryDetector::versions($contents))->toBe($versions);
})->with([
    'nothing' => [[], []],
    'an .nvmrc' => [['.nvmrc' => "v22.12.0\n"], ['node' => '22']],
    'an .nvmrc that follows LTS' => [['.nvmrc' => 'lts/*'], []],
    'engines, open-ended' => [['package.json' => '{"engines":{"node":">=18.17"}}'], ['node' => '24']],
    'engines, two majors' => [['package.json' => '{"engines":{"node":"^20.0.0 || ^22.0.0"}}'], ['node' => '22']],
    'engines with a space' => [['package.json' => '{"engines":{"node":">= 20 < 23"}}'], ['node' => '22']],
    'engines newer than the default' => [['package.json' => '{"engines":{"node":">=26"}}'], ['node' => '26']],
    'engines as 20.x' => [['package.json' => '{"engines":{"node":"20.x"}}'], ['node' => '20']],
    'a Node too old to offer' => [['.nvmrc' => '14'], []],
    'a .python-version' => [['.python-version' => '3.11.9'], ['python' => '3.11']],
    'requires-python' => [['pyproject.toml' => "[project]\nrequires-python = \">=3.10,<3.13\"\n"], ['python' => '3.12']],
    'a Gemfile' => [['Gemfile' => "source 'x'\nruby '~> 3.3.0'\n"], ['ruby' => '3.3']],
    'a .ruby-version' => [['.ruby-version' => 'ruby-3.2.4'], ['ruby' => '3.2']],
    'go.mod names the oldest' => [['go.mod' => "module x\n\ngo 1.23.1\n"], ['go' => '1.27']],
    'a pom' => [['pom.xml' => '<java.version>17</java.version>'], ['java' => '17']],
    'a Gradle toolchain' => [['build.gradle.kts' => 'languageVersion = JavaLanguageVersion.of(25)'], ['java' => '25']],
    'asdf' => [['.tool-versions' => "nodejs 20.11.0\npython 3.12.1\n"], ['node' => '20', 'python' => '3.12']],
    'a Laravel app with an old Node' => [
        ['composer.json' => '{"require":{"php":"^8.3","laravel/framework":"^13.0"}}', '.nvmrc' => '20'],
        ['php' => '8.5', 'node' => '20'],
    ],
    'packages locked for a PHP' => [['composer.json' => '{"require":{"php":"^8.2"},"config":{"platform":{"php":"8.3.12"}}}'], ['php' => '8.3']],
]);
