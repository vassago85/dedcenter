<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\ShootingMatch;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authoritative tablet device-lock enforcement for score + correction writes.
 *
 * Tablets on the range get "locked" to a squad or stage by the match director.
 * The lock *target* the device claims arrives in the X-Device-Lock-Squad /
 * X-Device-Lock-Stage headers — the server keeps no per-device lock state, so
 * which squad/stage a device claims is unavoidably client-supplied (same as the
 * EnforceDeviceLock middleware). What this trait adds over that advisory check
 * is that the shooter -> squad mapping is read from the database, so a locked
 * tablet can only write rows for shooters that genuinely sit in its claimed
 * squad (or shots on its claimed stage) — forging the request body cannot widen
 * that set. Offline-first scoring still works because the Vue scoring stores
 * replay the same headers when a queued write drains.
 *
 * This is not an access-control boundary: real authorization lives in
 * ShootingMatchPolicy::score. This is the "honest tablet, correct squad/stage"
 * guard that keeps a locked device from spilling writes onto the wrong relay.
 */
trait EnforcesDeviceLock
{
    /**
     * @param  array<int|string>  $shooterIds  shooter ids this write touches
     * @param  array<int|string>  $stageIds  stage (target set) ids this write touches
     */
    protected function enforceDeviceLock(
        Request $request,
        ShootingMatch $match,
        array $shooterIds = [],
        array $stageIds = [],
    ): void {
        $mode = $match->device_lock_mode ?? 'open';

        if ($mode === 'locked_to_squad') {
            $this->enforceSquadLock($request, $match, $shooterIds);
        } elseif ($mode === 'locked_to_stage') {
            $this->enforceStageLock($request, $stageIds);
        }
    }

    /**
     * @param  array<int|string>  $shooterIds
     */
    private function enforceSquadLock(Request $request, ShootingMatch $match, array $shooterIds): void
    {
        $lockedSquadId = $request->header('X-Device-Lock-Squad');

        // No squad declared by the device => nothing to enforce (advisory).
        if (! is_numeric($lockedSquadId)) {
            return;
        }
        $lockedSquadId = (int) $lockedSquadId;

        $shooterIds = array_values(array_unique(array_filter(
            array_map('intval', $shooterIds)
        )));
        if (empty($shooterIds)) {
            return;
        }

        // Authoritative: a shooter is in bounds only if the DB puts them in the
        // locked squad. The request body can't talk its way around this.
        $outOfSquad = $match->shooters()
            ->whereIn('shooters.id', $shooterIds)
            ->where('shooters.squad_id', '!=', $lockedSquadId)
            ->exists();

        if ($outOfSquad) {
            $this->denyDeviceLock('Device is locked to a different squad.');
        }
    }

    /**
     * @param  array<int|string>  $stageIds
     */
    private function enforceStageLock(Request $request, array $stageIds): void
    {
        $lockedStageId = $request->header('X-Device-Lock-Stage');

        if (! is_numeric($lockedStageId)) {
            return;
        }
        $lockedStageId = (int) $lockedStageId;

        foreach ($stageIds as $stageId) {
            if ((int) $stageId !== $lockedStageId) {
                $this->denyDeviceLock('Device is locked to a different stage.');
            }
        }
    }

    /**
     * Reject with a 403 that is tagged `device_lock` so clients can tell an
     * advisory lock refusal apart from a real authorization 403 (e.g. the
     * scorer losing `score` ability) and handle them differently.
     */
    private function denyDeviceLock(string $message): void
    {
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'device_lock' => true,
        ], Response::HTTP_FORBIDDEN));
    }
}
