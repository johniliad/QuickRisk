<?php

declare(strict_types=1);

/**
 * QuickRisk Decision Lab — treatment adapter.
 *
 * A treatment is never expressed as "reduce risk by X%". It states which QuickRisk driver it
 * changes and by how much, and this adapter turns that statement into a factor on the two
 * drivers the model actually samples:
 *
 *   frequency effect  -> multiplier on the material loss-event frequency
 *   magnitude effect  -> multiplier on the primary operational loss magnitude
 *
 * Secondary-event probability and secondary magnitude are separate FAIR components. The curated
 * frequency/magnitude vocabulary does not evidence an effect on either, so they are left unchanged
 * rather than being moved implicitly.
 *
 * Because the model's annual loss for one simulated year is linear in both drivers, a
 * treatment scales that year's loss by exactly alpha x beta. The Decision Lab therefore
 * evaluates treatments and portfolios on the *same* simulated years the QuickRisk engine
 * already produced — exact common random numbers, no second simulation, no second model.
 */

require_once __DIR__ . '/config.php';
require_once dirname(__DIR__) . '/distributions.php';
require_once dirname(__DIR__) . '/modifiers.php';
require_once dirname(__DIR__) . '/percentile.php';
require_once dirname(__DIR__) . '/inference_repository.php';

/**
 * Canonical component levers supported by Decision Lab.
 *
 * `magnitude` remains a wire-compatible alias for `primaryMagnitude`; it is never applied as a
 * second, independent mapping.
 *
 * @return array<int,string>
 */
function qk_decision_component_levers(): array
{
    return ['frequency', 'primaryMagnitude', 'secondaryProbability', 'secondaryMagnitude'];
}

/**
 * Reads one canonical effect estimate, translating the legacy curated `magnitude` vocabulary once.
 *
 * @param array<string,mixed> $treatment
 * @return array<string,mixed>|null
 */
function qk_decision_effect_estimate(array $treatment, string $lever): ?array
{
    $effects = (array) ($treatment['causalEffects'] ?? []);
    if ($lever === 'primaryMagnitude' && !isset($effects['primaryMagnitude']) && isset($effects['magnitude'])) {
        return is_array($effects['magnitude']) ? $effects['magnitude'] : null;
    }

    return isset($effects[$lever]) && is_array($effects[$lever]) ? $effects[$lever] : null;
}

/**
 * Realises each treatment's uncertain effect from its three-point estimate.
 *
 * One deterministic series per treatment/lever per analysis, seeded from the analysis seed and
 * the treatment identity, so the same seed always produces the same series while a different seed
 * explores the stated range. The mean and series are reported to the analyst and stored with the result.
 *
 * @param array<int,array<string,mixed>> $treatments
 * @return array<string,mixed>
 */
