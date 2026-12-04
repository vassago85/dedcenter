<?php

namespace Database\Seeders;

use App\Enums\MatchStatus;
use App\Models\Gong;
use App\Models\MatchCategory;
use App\Models\MatchDivision;
use App\Models\MatchRegistration;
use App\Models\Organization;
use App\Models\Shooter;
use App\Models\ShootingMatch;
use App\Models\Squad;
use App\Models\StageTarget;
use App\Models\TargetSet;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * PPRC Centerfire Club Match — Saturday, 5 December 2026 — Legends Adventure
 * Farm, Rayton.
 *
 * PRS scoring: 1 point per impact, no partial points, match total 40 across
 * 5 stages × 8 shots. Par time 105 s on every stage. Stage 5 ("Gate") is
 * the timed tie-breaker — equal impact totals are ranked by lower Stage 5
 * time, so it is the only stage flagged is_timed_stage / is_tiebreaker.
 *
 * The DeadCenter PRS model treats each Gong as a single shot slot in the
 * stage's shot sequence, so a stage's total_shots always equals its gong
 * count. Each gong carries the physical target it represents (shape, mm
 * size, distance, mil) so the on-phone stage reference shows the real COF.
 *
 * Roster: 19 shooters across 3 squads (Squad 1–3) exactly per the Impact
 * entries export. Only one division — "Overall" — is seeded; the export's
 * Senior flag is intentionally not mapped to a category for this match
 * (MD preference).
 *
 * Re-running wipes and rebuilds this match's divisions, squads, roster and
 * target sets so the seeder is idempotent. It never touches scores.
 */
