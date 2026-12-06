<?php

use App\Enums\MatchStatus;
use App\Jobs\SendPostMatchNotifications;
use App\Mail\ShooterMatchReport;
use App\Models\Organization;
use App\Models\Shooter;
use App\Models\ShootingMatch;
use App\Models\Squad;
use App\Models\User;
use App\Services\MatchReportService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->owner = User::factory()->create(['email_verified_at' => now()]);
    $this->org = Organization::factory()->create(['created_by' => $this->owner->id]);
    $this->org->admins()->attach($this->owner->id, ['is_owner' => true]);
});

function reportMatch(array $attrs = []): ShootingMatch
{
    return ShootingMatch::factory()->create(array_merge([
        'organization_id' => test()->org->id,
        'created_by' => test()->owner->id,
        'scoring_type' => 'standard',
        'status' => MatchStatus::Completed,
        'scores_published' => true,
    ], $attrs));
}

function linkedShooter(ShootingMatch $match, array $userAttrs = []): array
{
    $squad = Squad::factory()->create(['match_id' => $match->id]);
    $user = User::factory()->create($userAttrs);
    $shooter = Shooter::factory()->create([
        'squad_id' => $squad->id,
        'user_id' => $user->id,
        'status' => 'active',
    ]);

    return [$user, $shooter];
}

it('queues a shooter report even when the results email preference is off', function () {
    Mail::fake();

    $match = reportMatch();
    [$user] = linkedShooter($match, [
        'notification_preferences' => ['email_scores_published' => false],
    ]);

    (new SendPostMatchNotifications($match))->handle(app(MatchReportService::class));

    Mail::assertQueued(ShooterMatchReport::class, function (ShooterMatchReport $mail) use ($user) {
        return $mail->hasTo($user->email);
    });
});

it('queues another copy when reports are sent again', function () {
    Mail::fake();

    $match = reportMatch();
    linkedShooter($match);

    $service = app(MatchReportService::class);
    $first = $service->queueShooterReportEmails($match);
    $second = $service->queueShooterReportEmails($match);

    expect($first)->toBe(['eligible' => 1, 'queued' => 1])
        ->and($second)->toBe(['eligible' => 1, 'queued' => 1]);

    Mail::assertQueued(ShooterMatchReport::class, 2);
});

it('does not queue reports when the match is no longer completed', function () {
    Mail::fake();

    $match = reportMatch(['status' => MatchStatus::Active]);
    linkedShooter($match);

    (new SendPostMatchNotifications($match))->handle(app(MatchReportService::class));

    Mail::assertNothingQueued();
});

it('schedules report emails when a completed match is published from the hub', function () {
    Bus::fake();

    $match = reportMatch(['scores_published' => false]);

    $this->actingAs($this->owner);
    Volt::test('org.matches.hub', ['organization' => $this->org, 'match' => $match])
        ->call('toggleScoresPublished');

    Bus::assertDispatched(SendPostMatchNotifications::class, function (SendPostMatchNotifications $job) use ($match) {
        return $job->match->is($match) && $job->delay !== null;
    });
});

it('does not schedule report emails when publishing before the match is completed', function () {
    Bus::fake();

    $match = reportMatch([
        'status' => MatchStatus::Active,
        'scores_published' => false,
    ]);

    $this->actingAs($this->owner);
    Volt::test('org.matches.hub', ['organization' => $this->org, 'match' => $match])
        ->call('toggleScoresPublished');

    Bus::assertNotDispatched(SendPostMatchNotifications::class);
});

it('lets the reports page resend to every linked shooter', function () {
    Mail::fake();

    $match = reportMatch();
    [$user] = linkedShooter($match);

    $this->actingAs($this->owner);

    Volt::test('org.matches.reports', ['organization' => $this->org, 'match' => $match])
        ->assertSee('Send or resend reports')
        ->call('sendMatchReports')
        ->call('sendMatchReports');

    Mail::assertQueued(ShooterMatchReport::class, 2);
    Mail::assertQueued(ShooterMatchReport::class, function (ShooterMatchReport $mail) use ($user) {
        return $mail->hasTo($user->email);
    });
});
