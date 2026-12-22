<?php

use App\Mail\TestEmail;
use App\Models\Activity;
use App\Models\MailFailure;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Mail\MailHealth;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

beforeEach(function () {
    config(['serveros.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);
});

function brokenMailer(string $error = 'Connection could not be established with host "smtp.example.com:587"'): void
{
    Mail::extend('broken', fn () => new class($error) extends AbstractTransport
    {
        public function __construct(private string $error)
        {
            parent::__construct();
        }

        protected function doSend(SentMessage $message): void
        {
            throw new TransportException($this->error);
        }

        public function __toString(): string
        {
            return 'broken';
        }
    });
    config()->set('mail.mailers.smtp', ['transport' => 'broken', 'host' => 'smtp.example.com', 'port' => 587, 'password' => 'hunter2-secret']);
    config()->set('mail.default', 'smtp');
}

function mailSettingsUrl(Workspace $workspace, string $path): string
{
    return $workspace->url().'/settings/'.$path;
}

test('the install admin sees where email goes, when it last worked and what failed', function () {
    $workspace = Workspace::factory()->create();
    config()->set('mail.default', 'smtp');
    config()->set('mail.mailers.smtp.host', 'smtp.example.com');
    config()->set('mail.mailers.smtp.port', 587);
    config()->set('mail.from.address', 'panel@example.com');
    MailFailure::query()->create(['mailer' => 'smtp', 'error' => 'Expected response code 250 but got 554']);

    $this->actingAs($workspace->owner)->get(mailSettingsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('mailHealth.mailer', 'smtp')
            ->where('mailHealth.delivers', true)
            ->where('mailHealth.routes.0.host', 'smtp.example.com:587')
            ->where('mailHealth.from', 'panel@example.com')
            ->where('mailHealth.failures.0.error', 'Expected response code 250 but got 554')
            ->has('mailHealth.failures', 1));
});

test('a failover mailer lists each mailer it tries', function () {
    $workspace = Workspace::factory()->create();
    config()->set('mail.default', 'failover');
    config()->set('mail.mailers.failover.mailers', ['resend', 'brevo']);

    $this->actingAs($workspace->owner)->get(mailSettingsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('mailHealth.transport', 'failover')
            ->where('mailHealth.routes.0.mailer', 'resend')
            ->where('mailHealth.routes.1.mailer', 'brevo')
            ->where('mailHealth.delivers', true));
});

test('the log mailer is reported as not sending', function () {
    $workspace = Workspace::factory()->create();
    config()->set('mail.default', 'log');

    $this->actingAs($workspace->owner)->get(mailSettingsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page->where('mailHealth.delivers', false));
});

test('a test email goes to the admin who asked, and counts as the last send', function () {
    $workspace = Workspace::factory()->create();
    $transport = new ArrayTransport;
    Mail::extend('memory', fn () => $transport);
    config()->set('mail.mailers.memory', ['transport' => 'memory']);
    config()->set('mail.default', 'memory');

    $this->actingAs($workspace->owner)->post(mailSettingsUrl($workspace, 'mail/test'))
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($transport->messages())->toHaveCount(1)
        ->and($transport->messages()->first()->getEnvelope()->getRecipients()[0]->getAddress())->toBe($workspace->owner->email)
        ->and(MailHealth::props()['lastSentAt'])->not->toBeNull()
        ->and(MailFailure::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'panel.mail_test')->sole()->meta)->toMatchArray(['failed' => false]);
});

test('a last send time cached as a string still counts as sent', function () {
    config()->set('mail.default', 'smtp');
    Cache::put('mail-health:last-sent', (string) now()->timestamp, now()->addHour());

    expect(MailHealth::props()['lastSentAt'])->not->toBeNull();
});

test('a test email that fails shows the error and is kept in recent failures, without the password', function () {
    $workspace = Workspace::factory()->create();
    brokenMailer('Failed to authenticate with password "hunter2-secret"');

    $this->actingAs($workspace->owner)->post(mailSettingsUrl($workspace, 'mail/test'))
        ->assertSessionHasErrors(['mail' => 'The test email wasn’t sent: Failed to authenticate with password "[hidden]"']);

    $failure = MailFailure::query()->sole();
    expect($failure->mailer)->toBe('smtp')
        ->and($failure->error)->toBe('Failed to authenticate with password "[hidden]"')
        ->and(Activity::query()->where('action', 'panel.mail_test')->sole()->meta)->toMatchArray(['failed' => true]);
});

test('an email that fails anywhere in the panel is kept in recent failures', function () {
    brokenMailer();

    try {
        Mail::to('someone@example.com')->send(new TestEmail);
    } catch (TransportException $e) {
        report($e);
    }

    expect(MailFailure::query()->sole()->error)->toContain('smtp.example.com:587');
});

test('only the newest failures are kept', function () {
    foreach (range(1, MailHealth::KEEP + 5) as $i) {
        MailHealth::record(new TransportException("failure {$i}"));
    }

    expect(MailFailure::query()->count())->toBe(MailHealth::KEEP)
        ->and(MailFailure::query()->min('error'))->not->toBe('failure 1')
        ->and(MailHealth::props()['failures'])->toHaveCount(MailHealth::SHOWN)
        ->and(MailHealth::props()['failures'][0]['error'])->toBe('failure '.(MailHealth::KEEP + 5));
});

test('people who don’t run the install can’t see email settings or send a test', function () {
    $workspace = Workspace::factory()->create();
    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    Mail::fake();

    $this->actingAs($admin)->get(mailSettingsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page->where('mailHealth', null));
    $this->actingAs($admin)->post(mailSettingsUrl($workspace, 'mail/test'))->assertNotFound();

    Mail::assertNothingSent();
});

test('ServerOS Cloud doesn’t show the panel’s email settings', function () {
    config(['serveros.edition' => 'cloud']);
    $workspace = Workspace::factory()->create();
    Mail::fake();

    $this->actingAs($workspace->owner)->get(mailSettingsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page->where('mailHealth', null));
    $this->actingAs($workspace->owner)->post(mailSettingsUrl($workspace, 'mail/test'))->assertNotFound();

    Mail::assertNothingSent();
});
