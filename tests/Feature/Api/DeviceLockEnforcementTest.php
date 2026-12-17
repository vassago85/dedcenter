<?php

use App\Models\Gong;
use App\Models\Score;
use App\Models\Shooter;
use App\Models\ShootingMatch;
use App\Models\Squad;
use App\Models\TargetSet;
use App\Models\User;

/*
|--------------------------------------------------------------------------
| Device-lock enforcement on score + correction writes
|--------------------------------------------------------------------------
| A tablet locked to a squad or stage (match.device_lock_mode) may only write
| rows that belong to that squad / stage. The lock target arrives in the
| X-Device-Lock-Squad / X-Device-Lock-Stage headers; the server derives the
| shooter's real squad from the DB so a locked tablet can't score a shooter on
| another relay. These tests lock that contract for both fresh score batches
| and single-shooter corrections, and confirm the check stays advisory for
| clients that send no lock headers.
*/

beforeEach(function () {
    $this->creator = User::factory()->create(['role' => 'owner']);
    $this->match = ShootingMatch::factory()->active()->create(['created_by' => $this->creator->id]);

    $this->stageA = TargetSet::factory()->create(['match_id' => $this->match->id, 'sort_order' => 1]);
    $this->stageB = TargetSet::factory()->create(['match_id' => $this->match->id, 'sort_order' => 2]);
    $this->gongA = Gong::factory()->create(['target_set_id' => $this->stageA->id, 'number' => 1]);
    $this->gongB = Gong::factory()->create(['target_set_id' => $this->stageB->id, 'number' => 1]);

    $this->squadOne = Squad::factory()->create(['match_id' => $this->match->id]);
    $this->squadTwo = Squad::factory()->create(['match_id' => $this->match->id]);
    $this->shooterOne = Shooter::factory()->create(['squad_id' => $this->squadOne->id]);
    $this->shooterTwo = Shooter::factory()->create(['squad_id' => $this->squadTwo->id]);
});

function deviceLockScorePayload(Shooter $shooter, Gong $gong): array
{
    return [
        'scores' => [[
            'shooter_id' => $shooter->id,
            'gong_id' => $gong->id,
            'is_hit' => true,
            'device_id' => 'tablet-1',
            'recorded_at' => now()->toIso8601String(),
        ]],
    ];
}

function deviceLockCorrectionPayload(TargetSet $targetSet, Gong $gong): array
{
    return [
        'target_set_id' => $targetSet->id,
        'gong_states' => [$gong->id => true],
        'reason' => 'Caller revised the result.',
    ];
}

// --- Squad lock -------------------------------------------------------------

it('accepts a score for a shooter in the locked squad', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_squad']);

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Squad' => $this->squadOne->id])
        ->postJson("/api/matches/{$this->match->id}/scores", deviceLockScorePayload($this->shooterOne, $this->gongA))
        ->assertOk();

    expect(Score::count())->toBe(1);
});

it('rejects a score for a shooter in a different squad when locked to a squad', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_squad']);

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Squad' => $this->squadOne->id])
        ->postJson("/api/matches/{$this->match->id}/scores", deviceLockScorePayload($this->shooterTwo, $this->gongA))
        ->assertForbidden();

    expect(Score::count())->toBe(0);
});

it('rejects a single-shooter correction for a shooter outside the locked squad', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_squad']);

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Squad' => $this->squadOne->id])
        ->postJson(
            "/api/matches/{$this->match->id}/shooters/{$this->shooterTwo->id}/correct",
            deviceLockCorrectionPayload($this->stageA, $this->gongA),
        )
        ->assertForbidden();
});

it('accepts a single-shooter correction for a shooter in the locked squad', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_squad']);

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Squad' => $this->squadOne->id])
        ->postJson(
            "/api/matches/{$this->match->id}/shooters/{$this->shooterOne->id}/correct",
            deviceLockCorrectionPayload($this->stageA, $this->gongA),
        )
        ->assertOk();
});

// --- Stage lock -------------------------------------------------------------

it('rejects a score whose gong lives on a different stage when locked to a stage', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_stage']);

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Stage' => $this->stageA->id])
        ->postJson("/api/matches/{$this->match->id}/scores", deviceLockScorePayload($this->shooterOne, $this->gongB))
        ->assertForbidden();

    expect(Score::count())->toBe(0);
});

it('accepts a score on the locked stage', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_stage']);

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Stage' => $this->stageA->id])
        ->postJson("/api/matches/{$this->match->id}/scores", deviceLockScorePayload($this->shooterOne, $this->gongA))
        ->assertOk();

    expect(Score::count())->toBe(1);
});

it('rejects a single-shooter correction on a different stage when locked to a stage', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_stage']);

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Stage' => $this->stageA->id])
        ->postJson(
            "/api/matches/{$this->match->id}/shooters/{$this->shooterOne->id}/correct",
            deviceLockCorrectionPayload($this->stageB, $this->gongB),
        )
        ->assertForbidden();
});

// --- Advisory / open --------------------------------------------------------

it('allows writes with no lock header even when the match is locked (stays advisory)', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_squad']);

    // No X-Device-Lock-Squad header — an older client that predates device lock
    // must still be able to score.
    $this->actingAs($this->creator)
        ->postJson("/api/matches/{$this->match->id}/scores", deviceLockScorePayload($this->shooterTwo, $this->gongA))
        ->assertOk();

    expect(Score::count())->toBe(1);
});

it('ignores lock headers when the match is open', function () {
    expect($this->match->device_lock_mode)->not->toBe('locked_to_squad');

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Squad' => $this->squadOne->id])
        ->postJson("/api/matches/{$this->match->id}/scores", deviceLockScorePayload($this->shooterTwo, $this->gongA))
        ->assertOk();

    expect(Score::count())->toBe(1);
});
