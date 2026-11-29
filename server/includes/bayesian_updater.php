<?php

declare(strict_types=1);

require_once __DIR__ . '/distributions.php';

/**
 * Likelihood-weighted posterior updating for the single optional incident count.
 */
final class QkBayesianUpdater
{
    /**
     * @param array<int,array<string,mixed>> $draws
     * @param array<int,float>|null $materialRates allocated material-event rate per draw
     * @return array{draws:array<int,array<string,mixed>>,metadata:array<string,mixed>}
     */
    public static function update(
        array $draws,
        ?int $materialLossEventCount,
        int $outputCount,
        QkDistributions $rng,
        ?array $materialRates = null,
        float $observationWindowYears = 1.0,
        float $evidenceReliabilityWeight = 1.0,
        string $incidentCountBasis = 'confirmed-material-loss',
        string $detectionMaturity = 'unknown'
    ): array {
        if ($draws === []) {
            throw new InvalidArgumentException('Posterior draws are empty.');
        }
        $outputCount = max(1, $outputCount);
        if ($materialLossEventCount === null) {
            $uniform = 1.0 / count($draws);

            return [
                'draws' => self::cycle($draws, $outputCount),
                'metadata' => [
                    'evidenceUsed' => false,
                    'materialLossEventCount' => null,
                    'evidenceStatus' => 'reference-posterior',
                    'effectiveSampleSize' => (float) count($draws),
                    // Number of particles supplied to the updater. It is not a count of genuinely
                    // distinct parameter values and it is not a measure of the information gained,
                    // so it must not be read as an independent-sample size.
                    'uniqueParticles' => count($draws),
                    'degenerate' => false,
                    'likelihoodRateBasis' => 'none',
                    'observationWindowYears' => $observationWindowYears,
                    'observationWindowBasis' => 'declared-observation-window-years',
                    'incidentCountBasis' => $incidentCountBasis,
                    'detectionMaturity' => $detectionMaturity,
                    'evidenceReliabilityWeight' => $evidenceReliabilityWeight,
                    'likelihoodWeightingMethod' => 'power-likelihood-not-applied-no-count',
                    'updateMethod' => 'cycle',
                    // Without evidence every particle carries equal weight, so downstream weighted
                    // summaries (M-3) need no special case.
                    'weights' => array_fill(0, count($draws), $uniform),
                    'ancestorIndexes' => null,
                    'logEvidence' => null,
                    'supportParticles' => count($draws),
                    'supportCollapsed' => false,
                    'resampled' => false,
                    'outputDraws' => $outputCount,
                ],
            ];
        }
        if ($materialLossEventCount < 0) {
            throw new InvalidArgumentException('Material loss event count cannot be negative.');
        }
        if (!is_finite($observationWindowYears) || $observationWindowYears <= 0.0 || $observationWindowYears > 5.0) {
            throw new InvalidArgumentException('The observation window must be positive and no more than five years.');
        }
        if (!is_finite($evidenceReliabilityWeight) || $evidenceReliabilityWeight <= 0.0 || $evidenceReliabilityWeight > 1.0) {
            throw new InvalidArgumentException('The evidence reliability weight must be in the interval (0, 1].');
        }
        $incidentCountBasis = in_array($incidentCountBasis, ['confirmed-material-loss', 'suspected-or-incomplete'], true)
            ? $incidentCountBasis
            : 'confirmed-material-loss';
        $detectionMaturity = in_array($detectionMaturity, ['limited', 'moderate', 'mature', 'unknown'], true)
            ? $detectionMaturity
            : 'unknown';

        // A supplied rate array is authoritative: it must describe the same observable as the
        // simulation for every particle. Silently ignoring or reshaping it would evaluate the
        // likelihood against a different quantity than the caller asked about (audit P1-3).
        if ($materialRates !== null) {
            $materialRates = array_values($materialRates);
            if (count($materialRates) !== count($draws)) {
                throw new InvalidArgumentException(
                    'The supplied material-rate array must contain one finite, non-negative rate per posterior draw.'
                );
            }
            foreach ($materialRates as $rate) {
                $value = (float) $rate;
                if (!is_finite($value) || $value < 0.0) {
                    throw new InvalidArgumentException(
                        'The supplied material-rate array must contain one finite, non-negative rate per posterior draw.'
                    );
                }
            }
        }

        $logWeights = [];
        $maximum = -INF;
        foreach ($draws as $index => $draw) {
            // Power likelihood for a noisy incident count. The weight never reverses the direction
            // of evidence; it only tempers the likelihood when the user says the count is suspected,
            // incomplete, or supported by limited detection/reporting maturity (CAL-3.4).
            $logWeight = $evidenceReliabilityWeight * self::logLikelihood(
                (array) $draw,
                $materialLossEventCount,
                $materialRates === null ? null : (float) ($materialRates[$index] ?? 0.0),
                $observationWindowYears
            );
            $logWeights[] = $logWeight;
            $maximum = max($maximum, $logWeight);
        }
        if (!is_finite($maximum)) {
            throw new RuntimeException('The supplied evidence is incompatible with every posterior draw.');
        }
        $weights = [];
        $total = 0.0;
        foreach ($logWeights as $logWeight) {
            $weight = exp($logWeight - $maximum);
            $weights[] = $weight;
            $total += $weight;
        }
        if ($total <= 0.0 || !is_finite($total)) {
            throw new RuntimeException('Posterior likelihood weights are not finite.');
        }
        foreach ($weights as $index => $weight) {
            $weights[$index] = $weight / $total;
        }
        $ess = self::effectiveSampleSize($weights);
        $particles = count($draws);
        // Scale-free degeneracy. An absolute ESS threshold is meaningless for a small particle set
        // (a single particle always has ESS 1), so the effective sample is compared with the number
        // of particles supplied. The label then means "the evidence left fewer than 5% of the
        // particles carrying weight" at any package size.
        $essShare = $particles > 0 ? $ess / $particles : 0.0;
        $degenerate = $essShare < 0.05;
        // Mathematical incompatibility differs from statistical fragility: a collapsed support can
        // still have finite weights, and an incompatible observation is already rejected above.
        $supportParticles = 0;
        foreach ($weights as $weight) {
            if ($weight > 1.0e-12) {
                $supportParticles++;
            }
        }
        $supportCollapsed = $supportParticles < 30;
        $ancestors = self::systematicAncestors($weights, $outputCount, $rng->uniform());
        $resampledDraws = [];
        foreach ($ancestors as $ancestor) {
            $resampledDraws[] = $draws[$ancestor];
        }

        return [
            'draws' => $resampledDraws,
            'metadata' => [
                'evidenceUsed' => true,
                'materialLossEventCount' => $materialLossEventCount,
                'effectiveSampleSize' => $ess,
                'effectiveSampleSizeShare' => $essShare,
                'lowEffectiveSampleSize' => $degenerate,
                // 'evidence-updated' means the observation is compatible with the package;
                // 'evidence-incompatible' means the weights collapsed, so the returned estimates are
                // resampled duplicates rather than a calibrated organisation-specific posterior.
                'evidenceStatus' => $degenerate ? 'evidence-incompatible' : 'evidence-updated',
                // Particles supplied to the updater, before weighting and before the systematic
                // resample. The resample duplicates ancestors, so this is neither the number of
                // distinct values in the output nor evidence that the evidence was informative.
                'uniqueParticles' => $particles,
                'degenerate' => $degenerate,
                'supportParticles' => $supportParticles,
                'supportCollapsed' => $supportCollapsed,
                'likelihoodRateBasis' => $materialRates === null
                    ? 'draw-attack-rate-times-materiality'
                    : 'allocated-material-rate',
                'observationWindowYears' => $observationWindowYears,
                'observationWindowBasis' => 'declared-observation-window-years',
                'incidentCountBasis' => $incidentCountBasis,
                'detectionMaturity' => $detectionMaturity,
                'evidenceReliabilityWeight' => $evidenceReliabilityWeight,
                'likelihoodWeightingMethod' => 'power-likelihood',
                'updateMethod' => 'systematic-resample',
                // Exact posterior weights over the supplied particles. Deterministic expectations and
                // epistemic intervals must be computed from these, not from the duplicated draws
                // (M-3): resampling discards the weight information and makes duplicated ancestors
                // look like independent evidence.
                'weights' => $weights,
                'ancestorIndexes' => $ancestors,
                // Marginal log-evidence of the observation under the package,
                //   log (1/N) Σ_i L_i = maximum + log(total) − log(N),
                // with a uniform prior over the N supplied particles. The −log(N) term is the prior
                // normalisation: without it the reported figure grows with the particle count for an
                // unchanged observation, so two packages could not be compared (M-3).
                'logEvidence' => $maximum + log($total) - log((float) $particles),
                'logEvidenceBasis' => 'uniform-prior-over-supplied-particles',
                'resampled' => true,
                'outputDraws' => $outputCount,
                'resamplingVarianceReduction' => 'single-uniform-systematic',
            ],
        ];
    }

