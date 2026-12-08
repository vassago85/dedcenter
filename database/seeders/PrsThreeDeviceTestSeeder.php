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
use App\Models\TargetSet;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Three-device PRS test match.
 *
 * Config — one squad per tablet so a 3-device lab run exercises the full
 * cross-device sync surface:
 *  - PRS scoring
 *  - 3 squads × 6 shooters = 18 placeholder shooters
 *  - 3 stages × 8 shots
 *  - All stages timed, 120 s par. Stage 3 is the tiebreaker.
 *  - Paul is owner / created_by, NOT on the roster.
 *  - Reinier Kuschke is seeded as a platform owner (and PPRC owner) so he
 *    can score this match. He is not on the roster. See ReinierKuschkeOwnerSeeder.
 *
 * Re-running wipes and rebuilds this match's stages, squads, and shooters
 * so you can seed, bash on it from three devices, "Delete Forever" the
 * match in the admin UI, re-seed, repeat. Users created for the shooters
 * are reused across re-runs (they're keyed on `@import.invalid` emails).
 *
 * Run with:
 *     php artisan db:seed --class=PrsThreeDeviceTestSeeder
 */
class PrsThreeDeviceTestSeeder extends Seeder
{
    public function run(): void
    {
        $paul = User::where('email', 'paul@charsley.co.za')->first()
            ?? User::where('role', 'owner')->first();

        if (! $paul) {
            $this->command?->error('No user paul@charsley.co.za or owner found; aborting.');
            return;
        }

        $org = Organization::firstOrCreate(
            ['slug' => 'pretoria-precision-rifle-club'],
            [
                'name' => 'Pretoria Precision Rifle Club',
                'type' => 'club',
                'status' => 'active',
                'created_by' => $paul->id,
            ]
        );

        $org->admins()->syncWithoutDetaching([
            $paul->id => [
                'is_owner' => true,
                'is_match_director' => true,
                'is_range_officer' => true,
                'is_shooter' => false,
            ],
        ]);

        $matchName = 'PRS 3-Device Test — 3 stages × 8 shots × 3 squads';

        DB::transaction(function () use ($paul, $org, $matchName) {
            $match = ShootingMatch::firstOrNew([
                'organization_id' => $org->id,
                'name' => $matchName,
            ]);

            $isNew = ! $match->exists;

            $match->date = now()->toDateString();
            $match->location = 'PPRC Range — 3-device lab';
            $match->status = MatchStatus::Active;
            $match->scoring_type = 'prs';
            $match->scores_published = true;
            // Three squads scoring in parallel, one tablet each.
            $match->concurrent_relays = 3;
            $match->max_squad_size = 6;
            $match->entry_fee = 0;
            $match->self_squadding_enabled = false;
            $match->royal_flush_enabled = false;
            $match->side_bet_enabled = false;
            // Locking each tablet to its squad is the realistic lab setup —
            // it catches any accidental cross-squad score bleed that showed
            // up at the PPRC match on 5 Dec.
            $match->device_lock_mode = 'locked_to_squad';
            $match->notes = 'Three-device PRS test — Squad 1 = Device 1, Squad 2 = Device 2, Squad 3 = Device 3. Stage 3 is the tiebreaker (120 s par). All stages timed. Paul is owner, not a shooter.';
            $match->created_by = $paul->id;
            $match->save();

            $this->command?->info(($isNew ? 'Created' : 'Updated')." match [{$match->id}] {$match->name}.");

            $divOpen    = MatchDivision::firstOrCreate(['match_id' => $match->id, 'name' => 'Open'],    ['sort_order' => 1]);
            $divFactory = MatchDivision::firstOrCreate(['match_id' => $match->id, 'name' => 'Factory'], ['sort_order' => 2]);
            $divLimited = MatchDivision::firstOrCreate(['match_id' => $match->id, 'name' => 'Limited'], ['sort_order' => 3]);

            $catOverall = MatchCategory::firstOrCreate(
                ['match_id' => $match->id, 'slug' => 'overall'],
                ['name' => 'Overall', 'sort_order' => 1]
            );

            // Wipe and rebuild stages so re-seeding is idempotent.
            foreach ($match->targetSets as $existing) {
                $existing->gongs()->delete();
                $existing->delete();
            }

            // 3 stages × 8 shots. Distances spread so a tiebreaker on
            // Stage 3 has something to distinguish on. Target labels are
            // T1..T8 — matches the PRS shot-number UI.
            $stages = [
                [
                    'label' => 'Stage 1 — Prone 300–500m',
                    'par' => 120.0,
                    'timed' => true,
                    'tiebreaker' => false,
                    'distances' => [300, 325, 350, 400, 425, 450, 475, 500],
                ],
                [
                    'label' => 'Stage 2 — Barricade 400–600m',
                    'par' => 120.0,
                    'timed' => true,
                    'tiebreaker' => false,
                    'distances' => [400, 425, 450, 475, 500, 525, 575, 600],
                ],
                [
                    'label' => 'Stage 3 — Positional 500–800m (Tiebreaker)',
                    'par' => 120.0,
                    'timed' => true,
                    'tiebreaker' => true,
                    'distances' => [500, 550, 600, 650, 700, 725, 775, 800],
                ],
            ];

            foreach ($stages as $i => $stage) {
                $ts = TargetSet::create([
                    'match_id' => $match->id,
                    'label' => $stage['label'],
                    'distance_meters' => 0,
                    'distance_multiplier' => 1,
                    'sort_order' => $i + 1,
                    'is_tiebreaker' => $stage['tiebreaker'],
                    'par_time_seconds' => $stage['par'],
                    'total_shots' => count($stage['distances']),
                    'stage_number' => $i + 1,
                    'is_timed_stage' => $stage['timed'],
                ]);

                foreach ($stage['distances'] as $j => $distance) {
                    $size = $distance >= 600 ? '1 MOA' : ($distance >= 450 ? '1.5 MOA' : '2 MOA');
                    Gong::create([
                        'target_set_id' => $ts->id,
                        'number' => $j + 1,
                        'label' => 'T'.($j + 1),
                        'multiplier' => 1.00,
                        'distance_meters' => $distance,
                        'target_size' => $size,
                    ]);
                }
            }

            // Wipe and rebuild squads/shooters so re-seeding is idempotent.
            Squad::where('match_id', $match->id)->get()->each(function (Squad $squad) {
                $squad->shooters()->delete();
                $squad->delete();
            });

            $squads = [];
            for ($s = 1; $s <= 3; $s++) {
                $squads[$s] = Squad::create([
                    'match_id' => $match->id,
                    'name' => "Squad {$s}",
                    'sort_order' => $s,
                    'max_capacity' => 6,
                ]);
            }

            // 18 placeholder shooters — stable names so the tester can
            // predict which row they're scoring on each device.
            $divisions = [$divOpen, $divFactory, $divLimited];
            $calibers = ['6.5 Creedmoor', '6 Dasher', '6 GT', '308 Win', '6.5 PRC', '284 Shehane'];

            $bibNumber = 1;

            for ($s = 1; $s <= 3; $s++) {
                for ($p = 1; $p <= 6; $p++) {
                    $name = "Test Shooter S{$s}-P{$p}";
                    $caliber = $calibers[($p - 1) % count($calibers)];
                    $division = $divisions[($p - 1) % count($divisions)];

                    $slug = Str::slug($name, '.');
                    $email = "test.prs3.{$slug}@import.invalid";

                    $user = User::where('email', $email)->first();
                    if (! $user) {
                        $user = User::create([
                            'name' => $name,
                            'email' => $email,
                            'password' => bcrypt(Str::random(32)),
                        ]);
                    }

                    $reg = MatchRegistration::firstOrCreate(
                        ['match_id' => $match->id, 'user_id' => $user->id],
                        [
                            'payment_status' => 'confirmed',
                            'payment_reference' => MatchRegistration::generatePaymentReference($user),
                            'amount' => 0,
                            'is_free_entry' => true,
                        ]
                    );
                    if (empty($reg->caliber)) {
                        $reg->caliber = $caliber;
                        $reg->save();
                    }

                    $shooter = Shooter::create([
                        'squad_id' => $squads[$s]->id,
                        'name' => "{$name} — {$caliber}",
                        'user_id' => $user->id,
                        'bib_number' => 'T3-' . str_pad((string) $bibNumber, 2, '0', STR_PAD_LEFT),
                        'match_division_id' => $division->id,
                        'sort_order' => $p,
                        'status' => 'active',
                    ]);
                    $shooter->categories()->syncWithoutDetaching([$catOverall->id]);

                    $bibNumber++;
                }
            }

            $this->command?->info('Organization: Pretoria Precision Rifle Club (PPRC).');
            $this->command?->info('Match ID: ' . $match->id);
            $this->command?->info('Squads: Squad 1 (S1-P1..S1-P6), Squad 2 (S2-*), Squad 3 (S3-*).');
            $this->command?->info('Stages: 3 × 8 shots, all timed with 120 s par, Stage 3 is the tiebreaker.');
            $this->command?->info('Device lock: locked_to_squad — each tablet should pick its own squad.');
            $this->command?->info("Scoreboard URL: /scoreboard/{$match->id}");
        });

        $this->call(ReinierKuschkeOwnerSeeder::class);
    }
}