function qk_decision_realise_effects(
    array $treatments,
    int $seed,
    int $iterations = 1,
    ?QkInferenceRepository $inference = null
): array {
    $iterations = max(1, $iterations);
    $effects = [];
    $series = [];
    $draws = [];
    $seen = [];

    foreach ($treatments as $treatment) {
        $id = (string) $treatment['id'];
        if (isset($seen[$id])) {
            throw new InvalidArgumentException('A treatment identity may appear only once in an analysis: ' . $id);
        }
        $seen[$id] = true;
        $version = (string) ($treatment['version'] ?? '1.0');
        // One stream per (treatment, lever). A single stream shared by every treatment and lever meant
        // that adding or reordering a treatment rewrote every later realised effect (M-9).
        $treatmentSeed = qk_decision_stream_seed($seed, $id, $version);
        $entry = array_fill_keys(qk_decision_component_levers(), null);
        $draw = array_merge(['treatmentId' => $id, 'seed' => $treatmentSeed], array_fill_keys(qk_decision_component_levers(), null));
        $series[$id] = array_fill_keys(qk_decision_component_levers(), null);

        foreach (qk_decision_component_levers() as $lever) {
            $estimate = qk_decision_effect_estimate($treatment, $lever);
            if (!is_array($estimate)) {
                continue;
            }
            [$min, $mode, $max] = QkDistributions::normaliseRange(
                (float) ($estimate['min'] ?? 0.0),
                (float) ($estimate['mostLikely'] ?? 0.0),
                (float) ($estimate['max'] ?? 0.0)
            );
            $values = [];
            $leverSeed = qk_decision_stream_seed($seed, $id, $version, $lever);
            $rng = new QkDistributions($leverSeed);
            // Only the original curated frequency/magnitude evidence has treatment-effect draws in the
            // inference package. The primary-magnitude lever uses the curated magnitude posterior;
            // the newer secondary component levers use their declared three-point assumption until
            // component-specific evidence exists.
            $posteriorKey = $lever === 'primaryMagnitude' ? 'magnitude' : $lever;
            $posteriorIntegrated = false;
            for ($index = 0; $index < $iterations; $index++) {
                $posterior = $inference?->treatmentEffect($id, $version, $index);
                $usesPosterior = is_array($posterior) && is_array($posterior[$posteriorKey] ?? null);
                $posteriorIntegrated = $posteriorIntegrated || $usesPosterior;
                $value = $usesPosterior
                    ? (float) $posterior[$posteriorKey]['value']
                    : $rng->samplePert($min, $mode, $max);
                $values[] = QkDistributions::clamp($value, 0.0, 0.99);
            }
            $mean = array_sum($values) / count($values);
            $entry[$lever] = $mean;
            $series[$id][$lever] = $values;
            $draw[$lever] = [
                'min' => $min,
                'mostLikely' => $mode,
                'max' => $max,
                'realised' => $mean,
                'mean' => $mean,
                'status' => $posteriorIntegrated
                    ? 'assumption-only-posterior-integrated'
                    : 'assumption-only',
            ];
        }

        // Wire compatibility: `magnitude` remains visible to existing clients, but it is exactly the
        // primary-operational-magnitude lever and is never applied a second time server-side.
        $entry['magnitude'] = $entry['primaryMagnitude'];
        $series[$id]['magnitude'] = $series[$id]['primaryMagnitude'];
        $draw['magnitude'] = $draw['primaryMagnitude'];

        $effects[$id] = $entry;
        $draws[] = $draw;
    }

    return [
        'effects' => $effects,
        'series' => $series,
        'draws' => $draws,
        'effectUncertaintyIntegrated' => true,
        'iterations' => $iterations,
    ];
}

/**
 * Deterministic MT19937 seed for one decision stream.
 *
 * Derived from `SHA-256(seed | treatment | version | lever)` so every treatment and lever owns its own
 * stream: adding or reordering a treatment cannot shift another treatment's realised effect, which a
 * single shared CRC32-seeded generator allowed (M-9).
 */
function qk_decision_stream_seed(int $seed, string $id, string $version, string $lever = ''): int
{
    $digest = hash('sha256', $seed . '|' . $id . '|' . $version . '|' . $lever, true);
    $parts = unpack('N', substr($digest, 0, 4));
    $value = (int) ($parts[1] ?? 0) % 2147483646;

    return $value + 1;
}

/** Removes server-only effect series before a response or saved record is encoded. */
function qk_decision_public_effects(array $realised): array
{
    unset($realised['series']);

    return $realised;
}

/** Removes paired loss vectors from scenario factors while disclosing their presence. */
function qk_decision_public_factors(array $factors): array
{
    foreach ((array) ($factors['byScenario'] ?? []) as $code => $entry) {
        $hasSeries = isset($entry['lossSeries']) && is_array($entry['lossSeries']);
        unset($entry['lossSeries']);
        if ($hasSeries) {
            $entry['pairedLossSeriesAvailable'] = true;
        }
        $factors['byScenario'][$code] = $entry;
    }

    return $factors;
}

/**
 * Scales one built input (triangular or mixture) by a multiplier, using the model's own
 * clamping rules so a treatment can never push an input outside documented bounds.
 *
 * @param array<string,mixed> $input
 * @param array<string,float> $clamp
 * @return array<string,mixed>
 */
