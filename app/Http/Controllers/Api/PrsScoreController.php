<?php

namespace App\Http\Controllers\Api;

use App\Enums\MatchStatus;
use App\Http\Controllers\Api\Concerns\EnforcesDeviceLock;
use App\Http\Controllers\Controller;
use App\Models\PrsShotScore;
use App\Models\PrsStageResult;
use App\Models\Shooter;
use App\Models\ShootingMatch;
use App\Models\TargetSet;
use App\Services\AchievementService;
use App\Services\ScoreAuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PrsScoreController extends Controller
{
    use EnforcesDeviceLock;

    public function store(Request $request, ShootingMatch $match, TargetSet $stage)
    {
        $user = $request->user();

        Log::info('PRS score submission', [
            'match_id' => $match->id,
            'stage_id' => $stage->id,
            'user_id' => $user->id,
            'shooter_id' => $request->input('shooter_id'),
            'has_time' => $request->has('raw_time_seconds'),
            'shot_count' => is_array($request->input('shots')) ? count($request->input('shots')) : 0,
        ]);

        if (! $user->can('score', $match)) {
            Log::warning('PRS score rejected: not authorized', ['user_id' => $user->id, 'match_id' => $match->id]);

            return response()->json(['message' => 'You are not authorized to score this match.'], 403);
        }

        if ($match->status === MatchStatus::Completed) {
            Log::warning('PRS score rejected: match already scored', ['match_id' => $match->id]);

            return response()->json([
                'message' => 'Match already scored. Re-open the match to edit scores.',
                'status' => 'completed',
            ], 423);
        }

        if (! $match->isPrs()) {
            Log::warning('PRS score rejected: not a PRS match', ['match_id' => $match->id, 'scoring_type' => $match->scoring_type]);

            return response()->json(['message' => 'This match is not a PRS match.'], 422);
        }

        if ($stage->match_id !== $match->id) {
            Log::warning('PRS score rejected: stage mismatch', ['stage_match_id' => $stage->match_id, 'match_id' => $match->id]);

            return response()->json(['message' => 'Stage does not belong to this match.'], 422);
        }

        $validShooterIds = $match->shooters()->pluck('shooters.id')->toArray();
        $validSquadIds = $match->squads()->pluck('id')->toArray();

        $maxShots = max($stage->total_shots ?? 0, $stage->gongs()->count(), 1);

        $validated = $request->validate([
            'shooter_id' => ['required', 'integer', Rule::in($validShooterIds)],
            'squad_id' => ['required', 'integer', Rule::in($validSquadIds)],
            'raw_time_seconds' => ['nullable', 'numeric', 'min:0'],
            'shots' => ['required', 'array', 'min:1', "max:{$maxShots}"],
            'shots.*.shot_number' => ['required', 'integer', 'min:1'],
            'shots.*.result' => ['required', 'string', Rule::in(['hit', 'miss', 'not_taken'])],
            // See ScoreController::store for the full rationale. Optional
            // batch-wide note threaded into score_audit_logs.reason on
            // every PrsShotScore / PrsStageResult update so the MD's
            // corrections feed has the why, not just the what. Old
            // clients that don't send this still work — the null reason
            // just becomes a "silent" audit row.
            'correction_reason' => ['sometimes', 'nullable', 'string', 'min:3', 'max:500'],
        ]);

        // Authoritative device-lock check. The EnforceDeviceLock middleware on
        // this route already compares the locked stage to the route stage and
        // the locked squad to the body squad_id, but the squad side of that is
        // only as trustworthy as the body. Re-derive the shooter's real squad
        // from the DB so a locked tablet can't score a shooter outside its
        // relay even by sending a matching squad_id.
        $this->enforceDeviceLock($request, $match, [$validated['shooter_id']], [$stage->id]);

        // Server-side guards that match the PRS Vue client's preconditions.
        // The scoring UI already enforces "one row per shot" and "timed
        // stages need a recorded time", but offline submissions, manual
        // API replays, and the native app's request queue can all sneak
        // around the UI — so we re-check the contract here.
        $expectedShots = (int) ($stage->total_shots ?? 0);
        if ($expectedShots > 0 && count($validated['shots']) !== $expectedShots) {
            Log::warning('PRS score rejected: shot count mismatch', [
                'stage_id' => $stage->id,
                'expected' => $expectedShots,
                'received' => count($validated['shots']),
            ]);

            throw ValidationException::withMessages([
                'shots' => ["This stage requires exactly {$expectedShots} shot row(s); received ".count($validated['shots']).'.'],
            ]);
        }

        if (! empty($stage->is_timed_stage) && ($validated['raw_time_seconds'] ?? null) === null) {
            Log::warning('PRS score rejected: timed stage missing time', [
                'stage_id' => $stage->id,
            ]);

            throw ValidationException::withMessages([
                'raw_time_seconds' => ['A recorded time is required for timed stages.'],
            ]);
        }

        $deviceId = $request->header('X-Device-Id', $request->input('device_id'));
        $rawTime = $validated['raw_time_seconds'] ?? null;
        $reason = isset($validated['correction_reason']) && $validated['correction_reason'] !== ''
            ? trim($validated['correction_reason'])
            : null;

        $stageResult = DB::transaction(function () use ($validated, $match, $stage, $user, $deviceId, $rawTime, $request, $reason) {
            $hits = 0;
            $misses = 0;
            $notTaken = 0;

            $existingShots = PrsShotScore::where('shooter_id', $validated['shooter_id'])
                ->where('stage_id', $stage->id)
                ->get()
                ->keyBy('shot_number');

            foreach ($validated['shots'] as $shot) {
                $existingShot = $existingShots->get($shot['shot_number']);
                $oldShotValues = $existingShot?->toArray();

                $savedShot = $existingShot ?? new PrsShotScore([
                    'shooter_id' => $validated['shooter_id'],
                    'stage_id' => $stage->id,
                    'shot_number' => $shot['shot_number'],
                ]);
                $savedShot->fill([
                    'match_id' => $match->id,
                    'result' => $shot['result'],
                    'device_id' => $deviceId,
                    'recorded_at' => now(),
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                ])->save();
                $existingShots->put($shot['shot_number'], $savedShot);

                if ($existingShot && $oldShotValues && ($oldShotValues['result'] ?? '') !== $shot['result']) {
                    ScoreAuditService::logUpdated($match->id, $savedShot, $oldShotValues, $reason, $request);
                } elseif (! $existingShot) {
                    ScoreAuditService::logCreated($match->id, $savedShot, $request);
                }

                match ($shot['result']) {
                    'hit' => $hits++,
                    'miss' => $misses++,
                    default => $notTaken++,
                };
            }

            // Official time = the recorded raw time, capped at the stage par
            // (the hard time limit on the clock). We do NOT bump non-clears to
            // par: dropping a shot is a MISS, not a time-out. The scoring app
            // already records the par time itself when a shooter runs out of
            // time (i.e. leaves shots not-taken), so trusting raw_time here
            // keeps genuine sub-par times intact for the tiebreaker instead of
            // flattening everyone who missed a shot to par — which previously
            // collapsed the Stage-4 timed tiebreaker into a mass tie.
            $officialTime = $rawTime;
            if ($officialTime !== null && $stage->par_time_seconds) {
                $officialTime = min($officialTime, (float) $stage->par_time_seconds);
            }

            $stageResult = PrsStageResult::firstOrNew([
                'shooter_id' => $validated['shooter_id'],
                'stage_id' => $stage->id,
            ]);
            $oldResultValues = $stageResult->exists ? $stageResult->toArray() : null;

            $stageResult->fill([
                'match_id' => $match->id,
                'hits' => $hits,
                'misses' => $misses,
                'not_taken' => $notTaken,
                'raw_time_seconds' => $rawTime,
                'official_time_seconds' => $officialTime,
                'completed_at' => now(),
                'completed_by' => $user->id,
                'updated_by' => $user->id,
            ])->save();

            if ($oldResultValues) {
                ScoreAuditService::logUpdated($match->id, $stageResult, $oldResultValues, $reason, $request);
            } else {
                ScoreAuditService::logCreated($match->id, $stageResult, $request);
            }

            return $stageResult;
        });

        Log::info('PRS score saved', [
            'match_id' => $match->id,
            'stage_id' => $stage->id,
            'shooter_id' => $stageResult->shooter_id,
            'hits' => $stageResult->hits,
            'misses' => $stageResult->misses,
            'time' => $stageResult->raw_time_seconds,
        ]);

        try {
            $shooter = Shooter::find($stageResult->shooter_id);
            if ($shooter) {
                AchievementService::evaluateStageCompletion($match, $stage, $shooter, $stageResult);
            }
        } catch (\Throwable $e) {
            Log::warning('Achievement evaluation failed', ['error' => $e->getMessage()]);
        }

        return response()->json([
            'message' => 'Stage score saved.',
            'stage_result' => [
                'shooter_id' => $stageResult->shooter_id,
                'stage_id' => $stageResult->stage_id,
                'hits' => $stageResult->hits,
                'misses' => $stageResult->misses,
                'not_taken' => $stageResult->not_taken,
                'raw_time_seconds' => $stageResult->raw_time_seconds ? (float) $stageResult->raw_time_seconds : null,
                'official_time_seconds' => $stageResult->official_time_seconds ? (float) $stageResult->official_time_seconds : null,
                'completed_at' => $stageResult->completed_at?->toIso8601String(),
            ],
        ]);
    }

    public function show(Request $request, ShootingMatch $match, TargetSet $stage)
    {
        // Per-shot results include unpublished data — restrict to match staff
        // (score bar) rather than any authenticated Sanctum token.
        abort_unless($request->user()->can('score', $match), 403, 'You are not authorized to view scores for this match.');

        if ($stage->match_id !== $match->id) {
            return response()->json(['message' => 'Stage does not belong to this match.'], 422);
        }

        $results = PrsStageResult::where('match_id', $match->id)
            ->where('stage_id', $stage->id)
            ->get()
            ->map(fn ($r) => [
                'shooter_id' => $r->shooter_id,
                'hits' => $r->hits,
                'misses' => $r->misses,
                'not_taken' => $r->not_taken,
                'raw_time_seconds' => $r->raw_time_seconds ? (float) $r->raw_time_seconds : null,
                'official_time_seconds' => $r->official_time_seconds ? (float) $r->official_time_seconds : null,
                'completed_at' => $r->completed_at?->toIso8601String(),
            ]);

        $shots = PrsShotScore::where('match_id', $match->id)
            ->where('stage_id', $stage->id)
            ->orderBy('shooter_id')
            ->orderBy('shot_number')
            ->get()
            ->groupBy('shooter_id')
            ->map(fn ($group) => $group->map(fn ($s) => [
                'shot_number' => $s->shot_number,
                'result' => $s->result->value,
            ])->values());

        return response()->json([
            'stage_id' => $stage->id,
            'results' => $results,
            'shots' => $shots,
        ]);
    }
}
