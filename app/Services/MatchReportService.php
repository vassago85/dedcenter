<?php

namespace App\Services;

use App\Enums\PlacementKey;
use App\Mail\ShooterMatchReport;
use App\Models\ElrShot;
use App\Models\PrsShotScore;
use App\Models\PrsStageResult;
use App\Models\Score;
use App\Models\Setting;
use App\Models\Shooter;
use App\Models\ShootingMatch;
use App\Models\UserAchievement;
use App\Services\Scoring\AlrhaScoringService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class MatchReportService
{
    public function generateReport(ShootingMatch $match, Shooter $shooter): array
    {
        $report = match ($match->scoring_type) {
            'prs' => $this->generatePrsReport($match, $shooter),
            'elr' => $this->generateElrReport($match, $shooter),
            // ALRHA writes shots to `elr_shots`, so it starts from the
            // ELR report (stage breakdown, gong list, accuracy) and is
            // then re-summarised using ALRHA rules (per-class rank,
            // CBC excluded from hits/points).
            'alrha' => $this->generateAlrhaReport($match, $shooter),
            default => $this->generateStandardReport($match, $shooter),
        };

        // Per-shooter accuracy breakdown (first round %, follow-up %, rounds
        // fired %, distance / position / target-size brackets). The bracket
        // sections only materialise when the match director has populated
        // the relevant stage metadata, so a "minimal" match still gets the
        // shot-order tiles without bogus "Unknown distance" buckets.
        $report['accuracy_breakdown'] = $this->buildAccuracyBreakdown($match, $shooter);

        $report['sponsor'] = $this->sponsorData($match);

        return $report;
    }

    /**
     * Render the shooter's match report as PDF bytes.
     *
     * Goes through the SAME pipeline as the on-screen mobile share view:
     * `pages.match-share` Blade with `pdfMode=true`, the compiled Tailwind
     * stylesheet attached to the Gotenberg multipart payload as `app.css`,
     * `singlePage=true` so Chromium emits one continuous tall page. The
     * resulting file is a true print of the share card the shooter sees
     * in the browser — same hero rank tile, same gong stack with per-gong
     * values, same badge grid, just without the sticky share bar and the
     * inline JS island (both stripped by `pdfMode`).
     *
     * Used by:
     *   - `MatchReportController::download` ("Download My Match Report"
     *     button on the event-detail page) → forced attachment download
     *   - `MatchExportController::pdfMyShooterReport` (Download PDF button
     *     inside the share view itself) → inline display
     *
     * Both endpoints used to render different templates — the event-detail
     * button silently fell back to the old A4 narrative `exports.pdf-
     * match-report` even after the share view was supposed to be the
     * single source of truth, which is why "the downloaded report still
     * looks like the same shit". Consolidated here so the choice of
     * template is no longer a function of which button you clicked.
     */
    public function generatePdfBytes(ShootingMatch $match, Shooter $shooter): string
    {
        $report = $this->generateReport($match, $shooter);
        $renderer = app(PdfDocumentRenderer::class);

        return $renderer->generate(
            'pages.match-share',
            [
                'report'   => $report,
                'shareUrl' => null,
                'pdfUrl'   => null,
                'pdfMode'  => true,
            ],
            null,
            true,
            PdfDocumentRenderer::shareViewAssets(),
        );
    }

    private function sponsorData(ShootingMatch $match): ?array
    {
        if (! (bool) Setting::get('advertising_enabled', false)) {
            return null;
        }

        $resolver = app(SponsorPlacementResolver::class);
        $assignment = $resolver->resolve(PlacementKey::MatchResults, $match->id);

        if (! $assignment?->sponsor) {
            return null;
        }

        return [
            'name' => $assignment->sponsor->name,
            'logo_path' => $assignment->sponsor->logo_path,
        ];
    }

    public function getEmailableShooters(ShootingMatch $match): Collection
    {
        return $this->emailableShootersQuery($match)
            ->select('shooters.*')
            ->with('user')
            ->get();
    }

    public function countEmailableShooters(ShootingMatch $match): int
    {
        return $this->emailableShootersQuery($match)->count();
    }

    /**
     * Queue one shooter-report email per linked account.
     *
     * This is the audience both the automatic post-match job and the
     * Reports "send or resend" button use. Calling it again queues
     * another copy; nothing here records a "already sent" lock.
     * The email preference on Results Published does not apply — that
     * preference only gates the short in-app/email notification.
     *
     * @return array{eligible: int, queued: int}
     */
    public function queueShooterReportEmails(ShootingMatch $match): array
    {
        $shooters = $this->getEmailableShooters($match);
        $queued = 0;

        foreach ($shooters as $shooter) {
            if (! $shooter->user?->email) {
                continue;
            }

            try {
                $report = $this->generateReport($match, $shooter);
                Mail::to($shooter->user->email)->queue(new ShooterMatchReport($report));
                $queued++;
            } catch (\Throwable $e) {
                Log::warning('Match report email failed', [
                    'match_id' => $match->id,
                    'shooter' => $shooter->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'eligible' => $shooters->count(),
            'queued' => $queued,
        ];
    }

    private function emailableShootersQuery(ShootingMatch $match): Builder
    {
        return Shooter::query()
            ->join('squads', 'shooters.squad_id', '=', 'squads.id')
            ->where('squads.match_id', $match->id)
            ->where('shooters.status', 'active')
            ->whereNotNull('shooters.user_id')
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('users')
                    ->whereColumn('users.id', 'shooters.user_id')
                    ->whereNotNull('users.email')
                    ->where('users.email', '!=', '');
            });
    }

    // ── Standard (relay-based) ─────────────────────────────────────────

    private function generateStandardReport(ShootingMatch $match, Shooter $shooter): array
    {
        $targetSets = $match->targetSets()
            ->orderBy('sort_order')
            ->with(['gongs' => fn ($q) => $q->orderBy('number')])
            ->get();

        $allGongs = $targetSets->flatMap->gongs;
        $allGongIds = $allGongs->pluck('id');
        $totalGongCount = $allGongs->count();

        $maxPossible = $targetSets->sum(function ($ts) {
            $mult = (float) ($ts->distance_multiplier ?? 1);
            return $ts->gongs->sum(fn ($g) => round($mult * $g->multiplier, 2));
        });

        $allShooters = $this->getActiveShooters($match);
        $shooterIds = $allShooters->pluck('id');

        $allScores = Score::query()
            ->whereIn('shooter_id', $shooterIds)
            ->whereIn('gong_id', $allGongIds)
            ->get();

        $scoresByShooter = $allScores->groupBy('shooter_id');

        // Build per-shooter totals for ranking and field stats
        $fieldTotals = $allShooters->map(function ($s) use ($scoresByShooter, $targetSets) {
            $scores = $scoresByShooter->get($s->id, collect())->keyBy('gong_id');
            $total = 0.0;
            $hits = 0;
            $misses = 0;

            foreach ($targetSets as $ts) {
                $mult = (float) ($ts->distance_multiplier ?? 1);
                foreach ($ts->gongs as $g) {
                    $score = $scores->get($g->id);
                    if ($score) {
                        if ($score->is_hit) {
                            $hits++;
                            $total += round($mult * $g->multiplier, 2);
                        } else {
                            $misses++;
                        }
                    }
                }
            }

            return [
                'id' => $s->id,
                'name' => $s->name,
                'total' => round($total, 2),
                'hits' => $hits,
                'misses' => $misses,
            ];
        });

        $ranked = $fieldTotals->sortByDesc('total')->values();
        $shooterRank = $ranked->search(fn ($e) => $e['id'] === $shooter->id);
        $rank = $shooterRank !== false ? $shooterRank + 1 : $ranked->count();

        // Current shooter's detailed stage breakdown
        $shooterScores = $scoresByShooter->get($shooter->id, collect())->keyBy('gong_id');
        $stages = [];
        $totalScore = 0.0;
        $totalHits = 0;
        $totalMisses = 0;
        $totalNoShots = 0;

        foreach ($targetSets as $ts) {
            $mult = (float) ($ts->distance_multiplier ?? 1);
            $stageHits = 0;
            $stageMisses = 0;
            $stageNoShots = 0;
            $stageScore = 0.0;
            $gongDetails = [];

            foreach ($ts->gongs as $g) {
                $score = $shooterScores->get($g->id);
                // `value` is the gong's *nominal* point worth (distance
                // multiplier × per-gong multiplier — for Royal Flush stages
                // this scales 1.0 / 1.25 / 1.5 / 1.75 / 2.0 across the five
                // gongs and produces e.g. 5.0 / 6.25 / 7.5 / 8.75 / 10.0 at
                // 500m). The reports surface this so a viewer can see at a
                // glance which gong each dot represents and what was at
                // stake — the smallest gong on the line is also the
                // biggest payoff and that asymmetry was previously
                // invisible. `points` is preserved as "what the shooter
                // actually scored on this gong" so existing consumers
                // (CSV exports, regression tests) keep their old shape.
                $value = round($mult * (float) $g->multiplier, 2);

                if ($score) {
                    if ($score->is_hit) {
                        $stageHits++;
                        $stageScore += $value;
                        $gongDetails[] = ['number' => $g->number, 'label' => $g->label, 'multiplier' => (float) $g->multiplier, 'value' => $value, 'result' => 'hit', 'points' => $value];
                    } else {
                        $stageMisses++;
                        $gongDetails[] = ['number' => $g->number, 'label' => $g->label, 'multiplier' => (float) $g->multiplier, 'value' => $value, 'result' => 'miss', 'points' => 0];
                    }
                } else {
                    $stageNoShots++;
                    $gongDetails[] = ['number' => $g->number, 'label' => $g->label, 'multiplier' => (float) $g->multiplier, 'value' => $value, 'result' => 'no_shot', 'points' => 0];
                }
            }

            $stageTargets = $ts->gongs->count();
            $stages[] = [
                'label' => $ts->label,
                'distance_meters' => $ts->distance_meters,
                'distance_multiplier' => $mult,
                'hits' => $stageHits,
                'misses' => $stageMisses,
                'no_shots' => $stageNoShots,
                'score' => round($stageScore, 2),
                'time' => null,
                'hit_rate' => $stageTargets > 0 ? round($stageHits / $stageTargets * 100, 1) : 0,
                'gongs' => $gongDetails,
            ];

            $totalScore += $stageScore;
            $totalHits += $stageHits;
            $totalMisses += $stageMisses;
            $totalNoShots += $stageNoShots;
        }

        $totalScore = round($totalScore, 2);

        // Build gong→distance lookup from already-loaded target sets
        $gongDistanceMap = [];
        foreach ($targetSets as $ts) {
            foreach ($ts->gongs as $g) {
                $gongDistanceMap[$g->id] = $ts->distance_meters;
            }
        }

        // Hardest / easiest gong across all shooters
        $gongHitRates = $this->standardGongHitRates($allScores, $allGongs, $shooterIds->count(), $gongDistanceMap);

        $fieldScores = $ranked->pluck('total');
        $fieldHitRates = $ranked->map(fn ($e) => $totalGongCount > 0 ? round($e['hits'] / $totalGongCount * 100, 1) : 0);

        return [
            'match' => $this->matchMeta($match, $allShooters->count()),
            'shooter' => $this->shooterMeta($shooter),
            'placement' => $this->placement($rank, $allShooters->count()),
            'summary' => [
                'total_score' => $totalScore,
                'max_possible' => round($maxPossible, 2),
                'hit_rate' => $totalGongCount > 0 ? round($totalHits / $totalGongCount * 100, 1) : 0,
                'hits' => $totalHits,
                'misses' => $totalMisses,
                'no_shots' => $totalNoShots,
                'total_targets' => $totalGongCount,
                'total_time' => null,
            ],
            'stages' => $stages,
            'best_stage' => $this->bestStage($stages),
            'worst_stage' => $this->worstStage($stages),
            'field_stats' => [
                'avg_score' => round($fieldScores->avg(), 1),
                'median_score' => round($this->median($fieldScores), 1),
                'avg_hit_rate' => round($fieldHitRates->avg(), 1),
                'top_score' => $fieldScores->max(),
                'winner_name' => $ranked->first()['name'] ?? null,
                'winner_score' => $ranked->first()['total'] ?? 0,
                'hardest_gong' => $gongHitRates['hardest'],
                'easiest_gong' => $gongHitRates['easiest'],
            ],
            'fun_facts' => $this->generateStandardFunFacts(
                $shooter, $rank, $allShooters->count(), $totalScore, $totalHits,
                $totalGongCount, $stages, $ranked, $gongHitRates, $shooterScores, $allGongs, $fieldHitRates, $gongDistanceMap, $targetSets
            ),
            'badges' => $this->shooterBadges($match, $shooter),
        ];
    }

    // ── PRS ─────────────────────────────────────────────────────────────

    private function generatePrsReport(ShootingMatch $match, Shooter $shooter): array
    {
        $targetSets = $match->targetSets()->orderBy('sort_order')
            ->with(['gongs' => fn ($q) => $q->orderBy('number')])
            ->get();

        $tiebreakerStage = $targetSets->firstWhere('is_tiebreaker', true);
        $allShooters = $this->getActiveShooters($match);
        $shooterIds = $allShooters->pluck('id');

        $hasNewResults = PrsStageResult::where('match_id', $match->id)->exists();

        $gongCountByTs = [];
        foreach ($targetSets as $ts) {
            $gongCountByTs[$ts->id] = $ts->gongs->count();
        }
        $totalTargets = array_sum($gongCountByTs);

        if ($hasNewResults) {
            return $this->prsReportNew($match, $shooter, $targetSets, $tiebreakerStage, $allShooters, $gongCountByTs, $totalTargets);
        }

        return $this->prsReportLegacy($match, $shooter, $targetSets, $tiebreakerStage, $allShooters, $gongCountByTs, $totalTargets);
    }

    private function prsReportNew(
        ShootingMatch $match, Shooter $shooter, Collection $targetSets,
        $tiebreakerStage, Collection $allShooters, array $gongCountByTs, int $totalTargets
    ): array {
        $shooterIds = $allShooters->pluck('id');
        $allResults = PrsStageResult::where('match_id', $match->id)->get()->groupBy('shooter_id');
        $allPrsShots = PrsShotScore::where('match_id', $match->id)
            ->orderBy('shot_number')
            ->get()
            ->groupBy(fn ($s) => "{$s->shooter_id}-{$s->stage_id}");

        // Build per-shooter totals for ranking
        $fieldEntries = $allShooters->map(function ($s) use ($allResults, $tiebreakerStage) {
            $results = $allResults->get($s->id, collect());
            $hits = $results->sum('hits');
            $misses = $results->sum('misses');
            $notTaken = $results->sum('not_taken');
            $aggTime = $results->whereNotNull('official_time_seconds')
                ->sum(fn ($r) => (float) $r->official_time_seconds);

            $tbHits = 0;
            $tbTime = null;
            if ($tiebreakerStage) {
                $tbResult = $results->firstWhere('stage_id', $tiebreakerStage->id);
                if ($tbResult) {
                    $tbHits = $tbResult->hits;
                    $tbTime = $tbResult->official_time_seconds ? (float) $tbResult->official_time_seconds : null;
                }
            }

            return [
                'id' => $s->id,
                'name' => $s->name,
                'hits' => $hits,
                'misses' => $misses,
                'not_taken' => $notTaken,
                'agg_time' => round($aggTime, 2),
                'tb_hits' => $tbHits,
                'tb_time' => $tbTime,
            ];
        });

        $ranked = $this->rankPrs($fieldEntries);

        $shooterRank = $ranked->search(fn ($e) => $e['id'] === $shooter->id);
        $rank = $shooterRank !== false ? $shooterRank + 1 : $ranked->count();

        $myEntry = $ranked->firstWhere('id', $shooter->id);

        // Detailed stage breakdown for this shooter
        $myResults = $allResults->get($shooter->id, collect());
        $stages = [];
        foreach ($targetSets as $ts) {
            $stageResult = $myResults->firstWhere('stage_id', $ts->id);
            $stageShots = $allPrsShots->get("{$shooter->id}-{$ts->id}", collect());

            $gongDetails = $stageShots->map(function ($s) {
                $result = $s->result instanceof \BackedEnum ? $s->result->value : (string) $s->result;
                return [
                    'number' => $s->shot_number,
                    'label' => "Shot {$s->shot_number}",
                    'multiplier' => 1.0,
                    'value' => 1,
                    'result' => $result,
                    'points' => $result === 'hit' ? 1 : 0,
                ];
            })->values()->toArray();

            $expectedCount = $gongCountByTs[$ts->id] ?? 0;
            while (count($gongDetails) < $expectedCount) {
                $n = count($gongDetails) + 1;
                $gongDetails[] = ['number' => $n, 'label' => "Shot {$n}", 'multiplier' => 1.0, 'value' => 1, 'result' => 'not_taken', 'points' => 0];
            }

            $stageHits = $stageResult ? $stageResult->hits : 0;
            $stageMisses = $stageResult ? $stageResult->misses : 0;
            $stageNotTaken = $stageResult ? $stageResult->not_taken : ($expectedCount - $stageHits - $stageMisses);

            $stages[] = [
                'label' => $ts->label,
                'distance_meters' => $ts->distance_meters,
                'distance_multiplier' => (float) ($ts->distance_multiplier ?? 1),
                'hits' => $stageHits,
                'misses' => $stageMisses,
                'no_shots' => max(0, $stageNotTaken),
                'score' => $stageHits,
                'time' => $stageResult && $stageResult->official_time_seconds
                    ? round((float) $stageResult->official_time_seconds, 2) : null,
                'hit_rate' => $expectedCount > 0 ? round($stageHits / $expectedCount * 100, 1) : 0,
                'gongs' => $gongDetails,
            ];
        }

        $totalHits = $myEntry['hits'] ?? 0;
        $totalMisses = $myEntry['misses'] ?? 0;
        $totalNotTaken = $myEntry['not_taken'] ?? 0;
        $totalTime = $myEntry['agg_time'] ?? 0;

        // Per-shot hit rates for hardest/easiest
        $shotHitRates = $this->prsShotHitRates($match, $targetSets, $shooterIds->count());

        $fieldHits = $ranked->pluck('hits');
        $fieldTimes = $ranked->pluck('agg_time');

        return [
            'match' => $this->matchMeta($match, $allShooters->count()),
            'shooter' => $this->shooterMeta($shooter),
            'placement' => $this->placement($rank, $allShooters->count()),
            'summary' => [
                'total_score' => $totalHits,
                'max_possible' => $totalTargets,
                'hit_rate' => $totalTargets > 0 ? round($totalHits / $totalTargets * 100, 1) : 0,
                'hits' => $totalHits,
                'misses' => $totalMisses,
                'no_shots' => $totalNotTaken,
                'total_targets' => $totalTargets,
                'total_time' => round($totalTime, 2),
            ],
            'stages' => $stages,
            'best_stage' => $this->bestStage($stages),
            'worst_stage' => $this->worstStage($stages),
            'field_stats' => [
                'avg_score' => round($fieldHits->avg(), 1),
                'median_score' => round($this->median($fieldHits), 1),
                'avg_hit_rate' => $totalTargets > 0 ? round($fieldHits->avg() / $totalTargets * 100, 1) : 0,
                'top_score' => $fieldHits->max(),
                'winner_name' => $ranked->first()['name'] ?? null,
                'winner_score' => $ranked->first()['hits'] ?? 0,
                'hardest_gong' => $shotHitRates['hardest'],
                'easiest_gong' => $shotHitRates['easiest'],
            ],
            'fun_facts' => $this->generatePrsFunFacts(
                $shooter, $rank, $allShooters->count(), $totalHits, $totalTargets,
                $totalTime, $stages, $ranked, $shotHitRates
            ),
            'badges' => $this->shooterBadges($match, $shooter),
        ];
    }

    private function prsReportLegacy(
        ShootingMatch $match, Shooter $shooter, Collection $targetSets,
        $tiebreakerStage, Collection $allShooters, array $gongCountByTs, int $totalTargets
    ): array {
        $shooterIds = $allShooters->pluck('id');
        $allGongIds = $targetSets->flatMap(fn ($ts) => $ts->gongs->pluck('id'));

        $allScores = Score::query()
            ->whereIn('shooter_id', $shooterIds)
            ->whereIn('gong_id', $allGongIds)
            ->get()
            ->keyBy(fn ($s) => "{$s->shooter_id}-{$s->gong_id}");

        $allStageTimes = DB::table('stage_times')
            ->whereIn('target_set_id', $targetSets->pluck('id'))
            ->get()
            ->groupBy('shooter_id');

        $tiebreakerStageId = $tiebreakerStage?->id;

        $fieldEntries = $allShooters->map(function ($s) use ($targetSets, $allScores, $allStageTimes, $tiebreakerStageId, $totalTargets) {
            $hits = 0;
            $misses = 0;
            $tbHits = 0;

            foreach ($targetSets as $ts) {
                $stageHits = 0;
                foreach ($ts->gongs as $g) {
                    $score = $allScores->get("{$s->id}-{$g->id}");
                    if ($score) {
                        if ($score->is_hit) { $hits++; $stageHits++; }
                        else { $misses++; }
                    }
                }
                if ($ts->id === $tiebreakerStageId) {
                    $tbHits = $stageHits;
                }
            }

            $times = $allStageTimes->get($s->id, collect());
            $aggTime = (float) $times->sum('time_seconds');
            $tbTime = $tiebreakerStageId
                ? (float) ($times->firstWhere('target_set_id', $tiebreakerStageId)?->time_seconds ?? 0)
                : 0.0;

            return [
                'id' => $s->id,
                'name' => $s->name,
                'hits' => $hits,
                'misses' => $misses,
                'not_taken' => $totalTargets - $hits - $misses,
                'agg_time' => round($aggTime, 2),
                'tb_hits' => $tbHits,
                'tb_time' => round($tbTime, 2),
            ];
        });

        $ranked = $this->rankPrs($fieldEntries);

        $shooterRank = $ranked->search(fn ($e) => $e['id'] === $shooter->id);
        $rank = $shooterRank !== false ? $shooterRank + 1 : $ranked->count();
        $myEntry = $ranked->firstWhere('id', $shooter->id);

        // Detailed stage breakdown
        $shooterTimes = $allStageTimes->get($shooter->id, collect());
        $stages = [];
        foreach ($targetSets as $ts) {
            $stageHits = 0;
            $stageMisses = 0;
            $stageNoShots = 0;
            $gongDetails = [];

            foreach ($ts->gongs as $g) {
                $score = $allScores->get("{$shooter->id}-{$g->id}");
                // PRS scoring is flat (1 hit = 1 point, no multipliers), so
                // every gong's `value` is 1 and `multiplier` is 1. Including
                // these keys anyway keeps the gong-payload shape consistent
                // with the standard/RF branch above so the share view and
                // PDF templates don't need a per-scoring-type render path.
                if ($score) {
                    if ($score->is_hit) {
                        $stageHits++;
                        $gongDetails[] = ['number' => $g->number, 'label' => $g->label, 'multiplier' => 1.0, 'value' => 1, 'result' => 'hit', 'points' => 1];
                    } else {
                        $stageMisses++;
                        $gongDetails[] = ['number' => $g->number, 'label' => $g->label, 'multiplier' => 1.0, 'value' => 1, 'result' => 'miss', 'points' => 0];
                    }
                } else {
                    $stageNoShots++;
                    $gongDetails[] = ['number' => $g->number, 'label' => $g->label, 'multiplier' => 1.0, 'value' => 1, 'result' => 'not_taken', 'points' => 0];
                }
            }

            $expectedCount = $gongCountByTs[$ts->id] ?? 0;
            $stageTime = $shooterTimes->firstWhere('target_set_id', $ts->id);

            $stages[] = [
                'label' => $ts->label,
                'distance_meters' => $ts->distance_meters,
                'distance_multiplier' => (float) ($ts->distance_multiplier ?? 1),
                'hits' => $stageHits,
                'misses' => $stageMisses,
                'no_shots' => $stageNoShots,
                'score' => $stageHits,
                'time' => $stageTime ? round((float) $stageTime->time_seconds, 2) : null,
                'hit_rate' => $expectedCount > 0 ? round($stageHits / $expectedCount * 100, 1) : 0,
                'gongs' => $gongDetails,
            ];
        }

        $totalHits = $myEntry['hits'] ?? 0;
        $totalMisses = $myEntry['misses'] ?? 0;
        $totalNotTaken = $myEntry['not_taken'] ?? 0;
        $totalTime = $myEntry['agg_time'] ?? 0;

        $shotHitRates = $this->prsShotHitRatesLegacy($allScores, $targetSets, $shooterIds->count());

        $fieldHits = $ranked->pluck('hits');

        return [
            'match' => $this->matchMeta($match, $allShooters->count()),
            'shooter' => $this->shooterMeta($shooter),
            'placement' => $this->placement($rank, $allShooters->count()),
            'summary' => [
                'total_score' => $totalHits,
                'max_possible' => $totalTargets,
                'hit_rate' => $totalTargets > 0 ? round($totalHits / $totalTargets * 100, 1) : 0,
                'hits' => $totalHits,
                'misses' => $totalMisses,
                'no_shots' => $totalNotTaken,
                'total_targets' => $totalTargets,
                'total_time' => round($totalTime, 2),
            ],
            'stages' => $stages,
            'best_stage' => $this->bestStage($stages),
            'worst_stage' => $this->worstStage($stages),
            'field_stats' => [
                'avg_score' => round($fieldHits->avg(), 1),
                'median_score' => round($this->median($fieldHits), 1),
                'avg_hit_rate' => $totalTargets > 0 ? round($fieldHits->avg() / $totalTargets * 100, 1) : 0,
                'top_score' => $fieldHits->max(),
                'winner_name' => $ranked->first()['name'] ?? null,
                'winner_score' => $ranked->first()['hits'] ?? 0,
                'hardest_gong' => $shotHitRates['hardest'],
                'easiest_gong' => $shotHitRates['easiest'],
            ],
            'fun_facts' => $this->generatePrsFunFacts(
                $shooter, $rank, $allShooters->count(), $totalHits, $totalTargets,
                $totalTime, $stages, $ranked, $shotHitRates
            ),
            'badges' => $this->shooterBadges($match, $shooter),
        ];
    }

    private function rankPrs(Collection $entries): Collection
    {
        return $entries->sort(function ($a, $b) {
            if ($a['hits'] !== $b['hits']) return $b['hits'] <=> $a['hits'];
            if ($a['tb_hits'] !== $b['tb_hits']) return $b['tb_hits'] <=> $a['tb_hits'];

            $aTbTime = $a['tb_time'] ?? PHP_FLOAT_MAX;
            $bTbTime = $b['tb_time'] ?? PHP_FLOAT_MAX;
            if ($aTbTime !== $bTbTime) return $aTbTime <=> $bTbTime;

            return $a['agg_time'] <=> $b['agg_time'];
        })->values();
    }

    // ── ELR ─────────────────────────────────────────────────────────────

    private function generateElrReport(ShootingMatch $match, Shooter $shooter): array
    {
        $stages = $match->elrStages()
            ->with(['targets' => fn ($q) => $q->orderBy('sort_order'), 'scoringProfile'])
            ->get();

        $allTargetIds = $stages->flatMap(fn ($s) => $s->targets->pluck('id'))->toArray();
        $allShooters = $this->getActiveShooters($match);
        $shooterIds = $allShooters->pluck('id');

        $allShots = ElrShot::query()
            ->whereIn('shooter_id', $shooterIds)
            ->whereIn('elr_target_id', $allTargetIds)
            ->get()
            ->groupBy('shooter_id');

        $maxPossible = $stages->sum(function ($stage) {
            return $stage->targets->sum(fn ($t) => (float) $t->base_points);
        });

        $totalTargetCount = $stages->sum(fn ($s) => $s->targets->count());

        // Build field totals
        $fieldEntries = $allShooters->map(function ($s) use ($allShots, $stages) {
            $shooterShots = $allShots->get($s->id, collect());
            $shotsByTarget = $shooterShots->groupBy('elr_target_id');

            $totalPoints = 0.0;
            $totalHits = 0;
            $firstRoundHits = 0;
            $furthestHitM = 0;

            foreach ($stages as $stage) {
                foreach ($stage->targets as $target) {
                    $targetShots = $shotsByTarget->get($target->id, collect());
                    foreach ($targetShots as $shot) {
                        if ($shot->isHit()) {
                            $totalHits++;
                            $totalPoints += (float) $shot->points_awarded;
                            if ($shot->shot_number === 1) $firstRoundHits++;
                            if ($target->distance_m > $furthestHitM) $furthestHitM = $target->distance_m;
                        }
                    }
                }
            }

            return [
                'id' => $s->id,
                'name' => $s->name,
                'total_points' => round($totalPoints, 2),
                'total_hits' => $totalHits,
                'first_round_hits' => $firstRoundHits,
                'furthest_hit_m' => $furthestHitM,
            ];
        });

        $ranked = $fieldEntries->sort(function ($a, $b) {
            if ($a['total_points'] !== $b['total_points']) return $b['total_points'] <=> $a['total_points'];
            if ($a['furthest_hit_m'] !== $b['furthest_hit_m']) return $b['furthest_hit_m'] <=> $a['furthest_hit_m'];
            return $b['first_round_hits'] <=> $a['first_round_hits'];
        })->values();

        $shooterRank = $ranked->search(fn ($e) => $e['id'] === $shooter->id);
        $rank = $shooterRank !== false ? $shooterRank + 1 : $ranked->count();
        $myEntry = $ranked->firstWhere('id', $shooter->id);

        // Detailed stage breakdown for this shooter
        $myShots = $allShots->get($shooter->id, collect())->groupBy('elr_target_id');
        $stageDetails = [];
        $totalHits = 0;
        $totalMisses = 0;
        $totalNoShots = 0;
        $totalPoints = 0.0;
        $furthestHitM = 0;

        foreach ($stages as $stage) {
            $stageHits = 0;
            $stageMisses = 0;
            $stageNoShots = 0;
            $stagePoints = 0.0;
            $gongDetails = [];

            foreach ($stage->targets as $target) {
                $targetShots = $myShots->get($target->id, collect())->sortBy('shot_number');

                if ($targetShots->isEmpty()) {
                    $stageNoShots++;
                    $totalNoShots++;
                    $gongDetails[] = [
                        'number' => $target->sort_order ?? 1,
                        'label' => "{$target->name} ({$target->distance_m}m)",
                        'result' => 'no_shot',
                        'points' => 0,
                    ];
                    continue;
                }

                $targetHit = false;
                $targetPoints = 0.0;
                foreach ($targetShots as $shot) {
                    if ($shot->isHit()) {
                        $targetHit = true;
                        $targetPoints += (float) $shot->points_awarded;
                        if ($target->distance_m > $furthestHitM) $furthestHitM = $target->distance_m;
                    }
                }

                if ($targetHit) {
                    $stageHits++;
                    $stagePoints += $targetPoints;
                } else {
                    $stageMisses++;
                }

                $gongDetails[] = [
                    'number' => $target->sort_order ?? 1,
                    'label' => "{$target->name} ({$target->distance_m}m)",
                    'result' => $targetHit ? 'hit' : 'miss',
                    'points' => round($targetPoints, 2),
                ];
            }

            $stageTargetCount = $stage->targets->count();
            $stageDetails[] = [
                'label' => $stage->label,
                'distance_meters' => null,
                'distance_multiplier' => null,
                'hits' => $stageHits,
                'misses' => $stageMisses,
                'no_shots' => $stageNoShots,
                'score' => round($stagePoints, 2),
                'time' => null,
                'hit_rate' => $stageTargetCount > 0 ? round($stageHits / $stageTargetCount * 100, 1) : 0,
                'gongs' => $gongDetails,
            ];

            $totalHits += $stageHits;
            $totalMisses += $stageMisses;
            $totalPoints += $stagePoints;
        }

        $totalPoints = round($totalPoints, 2);

        // Target hit rates across field
        $targetHitRates = $this->elrTargetHitRates($allShots, $stages, $shooterIds->count());
        $fieldFurthest = $ranked->max('furthest_hit_m');

        $fieldPoints = $ranked->pluck('total_points');

        return [
            'match' => $this->matchMeta($match, $allShooters->count()),
            'shooter' => $this->shooterMeta($shooter),
            'placement' => $this->placement($rank, $allShooters->count()),
            'summary' => [
                'total_score' => $totalPoints,
                'max_possible' => round($maxPossible, 2),
                'hit_rate' => $totalTargetCount > 0 ? round($totalHits / $totalTargetCount * 100, 1) : 0,
                'hits' => $totalHits,
                'misses' => $totalMisses,
                'no_shots' => $totalNoShots,
                'total_targets' => $totalTargetCount,
                'total_time' => null,
            ],
            'stages' => $stageDetails,
            'best_stage' => $this->bestStage($stageDetails),
            'worst_stage' => $this->worstStage($stageDetails),
            'field_stats' => [
                'avg_score' => round($fieldPoints->avg(), 1),
                'median_score' => round($this->median($fieldPoints), 1),
                'avg_hit_rate' => $totalTargetCount > 0
                    ? round($ranked->avg('total_hits') / $totalTargetCount * 100, 1) : 0,
                'top_score' => $fieldPoints->max(),
                'winner_name' => $ranked->first()['name'] ?? null,
                'winner_score' => $ranked->first()['total_points'] ?? 0,
                'hardest_gong' => $targetHitRates['hardest'],
                'easiest_gong' => $targetHitRates['easiest'],
                'furthest_hit' => $fieldFurthest,
            ],
            'fun_facts' => $this->generateElrFunFacts(
                $shooter, $rank, $allShooters->count(), $totalPoints, $totalHits,
                $totalTargetCount, $furthestHitM, $stageDetails, $ranked, $targetHitRates, $fieldFurthest
            ),
            'badges' => $this->shooterBadges($match, $shooter),
        ];
    }

    /**
     * ALRHA shooter report.
     *
     * ALRHA shots live in `elr_shots`, so the base report is generated
     * through the ELR pipeline (per-target stage skeleton, accuracy
     * fields). We then re-summarise using `AlrhaScoringService` and
     * re-expand the stage breakdown to *shot-level* so the report
     * reflects ALRHA rules:
     *
     *   • Every ALRHA shot is scored 5-4-3-2-1 by shot order — each
     *     target is a five-shot engagement, not a single hit/miss
     *     event. The stage strip therefore emits one dot per shot
     *     (up to `max_shots` per target), and the stage "hits" /
     *     "miss" line counts *shots*, not targets. Without this the
     *     Near stage of a Varmint clean-run reads "3 hits / 0 miss"
     *     for what was actually a 15-shot clean run — the mismatch
     *     the shooter is seeing between the summary tile (per-shot)
     *     and the stage row (per-target).
     *   • CBC (Cold Bore Challenge) hits are excluded from `hits`,
     *     `misses`, and `total_score` on the summary (ALRHA rules §4
     *     — CBC is a season-long side game, not part of the match
     *     score). The CBC stage still renders in the stage list so
     *     the shooter can see they hit / missed the cold bore, but
     *     it's kept out of best-stage / worst-stage comparison.
     *   • The `rank` is the shooter's finishing position within their
     *     own class (Hunters or Varmint), not against the whole field.
     *   • `winner_name` / `winner_score` on field_stats reflect the
     *     class winner, so a Varmint shooter sees the top Varmint
     *     rather than the top Hunter.
     *
     * If ALRHA scoring returns no row for this shooter (e.g. bad
     * legacy data), we fall back to the ELR report as-is rather than
     * blank the screen.
     */
    private function generateAlrhaReport(ShootingMatch $match, Shooter $shooter): array
    {
        $report = $this->generateElrReport($match, $shooter);

        // Replace the ELR per-target stage list with an ALRHA
        // per-shot one so the checkmarks and hits/miss line agree
        // with the 5-4-3-2-1 scoring the summary tile is built on.
        $shotStages = $this->buildAlrhaShotLevelStages($match, $shooter);
        if ($shotStages !== []) {
            $report['stages'] = $shotStages;
            // Best/worst-stage headlines are derived from stage
            // hits/misses/targets, so once the stage rows go
            // shot-level, these follow automatically. CBC is a
            // side game — filter it out so a 1-shot CBC hit can't
            // be reported as "best stage" against a 45-pt Near
            // clean-run.
            $competitionStages = array_values(array_filter(
                $shotStages,
                fn ($s) => empty($s['is_cbc']),
            ));
            $report['best_stage'] = $this->bestStage($competitionStages);
            $report['worst_stage'] = $this->worstStage($competitionStages);
        }

        $data = app(AlrhaScoringService::class)->calculateStandings($match);

        // Locate this shooter's ALRHA row + the class-specific block
        // they belong to. Rows exist in `per_class`; each block has its
        // own `standings` array (already ranked 1..N within that class).
        // ELR pipeline rows key shooter as `id` (or `shooter_id` if a
        // future pipeline swaps the shape); accept either.
        $shooterRow = null;
        $classBlock = null;
        foreach ($data['per_class'] ?? [] as $block) {
            foreach ($block['standings'] ?? [] as $row) {
                $rowShooterId = (int) ($row['shooter_id'] ?? $row['id'] ?? 0);
                if ($rowShooterId === $shooter->id) {
                    $shooterRow = $row;
                    $classBlock = $block;
                    break 2;
                }
            }
        }

        if ($shooterRow === null) {
            return $report;
        }

        $classStandings = collect($classBlock['standings'] ?? []);
        $classRanked = $classStandings
            ->filter(fn ($r) => ! in_array($r['status'] ?? 'active', MatchStandingsService::NON_RANKED_STATUSES, true))
            ->values();
        $classSize = $classRanked->count();
        $classRank = (int) ($shooterRow['rank'] ?? 0) ?: ($classRanked->count() ?: 1);
        $classWinner = $classRanked->first();
        $classFieldPoints = $classRanked->pluck('total_points');

        $hits = (int) ($shooterRow['total_hits'] ?? 0);
        $shots = (int) ($shooterRow['shots_fired'] ?? 0);
        $misses = max(0, $shots - $hits);

        // Total possible ALRHA points for this class = number of
        // non-CBC targets × 5 (max per-target value). We reuse the
        // report's existing target count minus the CBC targets in the
        // shooter's stages so `max_possible` isn't inflated by the CBC
        // shot the rules already say doesn't count.
        $existingTargets = (int) ($report['summary']['total_targets'] ?? 0);
        $cbcShotsFired = (int) ($shooterRow['cbc_shots_fired'] ?? 0);
        $alrhaTargets = max(0, $existingTargets - $cbcShotsFired);
        $maxPossible = $alrhaTargets * 5.0;

        $totalPoints = (float) ($shooterRow['total_points'] ?? 0);

        $report['summary'] = array_merge($report['summary'] ?? [], [
            'total_score' => round($totalPoints, 2),
            'max_possible' => round($maxPossible, 2),
            'hits' => $hits,
            'misses' => $misses,
            'total_targets' => $alrhaTargets,
            'hit_rate' => $alrhaTargets > 0 ? round($hits / $alrhaTargets * 100, 1) : 0,
            // CBC surfaces separately so the shooter can see they hit
            // the cold bore even though it doesn't count towards their
            // match score.
            'cbc_hits' => (int) ($shooterRow['cbc_hits'] ?? 0),
            'cbc_points' => round((float) ($shooterRow['cbc_points'] ?? 0), 2),
        ]);

        $report['placement'] = $this->placement($classRank, max($classSize, 1));

        $report['field_stats'] = array_merge($report['field_stats'] ?? [], [
            'avg_score' => $classFieldPoints->isNotEmpty() ? round((float) $classFieldPoints->avg(), 1) : 0,
            'median_score' => $classFieldPoints->isNotEmpty() ? round($this->median($classFieldPoints), 1) : 0,
            'top_score' => $classFieldPoints->max() ?? 0,
            'winner_name' => $classWinner['name'] ?? null,
            'winner_score' => (float) ($classWinner['total_points'] ?? 0),
        ]);

        // Tag the match block so downstream views can render the ALRHA
        // class chip / prize table when they want to. Class comes from
        // the *block* the shooter was resolved into, not the shooter
        // row's `alrha_class` — legacy single-class matches have null
        // on the row but a real class on the block.
        $report['match'] = array_merge($report['match'] ?? [], [
            'scoring_type' => 'alrha',
            'alrha_class' => $classBlock['class'] ?? ($shooterRow['alrha_class'] ?? null),
            'alrha_class_label' => $classBlock['class_label'] ?? null,
        ]);

        return $report;
    }

    /**
     * Build the per-shot stage list for an ALRHA shooter report.
     *
     * For every stage we walk each target in `sort_order` and emit
     * one `gongs[]` entry per shot slot (1..`max_shots`). The
     * template's dot strip then renders one green ✓ per hit shot,
     * one red ✗ per miss, and one grey dash for a shot slot the
     * shooter never took. Values under each dot are the actual
     * `points_awarded` on that shot — for a standard ALRHA
     * 5-4-3-2-1 profile this ends up rendering "5 4 3 2 1"
     * underneath the five dots of each target, which is exactly
     * how ALRHA range officers score by hand.
     *
     * `stages[i]['hits']` / `misses` / `no_shots` count shots too so
     * the stage stat line ("15 hits / 0 miss") agrees with the
     * summary tile at the top of the report. `is_cbc` is set on
     * the CBC stage so the caller can filter it out of the best /
     * worst-stage comparison.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildAlrhaShotLevelStages(ShootingMatch $match, Shooter $shooter): array
    {
        $stages = $match->elrStages()
            ->with(['targets' => fn ($q) => $q->orderBy('sort_order')])
            ->orderBy('sort_order')
            ->get();

        if ($stages->isEmpty()) {
            return [];
        }

        $allTargetIds = $stages->flatMap(fn ($s) => $s->targets->pluck('id'))->all();
        $shotsByTarget = ElrShot::query()
            ->where('shooter_id', $shooter->id)
            ->whereIn('elr_target_id', $allTargetIds)
            ->get()
            ->groupBy('elr_target_id');

        $out = [];
        foreach ($stages as $stage) {
            $stageHits = 0;
            $stageMisses = 0;
            $stageNoShots = 0;
            $stagePoints = 0.0;
            $stageIsCbc = false;
            $gongDetails = [];
            $expectedShots = 0;

            foreach ($stage->targets as $target) {
                $maxShots = max(1, (int) ($target->max_shots ?? 1));
                $expectedShots += $maxShots;
                if ($target->is_cold_bore) {
                    $stageIsCbc = true;
                }

                $shotsByNumber = ($shotsByTarget->get($target->id, collect()))
                    ->keyBy(fn ($shot) => (int) $shot->shot_number);

                for ($shotNumber = 1; $shotNumber <= $maxShots; $shotNumber++) {
                    $shot = $shotsByNumber->get($shotNumber);

                    if ($shot === null) {
                        $stageNoShots++;
                        $gongDetails[] = [
                            'number' => $shotNumber,
                            'label' => $this->alrhaShotLabel($target, $shotNumber, $maxShots),
                            'result' => 'no_shot',
                            'value' => null,
                            'points' => 0,
                        ];
                        continue;
                    }

                    $isHit = $shot->isHit();
                    $points = (float) ($shot->points_awarded ?? 0);

                    if ($isHit) {
                        $stageHits++;
                        $stagePoints += $points;
                    } else {
                        $stageMisses++;
                    }

                    $gongDetails[] = [
                        'number' => $shotNumber,
                        'label' => $this->alrhaShotLabel($target, $shotNumber, $maxShots),
                        'result' => $isHit ? 'hit' : 'miss',
                        // `value` drives the point-strip under the
                        // dots — rendered when at least one shot
                        // has a distinct value (ALRHA's 5/4/3/2/1
                        // is always distinct). We fall back to a
                        // by-shot-number default so a miss still
                        // shows the slot's *potential* value.
                        'value' => $points > 0 ? $points : max(0, 6 - $shotNumber),
                        'points' => round($points, 2),
                    ];
                }
            }

            $out[] = [
                'label' => $stage->label,
                'distance_meters' => null,
                'distance_multiplier' => null,
                'hits' => $stageHits,
                'misses' => $stageMisses,
                'no_shots' => $stageNoShots,
                'score' => round($stagePoints, 2),
                'time' => null,
                'hit_rate' => $expectedShots > 0
                    ? round($stageHits / $expectedShots * 100, 1)
                    : 0,
                'gongs' => $gongDetails,
                'is_cbc' => $stageIsCbc,
            ];
        }

        return $out;
    }

    /**
     * Per-shot label for the ALRHA report's dot strip. Single-shot
     * targets (CBC) keep the plain target label; multi-shot targets
     * add "#N" so the dots for one target read "700m #1 #2 #3 #4 #5"
     * left-to-right and shooters can eyeball which shot each dot
     * represents.
     */
    private function alrhaShotLabel($target, int $shotNumber, int $maxShots): string
    {
        $base = trim(sprintf('%s (%dm)', $target->name ?? '', (int) ($target->distance_m ?? 0)));
        return $maxShots > 1 ? sprintf('%s #%d', $base, $shotNumber) : $base;
    }

    // ── Shared helpers ──────────────────────────────────────────────────

    /**
     * Shooter badges for the PDF/email report.
     *
     * We enrich each row with the BADGE_CONFIG metadata (icon name + tier +
     * earn-chip text) that drives the platform's preview-page styling, so
     * the PDF can render the same crest/tier look as /badges-preview
     * without the consumer having to re-implement the mapping.
     *
     * $ua->achievement might be null for orphaned rows (e.g. an achievement
     * was soft-deleted after it was awarded) — we skip those defensively
     * rather than 500 on a missing relation.
     */
    private function shooterBadges(ShootingMatch $match, Shooter $shooter): array
    {
        if (! $shooter->user_id) {
            return [];
        }

        $config = \App\Http\Controllers\BadgeGalleryController::BADGE_CONFIG;

        return UserAchievement::where('match_id', $match->id)
            ->where('user_id', $shooter->user_id)
            ->with(['achievement', 'stage:id,label'])
            ->orderBy('awarded_at')
            ->get()
            ->filter(fn ($ua) => $ua->achievement !== null)
            ->map(function ($ua) use ($config) {
                $slug = $ua->achievement->slug;
                $cfg = $config[$slug] ?? [];

                $competition = $ua->achievement->competition_type ?? 'prs';
                $family = $competition === 'royal_flush' ? 'rf' : 'prs';

                return [
                    'slug' => $slug,
                    'label' => $ua->achievement->label,
                    'description' => $ua->achievement->description,
                    'category' => $ua->achievement->category,
                    'competition_type' => $competition,
                    'family' => $family,
                    'icon' => $cfg['icon'] ?? 'target',
                    'tier' => $cfg['tier'] ?? 'earned',
                    'earn_chip' => $cfg['earnChip'] ?? null,
                    'stage' => $ua->stage?->label,
                    'metadata' => $ua->metadata,
                ];
            })
            ->values()
            ->toArray();
    }

    private function getActiveShooters(ShootingMatch $match): Collection
    {
        return Shooter::query()
            ->join('squads', 'shooters.squad_id', '=', 'squads.id')
            ->where('squads.match_id', $match->id)
            ->where('shooters.status', 'active')
            ->select('shooters.id', 'shooters.name', 'shooters.bib_number')
            ->get();
    }

    private function matchMeta(ShootingMatch $match, int $totalShooters): array
    {
        return [
            'name' => $match->name,
            'date' => $match->date?->toDateString(),
            'location' => $match->location,
            'scoring_type' => $match->scoring_type ?? 'standard',
            'total_shooters' => $totalShooters,
        ];
    }

    private function shooterMeta(Shooter $shooter): array
    {
        return [
            'name' => $shooter->name,
            'bib_number' => $shooter->bib_number,
            'division' => $shooter->division?->name,
            'squad' => $shooter->squad?->name,
        ];
    }

    /**
     * Placement payload consumed by the per-shooter PDF, the in-app/email
     * report, and the "did you know?" fun facts.
     *
     * Note on the `summary` field — the old code rendered every result as
     * "(top X%)" using `rank / total * 100`. Mathematically that's a real
     * percentile-position number, but the *copy* reads like a flex when it
     * isn't: rank 32 of 47 came out as "(top 68%)" which sounds like an
     * achievement but actually means the shooter is below average. We now
     * use "(top X%)" only when the shooter is in the top half (where the
     * phrase actually flatters) and switch to "beat N shooters" for the
     * bottom half — honest, unambiguous, and still positive.
     *
     * `percentile` is kept for any external consumer that read it, but the
     * three templates and three fun-fact generators use `summary` so they
     * all stay in lock-step.
     *
     * `rank_ordinal` replaces the buggy inline ordinal logic in the
     * templates (the old `match` only handled 1/2/3 so 22, 32, 42 etc.
     * came out as "32th" instead of "32nd").
     */
    private function placement(int $rank, int $total): array
    {
        $percentile = $total > 0 ? round(($rank / $total) * 100, 1) : 0;
        $beatCount = max(0, $total - $rank);

        return [
            'rank' => $rank,
            'total' => $total,
            'percentile' => $percentile,
            'beat_count' => $beatCount,
            'rank_ordinal' => $rank . self::ordinalSuffix($rank),
            'summary' => self::placementSummary($rank, $total),
        ];
    }

    /**
     * Human-friendly placement summary. Returns either "top X%", "beat N
     * shooters", or '' (last place / unranked) — never "top 68%".
     */
    public static function placementSummary(int $rank, int $total): string
    {
        if ($total <= 0 || $rank <= 0) {
            return '';
        }

        $percentile = round(($rank / $total) * 100, 1);

        if ($percentile <= 50) {
            return 'top ' . max(1, (int) round($percentile)) . '%';
        }

        $beatCount = $total - $rank;
        if ($beatCount > 0) {
            return 'beat ' . $beatCount . ' ' . ($beatCount === 1 ? 'shooter' : 'shooters');
        }

        return '';
    }

    /**
     * Compact, capitalised variant of placementSummary() — purpose-built
     * for chips, pills, badges, or anywhere we want a short label that
     * isn't a full sentence.
     *
     *   rank 5 of 47   → "Top 11%"
     *   rank 32 of 47  → "Beat 15"   (drops the noun, the chip context implies it)
     *   rank 47 of 47  → ""
     *
     * If the surrounding sentence already mentions "shooters", call
     * placementSummary() instead so the prose reads naturally.
     */
    public static function placementSummaryShort(int $rank, int $total): string
    {
        if ($total <= 0 || $rank <= 0) {
            return '';
        }

        $percentile = round(($rank / $total) * 100, 1);

        if ($percentile <= 50) {
            return 'Top ' . max(1, (int) round($percentile)) . '%';
        }

        $beatCount = $total - $rank;
        if ($beatCount > 0) {
            return 'Beat ' . $beatCount;
        }

        return '';
    }

    /**
     * Single source of truth for the "You finished #X of Y …" fun fact.
     * Drops the misleading "(top 68%)" copy and falls back to the honest
     * "beat N shooters" phrasing for bottom-half finishes.
     */
    private function placementFunFact(int $rank, int $total): string
    {
        $base = "You finished #{$rank} out of {$total} shooters";
        $summary = self::placementSummary($rank, $total);

        return $summary === '' ? $base : "{$base} ({$summary})";
    }

    /**
     * English ordinal suffix (1st, 2nd, 3rd, 4th, … 21st, 22nd, 23rd, …).
     * The 11th-13th teens are "th" regardless of last digit.
     */
    public static function ordinalSuffix(int $n): string
    {
        $abs = abs($n);
        if ($abs % 100 >= 11 && $abs % 100 <= 13) {
            return 'th';
        }

        return match ($abs % 10) {
            1 => 'st',
            2 => 'nd',
            3 => 'rd',
            default => 'th',
        };
    }

    /**
     * Best / worst stage is chosen by raw points (score), matching how the
     * match is won. Ties are broken by hit-rate so a stage with fewer
     * targets but a cleaner run still wins over a sloppy higher-target one.
     * We pass through hits/total so the report can show "3/5 impacts"
     * instead of a percentage — impacts is the canonical language shooters
     * use, percentage is derived and confusing next to the points value.
     */
    private function bestStage(array $stages): ?array
    {
        if (empty($stages)) return null;

        $best = collect($stages)
            ->sort(function ($a, $b) {
                if ($a['score'] !== $b['score']) return $b['score'] <=> $a['score'];
                return ($b['hit_rate'] ?? 0) <=> ($a['hit_rate'] ?? 0);
            })
            ->first();

        return $this->stageHeadline($best);
    }

    private function worstStage(array $stages): ?array
    {
        if (empty($stages)) return null;

        $worst = collect($stages)
            ->sort(function ($a, $b) {
                if ($a['score'] !== $b['score']) return $a['score'] <=> $b['score'];
                return ($a['hit_rate'] ?? 0) <=> ($b['hit_rate'] ?? 0);
            })
            ->first();

        return $this->stageHeadline($worst);
    }

    private function stageHeadline(array $stage): array
    {
        $hits = (int) ($stage['hits'] ?? 0);
        $misses = (int) ($stage['misses'] ?? 0);
        $noShots = (int) ($stage['no_shots'] ?? 0);
        $targets = $hits + $misses + $noShots;

        return [
            'label' => $stage['label'],
            'hit_rate' => $stage['hit_rate'] ?? 0,
            'score' => $stage['score'],
            'hits' => $hits,
            'targets' => $targets,
        ];
    }

    private function median(Collection $values): float
    {
        $sorted = $values->sort()->values();
        $count = $sorted->count();

        if ($count === 0) return 0;
        if ($count % 2 === 0) {
            return ($sorted[$count / 2 - 1] + $sorted[$count / 2]) / 2;
        }

        return $sorted[intdiv($count, 2)];
    }

    // ── Gong / shot hit-rate analysis ───────────────────────────────────

    private function standardGongHitRates(Collection $allScores, Collection $allGongs, int $shooterCount, array $gongDistanceMap = []): array
    {
        if ($shooterCount === 0 || $allGongs->isEmpty()) {
            return ['hardest' => null, 'easiest' => null];
        }

        $hitsByGong = $allScores->where('is_hit', true)->groupBy('gong_id')
            ->map(fn ($group) => $group->count());

        $gongRates = $allGongs->map(function ($g) use ($hitsByGong, $shooterCount, $gongDistanceMap) {
            $hits = $hitsByGong->get($g->id, 0);
            return [
                'gong_id' => $g->id,
                'label' => $g->label,
                'distance' => $gongDistanceMap[$g->id] ?? null,
                'hit_rate' => round($hits / $shooterCount * 100, 1),
            ];
        });

        $hardest = $gongRates->sortBy('hit_rate')->first();
        $easiest = $gongRates->sortByDesc('hit_rate')->first();

        $formatGong = function ($g) {
            $label = $g['label'];
            if ($g['distance']) $label .= " at {$g['distance']}m";
            return ['label' => $label, 'hit_rate' => $g['hit_rate']];
        };

        return [
            'hardest' => $hardest ? $formatGong($hardest) : null,
            'easiest' => $easiest ? $formatGong($easiest) : null,
        ];
    }

    private function prsShotHitRates(ShootingMatch $match, Collection $targetSets, int $shooterCount): array
    {
        if ($shooterCount === 0) {
            return ['hardest' => null, 'easiest' => null];
        }

        $shots = PrsShotScore::where('match_id', $match->id)->get();

        $grouped = $shots->groupBy(fn ($s) => "{$s->stage_id}-{$s->shot_number}");

        $rates = $grouped->map(function ($group, $key) use ($shooterCount, $targetSets) {
            [$stageId, $shotNumber] = explode('-', $key);
            $hits = $group->filter(function ($s) {
                $result = $s->result instanceof \BackedEnum ? $s->result->value : (string) $s->result;
                return $result === 'hit';
            })->count();

            $stage = $targetSets->firstWhere('id', (int) $stageId);
            $label = ($stage ? $stage->label : "Stage {$stageId}") . " Shot {$shotNumber}";

            return [
                'label' => $label,
                'hit_rate' => round($hits / $shooterCount * 100, 1),
            ];
        });

        return [
            'hardest' => $rates->sortBy('hit_rate')->first(),
            'easiest' => $rates->sortByDesc('hit_rate')->first(),
        ];
    }

    private function prsShotHitRatesLegacy(Collection $allScores, Collection $targetSets, int $shooterCount): array
    {
        if ($shooterCount === 0 || $targetSets->isEmpty()) {
            return ['hardest' => null, 'easiest' => null];
        }

        $allGongs = $targetSets->flatMap->gongs;
        $hitsByGong = collect();
        foreach ($allScores as $key => $score) {
            if ($score->is_hit) {
                $gongId = $score->gong_id;
                $hitsByGong[$gongId] = ($hitsByGong[$gongId] ?? 0) + 1;
            }
        }

        $rates = $allGongs->map(function ($g) use ($hitsByGong, $shooterCount, $targetSets) {
            $hits = $hitsByGong[$g->id] ?? 0;
            $stage = $targetSets->firstWhere('id', $g->target_set_id);
            $label = ($stage ? $stage->label : '') . " #{$g->number}";

            return [
                'label' => trim($label),
                'hit_rate' => round($hits / $shooterCount * 100, 1),
            ];
        });

        return [
            'hardest' => $rates->sortBy('hit_rate')->first(),
            'easiest' => $rates->sortByDesc('hit_rate')->first(),
        ];
    }

    // ── Accuracy breakdown ──────────────────────────────────────────────
    //
    // Per-shooter "where did your shots actually land?" view, surfaced on
    // the shooter share view / PDF. Five sections, each independently
    // gated on whether the underlying metadata exists:
    //
    //   shot_order            — first round impact %, follow-up shot %
    //                           (always available, derived from gong/shot
    //                           order on every match type)
    //   rounds_fired_pct      — % of available rounds the shooter actually
    //                           sent downrange (PRS only — standard / RF
    //                           don't track "didn't fire" as a distinct
    //                           result, every gong has a hit/miss)
    //   distance_brackets     — hit % grouped into 200-300 / 300-400 /
    //                           400-500 / 500-600 / 600-800 / 800m+
    //                           (only emitted when stages / gongs carry
    //                           distance metadata across more than one
    //                           bucket — otherwise it's noise)
    //   position_brackets     — hit % grouped by stage position name
    //                           ("Prone", "Positional", etc). Requires
    //                           the PRS stage author to have built a
    //                           `stage_shot_sequence` row per shot, which
    //                           only the new PRS pipeline supports.
    //   target_size_brackets  — hit % grouped by gong angular size in
    //                           mrad (≤0.5 / 0.5–1 / 1–2 / 2+). Computed
    //                           from gongs.target_size_mm divided by
    //                           distance, so requires both fields to be
    //                           populated for at least some gongs.

    /**
     * Top-level entry — collects the shooter's per-shot records once and
     * derives every bracket from that flat list, so every match type goes
     * through the same code path with the same edge cases.
     *
     * @return array<string, mixed>
     */
    private function buildAccuracyBreakdown(ShootingMatch $match, Shooter $shooter): array
    {
        $shots = $this->collectShooterShots($match, $shooter);

        $isPrs = $match->scoring_type === 'prs';

        return [
            'shot_order' => $this->bucketShotsByOrder($shots),
            'rounds_fired' => $isPrs ? $this->roundsFiredFromShots($shots) : null,
            'distance_brackets' => $this->bucketShotsByDistance($shots),
            'position_brackets' => $this->bucketShotsByPosition($shots),
            'target_size_brackets' => $this->bucketShotsByTargetSize($shots),
        ];
    }

    /**
     * Build a flat per-shot record list for the shooter, regardless of
     * scoring type. Each row has:
     *   stage_id         — int — needed so the bucketers can pair
     *                       shot #1 with shot #2 within the same stage
     *                       (e.g. follow-up impact % is shot #2 hit
     *                       rate **conditional on shot #1 hitting**,
     *                       which is per-stage logic — not a flat
     *                       cross-match shot-2 rate).
     *   order            — 1-based shot index within its stage
     *   hit              — true / false / null (null = "not taken")
     *   distance_m       — int|null
     *   position         — string|null  (PRS only; pulled via
     *                       stage_shot_sequence -> stage_positions.name)
     *   target_size_mrad — float|null   (computed from mm/distance)
     *
     * @return list<array{stage_id:int,order:int,hit:?bool,distance_m:?int,position:?string,target_size_mrad:?float}>
     */
    private function collectShooterShots(ShootingMatch $match, Shooter $shooter): array
    {
        if ($match->scoring_type === 'elr') {
            // ELR has its own scoring model + per-shot data already
            // surfaced via stage_details — keep the breakdown disabled
            // for now rather than half-fake it.
            return [];
        }

        $targetSets = $match->targetSets()
            ->orderBy('sort_order')
            ->with(['gongs' => fn ($q) => $q->orderBy('number')])
            ->get();

        if ($targetSets->isEmpty()) {
            return [];
        }

        // Per-stage metadata enrichers so PRS can attach position +
        // size + distance to the recorded prs_shot_scores rows. For
        // standard / RF we only need the gong list.
        $stageIds = $targetSets->pluck('id');
        $sequenceByStage = collect();
        $positionsById = collect();

        if ($match->scoring_type === 'prs') {
            $sequenceByStage = \App\Models\StageShotSequence::whereIn('stage_id', $stageIds)
                ->get()
                ->groupBy('stage_id')
                ->map(fn ($rows) => $rows->keyBy('shot_number'));

            $positionsById = \App\Models\StagePosition::whereIn('stage_id', $stageIds)
                ->get()
                ->keyBy('id');
        }

        $gongsById = $targetSets->flatMap->gongs->keyBy('id');

        $isPrsNew = $match->scoring_type === 'prs'
            && PrsStageResult::where('match_id', $match->id)->exists();

        if ($isPrsNew) {
            return $this->collectPrsShots(
                $match, $shooter, $targetSets, $sequenceByStage,
                $positionsById, $gongsById
            );
        }

        return $this->collectGongScoreShots($shooter, $targetSets, $gongsById);
    }

    /**
     * PRS new pipeline — one row per `prs_shot_scores` entry, enriched
     * with stage_shot_sequence position/gong if the match director set
     * up that mapping.
     *
     * @return list<array{stage_id:int,order:int,hit:?bool,distance_m:?int,position:?string,target_size_mrad:?float}>
     */
    private function collectPrsShots(
        ShootingMatch $match, Shooter $shooter, Collection $targetSets,
        Collection $sequenceByStage, Collection $positionsById, Collection $gongsById
    ): array {
        $shots = PrsShotScore::where('match_id', $match->id)
            ->where('shooter_id', $shooter->id)
            ->orderBy('stage_id')
            ->orderBy('shot_number')
            ->get();

        $expectedByStage = [];
        foreach ($targetSets as $ts) {
            $expectedByStage[$ts->id] = $ts->total_shots
                ?: $ts->gongs->count();
        }

        $stageDistanceById = $targetSets->keyBy('id')
            ->map(fn ($ts) => $ts->distance_meters);

        $rows = [];
        $seenByStage = [];

        foreach ($shots as $shot) {
            $stageId = $shot->stage_id;
            $shotNumber = (int) $shot->shot_number;
            $seenByStage[$stageId][$shotNumber] = true;

            $resultValue = $shot->result instanceof \BackedEnum
                ? $shot->result->value
                : (string) $shot->result;

            $hit = match ($resultValue) {
                'hit'  => true,
                'miss' => false,
                default => null,
            };

            $rows[] = $this->buildShotRow(
                $shotNumber, $hit, $stageId,
                $sequenceByStage, $positionsById, $gongsById, $stageDistanceById
            );
        }

        // Fill in "not taken" rows for any expected shot the shooter
        // didn't have a prs_shot_scores entry for, so rounds-fired %
        // accounts for shots they never sent.
        foreach ($expectedByStage as $stageId => $expectedCount) {
            for ($n = 1; $n <= $expectedCount; $n++) {
                if (! isset($seenByStage[$stageId][$n])) {
                    $rows[] = $this->buildShotRow(
                        $n, null, $stageId,
                        $sequenceByStage, $positionsById, $gongsById, $stageDistanceById
                    );
                }
            }
        }

        return $rows;
    }

    /**
     * Standard / Royal Flush / PRS legacy — one row per gong on each
     * stage, ordered by gong number. `hit` is null only when the
     * scorer never recorded a row for that gong (rare in practice, but
     * we treat it as "not taken" so the rounds-fired math still works
     * if a future scoring type opts in).
     *
     * @return list<array{stage_id:int,order:int,hit:?bool,distance_m:?int,position:?string,target_size_mrad:?float}>
     */
    private function collectGongScoreShots(
        Shooter $shooter, Collection $targetSets, Collection $gongsById
    ): array {
        $allGongIds = $gongsById->keys();

        $scoresByGong = Score::query()
            ->where('shooter_id', $shooter->id)
            ->whereIn('gong_id', $allGongIds)
            ->get()
            ->keyBy('gong_id');

        $rows = [];
        foreach ($targetSets as $ts) {
            foreach ($ts->gongs as $g) {
                $score = $scoresByGong->get($g->id);
                $hit = $score ? (bool) $score->is_hit : null;

                $distance = $g->distance_meters ?: $ts->distance_meters;
                $sizeMrad = $this->mradFromMm($g->target_size_mm, $distance);

                $rows[] = [
                    'stage_id' => (int) $ts->id,
                    'order' => (int) $g->number,
                    'hit' => $hit,
                    'distance_m' => $distance ? (int) $distance : null,
                    'position' => null,
                    'target_size_mrad' => $sizeMrad,
                ];
            }
        }

        return $rows;
    }

    /**
     * Build a single PRS shot record, looking up position + distance +
     * size via the stage_shot_sequence mapping when the author wired one
     * up. Falls back to the stage's distance if the sequence row or the
     * gong distance is missing.
     *
     * @return array{stage_id:int,order:int,hit:?bool,distance_m:?int,position:?string,target_size_mrad:?float}
     */
    private function buildShotRow(
        int $shotNumber, ?bool $hit, int $stageId,
        Collection $sequenceByStage, Collection $positionsById,
        Collection $gongsById, Collection $stageDistanceById
    ): array {
        $sequence = $sequenceByStage->get($stageId)?->get($shotNumber);

        $position = null;
        $distance = null;
        $sizeMrad = null;

        if ($sequence) {
            $position = $positionsById->get($sequence->position_id)?->name;
            $gong = $gongsById->get($sequence->gong_id);
            if ($gong) {
                $distance = $gong->distance_meters;
                $sizeMrad = $this->mradFromMm($gong->target_size_mm, $distance);
            }
        }

        $distance = $distance ?: $stageDistanceById->get($stageId);

        return [
            'stage_id' => $stageId,
            'order' => $shotNumber,
            'hit' => $hit,
            'distance_m' => $distance ? (int) $distance : null,
            'position' => $position,
            'target_size_mrad' => $sizeMrad,
        ];
    }

    /**
     * Convert plate width in mm at a given distance to angular size in
     * mrad (1 mrad = the angle that subtends 1 unit at 1000 units of
     * distance, so mm at meters → mm / (m * 1000) gives mrad). Returns
     * null when either input is missing or zero so we don't bucket on
     * fake data.
     */
    private function mradFromMm($mm, $distanceM): ?float
    {
        $mm = (float) $mm;
        $distance = (float) $distanceM;
        if ($mm <= 0 || $distance <= 0) {
            return null;
        }

        return round($mm / ($distance * 1000) * 1000, 2);
    }

    /**
     * "First Round Impact %" + "Follow-Up Shot %" tiles.
     *
     * - First Round Impact = % of shot #1 across all stages that hit
     *   (the easy-to-define one).
     *
     * - Follow-Up Shot = % of shot #2 that hit, **only counting
     *   stages where shot #1 hit**. This is the PRS definition of a
     *   follow-up shot — it's a conditional rate, not a flat
     *   shot-2-across-the-match rate. Doing the flat version makes
     *   the number meaningless: a shooter who first-rounds 33%
     *   would get the same "follow-up %" if their shot-2 was
     *   independent random as if it was tightly correlated with
     *   their shot-1, which conflates two very different skills.
     *   Conditional on shot-1 hitting tells you "given you got the
     *   first impact, did you stay on it for the follow-up" — which
     *   is the question the user actually wants answered.
     *
     * The follow-up tile only renders when there's at least one
     * stage where shot #1 hit AND a shot #2 exists, so we don't
     * confront the shooter with "0% follow-ups (0 of 0)" on a
     * single-shot match or a match where they didn't first-round
     * anything.
     *
     * @param  list<array<string, mixed>>  $shots
     * @return list<array{label:string,hit_rate:float,hits:int,attempts:int}>
     */
    private function bucketShotsByOrder(array $shots): array
    {
        if (empty($shots)) {
            return [];
        }

        // Group shots by stage so we can pair shot #1 with the matching
        // shot #2 on the same stage (the conditional follow-up math
        // doesn't make sense across stages).
        $byStage = [];
        foreach ($shots as $s) {
            $byStage[$s['stage_id']][$s['order']] = $s;
        }

        $firstRoundAttempts = 0;
        $firstRoundHits = 0;
        $followUpAttempts = 0;
        $followUpHits = 0;

        foreach ($byStage as $stageShots) {
            $shotOne = $stageShots[1] ?? null;
            $shotTwo = $stageShots[2] ?? null;

            if ($shotOne !== null) {
                // "Not taken" still counts as an attempt — if you
                // chose to skip your first round on a stage, that's
                // part of your first-round impact rate.
                $firstRoundAttempts++;
                if ($shotOne['hit'] === true) {
                    $firstRoundHits++;
                }
            }

            // Follow-up only counts when shot #1 was an impact AND
            // a shot #2 exists for that stage. If shot #1 missed
            // there's no follow-up to evaluate; if there's no shot
            // #2 the stage is single-round and irrelevant here.
            if ($shotOne !== null && $shotOne['hit'] === true && $shotTwo !== null) {
                $followUpAttempts++;
                if ($shotTwo['hit'] === true) {
                    $followUpHits++;
                }
            }
        }

        $out = [];

        if ($firstRoundAttempts > 0) {
            $out[] = [
                'label' => 'First Round Impact',
                'hit_rate' => round($firstRoundHits / $firstRoundAttempts * 100, 1),
                'hits' => $firstRoundHits,
                'attempts' => $firstRoundAttempts,
            ];
        }

        if ($followUpAttempts > 0) {
            $out[] = [
                'label' => 'Follow-Up Shot',
                'hit_rate' => round($followUpHits / $followUpAttempts * 100, 1),
                'hits' => $followUpHits,
                'attempts' => $followUpAttempts,
            ];
        }

        return $out;
    }

    /**
     * Shots actually sent downrange (hits + misses) versus shots the
     * stage allowed (hits + misses + not_taken). Only meaningful when
     * the scoring system tracks "not taken" as a distinct outcome,
     * which today is PRS only.
     *
     * @param  list<array<string, mixed>>  $shots
     * @return array{pct:float,fired:int,total:int}|null
     */
    private function roundsFiredFromShots(array $shots): ?array
    {
        if (empty($shots)) {
            return null;
        }

        $fired = 0;
        foreach ($shots as $s) {
            if ($s['hit'] !== null) {
                $fired++;
            }
        }
        $total = count($shots);

        return [
            'pct' => $total > 0 ? round($fired / $total * 100, 1) : 0.0,
            'fired' => $fired,
            'total' => $total,
        ];
    }

    /**
     * Distance brackets (200-300m, 300-400m, ...). Skipped when fewer
     * than two distinct buckets have any data — a single-bracket match
     * isn't telling the shooter anything new.
     *
     * @param  list<array<string, mixed>>  $shots
     * @return list<array{label:string,hit_rate:float,hits:int,attempts:int}>|null
     */
    private function bucketShotsByDistance(array $shots): ?array
    {
        $brackets = [
            '<200m'    => fn ($d) => $d < 200,
            '200-300m' => fn ($d) => $d >= 200 && $d < 300,
            '300-400m' => fn ($d) => $d >= 300 && $d < 400,
            '400-500m' => fn ($d) => $d >= 400 && $d < 500,
            '500-600m' => fn ($d) => $d >= 500 && $d < 600,
            '600-800m' => fn ($d) => $d >= 600 && $d < 800,
            '800m+'    => fn ($d) => $d >= 800,
        ];

        return $this->bucketShotsBy($shots, function ($s) use ($brackets) {
            $d = $s['distance_m'];
            if ($d === null) {
                return null;
            }
            foreach ($brackets as $label => $matches) {
                if ($matches($d)) {
                    return $label;
                }
            }
            return null;
        }, array_keys($brackets));
    }

    /**
     * Hit % per stage position name, ordered alphabetically so the
     * card is stable across reports.
     *
     * @param  list<array<string, mixed>>  $shots
     * @return list<array{label:string,hit_rate:float,hits:int,attempts:int}>|null
     */
    private function bucketShotsByPosition(array $shots): ?array
    {
        return $this->bucketShotsBy($shots, fn ($s) => $s['position'] ?: null);
    }

    /**
     * Target size buckets in mrad (smaller = harder shot at distance).
     * The cutoffs chosen here roughly map to the steel sizes most clubs
     * carry: ≤0.5 mrad is the "barely there" plate, 2+ mrad is "you
     * shouldn't be missing this".
     *
     * @param  list<array<string, mixed>>  $shots
     * @return list<array{label:string,hit_rate:float,hits:int,attempts:int}>|null
     */
    private function bucketShotsByTargetSize(array $shots): ?array
    {
        $brackets = [
            '≤0.5 mrad'  => fn ($v) => $v <= 0.5,
            '0.5–1 mrad' => fn ($v) => $v > 0.5 && $v <= 1.0,
            '1–2 mrad'   => fn ($v) => $v > 1.0 && $v <= 2.0,
            '2+ mrad'    => fn ($v) => $v > 2.0,
        ];

        return $this->bucketShotsBy($shots, function ($s) use ($brackets) {
            $v = $s['target_size_mrad'];
            if ($v === null) {
                return null;
            }
            foreach ($brackets as $label => $matches) {
                if ($matches($v)) {
                    return $label;
                }
            }
            return null;
        }, array_keys($brackets));
    }

    /**
     * Generic "group shots into named buckets and emit hit %" helper.
     * Returns null if the bucketer couldn't classify any shot or if
     * fewer than two non-empty buckets resulted — both cases mean the
     * card would be misleading or trivially uninteresting and should
     * be hidden, per the user's "only show if the match director sets
     * up the stages correctly" requirement.
     *
     * @param  list<array<string, mixed>>  $shots
     * @param  callable(array<string, mixed>): ?string  $bucketer
     * @param  list<string>|null  $orderedLabels  preferred order
     * @return list<array{label:string,hit_rate:float,hits:int,attempts:int}>|null
     */
    private function bucketShotsBy(array $shots, callable $bucketer, ?array $orderedLabels = null): ?array
    {
        if (empty($shots)) {
            return null;
        }

        $buckets = [];
        foreach ($shots as $s) {
            $label = $bucketer($s);
            if ($label === null) {
                continue;
            }
            $buckets[$label]['attempts'] = ($buckets[$label]['attempts'] ?? 0) + 1;
            if ($s['hit'] === true) {
                $buckets[$label]['hits'] = ($buckets[$label]['hits'] ?? 0) + 1;
            } else {
                $buckets[$label]['hits'] = $buckets[$label]['hits'] ?? 0;
            }
        }

        // Director didn't fill in metadata, or it was all the same
        // bracket — either way, hide the card.
        if (count($buckets) < 2) {
            return null;
        }

        $labels = $orderedLabels !== null
            ? array_values(array_filter($orderedLabels, fn ($l) => isset($buckets[$l])))
            : array_keys($buckets);

        if ($orderedLabels === null) {
            sort($labels);
        }

        $out = [];
        foreach ($labels as $label) {
            $entry = $buckets[$label];
            $out[] = [
                'label' => $label,
                'hit_rate' => $entry['attempts'] > 0
                    ? round($entry['hits'] / $entry['attempts'] * 100, 1)
                    : 0.0,
                'hits' => $entry['hits'],
                'attempts' => $entry['attempts'],
            ];
        }

        return $out;
    }

    private function elrTargetHitRates(Collection $allShots, Collection $stages, int $shooterCount): array
    {
        if ($shooterCount === 0) {
            return ['hardest' => null, 'easiest' => null];
        }

        $allTargets = $stages->flatMap->targets;
        $flatShots = $allShots->flatten(1);
        $hitsByTarget = $flatShots->filter(fn ($s) => $s->isHit())->groupBy('elr_target_id')
            ->map(fn ($group) => $group->unique('shooter_id')->count());

        $rates = $allTargets->map(function ($t) use ($hitsByTarget, $shooterCount) {
            $hitters = $hitsByTarget->get($t->id, 0);
            return [
                'label' => "{$t->name} ({$t->distance_m}m)",
                'hit_rate' => round($hitters / $shooterCount * 100, 1),
            ];
        });

        return [
            'hardest' => $rates->sortBy('hit_rate')->first(),
            'easiest' => $rates->sortByDesc('hit_rate')->first(),
        ];
    }

    // ── Fun facts ───────────────────────────────────────────────────────

    private function generateStandardFunFacts(
        Shooter $shooter, int $rank, int $total, float $totalScore, int $totalHits,
        int $totalGongCount, array $stages, Collection $ranked, array $gongHitRates,
        Collection $shooterScores, Collection $allGongs, Collection $fieldHitRates,
        array $gongDistanceMap = [], ?Collection $targetSets = null
    ): array {
        $facts = [];
        $facts[] = $this->placementFunFact($rank, $total);

        $hitRate = $totalGongCount > 0 ? round($totalHits / $totalGongCount * 100, 1) : 0;
        $avgHitRate = round($fieldHitRates->avg(), 1);
        $facts[] = "You hit {$totalHits} of {$totalGongCount} targets — {$hitRate}% hit rate"
            . ($hitRate > $avgHitRate ? " (above field average of {$avgHitRate}%)" : '');

        if (!empty($stages)) {
            $best = collect($stages)->sortByDesc('hit_rate')->first();
            $beatCount = $this->shootersBeatOnStage($best, $ranked, $stages);
            if ($beatCount > 0) {
                $beatPct = round($beatCount / max($total - 1, 1) * 100, 0);
                $facts[] = "Your best stage was {$best['label']} — you beat {$beatPct}% of shooters there";
            }
        }

        $winner = $ranked->first();
        if ($winner && $winner['id'] !== $shooter->id) {
            $diff = round($winner['total'] - $totalScore, 2);
            $facts[] = "The winner ({$winner['name']}) scored {$winner['total']} — {$diff} points ahead of you";
        }

        if ($gongHitRates['hardest']) {
            $hardest = $gongHitRates['hardest'];
            $shooterHitHardest = $this->didShooterHitGong($shooterScores, $allGongs, $hardest, $gongDistanceMap);
            $verb = $shooterHitHardest ? 'you nailed it' : 'you missed it';
            $facts[] = "The hardest gong was {$hardest['label']} ({$hardest['hit_rate']}% hit rate) — {$verb}";
        }

        $streak = $targetSets !== null
            ? $this->longestHitStreak($shooterScores, $targetSets)
            : $this->longestHitStreakFlat($shooterScores, $allGongs);
        if ($streak >= 3) {
            $facts[] = "Your longest hit streak was {$streak} consecutive hits on a single stage";
        }

        return array_slice($facts, 0, 6);
    }

    private function generatePrsFunFacts(
        Shooter $shooter, int $rank, int $total, int $totalHits, int $totalTargets,
        float $totalTime, array $stages, Collection $ranked, array $shotHitRates
    ): array {
        $facts = [];
        $facts[] = $this->placementFunFact($rank, $total);

        $hitRate = $totalTargets > 0 ? round($totalHits / $totalTargets * 100, 1) : 0;
        $avgHits = round($ranked->avg('hits'), 1);
        $facts[] = "You scored {$totalHits}/{$totalTargets} hits — {$hitRate}% hit rate";

        if ($totalHits > $avgHits) {
            $facts[] = "You beat the field average of {$avgHits} hits";
        }

        if ($totalTime > 0) {
            $avgTime = round($ranked->avg('agg_time'), 1);
            if ($totalTime < $avgTime) {
                $facts[] = "Your total time of {$totalTime}s was faster than the field average of {$avgTime}s";
            }
        }

        if (!empty($stages)) {
            $best = collect($stages)->sortByDesc('hit_rate')->first();
            $facts[] = "Your best stage was {$best['label']} with {$best['hit_rate']}% hit rate";
        }

        if ($shotHitRates['hardest']) {
            $hardest = $shotHitRates['hardest'];
            $facts[] = "The hardest shot was {$hardest['label']} — only {$hardest['hit_rate']}% of shooters hit it";
        }

        $winner = $ranked->first();
        if ($winner && $winner['id'] !== $shooter->id) {
            $diff = $winner['hits'] - $totalHits;
            $facts[] = "The winner ({$winner['name']}) had {$winner['hits']} hits — {$diff} more than you";
        }

        return array_slice($facts, 0, 6);
    }

    private function generateElrFunFacts(
        Shooter $shooter, int $rank, int $total, float $totalPoints, int $totalHits,
        int $totalTargets, int $furthestHitM, array $stages, Collection $ranked,
        array $targetHitRates, int $fieldFurthest
    ): array {
        $facts = [];
        $facts[] = $this->placementFunFact($rank, $total);

        $hitRate = $totalTargets > 0 ? round($totalHits / $totalTargets * 100, 1) : 0;
        $facts[] = "You scored {$totalPoints} points hitting {$totalHits} of {$totalTargets} targets ({$hitRate}%)";

        if ($furthestHitM > 0) {
            $facts[] = "Your furthest hit was at {$furthestHitM}m";
            if ($furthestHitM === $fieldFurthest) {
                $facts[] = "That ties for the furthest hit of the entire match!";
            }
        }

        $avgPoints = round($ranked->avg('total_points'), 1);
        if ($totalPoints > $avgPoints) {
            $facts[] = "You beat the field average of {$avgPoints} points";
        }

        if ($targetHitRates['hardest']) {
            $hardest = $targetHitRates['hardest'];
            $facts[] = "The hardest target was {$hardest['label']} — only {$hardest['hit_rate']}% hit it";
        }

        $winner = $ranked->first();
        if ($winner && $winner['id'] !== $shooter->id) {
            $diff = round($winner['total_points'] - $totalPoints, 2);
            $facts[] = "The winner ({$winner['name']}) scored {$winner['total_points']} — {$diff} points ahead";
        }

        return array_slice($facts, 0, 6);
    }

    // ── Fun-fact sub-helpers ────────────────────────────────────────────

    private function shootersBeatOnStage(array $bestStage, Collection $ranked, array $stages): int
    {
        $stageLabel = $bestStage['label'];
        $myScore = $bestStage['score'];
        $count = 0;

        // We don't have per-shooter-per-stage data in the ranked collection,
        // so we approximate using the shooter's score vs their proportional stage contribution.
        // For a simpler metric, count those with a lower total.
        foreach ($ranked as $entry) {
            if ($entry['total'] < $myScore) $count++;
        }

        return $count;
    }

    private function didShooterHitGong(Collection $shooterScores, Collection $allGongs, array $hardest, array $gongDistanceMap = []): bool
    {
        $label = $hardest['label'];

        foreach ($allGongs as $g) {
            $gongLabel = $g->label;
            $distance = $gongDistanceMap[$g->id] ?? null;
            if ($distance) $gongLabel .= " at {$distance}m";

            if ($gongLabel === $label) {
                $score = $shooterScores->get($g->id);
                return $score && $score->is_hit;
            }
        }

        return false;
    }

    /**
     * Longest run of consecutive hits constrained to a single stage (target set).
     * The streak does NOT carry across distance/stage boundaries — e.g. a hit
     * on the last 400 m gong followed by a hit on the first 500 m gong is NOT
     * a streak of 2, it's two independent streaks of 1.
     */
    private function longestHitStreak(Collection $shooterScores, Collection $targetSets): int
    {
        $maxStreak = 0;

        foreach ($targetSets as $ts) {
            $currentStreak = 0;

            $gongs = $ts->gongs ?? collect();
            foreach ($gongs as $g) {
                $score = $shooterScores->get($g->id);
                if ($score && $score->is_hit) {
                    $currentStreak++;
                    $maxStreak = max($maxStreak, $currentStreak);
                } else {
                    $currentStreak = 0;
                }
            }
        }

        return $maxStreak;
    }

    /**
     * Fallback used only when target sets are not threaded through to the fun-facts
     * generator. Iterates the flat gong list with no stage boundaries.
     */
    private function longestHitStreakFlat(Collection $shooterScores, Collection $allGongs): int
    {
        $maxStreak = 0;
        $currentStreak = 0;

        foreach ($allGongs as $g) {
            $score = $shooterScores->get($g->id);
            if ($score && $score->is_hit) {
                $currentStreak++;
                $maxStreak = max($maxStreak, $currentStreak);
            } else {
                $currentStreak = 0;
            }
        }

        return $maxStreak;
    }
}
