<?php

use App\Models\Gong;
use App\Models\Organization;
use App\Models\Shooter;
use App\Models\ShootingMatch;
use App\Models\Squad;
use App\Models\TargetSet;
use App\Models\User;
use Database\Seeders\PrsThreeDeviceTestSeeder;
use Database\Seeders\ReinierKuschkeOwnerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

/*
 * Smoke-check the three-device seeder so the next person who "just runs it"
 * before a lab session gets a clear signal if something drifts. Not a
 * perfectionist test — just the invariants the seeder promises in its
 * docblock.
 */

it('seeds a PRS match with 3 squads × 6 shooters and 3 stages × 8 shots', function () {
    User::factory()->create(['email' => 'paul@charsley.co.za']);

    $this->seed(PrsThreeDeviceTestSeeder::class);

    $match = ShootingMatch::where('name', 'like', 'PRS 3-Device Test%')->first();
    expect($match)->not->toBeNull();
    expect($match->scoring_type)->toBe('prs');
    expect($match->device_lock_mode)->toBe('locked_to_squad');
    expect($match->max_squad_size)->toBe(6);
    expect($match->concurrent_relays)->toBe(3);

    $squads = Squad::where('match_id', $match->id)->orderBy('sort_order')->get();
    expect($squads)->toHaveCount(3);
    foreach ($squads as $i => $squad) {
        expect($squad->name)->toBe('Squad '.($i + 1));
        expect($squad->shooters()->count())->toBe(6);
    }

    expect(Shooter::whereIn('squad_id', $squads->pluck('id'))->count())->toBe(18);

    $stages = TargetSet::where('match_id', $match->id)->orderBy('sort_order')->get();
    expect($stages)->toHaveCount(3);
    foreach ($stages as $stage) {
        expect($stage->total_shots)->toBe(8);
        expect($stage->is_timed_stage)->toBeTrue();
        expect((float) $stage->par_time_seconds)->toBe(120.0);
        expect(Gong::where('target_set_id', $stage->id)->count())->toBe(8);
    }
    // Only stage 3 is the tiebreaker.
    expect($stages[0]->is_tiebreaker)->toBeFalse();
    expect($stages[1]->is_tiebreaker)->toBeFalse();
    expect($stages[2]->is_tiebreaker)->toBeTrue();

    $reinier = User::where('email', ReinierKuschkeOwnerSeeder::EMAIL)->first();
    expect($reinier)->not->toBeNull();
    expect($reinier->role)->toBe('owner');
    expect($reinier->hasVerifiedEmail())->toBeTrue();
    expect($reinier->can('score', $match))->toBeTrue();
    expect($reinier->isOrgOwner($match->organization))->toBeTrue();
    expect($match->staff()->where('users.id', $reinier->id)->where('match_staff.role', 'match_director')->exists())->toBeTrue();
    expect(Shooter::where('user_id', $reinier->id)->whereIn('squad_id', $squads->pluck('id'))->exists())->toBeFalse();
});

it('promotes an existing Reinier account without resetting his password or the match', function () {
    User::factory()->create(['email' => 'paul@charsley.co.za']);
    $existing = User::factory()->create([
        'name' => 'Reinier',
        'email' => 'Kuschke.Reinier@gmail.com',
        'password' => 'already-set',
        'role' => 'shooter',
    ]);

    $this->seed(PrsThreeDeviceTestSeeder::class);

    $existing->refresh();
    expect($existing->role)->toBe('owner');
    expect($existing->name)->toBe(ReinierKuschkeOwnerSeeder::NAME);
    expect($existing->email)->toBe('Kuschke.Reinier@gmail.com');
    expect(Hash::check('already-set', $existing->password))->toBeTrue();
    expect(Hash::check(ReinierKuschkeOwnerSeeder::PASSWORD, $existing->password))->toBeFalse();

    $match = ShootingMatch::where('name', ReinierKuschkeOwnerSeeder::MATCH_NAME)->first();
    expect($existing->can('score', $match))->toBeTrue();
    expect(Shooter::whereIn('squad_id', Squad::where('match_id', $match->id)->pluck('id'))->count())->toBe(18);
});

it('re-running the seeder is idempotent (same counts, same match row)', function () {
    User::factory()->create(['email' => 'paul@charsley.co.za']);

    $this->seed(PrsThreeDeviceTestSeeder::class);
    $firstId = ShootingMatch::where('name', 'like', 'PRS 3-Device Test%')->value('id');

    $this->seed(PrsThreeDeviceTestSeeder::class);
    $secondId = ShootingMatch::where('name', 'like', 'PRS 3-Device Test%')->value('id');

    expect($secondId)->toBe($firstId);
    expect(ShootingMatch::where('name', 'like', 'PRS 3-Device Test%')->count())->toBe(1);
    expect(Squad::where('match_id', $firstId)->count())->toBe(3);
    expect(Shooter::whereIn('squad_id', Squad::where('match_id', $firstId)->pluck('id'))->count())->toBe(18);
    expect(TargetSet::where('match_id', $firstId)->count())->toBe(3);
});

it('uses an existing PPRC org when one is already there, instead of making a second one', function () {
    $paul = User::factory()->create(['email' => 'paul@charsley.co.za']);
    Organization::create([
        'slug' => 'pretoria-precision-rifle-club',
        'name' => 'Pretoria Precision Rifle Club',
        'type' => 'club',
        'status' => 'active',
        'created_by' => $paul->id,
    ]);

    $this->seed(PrsThreeDeviceTestSeeder::class);

    expect(Organization::where('slug', 'pretoria-precision-rifle-club')->count())->toBe(1);
});