    /**
     * Poisson log-likelihood of the observed material-event count.
     *
     * @param array<string,mixed> $draw
     */
    private static function logLikelihood(array $draw, int $count, ?float $materialRate = null, float $observationWindowYears = 1.0): float
    {
        // A supplied rate is authoritative even when it is zero: zero means "no material events are
        // possible for this draw", which is a different statement from "no rate was supplied"
        // (audit P1-3). Substituting the draw's attackRate x materiality would evaluate the
        // likelihood against an observable the caller did not ask about.
        if ($materialRate !== null) {
            if (!is_finite($materialRate) || $materialRate < 0.0) {
                throw new InvalidArgumentException('A supplied material rate must be finite and non-negative.');
            }
            $rate = $materialRate;
        } else {
            $rate = max(0.0, (float) $draw['attackRate'] * (float) $draw['materialProbability']);
        }

        if ($rate <= 0.0) {
            return $count > 0 ? -INF : 0.0;
        }
        $expectedCount = $rate * $observationWindowYears;

        return (-$expectedCount + $count * log($expectedCount)) - self::logFactorial($count);
    }

    /** @param array<int,float> $weights */
    public static function effectiveSampleSize(array $weights): float
    {
        $sum = 0.0;
        $sumSquares = 0.0;
        foreach ($weights as $weight) {
            $sum += $weight;
            $sumSquares += $weight * $weight;
        }

        return $sumSquares > 0.0 ? ($sum * $sum) / $sumSquares : 0.0;
    }