function qk_decision_scale_input(array $input, float $multiplier, array $clamp): array
{
    $clampBounds = [
        'min' => (float) ($clamp['min'] ?? 0.0),
        'max' => (float) ($clamp['max'] ?? 1.0e12),
    ];

    if (($input['kind'] ?? 'triangular') !== 'mixture') {
        $scaled = QkModifiers::applyRange(
            [
                'min' => (float) $input['min'],
                'mode' => (float) $input['mode'],
                'max' => (float) $input['max'],
            ],
            $multiplier,
            1.0,
            $clampBounds
        );

        return [
            'kind' => 'triangular',
            'min' => $scaled['min'],
            'mode' => $scaled['mode'],
            'max' => $scaled['max'],
            'components' => [],
        ];
    }

    $components = [];
    $minimum = INF;
    $maximum = -INF;
    $modeTotal = 0.0;
    $weightTotal = 0.0;

    foreach ((array) ($input['components'] ?? []) as $component) {
        $scaled = QkModifiers::applyRange(
            [
                'min' => (float) $component['min'],
                'mode' => (float) $component['mode'],
                'max' => (float) $component['max'],
            ],
            $multiplier,
            1.0,
            $clampBounds
        );
        $weight = (float) $component['weight'];
        $components[] = [
            'optionCode' => (string) ($component['optionCode'] ?? ''),
            'weight' => $weight,
            'min' => $scaled['min'],
            'mode' => $scaled['mode'],
            'max' => $scaled['max'],
        ];
        $minimum = min($minimum, (float) $scaled['min']);
        $maximum = max($maximum, (float) $scaled['max']);
        $modeTotal += $weight * (float) $scaled['mode'];
        $weightTotal += $weight;
    }

    return [
        'kind' => 'mixture',
        'min' => is_finite($minimum) ? $minimum : 0.0,
        'mode' => $weightTotal > 0.0 ? $modeTotal / $weightTotal : (is_finite($minimum) ? $minimum : 0.0),
        'max' => is_finite($maximum) ? $maximum : 0.0,
        'components' => $components,
    ];
}

/**
 * Computes the driver factors a set of treatments produces for every scenario.
 *
 * Overlap handling (requirement 23/24): treatments are grouped by mechanism group and lever. Within
 * one group the largest realised effect in each simulated year delivers its full standalone effect
 * and every further treatment delivers `sameGroupIndependentCoverage` of its own effect. Grouping by
 * realised value rather than by identifier keeps the result invariant to renaming (audit P2-1).
 * Agents in different groups are treated as independent. No percentages are ever added together.
 *
 * @param array<string,mixed> $vectors output of FairEngine::lossVectors()
 * @param array<int,array<string,mixed>> $treatments selected treatments (resolved definitions)
 * @param array<string,array<string,float|null>> $effects realised effects by treatment id
 * @param array<string,mixed> $config decision configuration
 * @return array<string,mixed>
 */