class PprcCenterfireLegends20261205Seeder extends Seeder
{
    public function run(): void
    {
        $owner = User::where('email', 'paul@charsley.co.za')->first()
            ?? User::where('role', 'owner')->first();

        if (! $owner) {
            $this->command?->error('No paul@charsley.co.za or owner user found; aborting.');
            return;
        }

        $org = Organization::firstOrCreate(
            ['slug' => 'pretoria-precision-rifle-club'],
            [
                'name' => 'Pretoria Precision Rifle Club',
                'type' => 'club',
                'status' => 'active',
                'created_by' => $owner->id,
                'province' => 'Gauteng',
            ]
        );

        $org->admins()->syncWithoutDetaching([
            $owner->id => [
                'is_owner' => true,
                'is_match_director' => true,
                'is_range_officer' => true,
                'is_shooter' => false,
            ],
        ]);

        $matchName = 'PPRC Centerfire Club Match — 5 December 2026';

        DB::transaction(function () use ($owner, $org, $matchName) {
            $match = ShootingMatch::firstOrNew([
                'organization_id' => $org->id,
                'name' => $matchName,
            ]);

            $isNew = ! $match->exists;

            $match->date = '2026-12-05';
            $match->location = 'Legends Adventure Farm, Rayton';
            $match->status = MatchStatus::Ready;
            $match->scoring_type = 'prs';
            $match->scores_published = false;
            $match->concurrent_relays = 1;
            $match->max_squad_size = 8;
            $match->entry_fee = 0;
            $match->self_squadding_enabled = false;
            $match->royal_flush_enabled = false;
            $match->side_bet_enabled = false;
            $match->notes = 'PPRC Centerfire Club Match at Legends Adventure Farm, Rayton. PRS scoring — 1 point per impact, no partial points, match total 40 (5 stages × 8 shots). Par time 105 s on all stages. Stage 5 "Gate" is the timed tie-breaker: equal impact totals are ranked by lower Stage 5 time. Roster imported from Impact entries export.';
            $match->created_by = $owner->id;
            $match->save();

            $this->command?->info(($isNew ? 'Created' : 'Updated')." match [{$match->id}] {$match->name}.");

            // Wipe roster + classification so re-seeding is idempotent.
            // Order matters: shooters FK both squads and divisions, so they
            // must go before either is removed.
            foreach ($match->squads()->get() as $existingSquad) {
                $existingSquad->shooters()->delete();
            }
            $match->squads()->delete();
            MatchDivision::where('match_id', $match->id)->delete();
            MatchCategory::where('match_id', $match->id)->delete();

            // Single division — "Overall" — per MD direction for this match.
            // The export carries a Senior flag on 4 shooters but it is
            // intentionally not mapped to a category.
            $overallDivisionId = MatchDivision::create([
                'match_id' => $match->id,
                'name' => 'Overall',
                'sort_order' => 1,
            ])->id;

            // Wipe & rebuild stages so re-seeding is idempotent.
            foreach ($match->targetSets as $existing) {
                $existing->gongs()->delete();
                $existing->delete();
            }

            foreach ($this->stages() as $i => $stage) {
                $ts = TargetSet::create([
                    'match_id' => $match->id,
                    'label' => $stage['label'],
                    'distance_meters' => 0,
                    'distance_multiplier' => 1,
                    'sort_order' => $i + 1,
                    'stage_number' => $i + 1,
                    'total_shots' => count($stage['targets']),
                    'par_time_seconds' => 105.0,
                    'is_timed_stage' => $stage['timed'] ?? false,
                    'is_tiebreaker' => $stage['tiebreaker'] ?? false,
                    'notes' => $stage['brief'],
                ]);

                foreach ($stage['targets'] as $j => $targetKey) {
                    $t = $stage['targetMap'][$targetKey];
                    $position = $stage['positions'][$j];
                    $label = "P{$position} · {$t['label']}";

                    Gong::create([
                        'target_set_id' => $ts->id,
                        'number' => $j + 1,
                        'label' => $label,
                        'multiplier' => 1.00,
                        'distance_meters' => $t['dist'],
                        'target_size_mm' => $t['mm'],
                        'target_size' => "{$t['mm']} mm {$t['shape']} @ {$t['dist']} m · {$t['mil']} mil",
                    ]);

                    // Mirror each shot slot as a StageTarget so the scoring
                    // app's per-shot "Target Info" reference shows the real
                    // COF (target name, distance, size, mil) on the scorer's
                    // phone.
                    StageTarget::create([
                        'stage_id' => $ts->id,
                        'sequence_number' => $j + 1,
                        'target_name' => $label,
                        'target_reference' => $t['shape'],
                        'distance_meters' => $t['dist'],
                        'target_size_mm' => $t['mm'],
                        'target_size_mrad' => $t['mil'],
                    ]);
                }
            }

            $total = $match->targetSets()->sum('total_shots');
            $this->command?->info("5 stages seeded, {$total} shots total (Stage 5 = timed tie-breaker).");

            // Squads + roster. Squad layout + shooter emails come from the
            // Impact entries export (export (5).csv). All shooters go into
            // the Overall division. Where a DeadCenter account exists for
            // the registered email we link it, so scoring, claims and
            // post-match reports resolve to the real user; walk-ins stay
            // unlinked via an @import.invalid placeholder.
            $linked = 0;
            foreach ($this->roster() as $squadIndex => $squadData) {
                $squad = Squad::create([
                    'match_id' => $match->id,
                    'name' => $squadData['name'],
                    'sort_order' => $squadIndex + 1,
                    'max_capacity' => 8,
                ]);

                foreach ($squadData['shooters'] as $sIndex => $sh) {
                    $user = User::whereRaw('LOWER(email) = ?', [strtolower($sh['email'])])->first();
                    if ($user) {
                        $linked++;
                    } else {
                        // Every shooter must resolve to a user so podium /
                        // achievement badges have somewhere to land. When
                        // no real account matches, attach an import
                        // placeholder — it surfaces as "awaiting claim" and
                        // transfers to the real profile once claimed.
                        $user = $this->placeholderUser($match, $sh['name'], $squadIndex * 100 + $sIndex);
                    }

                    Shooter::create([
                        'squad_id' => $squad->id,
                        'name' => $sh['name'],
                        'match_division_id' => $overallDivisionId,
                        'user_id' => $user->id,
                        'sort_order' => $sIndex + 1,
                        'status' => 'active',
                    ]);

                    // The MD / org dashboards + match hub count
                    // match_registrations, not shooters, so each entered
                    // shooter needs a confirmed registration row for the
                    // "N registered" badges and the Reports pipeline to
                    // report the right numbers. firstOrCreate is used so
                    // re-seeding never clobbers a real registration that
                    // may already carry equipment / payment data.
                    MatchRegistration::firstOrCreate(
                        ['match_id' => $match->id, 'user_id' => $user->id],
                        [
                            'payment_status' => 'confirmed',
                            'payment_reference' => MatchRegistration::generatePaymentReference($user),
                            'amount' => 0,
                            'is_free_entry' => true,
                        ]
                    );
                }
            }

            $shooterCount = Shooter::whereHas('squad', fn ($q) => $q->where('match_id', $match->id))->count();
            $registrationCount = MatchRegistration::where('match_id', $match->id)->count();
            $this->command?->info("{$shooterCount} shooters seeded across {$match->squads()->count()} squads ({$linked} linked to existing accounts).");
            $this->command?->info("{$registrationCount} match registrations in place (confirmed, free entry).");
            $this->command?->info("Scoreboard URL: /scoreboard/{$match->id}");
        });
    }