    /**
     * @param array<int,float> $weights
     * @param array<int,array<string,mixed>> $draws
     * @return array<int,array<string,mixed>>
     */
    private static function systematicResample(
        array $weights,
        array $draws,
        int $outputCount,
        float $uniform
    ): array {
        $output = [];
        foreach (self::systematicAncestors($weights, $outputCount, $uniform) as $ancestor) {
            $output[] = $draws[$ancestor];
        }

        return $output;
    }

    /**
     * Ancestor indexes of a single-uniform systematic resample.
     *
     * Invariant (audit D-6): an ancestor with zero likelihood weight is never emitted. The walk
     * therefore stops at the first index whose cumulative weight is strictly greater than the
     * position, and leading zero-weight ancestors are skipped before the first sample. With weights
     * `[0, 1]` and uniform `0` the previous loop emitted the impossible particle. The indexes are
     * returned as well as the draws so a caller can keep the exact weights alongside the resample
     * (M-3).
     *
     * @param array<int,float> $weights normalised particle weights
     * @return array<int,int>
     */
    private static function systematicAncestors(array $weights, int $outputCount, float $uniform): array
    {
        $count = count($weights);
        if ($count === 0) {
            throw new InvalidArgumentException('Resampling requires at least one weighted particle.');
        }

        $output = [];
        $position = $uniform / $outputCount;
        $index = 0;
        $cumulative = (float) $weights[0];
        while ($index < $count - 1 && $cumulative <= 0.0) {
            $index++;
            $cumulative += (float) $weights[$index];
        }
        for ($sample = 0; $sample < $outputCount; $sample++) {
            while ($position >= $cumulative && $index < $count - 1) {
                $index++;
                $cumulative += (float) $weights[$index];
            }
            $output[] = $index;
            $position += 1.0 / $outputCount;
        }

        return $output;
    }

    /**
     * @param array<int,array<string,mixed>> $draws
     * @return array<int,array<string,mixed>>
     */
    private static function cycle(array $draws, int $outputCount): array
    {
        $output = [];
        $count = count($draws);
        for ($index = 0; $index < $outputCount; $index++) {
            $output[] = $draws[$index % $count];
        }

        return $output;
    }

    private static function logFactorial(int $value): float
    {
        return QkDistributions::logFactorial($value);
    }
}