function qk_decision_scenario_factors(array $vectors, array $treatments, array $effects, array $config): array
{
    if (!isset($effects['effects'])) {
        $effects = ['effects' => $effects, 'series' => []];
    }
    $defaultCoverage = (float) ($config['sameGroupIndependentCoverage'] ?? 0.65);
    $ordered = $treatments;
    usort($ordered, static fn (array $left, array $right): int => strcmp((string) $left['id'], (string) $right['id']));

    $byScenario = [];
    $notes = [];
    $clampWarning = false;

    foreach ($vectors['scenarios'] as $scenario) {
        $code = (string) $scenario['code'];
        $frequencyMultiplier = 1.0;
        $magnitudeMultiplier = 1.0;
        $applied = [];
        $iterations = count((array) $scenario['losses']);
        $frequencySeries = array_fill(0, $iterations, 1.0);
        $magnitudeSeries = array_fill(0, $iterations, 1.0);
        $secondaryProbabilitySeries = array_fill(0, $iterations, 1.0);
        $secondaryMagnitudeSeries = array_fill(0, $iterations, 1.0);

        // Group the applicable treatments by mechanism and lever before combining them. Within a
        // mechanism group the largest effect in each simulated year takes full credit and each
        // further, overlapping treatment adds only its documented independent coverage. Choosing
        // "the largest" by value rather than by identifier makes the result invariant to renaming;
        // the previous loop gave full credit to whichever id sorted first (audit P2-1).
        $byGroup = array_fill_keys(qk_decision_component_levers(), []);
        foreach ($ordered as $treatment) {
            $applicable = (array) ($treatment['applicableScenarios'] ?? []);
            if (!in_array($code, $applicable, true) && !in_array('all', $applicable, true)) {
                continue;
            }
            $id = (string) $treatment['id'];
            $group = (string) ($treatment['mechanismGroup'] ?? 'governance');
            $coverage = max(0.0, min(1.0, (float) (
                $treatment['interactionDefaults']['sameGroupIndependentCoverage'] ?? $defaultCoverage
            )));
            $effect = array_merge(array_fill_keys(qk_decision_component_levers(), null), (array) ($effects['effects'][$id] ?? []));
            if (($effect['primaryMagnitude'] ?? null) === null && ($effect['magnitude'] ?? null) !== null) {
                // One explicit compatibility translation, mirroring the validator: legacy magnitude is
                // primary operational magnitude and is never also applied to secondary loss.
                $effect['primaryMagnitude'] = $effect['magnitude'];
            }
            foreach (qk_decision_component_levers() as $lever) {
                if (($effect[$lever] ?? null) === null) {
                    continue;
                }
                $leverSeries = $effects['series'][$id][$lever] ?? null;
                $byGroup[$lever][$group][] = [
                    'series' => is_array($leverSeries) ? array_values($leverSeries) : null,
                    'effect' => (float) $effect[$lever],
                    'coverage' => $coverage,
                ];
            }
            $applied[] = ['id' => $id, 'group' => $group, 'coverage' => $coverage];
        }

        foreach (qk_decision_component_levers() as $lever) {
            foreach ($byGroup[$lever] as $entries) {
                // Overlap applies to treatments that actually deliver an effect. A member whose
                // realised effect is zero cannot overlap with anything, so it is excluded from both
                // the residual product and the group coverage. Folding it in changed the residual
                // factor from 0.522 to 0.600 — adding a no-op treatment made the portfolio look
                // worse (audit D-4).
                $active = [];
                foreach ($entries as $entry) {
                    if ((float) $entry['effect'] > 0.0) {
                        $active[] = $entry;
                    }
                }
                if ($active === []) {
                    continue;
                }
                // The group's overlap assumption is the smallest declared coverage among the
                // participating treatments, so the combined result does not depend on which member
                // happened to be inspected first.
                $groupCoverage = 1.0;
                foreach ($active as $entry) {
                    $groupCoverage = min($groupCoverage, $entry['coverage']);
                }
                for ($index = 0; $index < $iterations; $index++) {
                    $values = [];
                    foreach ($active as $entry) {
                        $values[] = $entry['series'] === null
                            ? $entry['effect']
                            : (float) ($entry['series'][$index] ?? $entry['effect']);
                    }
                    rsort($values, SORT_NUMERIC);
                    $remaining = 1.0;
                    foreach ($values as $position => $value) {
                        $coverage = $position === 0 ? 1.0 : $groupCoverage;
                        $remaining *= max(0.0, 1.0 - $coverage * $value);
                    }
                    if ($lever === 'frequency') {
                        $frequencySeries[$index] *= $remaining;
                    } elseif ($lever === 'primaryMagnitude') {
                        $magnitudeSeries[$index] *= $remaining;
                    } elseif ($lever === 'secondaryProbability') {
                        $secondaryProbabilitySeries[$index] *= $remaining;
                    } else {
                        $secondaryMagnitudeSeries[$index] *= $remaining;
                    }
                }
            }
        }

        $frequencyMultiplier = $iterations > 0 ? array_sum($frequencySeries) / $iterations : 1.0;
        $magnitudeMultiplier = $iterations > 0 ? array_sum($magnitudeSeries) / $iterations : 1.0;
        $secondaryProbabilityMultiplier = $iterations > 0 ? array_sum($secondaryProbabilitySeries) / $iterations : 1.0;
        $secondaryMagnitudeMultiplier = $iterations > 0 ? array_sum($secondaryMagnitudeSeries) / $iterations : 1.0;

        if (isset($scenario['events'], $scenario['materialRates'], $scenario['frequencyUniforms'])) {
            // The magnitude multiplier is applied to each declared loss component and then clamped to
            // the same bounds the sampler used, so a treated draw cannot leave the range that the
            // untreaded draw was confined to (audit P1-15). A component that reaches a bound is
            // reported through `clampBound` rather than silently truncated.
            $magnitudeClamp = (array) ($scenario['clamps']['lossMagnitude'] ?? []);
            $clampMin = (float) ($magnitudeClamp['min'] ?? 1000.0);
            $clampMax = (float) ($magnitudeClamp['max'] ?? 500000000.0);
            $lossSeries = [];
            $clampBound = false;
            $latentUnavailable = false;
            for ($index = 0; $index < $iterations; $index++) {
                $rate = max(0.0, (float) $scenario['materialRates'][$index] * $frequencySeries[$index]);
                $count = QkDistributions::poissonQuantile(
                    (float) $scenario['frequencyUniforms'][$index],
                    $rate
                );
                $events = (array) ($scenario['events'][$index] ?? []);
                // A treatment may not invent events that the recorded realisation did not contain.
                $count = min($count, count($events));
                $treatedLoss = 0.0;
                for ($eventIndex = 0; $eventIndex < $count; $eventIndex++) {
                    $event = (array) $events[$eventIndex];
                    $primary = (float) ($event['primary'] ?? $event['loss'] ?? 0.0);
                    $secondary = (float) ($event['secondary'] ?? 0.0);
                    // Apply the treatment to the latent (pre-clamp) component when the simulation
                    // recorded it, so the counterfactual is clip(f·X) rather than clip(f·clip(X))
                    // (M-9). When the latent value is unavailable the approximation is disclosed
                    // instead of a directional claim being made.
                    $primaryLatent = array_key_exists('primaryRaw', $event) ? (float) $event['primaryRaw'] : null;
                    $secondaryLatent = array_key_exists('secondaryRaw', $event) ? (float) $event['secondaryRaw'] : null;
                    if ($primaryLatent === null || $secondaryLatent === null) {
                        $latentUnavailable = true;
                    }
                    $scaledPrimary = ($primaryLatent ?? $primary) * $magnitudeSeries[$index];
                    $treatedPrimary = QkDistributions::clamp($scaledPrimary, $clampMin, $clampMax);

                    // Secondary probability and secondary magnitude are separate FAIR components.
                    // Reuse the recorded Bernoulli uniform so a probability treatment removes exactly
                    // the marginal secondary occurrences rather than drawing a new, uncorrelated event.
                    $baselineSecondaryProbability = array_key_exists('secondaryProbability', $event)
                        ? QkDistributions::clamp((float) $event['secondaryProbability'], 0.0, 1.0)
                        : QkDistributions::clamp((float) ($scenario['inputExpectations']['secondaryLossProbability'] ?? 0.0), 0.0, 1.0);
                    $treatedSecondaryProbability = QkDistributions::clamp(
                        $baselineSecondaryProbability * $secondaryProbabilitySeries[$index],
                        0.0,
                        1.0
                    );
                    $secondaryUniform = isset($event['secondaryUniform']) && is_numeric($event['secondaryUniform'])
                        ? (float) $event['secondaryUniform']
                        : null;
                    if ($secondaryUniform !== null) {
                        $secondaryOccursTreated = $secondaryUniform < $treatedSecondaryProbability;
                    } elseif ($baselineSecondaryProbability >= 1.0) {
                        $secondaryOccursTreated = $treatedSecondaryProbability >= 1.0;
                    } elseif ($baselineSecondaryProbability <= 0.0) {
                        $secondaryOccursTreated = false;
                    } else {
                        $secondaryOccursTreated = $secondary > 0.0;
                    }

                    // A latent secondary magnitude is recorded for every material event by the engine.
                    // Older saved vectors may not have it for a non-occurring secondary event; in that
                    // case the capped baseline is the fallback and the approximation is disclosed.
                    if ($secondaryProbabilitySeries[$index] === 1.0 && $secondaryMagnitudeSeries[$index] === 1.0) {
                        // Exact no-op identity: when neither secondary lever moves, reuse the booked
                        // baseline component rather than reconstructing it. This keeps a zero-effect
                        // treatment bit-identical even for legacy vectors with incomplete latent fields.
                        $scaledSecondary = $secondary;
                        $treatedSecondary = $secondary;
                    } else {
                        $scaledSecondary = ($secondaryLatent ?? $secondary) * $secondaryMagnitudeSeries[$index];
                        $treatedSecondary = !$secondaryOccursTreated
                            ? 0.0
                            : QkDistributions::clamp($scaledSecondary, $clampMin, $clampMax);
                    }
                    if ($treatedPrimary !== $scaledPrimary
                        || ($secondaryOccursTreated && $treatedSecondary !== $scaledSecondary)) {
                        $clampBound = true;
                    }
                    $treatedLoss += $treatedPrimary + $treatedSecondary;
                }
                $lossSeries[] = $treatedLoss;
            }
            if ($clampBound) {
                // A component that reached its bound makes the modelled reduction depend on where the
                // treatment is applied, so the disclosure has to reach the aggregate warning as well as
                // the per-scenario flag (audit D-5). The direction is not asserted: clipping after the
                // treatment can overstate or understate the reduction depending on the cap.
                $clampWarning = true;
                $notes[] = sprintf(
                    'In %s, a treated primary or secondary loss component reached the documented clamp after the treatment was applied, so the modelled reduction is bounded by that clamp rather than by the treatment alone.',
                    $code
                );
            }
            if ($latentUnavailable) {
                $notes[] = sprintf(
                    'In %s, a recorded event lacked its pre-clamp component, so the treatment was applied to the capped loss; the reduction is an approximation.',
                    $code
                );
            }
            $baseMean = QkPercentile::mean((array) $scenario['losses']);
            $treatedMean = QkPercentile::mean($lossSeries);
            $byScenario[$code] = [
                'frequencyFactor' => $frequencyMultiplier,
                'magnitudeFactor' => $magnitudeMultiplier,
                'kappa' => $baseMean > 0.0 ? $treatedMean / $baseMean : 1.0,
                'kappaBasis' => 'simulated-mean',
                'frequencyMultiplierRequested' => $frequencyMultiplier,
                'magnitudeMultiplierRequested' => $magnitudeMultiplier,
                'primaryMagnitudeMultiplierRequested' => $magnitudeMultiplier,
                'secondaryProbabilityMultiplierRequested' => $secondaryProbabilityMultiplier,
                'secondaryMagnitudeMultiplierRequested' => $secondaryMagnitudeMultiplier,
                'magnitudeAppliesTo' => 'primary-operational-loss-only',
                'frequencyAppliesTo' => 'material-loss-event-frequency',
                'secondaryProbabilityAppliesTo' => 'secondary-event-occurrence-probability',
                'secondaryMagnitudeAppliesTo' => 'secondary-loss-magnitude-only',
                'secondaryCounterfactualBasis' => 'common-bernoulli-uniform-and-latent-secondary-magnitude',
                'legacyMagnitudeMapping' => 'primaryMagnitude-only',
                'clampBound' => $clampBound,
                'latentBasis' => $latentUnavailable ? 'factor-on-capped-component' : 'latent-component',
                'applied' => $applied,
                'lossSeries' => $lossSeries,
                'effectiveMode' => 'posterior-event-count-and-severity',
            ];
            continue;
        }

        $inputs = [
            'susceptibility' => qk_decision_scale_input(
                (array) $scenario['ranges']['susceptibility'],
                $frequencyMultiplier,
                (array) $scenario['clamps']['susceptibility']
            ),
            'anchor' => qk_decision_scale_input(
                (array) $scenario['ranges']['lossMagnitudeAnchor'],
                $magnitudeMultiplier,
                (array) $scenario['clamps']['lossMagnitude']
            ),
            // A magnitude treatment scales primary and secondary magnitude alike. The secondary
            // product is built from the pristine anchor (CAL-2.6), so it must be scaled explicitly.
            'baseAnchor' => qk_decision_scale_input(
                (array) ($scenario['ranges']['baseAnchor'] ?? $scenario['ranges']['lossMagnitudeAnchor']),
                $magnitudeMultiplier,
                (array) $scenario['clamps']['lossMagnitude']
            ),
        ];

        $originalSusceptibility = (float) $scenario['inputExpectations']['susceptibility'];
        $lossClamp = [
            'min' => (float) ($scenario['clamps']['lossMagnitude']['min'] ?? 1000.0),
            'max' => (float) ($scenario['clamps']['lossMagnitude']['max'] ?? 500000000.0),
        ];
        $originalMagnitude = (float) ($scenario['inputExpectations']['lossMagnitude'] ?? 0.0);
        if ($originalMagnitude <= 0.0) {
            $originalMagnitude = FairEngine::expectedLossMagnitude((array) $scenario['ranges'], $lossClamp);
        }
        $treatedRanges = (array) $scenario['ranges'];
        $treatedRanges['lossMagnitudeAnchor'] = $inputs['anchor'];
        $treatedRanges['baseAnchor'] = $inputs['baseAnchor'];
        $treatedMagnitude = FairEngine::expectedLossMagnitude($treatedRanges, $lossClamp);

        $alpha = $originalSusceptibility > 0.0
            ? FairEngine::inputExpectation($inputs['susceptibility']) / $originalSusceptibility
            : 1.0;
        $beta = $originalMagnitude > 0.0 ? $treatedMagnitude / $originalMagnitude : 1.0;

        // Report when the documented input bounds, rather than the treatment, limit the effect.
        $clamped = false;
        if ($frequencyMultiplier < 1.0 && abs($alpha - $frequencyMultiplier) > 1.0e-6 * max($frequencyMultiplier, 1.0e-9)) {
            $clamped = true;
        }
        if ($magnitudeMultiplier < 1.0 && abs($beta - $magnitudeMultiplier) > 1.0e-6 * max($magnitudeMultiplier, 1.0e-9)) {
            $clamped = true;
        }
        $componentCapBound = qk_decision_component_cap_reachable(
            (array) $scenario['ranges'],
            $lossClamp
        ) || qk_decision_component_cap_reachable($treatedRanges, $lossClamp);
        $inputClampBound = $clamped;
        if ($componentCapBound) {
            $clamped = true;
            $notes[] = sprintf(
                'In %s, a sampled primary or secondary loss component can reach the documented cap, so applying the treatment as a factor to paired yearly losses is an approximation.',
                $code
            );
        }
        if ($clamped) {
            $clampWarning = true;
            if ($inputClampBound) {
                $notes[] = sprintf(
                    'In %s, the modelled effect is limited by the documented input bounds for at least one driver.',
                    $code
                );
            }
        }

        $byScenario[$code] = [
            'frequencyFactor' => $alpha,
            'magnitudeFactor' => $beta,
            'kappa' => $alpha * $beta,
            'kappaBasis' => 'analytic-expected-value',
            'frequencyMultiplierRequested' => $frequencyMultiplier,
            'magnitudeMultiplierRequested' => $magnitudeMultiplier,
            'magnitudeAppliesTo' => 'primary-operational-loss-only',
                'frequencyAppliesTo' => 'material-loss-event-frequency',
                'secondaryEffectAssumption' => 'unchanged-no-evidence-in-curated-levers',
            'clampBound' => $clamped,
            'applied' => $applied,
        ];
    }

    return [
        'byScenario' => $byScenario,
        'notes' => array_values(array_unique($notes)),
        'clampWarning' => $clampWarning,
    ];
}