    /**
     * Create (or reuse) an import placeholder account for a shooter with no
     * real DeadCenter login yet. Uses the platform-standard @import.invalid
     * email so isImportPlaceholder() reports true, the scoreboard keeps
     * showing "Claim your result", and any badges transfer to the real
     * account on claim approval.
     */
    private function placeholderUser(ShootingMatch $match, string $name, int $index): User
    {
        $hash = substr(hash('sha256', $match->id.'|'.$name.'|'.$index), 0, 20);
        $email = sprintf('pprc.m%d.n%s%s', $match->id, $hash, User::IMPORT_PLACEHOLDER_EMAIL_SUFFIX);

        $user = User::where('email', $email)->first();
        if ($user) {
            return $user;
        }

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'role' => 'shooter',
            'accepted_terms_at' => now(),
        ]);
        $user->forceFill(['email_verified_at' => null])->save();

        return $user;
    }

    /**
     * Squad roster from the Impact entries export (Downloads/export (5).csv).
     * All 19 shooters registered as division "Overall". `email` is used to
     * link an existing DeadCenter account when one is present.
     *
     * @return array<int,array{name:string,shooters:array<int,array{name:string,email:string}>}>
     */
    private function roster(): array
    {
        return [
            [
                'name' => 'Squad 1',
                'shooters' => [
                    ['name' => 'Andre PJ van der Westhuizen', 'email' => 'andre_pj@me.com'],
                    ['name' => 'Corne Zwart',                 'email' => 'cornezwart74@gmail.com'],
                    ['name' => 'Eugene Dreyer',               'email' => 'edreyer@lantic.net'],
                    ['name' => 'Lee Thompson',                'email' => 'thompsonlee01@gmail.com'],
                    // Paul's DeadCenter account is paul@charsley.co.za; his
                    // Impact entries row used a different gmail address which
                    // doesn't exist as a User on prod, so the first run of
                    // this seeder linked his shooter row to an @import.invalid
                    // placeholder and his MD/"My Matches" views couldn't see
                    // the match. Mapping here goes to the real account.
                    ['name' => 'Paul Charsley',               'email' => 'paul@charsley.co.za'],
                    ['name' => 'Reinier Kuschke',             'email' => 'kuschke.reinier@gmail.com'],
                ],
            ],
            [
                'name' => 'Squad 2',
                'shooters' => [
                    ['name' => 'AJ Spamers',        'email' => 'aj@eagle-equipment.co.za'],
                    ['name' => 'Brendan De Clercq', 'email' => 'brendan.snoek@gmail.com'],
                    ['name' => 'Michael Andrews',   'email' => 'stixandrews@gmail.com'],
                    ['name' => 'Neville Glynn',     'email' => 'nevz84@gmail.com'],
                    ['name' => "O'Kennedy Smit",    'email' => 'okennedy.smit@gmail.com'],
                    ['name' => 'Sean Swarts',       'email' => 'seanswarts@gmail.com'],
                ],
            ],
            [
                'name' => 'Squad 3',
                'shooters' => [
                    ['name' => 'Cornel Combrinck', 'email' => 'cornelcombrinck@gmail.com'],
                    ['name' => 'Danie Du Preez',   'email' => 'drdp@absamail.co.za'],
                    ['name' => 'Ian Carr',         'email' => 'tomanyusers@gmail.com'],
                    ['name' => 'Muis Van As',      'email' => 'muisvanas@gmail.com'],
                    ['name' => 'Ruan du Plessis',  'email' => 'ruandup@rocketmail.com'],
                    ['name' => 'Ruan Merry',       'email' => 'ruanmerry008@gmail.com'],
                    ['name' => 'Werner Koen',      'email' => 'cpo.wmkoen@gmail.com'],
                ],
            ],
        ];
    }

    /**
     * Course of fire per the MD's stage brief (extracted via Claude JSON).
     * Each stage's `targets` list defines the per-shot sequence of target
     * keys, which look up into `targetMap` for the physical target spec.
     * `positions` is the shooter position index per shot (1-based). mils
     * are size_mm / distance_m rounded to 0.01 mrad.
     *
     * @return array<int,array{label:string,timed?:bool,tiebreaker?:bool,brief:string,positions:array<int,int>,targets:array<int,string>,targetMap:array<string,array{label:string,shape:string,mm:int,dist:int,mil:float}>}>
     */
    private function stages(): array
    {
        return [
            [
                'label' => 'Stage 1 — Christmas Tree',
                'brief' => 'A-Frame — 8 rounds. 4 positions on timber A-frame (middle left, top left, top right, middle right). Big (T1) then small (T2) per position. Targets Ref 7 @ 414 m: T1 square 300 mm (0.73 mil), T2 round 250 mm (0.60 mil). Par 105 s.',
                'positions' => [1, 1, 2, 2, 3, 3, 4, 4],
                'targets'   => ['T1', 'T2', 'T1', 'T2', 'T1', 'T2', 'T1', 'T2'],
                'targetMap' => [
                    'T1' => ['label' => 'T1 (big)',   'shape' => 'square', 'mm' => 300, 'dist' => 414, 'mil' => 0.73],
                    'T2' => ['label' => 'T2 (small)', 'shape' => 'circle', 'mm' => 250, 'dist' => 414, 'mil' => 0.60],
                ],
            ],
            [
                'label' => 'Stage 2 — Tyres',
                'brief' => 'Earthmover Tyres — 8 rounds. 2 positions, one per tyre. T1 twice then T2 (jackal) twice per position; finish P1 before P2. T1 Ref 66 square 300 mm @ 405 m (0.74 mil). T2 "jackal" Ref 13 silhouette 600×200 mm @ 500 m — 0.40 mil on the 200 mm vertical. Par 105 s.',
                'positions' => [1, 1, 1, 1, 2, 2, 2, 2],
                'targets'   => ['T1', 'T1', 'T2', 'T2', 'T1', 'T1', 'T2', 'T2'],
                'targetMap' => [
                    'T1' => ['label' => 'T1',          'shape' => 'square',     'mm' => 300, 'dist' => 405, 'mil' => 0.74],
                    'T2' => ['label' => 'T2 (jackal)', 'shape' => 'silhouette', 'mm' => 200, 'dist' => 500, 'mil' => 0.40],
                ],
            ],
            [
                'label' => 'Stage 3 — PRS Barricade',
                'brief' => 'Stepped PRS Barricade — 8 rounds. 4 step positions (top step not used). Big (T1) then small (T2) per position. Targets Ref 3 @ 502 m: T1 square 300 mm (0.60 mil), T2 round 250 mm (0.50 mil). Par 105 s.',
                'positions' => [1, 1, 2, 2, 3, 3, 4, 4],
                'targets'   => ['T1', 'T2', 'T1', 'T2', 'T1', 'T2', 'T1', 'T2'],
                'targetMap' => [
                    'T1' => ['label' => 'T1 (big)',   'shape' => 'square', 'mm' => 300, 'dist' => 502, 'mil' => 0.60],
                    'T2' => ['label' => 'T2 (small)', 'shape' => 'circle', 'mm' => 250, 'dist' => 502, 'mil' => 0.50],
                ],
            ],
            [
                'label' => 'Stage 4 — Cable Spool',
                'brief' => 'Cable Spool — 8 rounds, single position on top of the spool. Double-tap each plate big to small on the Ref 17 rack @ 503 m: T1 square 500 mm (0.99 mil), T2 square 300 mm (0.60 mil), T3 square 200 mm (0.40 mil), T4 square 150 mm (0.30 mil). Par 105 s.',
                'positions' => [1, 1, 1, 1, 1, 1, 1, 1],
                'targets'   => ['T1', 'T1', 'T2', 'T2', 'T3', 'T3', 'T4', 'T4'],
                'targetMap' => [
                    'T1' => ['label' => 'T1 (500)', 'shape' => 'square', 'mm' => 500, 'dist' => 503, 'mil' => 0.99],
                    'T2' => ['label' => 'T2 (300)', 'shape' => 'square', 'mm' => 300, 'dist' => 503, 'mil' => 0.60],
                    'T3' => ['label' => 'T3 (200)', 'shape' => 'square', 'mm' => 200, 'dist' => 503, 'mil' => 0.40],
                    'T4' => ['label' => 'T4 (150)', 'shape' => 'square', 'mm' => 150, 'dist' => 503, 'mil' => 0.30],
                ],
            ],
            [
                'label' => 'Stage 5 — Gate',
                'timed' => true,
                'tiebreaker' => true,
                'brief' => 'Gate (left panel) — 8 rounds — TIMED TIE-BREAKER. 8 positions on the left panel: left column P1-P3, middle column P6-P8, right edge P4 (top) / P5 (lower). 1 shot per position. Target Ref 6 diamond 400 mm @ 585 m (0.68 mil). Par 105 s; time defaults to 105.00 on a time-out.',
                'positions' => [1, 2, 3, 4, 5, 6, 7, 8],
                'targets'   => ['T1', 'T1', 'T1', 'T1', 'T1', 'T1', 'T1', 'T1'],
                'targetMap' => [
                    'T1' => ['label' => 'T1 (diamond)', 'shape' => 'diamond', 'mm' => 400, 'dist' => 585, 'mil' => 0.68],
                ],
            ],
        ];
    }
}
