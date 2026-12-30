<?php

declare(strict_types=1);

namespace App\Services;

/** Explicit numerical input contract, independent of storage IDs and presentation provenance. */
final class NhlPreparedPredictionContract
{
    public const VERSION = 1;

    /** Select every input used by the adopted calculator, retaining lineup and starter identities. */
    public function values(array $input): array
    {
        $out = array_intersect_key($input, array_flip(['retained_bucket_keys', 'league_usage_seconds', 'league_pk_probability']));
        foreach ($input['teams'] ?? [] as $venue => $team) {
            $side = array_intersect_key($team, array_flip(['id', 'abbrev', 'starting_goalie_id', 'goalie_confidence_buckets',
                'train_opportunity_share', 'pk_opportunities_l10', 'pp_allowed_l5', 'pk_probability', 'pp_offense_l20']));
            $side['schedule'] = array_intersect_key($team['schedule'] ?? [], array_flip([
                'back_to_back', 'games_including_target_last_7_days', 'third_in_seven', 'fourth_in_seven', 'back_to_back_fourth_in_seven']));
            $side['last_5'] = $team['team_metrics']['last_5'] ?? null;
            foreach ($team['players'] ?? [] as $id => $player) {
                $side['players'][$id] = array_intersect_key($player, array_flip(['role', 'confidence_score', 'usage', 'complete', 'history']));
                foreach ($player['buckets'] ?? [] as $strength => $buckets) {
                    foreach ($buckets as $key => $bucket) {
                        $side['players'][$id]['buckets'][$strength][$key] = array_intersect_key($bucket,
                            array_flip(['sat_per_60', 'defense_allowance', 'defense_reference', 'sog_probability', 'goal_probability',
                                'personal_sog_sample', 'personal_goal_sample', 'goal_conversion']));
                    }
                }
            }
            $out['teams'][$venue] = $side;
        }

        return $out;
    }

    /** Retain full mismatch counts with bounded examples; rounding cannot hide an input difference. */
    public function compare(array $expected, array $actual): array
    {
        $differences = [];
        $count = 0;
        $this->compareValue($expected, $actual, [], $differences, $count);

        return ['matches' => $count === 0, 'mismatch_count' => $count, 'examples' => $differences];
    }

    /** Component IDs and provenance timestamps may differ; all numerical forecasts and identities must match. */
    public function outcomes(array $prediction): array
    {
        $out = [];
        foreach ($prediction as $key => $value) {
            if (in_array($key, ['context_id', 'source_cutoff_at'], true)) {
                continue;
            }
            $out[$key] = is_array($value) ? $this->outcomes($value) : $value;
        }

        return $out;
    }

    /** Numeric parity permits floating representation noise only, never missing fields or fabricated zeros. */
    private function compareValue(mixed $expected, mixed $actual, array $path, array &$examples, int &$count): void
    {
        if (is_array($expected) && is_array($actual)) {
            foreach (array_unique([...array_keys($expected), ...array_keys($actual)]) as $key) {
                if (! array_key_exists($key, $expected) || ! array_key_exists($key, $actual)) {
                    $count++;
                    if (count($examples) < 30) {
                        $examples[] = ['path' => implode('.', [...$path, $key]), 'reason' => 'missing_field'];
                    }
                } else {
                    $this->compareValue($expected[$key], $actual[$key], [...$path, $key], $examples, $count);
                }
            }
            return;
        }
        $matches = is_numeric($expected) && is_numeric($actual)
            ? is_finite((float) $expected) && is_finite((float) $actual) && abs((float) $expected - (float) $actual) <= 1.0e-9
            : $expected === $actual;
        if (! $matches) {
            $count++;
            if (count($examples) < 30) {
                $examples[] = ['path' => implode('.', $path), 'expected' => $expected, 'actual' => $actual];
            }
        }
    }
}