/**
 * True when either sampled component can reach the common min/max loss-magnitude clamp.
 *
 * @param array<string,mixed> $ranges
 * @param array{min:float,max:float} $clamp
 */
function qk_decision_component_cap_reachable(array $ranges, array $clamp): bool
{
    $pairs = [
        ['lossMagnitudeAnchor', 'impactMultiplier'],
        ['lossMagnitudeAnchor', 'secondaryLossMultiplier'],
    ];
    foreach ($pairs as [$leftKey, $rightKey]) {
        $left = (array) ($ranges[$leftKey] ?? []);
        $right = (array) ($ranges[$rightKey] ?? []);
        $leftBounds = qk_decision_input_bounds($left);
        $rightBounds = qk_decision_input_bounds($right);
        if ($leftBounds['min'] * $rightBounds['min'] < (float) $clamp['min']
            || $leftBounds['max'] * $rightBounds['max'] > (float) $clamp['max']) {
            return true;
        }
    }

    return false;
}

/**
 * Minimum and maximum support of a triangular or weighted-mixture input.
 *
 * @param array<string,mixed> $input
 * @return array{min:float,max:float}
 */
function qk_decision_input_bounds(array $input): array
{
    if (($input['kind'] ?? 'triangular') !== 'mixture' || (array) ($input['components'] ?? []) === []) {
        return [
            'min' => (float) ($input['min'] ?? 0.0),
            'max' => (float) ($input['max'] ?? 0.0),
        ];
    }
    $minimum = INF;
    $maximum = -INF;
    foreach ((array) $input['components'] as $component) {
        $minimum = min($minimum, (float) ($component['min'] ?? 0.0));
        $maximum = max($maximum, (float) ($component['max'] ?? 0.0));
    }

    return [
        'min' => is_finite($minimum) ? $minimum : 0.0,
        'max' => is_finite($maximum) ? $maximum : 0.0,
    ];
}

