<?php

namespace Database\Seeders;

use App\Models\Organization;
use App\Models\ShootingMatch;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Reinier Kuschke — platform owner who can score the latest PRS test match.
 *
 * Does not touch squads, stages, or scores. Safe to run against a match
 * that is already in use.
 *
 * First create sets the password below. Later runs leave an existing
 * password alone and only lift the role / org ownership / match-team seat.
 *
 *     php artisan db:seed --class=ReinierKuschkeOwnerSeeder
 */
class ReinierKuschkeOwnerSeeder extends Seeder
{
    public const EMAIL = 'kuschke.reinier@gmail.com';

    public const NAME = 'Reinier Kuschke';

    public const PASSWORD = 'Reinier-Test-2026';

    public const ORG_SLUG = 'pretoria-precision-rifle-club';

    public const MATCH_NAME = 'PRS 3-Device Test — 3 stages × 8 shots × 3 squads';

    public function run(): void
    {
        $created = false;
        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [self::EMAIL])
            ->first();

        if (! $user) {
            $created = true;
            $user = User::create([
                'name' => self::NAME,
                'email' => self::EMAIL,
                'password' => self::PASSWORD,
                'role' => 'owner',
            ]);
        }

        $user->forceFill([
            'name' => self::NAME,
            'role' => 'owner',
            'email_verified_at' => $user->email_verified_at ?? now(),
            'accepted_terms_at' => $user->accepted_terms_at ?? now(),
            'onboarded_at' => $user->onboarded_at ?? now(),
        ])->save();

        $match = $this->resolveTestMatch();

        foreach ($this->organizationsFor($match) as $org) {
            $this->grantOrgOwnership($org, $user);
        }

        if ($match) {
            $already = $match->staff()->where('users.id', $user->id)->exists();
            if ($already) {
                $match->staff()->updateExistingPivot($user->id, ['role' => 'match_director']);
            } else {
                $match->staff()->attach($user->id, ['role' => 'match_director']);
            }
        }

        $user = $user->fresh();

        if ($created) {
            $this->command?->info('Created '.self::NAME.' ('.self::EMAIL.'). Sign-in password: '.self::PASSWORD);
        } else {
            $this->command?->info('Promoted existing '.self::EMAIL.' to owner. Password left unchanged.');
        }

        if ($match) {
            $canScore = $user->can('score', $match);
            $this->command?->info("Match [{$match->id}] {$match->name} — can score: ".($canScore ? 'yes' : 'no'));
        } else {
            $this->command?->warn('No PRS test match found. Reinier is an owner and will see it once it is seeded.');
        }
    }

    private function resolveTestMatch(): ?ShootingMatch
    {
        $named = ShootingMatch::query()->where('name', self::MATCH_NAME)->first();
        if ($named) {
            return $named;
        }

        return ShootingMatch::query()
            ->where('scoring_type', 'prs')
            ->where('name', 'like', '%Test%')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return list<Organization>
     */
    private function organizationsFor(?ShootingMatch $match): array
    {
        $orgs = [];

        $pprc = Organization::query()->where('slug', self::ORG_SLUG)->first();
        if ($pprc) {
            $orgs[] = $pprc;
        }

        $matchOrg = $match?->organization;
        if ($matchOrg && collect($orgs)->doesntContain(fn (Organization $org) => $org->id === $matchOrg->id)) {
            $orgs[] = $matchOrg;
        }

        return $orgs;
    }

    private function grantOrgOwnership(Organization $org, User $user): void
    {
        $flags = [
            'is_owner' => true,
            'is_match_director' => true,
            'is_range_officer' => true,
        ];

        if ($org->admins()->where('users.id', $user->id)->exists()) {
            $org->admins()->updateExistingPivot($user->id, $flags);

            return;
        }

        $org->admins()->attach($user->id, $flags + ['is_shooter' => true]);
        $this->command?->info("Owner of {$org->name}.");
    }
}
