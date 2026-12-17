<?php

use App\Models\Gong;
use App\Models\PrsShotScore;
use App\Models\Score;
use App\Models\Shooter;
use App\Models\ShootingMatch;
use App\Models\Squad;
use App\Models\TargetSet;
use App\Models\User;

/*
|--------------------------------------------------------------------------
| Device-lock enforcement on per-action score + correction writes
|--------------------------------------------------------------------------
| A tablet locked to a squad or stage (match.device_lock_mode) may only apply
| single-shooter corrections and PRS live-stage scores that belong to that
| squad / stage. The lock target arrives in the X-Device-Lock-Squad /
| X-Device-Lock-Stage headers; the server derives the shooter's real squad from
| the DB so a locked tablet can't correct/score a shooter on another relay even
| with a matching squad_id in the body.
|
| The batch sync endpoints (ScoreController::store, ElrScoreController::store)
| are intentionally NOT enforced — see the regression guard at the bottom — so
| one stray out-of-lock row can't poison a whole offline batch.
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

function deviceLockCorrectionPayload(TargetSet $targetSet, Gong $gong): array
{
    return [
        'target_set_id' => $targetSet->id,
        'gong_states' => [$gong->id => true],
        'reason' => 'Caller revised the result.',
    ];
}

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

// --- Single-shooter correction: squad lock ----------------------------------

it('accepts a correction for a shooter in the locked squad', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_squad']);

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Squad' => $this->squadOne->id])
        ->postJson(
            "/api/matches/{$this->match->id}/shooters/{$this->shooterOne->id}/correct",
            deviceLockCorrectionPayload($this->stageA, $this->gongA),
        )
        ->assertOk();
});

it('rejects a correction for a shooter outside the locked squad', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_squad']);

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Squad' => $this->squadOne->id])
        ->postJson(
            "/api/matches/{$this->match->id}/shooters/{$this->shooterTwo->id}/correct",
            deviceLockCorrectionPayload($this->stageA, $this->gongA),
        )
        ->assertForbidden()
        ->assertJson(['device_lock' => true]);
});

// --- Single-shooter correction: stage lock ----------------------------------

it('accepts a correction on the locked stage', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_stage']);

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Stage' => $this->stageA->id])
        ->postJson(
            "/api/matches/{$this->match->id}/shooters/{$this->shooterOne->id}/correct",
            deviceLockCorrectionPayload($this->stageA, $this->gongA),
        )
        ->assertOk();
});

it('rejects a correction on a different stage when locked to a stage', function () {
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

it('allows a correction with no lock header even when the match is locked (stays advisory)', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_squad']);

    // No X-Device-Lock-Squad header — an older client that predates device lock
    // must still be able to correct.
    $this->actingAs($this->creator)
        ->postJson(
            "/api/matches/{$this->match->id}/shooters/{$this->shooterTwo->id}/correct",
            deviceLockCorrectionPayload($this->stageA, $this->gongA),
        )
        ->assertOk();
});

it('ignores lock headers on a correction when the match is open', function () {
    expect($this->match->device_lock_mode)->not->toBe('locked_to_squad');

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Squad' => $this->squadOne->id])
        ->postJson(
            "/api/matches/{$this->match->id}/shooters/{$this->shooterTwo->id}/correct",
            deviceLockCorrectionPayload($this->stageA, $this->gongA),
        )
        ->assertOk();
});

// --- PRS live stage scoring (authoritative squad derivation) ----------------

it('rejects a PRS stage score for a shooter outside the locked squad even with a matching squad_id', function () {
    $prsMatch = ShootingMatch::factory()->active()->prs()->create(['created_by' => $this->creator->id]);
    $prsMatch->update(['device_lock_mode' => 'locked_to_squad']);
    $stage = TargetSet::factory()->create(['match_id' => $prsMatch->id, 'total_shots' => 1]);
    $squadOne = Squad::factory()->create(['match_id' => $prsMatch->id]);
    $squadTwo = Squad::factory()->create(['match_id' => $prsMatch->id]);
    $shooterTwo = Shooter::factory()->create(['squad_id' => $squadTwo->id]);

    // squad_id in the body matches the device lock (so the advisory middleware
    // passes), but the shooter actually belongs to squadTwo — the authoritative
    // DB-derived check must still reject.
    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Squad' => $squadOne->id])
        ->postJson("/api/matches/{$prsMatch->id}/stages/{$stage->id}/score", [
            'shooter_id' => $shooterTwo->id,
            'squad_id' => $squadOne->id,
            'shots' => [['shot_number' => 1, 'result' => 'hit']],
        ])
        ->assertForbidden();

    expect(PrsShotScore::count())->toBe(0);
});

it('accepts a PRS stage score for a shooter in the locked squad', function () {
    $prsMatch = ShootingMatch::factory()->active()->prs()->create(['created_by' => $this->creator->id]);
    $prsMatch->update(['device_lock_mode' => 'locked_to_squad']);
    $stage = TargetSet::factory()->create(['match_id' => $prsMatch->id, 'total_shots' => 1]);
    $squadOne = Squad::factory()->create(['match_id' => $prsMatch->id]);
    $shooterOne = Shooter::factory()->create(['squad_id' => $squadOne->id]);

    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Squad' => $squadOne->id])
        ->postJson("/api/matches/{$prsMatch->id}/stages/{$stage->id}/score", [
            'shooter_id' => $shooterOne->id,
            'squad_id' => $squadOne->id,
            'shots' => [['shot_number' => 1, 'result' => 'hit']],
        ])
        ->assertOk();

    expect(PrsShotScore::count())->toBe(1);
});

// --- Regression guard: batch sync stays unblocked ---------------------------

it('does not block the batch score sync when locked (avoids the poison-pill)', function () {
    $this->match->update(['device_lock_mode' => 'locked_to_squad']);

    // An out-of-lock row in a batch must NOT 403 the whole batch, or one stray
    // score would strand every legitimate locked-relay score behind it.
    $this->actingAs($this->creator)
        ->withHeaders(['X-Device-Lock-Squad' => $this->squadOne->id])
        ->postJson("/api/matches/{$this->match->id}/scores", deviceLockScorePayload($this->shooterTwo, $this->gongA))
        ->assertOk();

    expect(Score::count())->toBe(1);
});
