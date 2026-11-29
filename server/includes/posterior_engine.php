<?php

declare(strict_types=1);

require_once __DIR__ . '/distributions.php';
require_once __DIR__ . '/percentile.php';
require_once __DIR__ . '/canonical_json.php';
require_once __DIR__ . '/confidence.php';
require_once __DIR__ . '/bayesian_updater.php';
require_once __DIR__ . '/inference_repository.php';
require_once __DIR__ . '/modifiers.php';

/**
 * Joint posterior-predictive annual-loss engine.
 */
final class QkPosteriorEngine
{
    /**
     * @param array<string,mixed> $payload validated profileAnswers/scenarioAnswers/organisationEvidence
     * @return array<string,mixed>
     */
    public static function calculateAssessment(
        QkModel $model,
        QkInferenceRepository $inference,
        array $payload,
        int $seed,
        ?int $iterations = null,
        ?QkProgressReporter $progress = null
    ): array {
        if (!$inference->isActive()) {
            throw new QkInferenceException('The posterior inference package is not active.');
        }
        $iterations = self::resolveIterations($model, $iterations ?? $model->defaultIterations());
        $simulation = self::simulate($model, $inference, $payload, $seed, $iterations, false, $progress);
        $metadata = self::meta($model, $inference, $seed, $iterations, $simulation['evidenceMetadata']);
        $exactMeans = self::exactScenarioMeans(
            $model,
            $inference,
            (array) ($payload['profileAnswers'] ?? []),
            (array) ($payload['scenarioAnswers'] ?? []),
            (array) ($simulation['particles'] ?? $simulation['draws']),
            (array) ($simulation['weights'] ?? [])
        );
        $progress?->add(3.0, 'exact-integration', 'Exact posterior scenario means integrated');
        $scenarios = [];
        $confidenceScores = [];
        foreach ($simulation['scenarios'] as $scenario) {
            $summary = self::scenarioResult(
                $model,
                $inference,
                $scenario,
                $metadata,
                (array) ($exactMeans[(string) $scenario['code']] ?? [])
            );
            $scenarios[] = $summary;
            $confidenceScores[] = [
                'score' => (int) $summary['confidence']['score'],
                'level' => (string) $summary['confidence']['level'],
            ];
        }
        $portfolio = self::portfolioSummary(
            $model,
            $inference,
            $simulation,
            $scenarios,
            $confidenceScores,
            $metadata,
            self::exactPortfolioTotal($exactMeans)
        );
        $profile = (array) ($payload['profileAnswers'] ?? []);
        $answers = (array) ($payload['scenarioAnswers'] ?? []);
        // Four separately named quantities (audit P1-5, P1-9): the conditional mean over the
        // weighted particles, the epistemic spread of that conditional mean, the posterior-predictive
        // annual totals, and the simulation error of the reported statistic. They are never merged,
        // because a wider predictive interval is not evidence of a less certain organisation.
        $uncertainty = self::uncertainty(
            $model,
            $inference,
            $profile,
            $answers,
            (array) ($simulation['particles'] ?? $simulation['draws']),
            (array) ($simulation['weights'] ?? []),
            count((array) $simulation['portfolioLosses']),
            (float) ($portfolio['simulatedAnnualLossMean'] ?? $portfolio['expectedAnnualLoss']),
            (float) $portfolio['meanStandardError']
        );
        $portfolio['uncertainty'] = $uncertainty['report'];
        // Genuinely distinct parameter values, computed by hashing each selected particle. The
        // previous value was the number of draws walked, which equalled the iteration count.
        $metadata['distinctParameterDraws'] = (int) $uncertainty['distinctParticles'];
        // The sensitivity must recondition a reference-class alternative on the same observation the
        // assessment used, so the evidence and the stream that produced the draws travel with it.
        $sensitivityEvidenceCount = $payload['organisationEvidence']['materialLossEventCount'] ?? null;
        $portfolio['sensitivity'] = self::sensitivity(
            $model,
            $inference,
            $profile,
            $answers,
            (array) ($simulation['particles'] ?? $simulation['draws']),
            [
                'count' => is_numeric($sensitivityEvidenceCount) ? (int) $sensitivityEvidenceCount : null,
                'seed' => $seed,
                'iterations' => count((array) $simulation['portfolioLosses']),
                'observationWindowYears' => (float) ($payload['organisationEvidence']['observationWindowYears'] ?? 1.0),
                'incidentCountBasis' => (string) ($payload['organisationEvidence']['incidentCountBasis'] ?? 'confirmed-material-loss'),
                'detectionMaturity' => (string) ($payload['organisationEvidence']['detectionMaturity'] ?? 'unknown'),
            ],
            (array) ($simulation['weights'] ?? []),
            $progress
        );
        // Disclose the quadrature error against the exact weighted-particle mean for this assessment.
        // The tornado remains comparative; the exact mean is reported separately rather than silently
        // replacing the sensitivity baseline (Rank 4).
        $exactBaseline = self::exactPortfolioTotal($exactMeans);
        $approximationError = abs((float) $portfolio['sensitivity']['baselineExpectedAnnualLoss'] - $exactBaseline);
        $portfolio['sensitivity']['exactBaselineExpectedAnnualLoss'] = $exactBaseline;
        $portfolio['sensitivity']['approximationAbsoluteError'] = $approximationError;
        $portfolio['sensitivity']['approximationRelativeError'] = $exactBaseline > 0.0
            ? $approximationError / $exactBaseline
            : null;
        $portfolio['sensitivity']['approximationErrorBasis'] = 'current-assessment-vs-exact-weighted-particle-mean';
        // A digest over the deterministic part of the response, so a replay can be verified
        // without comparing the wall-clock timestamp. The exact scope is documented on replayDigest.
        $metadata['replayDigest'] = self::replayDigest($metadata, $scenarios, $portfolio, $payload);
        // Exact-scope digest: the same deterministic content without rounding, so a replay comparison
        // is not limited to six decimal places (M-10).
        $metadata['replayDigestExact'] = self::replayDigestExact($metadata, $scenarios, $portfolio, $payload);

        return [
            'status' => 'ok',
            'meta' => $metadata,
            'portfolio' => $portfolio,
            'scenarios' => $scenarios,
        ];
    }

    /**
     * Raw joint annual-loss vectors for Decision Lab.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function lossVectors(
        QkModel $model,
        QkInferenceRepository $inference,
        array $payload,
        int $seed,
        int $iterations
    ): array {
        if (!$inference->isActive()) {
            throw new QkInferenceException('The posterior inference package is not active.');
        }
        $iterations = self::resolveIterations($model, $iterations);
        $simulation = self::simulate($model, $inference, $payload, $seed, $iterations, true);
        $scenarios = [];
        foreach ($simulation['scenarios'] as $scenario) {
            $scenarios[] = [
                'code' => (string) $scenario['code'],
                'name' => (string) $scenario['name'],
                'shortLabel' => (string) $scenario['shortLabel'],
                'losses' => $scenario['losses'],
                'events' => $scenario['events'],
                'frequencyUniforms' => $scenario['frequencyUniforms'],
                'materialRates' => $scenario['materialRates'],
                'inputs' => $scenario['inputs'],
                'inputExpectations' => [
                    'threatEventFrequency' => $scenario['expectedAttackRate'],
                    'susceptibility' => $scenario['expectedMaterialProbability'],
                    'lossMagnitudeAnchor' => $scenario['expectedEventSeverity'],
                    'lossMagnitude' => $scenario['expectedEventSeverity'],
                    'secondaryLossProbability' => $scenario['expectedSecondaryLossFrequency'],
                    'secondaryLossMagnitude' => $scenario['expectedSecondaryEventSeverity'],
                ],
                'clamps' => [
                    'lossMagnitude' => (array) (
                        $model->parameters()['sampling']['clamps']['lossMagnitude']
                        ?? ['min' => 1000.0, 'max' => 500000000.0]
                    ),
                    'susceptibility' => (array) (
                        $model->parameters()['sampling']['clamps']['susceptibility']
                        ?? ['min' => 0.0, 'max' => 1.0]
                    ),
                ],
            ];
        }

        return [
            'scenarios' => $scenarios,
            'portfolioLosses' => $simulation['portfolioLosses'],
            'meta' => [
                'seed' => $seed,
                'iterations' => $iterations,
                'scenarioOrder' => $model->scenarioOrder(),
                'thresholds' => $model->lossThresholds(),
                'jointPercentilesAvailable' => true,
                'inference' => $inference->metadata(),
                'evidenceUpdate' => $simulation['evidenceMetadata'],
                'annualisationMethod' => 'posterior-predictive-compound-poisson-annual-total',
                'realisedAnnualTotalsModelled' => true,
            ],
        ];
    }

    private static function resolveIterations(QkModel $model, int $iterations): int
    {
        $minimum = (int) ($model->parameters()['engineLimits']['minimumIterations'] ?? 1000);
        $maximum = min(
            $model->maximumIterations(),
            (int) ($model->parameters()['engineLimits']['maximumIterations'] ?? 50000)
        );

        return max($minimum, min($maximum, $iterations));
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private static function simulate(
        QkModel $model,
        QkInferenceRepository $inference,
        array $payload,
        int $seed,
        int $iterations,
        bool $retainEvents,
        ?QkProgressReporter $progress = null
    ): array {
        $profile = (array) ($payload['profileAnswers'] ?? []);
        $answers = (array) ($payload['scenarioAnswers'] ?? []);
        $evidenceCount = $payload['organisationEvidence']['materialLossEventCount'] ?? null;
        $evidenceCount = is_numeric($evidenceCount) ? (int) $evidenceCount : null;
        $profileUnknownCount = 0;
        foreach ($profile as $answerCode) {
            if ((string) $answerCode === $model->unknownCode()) {
                $profileUnknownCount++;
            }
        }
        $disruptionCostUnknown = (string) ($profile['QP8'] ?? $model->unknownCode()) === $model->unknownCode();
        // CAL-3.1: the reference class is selected by employee count (QP9), which is what the
        // published evidence is reported by. QP1 remains economic scale and the anchor fallback.
        $sizeCode = (string) ($profile['QP9'] ?? 'UNKNOWN');
        $class = $inference->referenceClass($sizeCode);
        $baseDraws = [];
        $drawCount = max(1, $inference->drawCount($class));
        for ($index = 0; $index < $drawCount; $index++) {
            $baseDraws[] = $inference->draw($class, $index);
        }
        $evidenceRng = new QkDistributions($seed);
        // When an incident count is supplied, the likelihood must be evaluated on the same
        // allocated material rate the simulator predicts with. The rate depends on the answers,
        // so it is computed here rather than inside the updater, and only when evidence exists.
        // The observable is passed unchanged, including a genuine zero: flooring it here made a
        // configuration that predicts no material events accept a positive count as if it were
        // compatible evidence (audit D-7). A zero observable with k > 0 now fails closed.
        $evidenceRates = null;
        if ($evidenceCount !== null) {
            $evidenceRates = [];
            foreach ($baseDraws as $baseDraw) {
                $baseDraw = (array) $baseDraw;
                $rates = self::scenarioRateFactors($model, $inference, $profile, $answers, $baseDraw);
                $observable = 0.0;
                foreach ($model->scenarioOrder() as $code) {
                    $scenario = self::scenarioParameters(
                        $model,
                        $inference,
                        $profile,
                        (array) ($answers[$code] ?? []),
                        (string) $code,
                        $baseDraw,
                        $rates
                    );
                    $observable += (float) $scenario['materialRate'];
                }
                $evidenceRates[] = $observable;
            }
        }
        $organisationEvidence = (array) ($payload['organisationEvidence'] ?? []);
        $observationWindowYears = (float) ($organisationEvidence['observationWindowYears'] ?? 1.0);
        $updated = QkBayesianUpdater::update(
            $baseDraws,
            $evidenceCount,
            $iterations,
            $evidenceRng,
            $evidenceRates,
            $observationWindowYears,
            self::evidenceReliabilityWeight($model, $organisationEvidence),
            (string) ($organisationEvidence['incidentCountBasis'] ?? 'confirmed-material-loss'),
            (string) ($organisationEvidence['detectionMaturity'] ?? 'unknown')
        );
        $draws = $updated['draws'];
        $progress?->add(3.0, 'posterior-preparation', 'Posterior particles and evidence weights prepared');
        $scenarios = [];
        $scenarioRngs = [];
        $secondaryRngs = [];
        foreach ($model->scenarioOrder() as $code) {
            $scenarioRngs[$code] = new QkDistributions(
                self::scenarioSeed($seed, (string) $code, self::algorithmVersion($model))
            );
            // Independent latent secondary-magnitude stream. Drawing it for every material event
            // makes a secondary-probability counterfactual real without disturbing the primary
            // frequency/severity stream (Decision Lab component levers).
            $secondaryRngs[$code] = new QkDistributions(
                self::scenarioSeed($seed, (string) $code . '|secondary-magnitude', self::algorithmVersion($model))
            );
            $scenario = $model->scenario($code);
            $scenarios[$code] = [
                'code' => $code,
                'name' => (string) $scenario['name'],
                'shortLabel' => (string) $scenario['shortLabel'],
                'losses' => [],
                'events' => [],
                'frequencyUniforms' => [],
                'materialRates' => [],
                'rateValues' => [],
                'materialProbabilityValues' => [],
                'eventSeverityValues' => [],
                'secondarySeverityValues' => [],
                'primaryValues' => [],
                'secondaryValues' => [],
                'secondaryYears' => 0,
                'severitySummaryTruncated' => false,
                'clampedPrimaryCount' => 0,
                'clampedSecondaryCount' => 0,
                'materialRateSum' => 0.0,
                'attackRateSum' => 0.0,
                'materialProbabilitySum' => 0.0,
                'severityEventSum' => 0.0,
                'secondaryEventSum' => 0.0,
                'eventCountSum' => 0,
                'secondaryEventCountSum' => 0,
                'primarySum' => 0.0,
                'secondarySum' => 0.0,
                'retainEvents' => $retainEvents,
                'profileUnknownCount' => $profileUnknownCount,
                'disruptionCostUnknown' => $disruptionCostUnknown,
            ];
        }
        $portfolioLosses = array_fill(0, $iterations, 0.0);
        $modelParameters = $model->parameters();
        $lossClampMax = (float) ($modelParameters['sampling']['clamps']['lossMagnitude']['max'] ?? 500000000.0);
        $lossClampMin = (float) ($modelParameters['sampling']['clamps']['lossMagnitude']['min'] ?? 1000.0);
        for ($iteration = 0; $iteration < $iterations; $iteration++) {
            $draw = (array) $draws[$iteration % count($draws)];
            $rateFactors = self::scenarioRateFactors($model, $inference, $profile, $answers, $draw);
            foreach ($model->scenarioOrder() as $code) {
                $parameters = self::scenarioParameters(
                    $model,
                    $inference,
                    $profile,
                    (array) ($answers[$code] ?? []),
                    $code,
                    $draw,
                    $rateFactors
                );
                // Only the invariant answer codes are kept. Storing the whole parameter array held
                // the values of the last iteration only, which would be reported as run-wide.
                if (!isset($scenarios[$code]['parameters'])) {
                    $scenarios[$code]['parameters'] = [
                        'likelihoodCode' => (string) $parameters['likelihoodCode'],
                        'impactCode' => (string) $parameters['impactCode'],
                    ];
                }
                $scenarioRng = $scenarioRngs[$code];
                $uniform = $scenarioRng->uniform();
                $count = QkDistributions::poissonQuantile($uniform, $parameters['materialRate']);
                $events = [];
                $annual = 0.0;
                $severityTotal = 0.0;
                $primaryTotal = 0.0;
                $secondaryTotal = 0.0;
                $secondaryCount = 0;
                for ($eventIndex = 0; $eventIndex < $count; $eventIndex++) {
                    // Both bounds of the documented component clamp apply, exactly as in the
                    // legacy engine: the probe may not fall below the floor or above the cap.
                    $sampledPrimary = $scenarioRng->sampleLognormal(
                        $parameters['severityMu'],
                        $parameters['severitySigma']
                    );
                    $severity = QkDistributions::clamp($sampledPrimary, $lossClampMin, $lossClampMax);
                    if ($severity !== $sampledPrimary) {
                        $scenarios[$code]['clampedPrimaryCount']++;
                    }

                    // FAIR secondary loss: a separate Bernoulli secondary-event draw (SLEF) per
                    // material event, followed by an independent secondary-loss magnitude (SLM).
                    // The pre-CAL-2.3 engine split every event's severity deterministically, which
                    // made a consequential loss certain and mislabelled its occurrence rate.
                    $secondary = 0.0;
                    $secondaryProbability = (float) $parameters['secondaryLossProbability'];
                    $secondaryUniform = null;
                    $secondaryOccurs = false;
                    if ($secondaryProbability >= 1.0) {
                        $secondaryOccurs = true;
                    } elseif ($secondaryProbability > 0.0) {
                        $secondaryUniform = $scenarioRng->uniform();
                        $secondaryOccurs = $secondaryUniform < $secondaryProbability;
                    }
                    // The latent secondary magnitude is drawn for every material event from its own
                    // stream, even when the baseline Bernoulli event did not occur. Decision Lab can
                    // therefore evaluate a secondary-probability treatment by reusing the same uniform
                    // and the same latent magnitude rather than inventing a new random draw.
                    $sampledSecondary = $secondaryRngs[$code]->sampleLognormal(
                        $parameters['secondaryLossMu'],
                        $parameters['secondaryLossSigma']
                    );
                    if ($secondaryOccurs) {
                        $secondary = QkDistributions::clamp($sampledSecondary, $lossClampMin, $lossClampMax);
                        if ($secondary !== $sampledSecondary) {
                            $scenarios[$code]['clampedSecondaryCount']++;
                        }
                        $secondaryCount++;
                        if (count($scenarios[$code]['secondarySeverityValues']) < 200000) {
                            $scenarios[$code]['secondarySeverityValues'][] = $secondary;
                        } else {
                            $scenarios[$code]['severitySummaryTruncated'] = true;
                        }
                    }

                    $eventLoss = $severity + $secondary;
                    // The clamped values are what the run books; the raw draws are kept alongside them
                    // so a Decision Lab treatment is evaluated as clip(f · X) rather than
                    // clip(f · clip(X)) (M-9). They are only retained when events are retained.
                    $events[] = [
                        'loss' => $eventLoss,
                        'primary' => $severity,
                        'secondary' => $secondary,
                        'primaryRaw' => $sampledPrimary,
                        'secondaryRaw' => $sampledSecondary,
                        'secondaryUniform' => $secondaryUniform,
                        'secondaryProbability' => $secondaryProbability,
                    ];
                    $annual += $eventLoss;
                    $severityTotal += $eventLoss;
                    $primaryTotal += $severity;
                    $secondaryTotal += $secondary;
                    // Per-event severities feed the reported per-event magnitude distribution. The
                    // list is bounded so a high-rate profile cannot grow request memory without limit.
                    if (count($scenarios[$code]['eventSeverityValues']) < 200000) {
                        $scenarios[$code]['eventSeverityValues'][] = $eventLoss;
                    } else {
                        $scenarios[$code]['severitySummaryTruncated'] = true;
                    }
                }
                $scenarios[$code]['losses'][] = $annual;
                if ($retainEvents) {
                    $scenarios[$code]['events'][] = $events;
                    $scenarios[$code]['frequencyUniforms'][] = $uniform;
                    $scenarios[$code]['materialRates'][] = $parameters['materialRate'];
                }
                $scenarios[$code]['rateValues'][] = $parameters['attackRate'];
                $scenarios[$code]['materialProbabilityValues'][] = $parameters['materialProbability'];
                $scenarios[$code]['materialRateSum'] += $parameters['materialRate'];
                $scenarios[$code]['attackRateSum'] += $parameters['attackRate'];
                $scenarios[$code]['materialProbabilitySum'] += $parameters['materialProbability'];
                $scenarios[$code]['severityEventSum'] += $severityTotal;
                $scenarios[$code]['secondaryEventSum'] += $secondaryTotal;
                $scenarios[$code]['eventCountSum'] += $count;
                $scenarios[$code]['secondaryEventCountSum'] += $secondaryCount;
                $scenarios[$code]['primarySum'] += $primaryTotal;
                $scenarios[$code]['secondarySum'] += $secondaryTotal;
                if ($secondaryTotal > 0.0) {
                    $scenarios[$code]['secondaryYears']++;
                }
                $portfolioLosses[$iteration] += $annual;
            }
            $progress?->add(15.0 / max(1, $iterations), 'monte-carlo', 'Simulating joint annual-loss years');
        }
        foreach ($scenarios as $code => $scenario) {
            $scenarios[$code]['inputs'] = self::posteriorInputSummaries($inference, $scenario);
            $scenarios[$code]['expectedAttackRate'] = $scenario['attackRateSum'] / $iterations;
            $scenarios[$code]['expectedMaterialProbability'] = $scenario['materialProbabilitySum'] / $iterations;
            // Per-event severity is the mean over material events only. Accumulating annual totals
            // here (the pre-CAL-2.2 behaviour) reported the expected annual loss under a per-event
            // label, which understated the modelled cost of one event by the event rate.
            $scenarios[$code]['expectedEventSeverity'] = $scenario['eventCountSum'] > 0
                ? $scenario['severityEventSum'] / $scenario['eventCountSum']
                : 0.0;
            $scenarios[$code]['expectedSecondaryEventSeverity'] = $scenario['secondaryEventCountSum'] > 0
                ? $scenario['secondaryEventSum'] / $scenario['secondaryEventCountSum']
                : 0.0;
            $scenarios[$code]['expectedSecondaryLossFrequency'] = $scenario['eventCountSum'] > 0
                ? $scenario['secondaryEventCountSum'] / $scenario['eventCountSum']
                : 0.0;
            $scenarios[$code]['materialRateMean'] = $scenario['materialRateSum'] / $iterations;
            $scenarios[$code]['primaryMean'] = $scenario['primarySum'] / $iterations;
            $scenarios[$code]['secondaryMean'] = $scenario['secondarySum'] / $iterations;
            unset(
                $scenarios[$code]['rateValues'],
                $scenarios[$code]['materialProbabilityValues'],
                $scenarios[$code]['primaryValues'],
                $scenarios[$code]['secondaryValues'],
                $scenarios[$code]['materialRateSum'],
                $scenarios[$code]['attackRateSum'],
                $scenarios[$code]['materialProbabilitySum'],
                $scenarios[$code]['severityEventSum'],
                $scenarios[$code]['secondaryEventSum'],
                $scenarios[$code]['eventCountSum'],
                $scenarios[$code]['secondaryEventCountSum'],
                $scenarios[$code]['eventSeverityValues'],
                $scenarios[$code]['secondarySeverityValues'],
                $scenarios[$code]['primarySum'],
                $scenarios[$code]['secondarySum']
            );
        }

        return [
            'scenarios' => array_values($scenarios),
            'portfolioLosses' => $portfolioLosses,
            'evidenceMetadata' => $updated['metadata'],
            'class' => $class,
            // Post-evidence particles. The sensitivity analysis must evaluate the same set the
            // simulation used, or it silently ignores the supplied incident evidence.
            'draws' => $draws,
            // Exact posterior weights over the supplied particles, so deterministic expectations and
            // epistemic intervals never depend on how many times an ancestor was resampled (M-3).
            'weights' => array_values((array) ($updated['metadata']['weights'] ?? [])),
            // Pre-resample particles: the set the weights describe. The resampled `draws` are what the
            // simulation walked; weighted summaries must use this set instead.
            'particles' => $baseDraws,
        ];
    }

    /**
     * Profile exposure factor for one scenario: QP3 (internet-facing surface) for every
     * scenario, QP5 (third-party dependency) for the supplier scenario.
     *
     * @param array<string,mixed> $questionnaire
     * @param array<string,string> $profile
     */
    private static function profileFrequencyFactor(array $questionnaire, array $profile, string $code): float
    {
        if ($code === 'S4') {
            $map = (array) ($questionnaire['thirdPartyFrequencyFactor']['QP5'] ?? []);

            return (float) ($map[(string) ($profile['QP5'] ?? 'UNKNOWN')] ?? 1.0);
        }

        $map = (array) ($questionnaire['profileFrequencyFactors']['QP3'] ?? []);

        return (float) ($map[(string) ($profile['QP3'] ?? 'UNKNOWN')] ?? 1.0);
    }

    /**
     * Relevant-profile cache key. Frequency/magnitude factorisation depends on omitting
     * irrelevant answers exactly, not merely on caching more values: changing QP3 must not
     * invalidate a QP10 magnitude calculation, and changing QP10 must not invalidate a QP3/QP5
     * frequency allocation.
     *
     * @param array<string,string> $profile
     * @param array<int,string> $questionCodes
     */
    private static function profileCacheKey(array $profile, array $questionCodes): string
    {
        $parts = [];
        foreach ($questionCodes as $questionCode) {
            $parts[] = $questionCode . '=' . (string) ($profile[$questionCode] ?? '');
        }

        return implode('|', $parts);
    }

    /**
     * Request-local exact reuse of the frequency allocation for one posterior particle.
     *
     * The allocation depends only on likelihood answers, QP3/QP5 and the draw's scenario
     * weights/frequency offsets. Magnitude answers and magnitude-only profile answers are
     * deliberately outside the key, so impact, QP2/QP6/QP8/QP10/QP11 sensitivity variants reuse
     * the identical frequency allocation rather than recomputing it. Baseline evaluations populate
     * the cache; one-off variants read it but do not grow request memory with values used once.
     *
     * @param array<string,string> $profile
     * @param array<string,array<string,string>> $answers
     * @param array<string,mixed> $draw
     * @param array<string,mixed>|null $integrationCache
     * @return array<string,float>
     */
    private static function memoisedScenarioRateFactors(
        QkModel $model,
        QkInferenceRepository $inference,
        array $profile,
        array $answers,
        array $draw,
        ?array &$integrationCache = null,
        bool $write = false,
        ?string $particleSetKey = null,
        ?int $drawIndex = null
    ): array {
        if ($integrationCache === null || !isset($integrationCache['K'])) {
            return self::scenarioRateFactors($model, $inference, $profile, $answers, $draw);
        }
        $likelihoods = [];
        foreach ($model->scenarioOrder() as $scenarioCode) {
            $scenarioCode = (string) $scenarioCode;
            $scenario = $model->scenario($scenarioCode);
            $questionCode = (string) ($scenario['likelihoodQuestion']['code'] ?? '');
            $likelihoods[$scenarioCode] = (string) ($answers[$scenarioCode][$questionCode] ?? $model->unknownCode());
        }
        // The particle-set key and index are supplied by the single integration loop in this
        // request. Together they identify the exact numeric draw without serialising its weight
        // and offset vectors for every one of the 115 sensitivity alternatives. This remains pure
        // request-local reuse: the cache never crosses requests, class particle sets carry distinct
        // set keys, and no process state can make a warm worker differ from a cold one.
        if ($particleSetKey !== null && $drawIndex !== null) {
            $drawIdentity = $particleSetKey . '#' . $drawIndex;
        } else {
            $drawIdentity = hash('sha256', qk_canonical_json([
                'weights' => array_values((array) ($draw['scenarioWeights'] ?? [])),
                'offsets' => array_values((array) ($draw['scenarioFrequencyLogOffsets'] ?? [])),
            ]));
        }
        // Answer and profile codes are validated enumerable tokens, so a delimited token key is exact.
        // Avoiding a recursive canonical-JSON serialisation here matters: this lookup happens once per
        // particle for every sensitivity alternative.
        $state = self::profileCacheKey($profile, ['QP3', 'QP5']);
        foreach ($model->scenarioOrder() as $scenarioCode) {
            $state .= '|' . (string) $scenarioCode . '=' . (string) ($likelihoods[(string) $scenarioCode] ?? '');
        }
        $key = 'RF|' . $integrationCache['K'] . '|' . $drawIdentity . '|' . $state;
        if (isset($integrationCache[$key])) {
            return (array) $integrationCache[$key];
        }
        $factors = self::scenarioRateFactors($model, $inference, $profile, $answers, $draw);
        if ($write) {
            $integrationCache[$key] = $factors;
        }

        return $factors;
    }

    /**
     * Per-draw scenario shares of the portfolio material-event rate.
     *
     * Each share combines the documented frequency scale, the likelihood factor, the scenario
     * weight, the log-space scenario offset and the profile exposure factor, then the five
     * shares are normalised to sum to one. Because the shares sum to one on every draw, the
     * portfolio rate is attackRate x referenceExposure whenever every factor equals the neutral
     * denominator factor; the previous arithmetic-mean normalisation missed that reference
     * identity (the measured ratio ranged from 0.42 to 2.06).
     *
     * Invariance limit: the denominator carries no answer, so the *reference allocation* is
     * answer-free, but a scenario's numerator is answer-dependent. Because the denominator is
     * unchanged, moving one answer changes that scenario's rate and the portfolio total without
     * moving the other scenario rates. The suite pins the neutral-factor identity and this
     * scenario-local effect, not total invariance under arbitrary answers.
     *
     * An Unknown likelihood answer multiplies the offset by the configured dispersion multiplier
     * and subtracts (k^2 - 1) * sigma^2 / 2. That correction is mean-preserving for the lognormal
     * multiplier exp(k*delta) itself; after the shared-denominator division the scenario rate and
     * the portfolio total are preserved only in expectation, not on every draw.
     *
     * @param array<string,string> $profile
     * @param array<string,array<string,string>> $answers answers keyed by scenario code
     * @param array<string,mixed> $draw
     * @return array<string,array{expectedAnnualLoss:float,primaryExpectedAnnualLoss:float,secondaryExpectedAnnualLoss:float,materialRateMean:float,secondaryEventIntensityMean:float}>
     */
    private static function scenarioRateFactors(
        QkModel $model,
        QkInferenceRepository $inference,
        array $profile,
        array $answers,
        array $draw
    ): array {
        $order = array_values($model->scenarioOrder());
        if (count($order) === 1) {
            return [(string) $order[0] => 1.0];
        }

        $questionnaire = $inference->questionnaireModel();
        $weights = (array) ($draw['scenarioWeights'] ?? []);
        $offsets = (array) ($draw['scenarioFrequencyLogOffsets'] ?? []);
        $factors = (array) ($questionnaire['frequencyFactors'] ?? []);
        $neutralFactor = max(1.0e-12, (float) ($factors['POSSIBLE'] ?? 1.0));
        $unknownCode = $model->unknownCode();
        $widen = max(1.0, (float) (
            $model->parameters()['posteriorInference']['unknownLikelihoodDispersionMultiplier'] ?? 2.0
        ));
        $sigma = $inference->frequencyLogSigma();
        $scaling = (array) ($model->parameters()['scenarioScaling']['scenarios'] ?? []);
        $referenceExposure = self::profileFrequencyFactor($questionnaire, $profile, 'S1');

        // Reference denominator: the same draw with a neutral likelihood answer and no profile
        // exposure factor. It carries no answer, so the reference allocation is answer-free and
        // dividing by the draw's own offsets stops the total drifting with a static mean. It does
        // not make an arbitrary answer set total-preserving: the answer changes its own numerator
        // while the other scenario rates remain unchanged (see the invariance note above).
        // The suite pins the neutral-factor identity and the scenario-local factors for QP3/QP5.
        $denominator = 0.0;
        foreach ($order as $index => $scenarioCode) {
            $scenarioCode = (string) $scenarioCode;
            $denominator += max(0.0, (float) ($weights[$index] ?? 0.0))
                * max(0.0, (float) ($scaling[$scenarioCode]['frequencyScale'] ?? 1.0))
                * $neutralFactor
                * exp((float) ($offsets[$index] ?? 0.0));
        }
        if (!is_finite($denominator) || $denominator <= 0.0) {
            $denominator = 1.0;
        }

        $rateFactors = [];
        foreach ($order as $index => $scenarioCode) {
            $scenarioCode = (string) $scenarioCode;
            $scenario = $model->scenario($scenarioCode);
            $likelihoodCode = (string) (
                $answers[$scenarioCode][(string) $scenario['likelihoodQuestion']['code']] ?? $unknownCode
            );
            $k = $likelihoodCode === $unknownCode ? $widen : 1.0;
            // Mean-preserving widening: E[exp(k*delta)] = exp(k^2*sigma^2/2), so subtracting
            // (k^2 - 1) * sigma^2 / 2 keeps the expected level and only widens the dispersion.
            $offset = $k * (float) ($offsets[$index] ?? 0.0) - 0.5 * (($k * $k) - 1.0) * $sigma * $sigma;
            $exposure = self::profileFrequencyFactor($questionnaire, $profile, $scenarioCode);
            $value = max(0.0, (float) ($weights[$index] ?? 0.0))
                * max(0.0, (float) ($scaling[$scenarioCode]['frequencyScale'] ?? 1.0))
                * max(0.0, (float) ($factors[$likelihoodCode] ?? 1.0))
                * ($referenceExposure > 0.0 ? $exposure / $referenceExposure : 1.0)
                * exp($offset);
            $rateFactors[$scenarioCode] = (is_finite($value) && $value > 0.0) ? $value / $denominator : 0.0;
        }

        return $rateFactors;
    }

    /**
     * Version-controlled power-likelihood reliability weight for the optional incident count.
     *
     * @param array<string,mixed> $organisationEvidence
     */
    private static function evidenceReliabilityWeight(QkModel $model, array $organisationEvidence): float
    {
        $parameters = (array) ($model->parameters()['incidentEvidenceQuality'] ?? []);
        $basis = (string) ($organisationEvidence['incidentCountBasis'] ?? 'confirmed-material-loss');
        $maturity = (string) ($organisationEvidence['detectionMaturity'] ?? 'unknown');
        $basisWeights = (array) ($parameters['countBasisWeights'] ?? []);
        $maturityWeights = (array) ($parameters['detectionMaturityWeights'] ?? []);
        $basisWeight = (float) ($basisWeights[$basis] ?? 1.0);
        $maturityWeight = (float) ($maturityWeights[$maturity] ?? 0.75);
        $weight = $basisWeight * $maturityWeight;
        if (!is_finite($weight)) {
            return 1.0;
        }

        return QkDistributions::clamp($weight, 0.05, 1.0);
    }

    /**
     * @param array<string,string> $profile
     * @param array<string,string> $answers
     * @param array<string,mixed> $draw
     * @return array<string,mixed>
     */
    private static function scenarioParameters(
        QkModel $model,
        QkInferenceRepository $inference,
        array $profile,
        array $answers,
        string $code,
        array $draw,
        ?array $rateFactors = null,
        ?array &$stateCache = null
    ): array {
        $scenario = $model->scenario($code);
        $likelihoodCode = (string) (
            $answers[(string) $scenario['likelihoodQuestion']['code']] ?? $model->unknownCode()
        );
        $impactCode = (string) (
            $answers[(string) $scenario['impactQuestion']['code']] ?? $model->unknownCode()
        );
        $questionnaire = $inference->questionnaireModel();
        $weightIndex = array_search($code, $inference->scenarioOrder(), true);
        $weightIndex = $weightIndex === false ? 0 : (int) $weightIndex;
        $severityOffsets = (array) ($draw['scenarioSeverityLogOffsets'] ?? [0, 0, 0, 0, 0]);
        $materialOffsets = (array) ($draw['scenarioMaterialityLogitOffsets'] ?? [0, 0, 0, 0, 0]);
        $frequencyFactors = (array) ($questionnaire['frequencyFactors'] ?? []);
        $frequencyFactor = (float) ($frequencyFactors[$likelihoodCode] ?? 1.0);
        $profileFrequency = self::profileFrequencyFactor($questionnaire, $profile, $code);

        $maturityMap = (array) ($questionnaire['profileMaterialityOddsFactors']['QP7'] ?? []);
        $maturityOdds = max(0.01, (float) ($maturityMap[(string) ($profile['QP7'] ?? 'UNKNOWN')] ?? 1.0));

        // QP4 (sensitive information) is deliberately absent here: since CAL-2.3 it scales the
        // secondary-loss event probability (SLEF) only, matching its documented purpose in
        // questions.json ("Scales the secondary-loss probability only").
        $severityFactor = 1.0;
        foreach (['QP2', 'QP6'] as $questionCode) {
            $map = (array) ($questionnaire['profileSeverityFactors'][$questionCode] ?? []);
            $severityFactor *= max(
                0.01,
                (float) ($map[(string) ($profile[$questionCode] ?? 'UNKNOWN')] ?? 1.0)
            );
        }
        // Loss magnitude follows the documented CAL-3.4 decomposition in
        // parameters.impactMultiplier: the impact answer is full-disruption-equivalent duration,
        // the downtime component is the daily disruption-cost anchor multiplied by that duration,
        // and response/recovery cost is summed separately. CAL-3.3 sets the anchor elasticity to
        // 1.0, while the versioned transform remains bounded for older packaged values.
        $impactScale = (float) ($model->parameters()['scenarioScaling']['scenarios'][$code]['impactScale'] ?? 1.0);
        $severityMagnitude = self::lossMagnitude($model, $questionnaire, $profile, $impactCode, $impactScale, $stateCache);
        // FAIR secondary loss: SLEF (probability a material event triggers a consequential loss)
        // and SLM (a separate loss magnitude) are modelled per event rather than as a fixed split
        // of the primary severity (CAL-2.3).
        $secondaryMagnitude = self::secondaryLossMagnitude($model, $questionnaire, $profile, $code, $stateCache);
        $secondaryProbability = self::secondaryLossProbability($model, $inference, $profile, $code, $draw, $weightIndex, $stateCache);
        $materialProbability = self::logistic(
            self::logit((float) $draw['materialProbability'])
            + (float) ($materialOffsets[$weightIndex] ?? 0.0)
            + log($maturityOdds)
        );
        // CAL-2.5: the scenario rate is a normalised share of one reference denominator per draw.
        // Neutral answers reproduce the DSIT-anchored total exactly. The denominator is answer-free,
        // so non-neutral answers deliberately move the portfolio total without redistributing loss
        // across other scenarios. The previous arithmetic-mean scale factor did not preserve the
        // neutral reference identity (the measured total ranged from 0.42x to 2.06x the reference rate).
        $rateFactors = $rateFactors ?? self::scenarioRateFactors($model, $inference, $profile, [$code => $answers], $draw);
        $referenceExposure = self::profileFrequencyFactor($questionnaire, $profile, 'S1');
        $scenarioRate = max(0.0, (float) $draw['attackRate'])
            * $referenceExposure
            * (float) ($rateFactors[$code] ?? 0.0);

        // Rank-1 frequency identification correction: the reference rate is derived from an
        // organisation-level prevalence probability, while materialProbability is likewise an
        // organisation-level conditional share. Multiplying a Poisson intensity directly by that
        // conditional share systematically inflates the material-event intensity. The declared
        // approximation is therefore evaluated on the probability scale and converted back to an
        // annual Poisson intensity: lambda = -ln(1 - p_attack * p_material). For small rates this
        // tends to lambda_attack * p_material, while avoiding the linear-product bias at the
        // prevalence levels published by the source survey.
        $attackProbability = 1.0 - exp(-min(50.0, $scenarioRate));
        $jointMaterialProbability = min(0.999999, max(0.0, $attackProbability * $materialProbability));
        $materialRate = -log(1.0 - $jointMaterialProbability);

        return [
            'attackRate' => $scenarioRate,
            'materialRate' => $materialRate,
            'materialityOddsFactor' => $maturityOdds,
            'materialProbability' => $materialProbability,
            'severityMu' => $severityMagnitude['mu']
                + (float) ($severityOffsets[$weightIndex] ?? 0.0)
                + log(max(0.01, $severityFactor)),
            'severitySigma' => $severityMagnitude['sigma'],
            'secondaryLossProbability' => $secondaryProbability,
            'secondaryLossMu' => $secondaryMagnitude['mu']
                + (float) ($severityOffsets[$weightIndex] ?? 0.0),
            'secondaryLossSigma' => $secondaryMagnitude['sigma'],
            'likelihoodCode' => $likelihoodCode,
            'impactCode' => $impactCode,
            'frequencyFactor' => $frequencyFactor * $profileFrequency,
            'severityFactor' => $severityFactor,
        ];
    }

    /**
     * Per-event material loss magnitude, anchored to the organisation's daily disruption cost.
     *
     * parameters.impactMultiplier defines the scenario answer as full-disruption-equivalent
     * downtime duration. That duration is multiplied by the daily-cost anchor for the downtime
     * component, then combined with the separately elicited response/recovery cost component.
     *
     * Two corrections are applied (CAL-2.2):
     *
     * 1. The anchor enters with the package's documented elasticity. CAL-3.3 sets
     *    qp8Elasticity to 1.0, so the user's daily-cost answer enters linearly and there is no
     *    hidden regression toward the legacy qp8ReferenceDailyCostEUR constant. The transform is
     *    retained so older packaged values remain interpretable and bounded.
     * 2. When QP8 is unknown, the documented fallback band is scaled by the organisation-size
     *    modifier exactly as the legacy engine does, so skipping the question cannot price the
     *    organisation far above its reported size band.
     *
     * @param array<string,mixed> $questionnaire Questionnaire model from the inference package
     * @param array<string,string> $profile
     * @return array{mu:float,sigma:float,median:float,anchorFromFallback:bool}
     */
    private static function lossMagnitude(
        QkModel $model,
        array $questionnaire,
        array $profile,
        string $impactCode,
        float $impactScale = 1.0,
        ?array &$stateCache = null
    ): array {
        $parameters = $model->parameters();
        $cacheKey = null;
        if ($stateCache !== null && isset($stateCache['K'])) {
            $cacheKey = 'L|' . $stateCache['K'] . '|' . self::profileCacheKey($profile, ['QP1', 'QP8', 'QP10']) . '|' . $impactCode . '|' . pack('E', $impactScale);
            if (isset($stateCache[$cacheKey])) {
                return (array) $stateCache[$cacheKey];
            }
        }
        $anchor = self::disruptionCostAnchor($model, $questionnaire, $profile, $stateCache);
        $anchorFromFallback = $anchor['fromFallback'];
        $anchorMu = $anchor['mu'];
        $anchorSigma = $anchor['sigma'];

        $impact = self::impactMultiplierLognormal($parameters, $impactCode, $impactScale);
        $impactMu = $impact['mu'];
        $impactSigmaSquared = $impact['sigma'] * $impact['sigma'];

        // CAL-3.4 decomposition: the scenario answer is now a disruption duration, so
        // anchor x duration is only the downtime/output component. Response, investigation,
        // containment, restoration and recovery work is elicited separately in QP10 and summed
        // with downtime. The components are conditionally independent given the answers; common
        // recovery capability is represented by the explicit QP6 adjustment outside this sum.
        $downtimeMu = $anchorMu + $impactMu;
        $downtimeSigma = sqrt(max(0.0, $anchorSigma * $anchorSigma + $impactSigmaSquared));
        $responseCost = self::incidentCostLognormal($parameters, $profile, 'responseRecoveryCost');
        $combined = QkDistributions::sumIndependentLognormals(
            $downtimeMu,
            $downtimeSigma,
            (float) $responseCost['mu'],
            (float) $responseCost['sigma']
        );
        $mu = (float) $combined['mu'];
        $sigma = (float) $combined['sigma'];
        if (!is_finite($mu)) {
            $mu = log(1.0);
        }
        if (!is_finite($sigma) || $sigma <= 0.0) {
            $sigma = 0.05;
        }

        $floor = (float) ($parameters['sampling']['lossMagnitudeSigmaFloor'] ?? 0.0);
        if (!is_finite($floor) || $floor < 0.0) {
            $floor = 0.0;
        }
        // Mean-preserving: the floor widens the tail without moving the central estimate.
        $bounded = QkDistributions::applySigmaFloor($mu, min(3.0, $sigma), $floor);

        $result = [
            'mu' => $bounded['mu'],
            'sigma' => $bounded['sigma'],
            'median' => exp($bounded['mu']),
            'anchorFromFallback' => $anchorFromFallback,
        ];
        if ($cacheKey !== null) {
            $stateCache[$cacheKey] = $result;
        }

        return $result;
    }

    /**
     * Damped daily disruption-cost anchor, shared by the primary and secondary magnitude paths.
     *
     * The band comes from the QP8 answer, or from the documented fallback scaled by the
     * organisation-size modifier when QP8 is unknown. The anchor enters with the package's
     * published elasticity (CAL-2.2) and the per-event sigma is bounded below by
     * sampling.lossMagnitudeSigmaFloor (CAL-2.3), so one low-band answer cannot collapse the
     * magnitude scale and the modelled tail is not narrower than the documented floor.
     *
     * @param array<string,mixed> $questionnaire
     * @param array<string,string> $profile
     * @return array{mu:float,sigma:float,fromFallback:bool}
     */
    private static function disruptionCostAnchor(QkModel $model, array $questionnaire, array $profile, ?array &$stateCache = null): array
    {
        $cacheKey = null;
        if ($stateCache !== null && isset($stateCache['K'])) {
            $cacheKey = 'A|' . $stateCache['K'] . '|' . self::profileCacheKey($profile, ['QP1', 'QP8']);
            if (isset($stateCache[$cacheKey])) {
                return (array) $stateCache[$cacheKey];
            }
        }
        $parameters = $model->parameters();
        $unknown = $model->unknownCode();
        $bands = (array) ($parameters['disruptionCostAnchor']['bands'] ?? []);
        $anchorAnswer = (string) ($profile['QP8'] ?? $unknown);
        $fromFallback = !isset($bands[$anchorAnswer]);

        if ($fromFallback) {
            $fallback = (array) ($parameters['disruptionCostAnchor']['fallback'] ?? []);
            $clamps = (array) ($parameters['sampling']['clamps'] ?? []);
            $lossClamp = (array) ($clamps['lossMagnitude'] ?? ['min' => 1000.0, 'max' => 500000000.0]);
            $cap = (float) ($parameters['sampling']['wideningMeanShiftCap'] ?? 1.0);
            $sizeModifiers = QkModifiers::apply(
                (array) ($parameters['modifiers'] ?? []),
                $profile,
                'ALL',
                QkModifiers::TARGET_ANCHOR_FALLBACK,
                $unknown
            );
            $anchor = QkModifiers::applyRange(
                $fallback,
                $sizeModifiers['multiplier'],
                $sizeModifiers['widen'],
                $lossClamp,
                $cap
            );
        } else {
            $anchor = (array) $bands[$anchorAnswer];
        }

        $anchorMin = max(0.01, (float) ($anchor['min'] ?? 1.0));
        $anchorMode = max($anchorMin, (float) ($anchor['mode'] ?? $anchorMin));
        $anchorMax = max($anchorMode, (float) ($anchor['max'] ?? $anchorMode));
        $anchorLognormal = QkDistributions::triangularToLognormalParameters($anchorMin, $anchorMode, $anchorMax);

        $elasticity = (float) ($questionnaire['qp8Elasticity'] ?? 1.0);
        $referenceDailyCost = (float) ($questionnaire['qp8ReferenceDailyCostEUR'] ?? 0.0);
        if ($elasticity > 0.0 && $elasticity < 1.0 && $referenceDailyCost > 0.0) {
            $referenceLog = log($referenceDailyCost);
            $anchorMu = $referenceLog + $elasticity * ($anchorLognormal['mu'] - $referenceLog);
            $anchorSigma = $elasticity * $anchorLognormal['sigma'];
        } else {
            $anchorMu = $anchorLognormal['mu'];
            $anchorSigma = $anchorLognormal['sigma'];
        }

        $result = [
            'mu' => $anchorMu,
            'sigma' => $anchorSigma,
            'fromFallback' => $fromFallback,
        ];
        if ($cacheKey !== null) {
            $stateCache[$cacheKey] = $result;
        }

        return $result;
    }

    /**
     * Lognormal parameters for one directly elicited incident-cost component.
     *
     * A known answer uses that answer's currency band. An unknown or omitted answer uses the
     * documented QP1-size fallback, never the daily disruption anchor: a missing response-cost or
     * secondary-consequence estimate must not silently reconstruct the pre-CAL-3.4 proportional
     * magnitude chain. The fallback is explicitly heuristic in parameters.json.
     *
     * @param array<string,mixed> $parameters
     * @param array<string,string> $profile
     * @return array{mu:float,sigma:float,fromFallback:bool,basis:string}
     */
    private static function incidentCostLognormal(array $parameters, array $profile, string $component): array
    {
        $definition = (array) ($parameters['incidentCostComponents'][$component] ?? []);
        $questionCode = (string) ($definition['questionCode'] ?? '');
        $bands = (array) ($definition['bands'] ?? []);
        $answer = (string) ($profile[$questionCode] ?? 'UNKNOWN');
        $band = $bands[$answer] ?? null;
        $fromFallback = !is_array($band);
        if (!is_array($band)) {
            $size = (string) ($profile['QP1'] ?? 'UNKNOWN');
            $fallbacks = (array) ($definition['fallbackByOrganisationSize'] ?? []);
            $band = (array) ($fallbacks[$size] ?? $fallbacks['UNKNOWN'] ?? ['min' => 1000.0, 'mode' => 50000.0, 'max' => 500000.0]);
        }
        $minimum = max(1.0, (float) ($band['min'] ?? 1000.0));
        $mode = max($minimum, (float) ($band['mode'] ?? $minimum));
        $maximum = max($mode, (float) ($band['max'] ?? $mode));
        $lognormal = QkDistributions::triangularToLognormalParameters($minimum, $mode, $maximum);

        return [
            'mu' => (float) $lognormal['mu'],
            'sigma' => max(0.05, (float) $lognormal['sigma']),
            'fromFallback' => $fromFallback,
            'basis' => $fromFallback ? 'organisation-size-heuristic-fallback' : 'direct-answer-band',
        ];
    }

    /**
     * Secondary-loss magnitude (SLM) for one material event (FAIR, CAL-2.3).
     *
     * The directly elicited QP11 consequence-cost distribution is scaled by the scenario's documented
     * secondaryLossMultiplier band and moment-matched to a lognormal, so a consequential loss has
     * its own scale instead of being a fixed share of the primary severity.
     *
     * @param array<string,mixed> $questionnaire
     * @param array<string,string> $profile
     * @return array{mu:float,sigma:float}
     */
    private static function secondaryLossMagnitude(
        QkModel $model,
        array $questionnaire,
        array $profile,
        string $code,
        ?array &$stateCache = null
    ): array {
        $cacheKey = null;
        if ($stateCache !== null && isset($stateCache['K'])) {
            $cacheKey = 'SL|' . $stateCache['K'] . '|' . self::profileCacheKey($profile, ['QP1', 'QP11']) . '|' . $code;
            if (isset($stateCache[$cacheKey])) {
                return (array) $stateCache[$cacheKey];
            }
        }
        $parameters = $model->parameters();
        $scenario = (array) ($parameters['scenarioScaling']['scenarios'][$code] ?? []);
        $band = (array) ($scenario['secondaryLossMultiplier'] ?? ['min' => 0.3, 'mode' => 1.0, 'max' => 2.0]);
        $multiplier = QkDistributions::triangularToLognormalParameters(
            (float) ($band['min'] ?? 0.3),
            (float) ($band['mode'] ?? 1.0),
            (float) ($band['max'] ?? 2.0)
        );
        // CAL-3.4: consequential loss is directly elicited in QP11. The scenario multiplier is
        // retained only as a relative scenario profile (for example, ransomware versus service
        // disruption); it is no longer a second multiple of the operational disruption anchor.
        $consequenceCost = self::incidentCostLognormal($parameters, $profile, 'secondaryConsequenceCost');

        $mu = (float) $consequenceCost['mu'] + $multiplier['mu'];
        $sigma = sqrt(max(
            0.0,
            ((float) $consequenceCost['sigma'] * (float) $consequenceCost['sigma'])
                + ($multiplier['sigma'] * $multiplier['sigma'])
        ));
        if (!is_finite($mu)) {
            $mu = log(1.0);
        }
        if (!is_finite($sigma) || $sigma <= 0.0) {
            $sigma = 0.05;
        }

        $floor = (float) ($parameters['sampling']['lossMagnitudeSigmaFloor'] ?? 0.0);
        if (!is_finite($floor) || $floor < 0.0) {
            $floor = 0.0;
        }
        $bounded = QkDistributions::applySigmaFloor($mu, min(3.0, $sigma), $floor);

        $result = ['mu' => $bounded['mu'], 'sigma' => $bounded['sigma']];
        if ($cacheKey !== null) {
            $stateCache[$cacheKey] = $result;
        }

        return $result;
    }

    /**
     * Secondary-loss event probability (SLEF) for one material event (FAIR, CAL-2.3 / CAL-2.6).
     *
     * The scenario's documented `secondaryLossProbability` band supplies the mode, and **every**
     * configured modifier whose target is `secondaryLossProbability` is applied — sensitive
     * information for all scenarios and supplier dependency for S4.
     *
     * The particle's own logit offset then varies the probability:
     *
     *   q = logistic(c + w * eps),   eps ~ N(0, sigma^2 package scale),  w = modifier widening
     *
     * Two corrections (audit D-1, D-2):
     *
     * 1. The centring constant `c` is solved on a deterministic normal-probability grid so the
     *    finite-particle mean of `logistic(c + w*eps)` equals the declared base. The previous
     *    `-sigma^2/2` term is the lognormal correction; inside a logistic transform it shifts the
     *    level instead of preserving it, and it does not centre the transformed variable at all.
     * 2. The widening factor multiplies the dispersion `w`, not the clamped base. Multiplying the
     *    base by a widening factor moved the level and left the spread unchanged, so an Unknown
     *    answer reported "wider" while producing the same standard deviation.
     *
     * @param array<string,string> $profile
     * @param array<string,mixed> $draw
     */
    private static function secondaryLossProbability(
        QkModel $model,
        QkInferenceRepository $inference,
        array $profile,
        string $code,
        array $draw,
        int $weightIndex,
        ?array &$stateCache = null
    ): float {
        $parameters = $model->parameters();
        $scenario = (array) ($parameters['scenarioScaling']['scenarios'][$code] ?? []);
        $band = (array) ($scenario['secondaryLossProbability'] ?? ['min' => 0.15, 'mode' => 0.35, 'max' => 0.6]);
        $base = (float) ($band['mode'] ?? 0.35);

        $modifierKey = null;
        if ($stateCache !== null && isset($stateCache['K'])) {
            $modifierKey = 'SPM|' . $stateCache['K'] . '|' . self::profileCacheKey($profile, ['QP4', 'QP5']) . '|' . $code;
        }
        if ($modifierKey !== null && isset($stateCache[$modifierKey])) {
            $modifiers = (array) $stateCache[$modifierKey];
        } else {
            $modifiers = QkModifiers::apply(
                (array) ($parameters['modifiers'] ?? []),
                $profile,
                $code,
                QkModifiers::TARGET_SECONDARY_PROBABILITY,
                $model->unknownCode()
            );
            if ($modifierKey !== null) {
                $stateCache[$modifierKey] = $modifiers;
            }
        }
        $multiplier = (float) ($modifiers['multiplier'] ?? 1.0);
        if (!is_finite($multiplier) || $multiplier <= 0.0) {
            $multiplier = 1.0;
        }
        $base = QkDistributions::clamp($base * $multiplier, 0.01, 0.99);

        $widen = max(1.0, (float) ($modifiers['widen'] ?? 1.0));
        $sigma = $inference->secondaryLogitSigma() * $widen;
        $offsets = (array) ($draw['scenarioSecondaryLogitOffsets'] ?? []);
        $offset = (float) ($offsets[$weightIndex] ?? 0.0);
        if ($sigma > 0.0 && is_finite($offset)) {
            $base = self::logistic(self::secondaryLogitCentre($base, $sigma) + $widen * $offset);
        }

        return QkDistributions::clamp($base, 0.01, 0.99);
    }

    /**
     * Centring constant for a logit-normal secondary-loss probability.
     *
     * Solves `mean_z logistic(c + sigma*z) = base` for `c`, with `z` on a fixed midpoint grid of
     * the standard normal CDF. The grid makes the result a pure, cached function of `(base, sigma)`,
     * so every evaluation path — simulation, sensitivity, uncertainty — centres the same quantity
     * without a second RNG stream. Bisection is used because the mean is monotone in `c`; the
     * function is deterministic and bounded, so no tolerance can drift with a package change.
     */
    private static function secondaryLogitCentre(float $base, float $sigma): float
    {
        $target = self::logit(QkDistributions::clamp($base, 1.0e-6, 1.0 - 1.0e-6));
        if (!is_finite($sigma) || $sigma <= 0.0) {
            return $target;
        }

        static $cache = [];
        $key = sprintf('%.12F|%.12F', $base, $sigma);
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        $nodes = [];
        $count = 64;
        for ($index = 0; $index < $count; $index++) {
            $nodes[] = QkDistributions::normalQuantile(($index + 0.5) / $count);
        }

        $low = $target - 10.0;
        $high = $target + 10.0;
        for ($step = 0; $step < 80; $step++) {
            $midpoint = ($low + $high) / 2.0;
            $total = 0.0;
            foreach ($nodes as $node) {
                $total += self::logistic($midpoint + $sigma * $node);
            }
            if (($total / $count) < $base) {
                $low = $midpoint;
            } else {
                $high = $midpoint;
            }
        }
        $cache[$key] = ($low + $high) / 2.0;

        return $cache[$key];
    }

    /**
     * Lognormal parameters for the impact-answer multiplier.
     *
     * A known answer uses its own band. An Unknown answer is centred on the middle band — so it
     * does not assume an adverse extreme — and widened across the full five-band spread with the
     * mean preserved, so an Unknown answer changes the range but not the central estimate, which
     * is the CAL-1.2 correction the audit tests pin.
     *
     * The documented per-scenario impact scale (scenarioScaling.impactScale) is applied to the
     * band before moment-matching, so ransomware carries its documented higher consequence and
     * denial-of-service its documented lower consequence instead of relying on random offsets.
     *
     * @param array<string,mixed> $parameters
     * @return array{mu:float,sigma:float}
     */
    private static function impactMultiplierLognormal(
        array $parameters,
        string $impactCode,
        float $impactScale = 1.0
    ): array {
        $bands = (array) ($parameters['impactMultiplier']['bands'] ?? []);
        $clamp = (array) ($parameters['sampling']['clamps']['impactMultiplier'] ?? ['min' => 0.05, 'max' => 60.0]);
        $scale = ($impactScale > 0.0 && is_finite($impactScale)) ? $impactScale : 1.0;
        $scaled = static function (array $band) use ($scale, $clamp): array {
            if ($scale === 1.0) {
                return $band;
            }

            return QkModifiers::applyRange($band, $scale, 1.0, $clamp, 1.0);
        };
        $band = $bands[$impactCode] ?? null;

        if (is_array($band)) {
            $band = $scaled($band);

            return QkDistributions::triangularToLognormalParameters(
                (float) $band['min'],
                (float) $band['mode'],
                (float) $band['max']
            );
        }

        $entries = [];
        foreach ($bands as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $candidate = $scaled($candidate);
            $lognormal = QkDistributions::triangularToLognormalParameters(
                (float) $candidate['min'],
                (float) $candidate['mode'],
                (float) $candidate['max']
            );
            $entries[] = [
                'mode' => (float) $candidate['mode'],
                'mu' => $lognormal['mu'],
                'sigma' => $lognormal['sigma'],
            ];
        }

        if ($entries === []) {
            return ['mu' => 0.0, 'sigma' => 0.05];
        }

        usort($entries, static fn (array $left, array $right): int => $left['mode'] <=> $right['mode']);
        $centre = $entries[intdiv(count($entries), 2)];

        $meanMu = 0.0;
        $secondMoment = 0.0;
        foreach ($entries as $entry) {
            $meanMu += $entry['mu'];
            $secondMoment += $entry['sigma'] * $entry['sigma'] + $entry['mu'] * $entry['mu'];
        }
        $meanMu /= count($entries);
        $secondMoment /= count($entries);
        $spreadSquared = max(0.0, $secondMoment - $meanMu * $meanMu);
        $sigma = sqrt(max($centre['sigma'] * $centre['sigma'], $spreadSquared));

        // Mean-preserving widening: raising sigma alone would lift the lognormal mean, which
        // would turn "Unknown" into a silent uplift of the central estimate.
        $mu = $centre['mu'] - 0.5 * ($sigma * $sigma - $centre['sigma'] * $centre['sigma']);

        return ['mu' => $mu, 'sigma' => $sigma];
    }

    private static function logistic(float $value): float
    {
        if ($value >= 50.0) {
            return 0.995;
        }
        if ($value <= -50.0) {
            return 0.005;
        }

        return min(0.995, max(0.005, 1.0 / (1.0 + exp(-$value))));
    }

    private static function logit(float $value): float
    {
        $value = min(0.995, max(0.005, $value));

        return log($value / (1.0 - $value));
    }

    /**
     * Versioned identity of the engine's numerical contract (M-10).
     *
     * The version travels with every response and with every derived stream seed, so a replay can be
     * tied to one algorithm rather than to "whatever the deployed code happened to be".
     */
    private static function algorithmVersion(QkModel $model): string
    {
        $declared = (string) ($model->parameters()['engineLimits']['algorithmVersion'] ?? '');

        return $declared === '' ? 'QKE-2.5.0' : $declared;
    }

    /**
     * Deterministic per-scenario stream seed.
     *
     * Derived as `SHA-256(seed | "scenario" | code | algorithmVersion)` and reduced to the MT19937
     * domain, so the stream contract is explicit and auditable. The previous `seed ^ crc32(...)` mix
     * had no documented basis, and two scenario codes could in principle collide.
     */
    private static function scenarioSeed(int $seed, string $code, string $algorithmVersion = ''): int
    {
        $digest = hash('sha256', $seed . '|scenario|' . $code . '|' . $algorithmVersion, true);
        $parts = unpack('N', substr($digest, 0, 4));
        $value = (int) ($parts[1] ?? 0) % 2147483646;

        return $value + 1;
    }

    /** @return array<string,mixed> */
    private static function meta(
        QkModel $model,
        QkInferenceRepository $inference,
        int $seed,
        int $iterations,
        array $evidenceMetadata
    ): array {
        $version = $model->versionMeta();
        $parameters = $model->parameters();

        return [
            ...$version,
            'iterations' => $iterations,
            // Which estimator produced the numbers. The legacy engine answers a different question,
            // so a client must be able to tell them apart from the payload alone (audit P0-6).
            'engine' => 'posterior-reference-class',
            'evidenceStatus' => (string) ($evidenceMetadata['evidenceStatus'] ?? 'reference-posterior'),
            'scenarioCount' => count($model->scenarioOrder()),
            'calculatedAt' => gmdate('Y-m-d\\TH:i:s\\Z'),
            'seedPersisted' => false,
            'seedDisclosed' => true,
            'simulationSeed' => $seed,
            'jointPercentilesAvailable' => true,
            'annualisationMethod' => (string) (
                $parameters['annualisation']['method'] ?? 'posterior-predictive-compound-poisson-annual-total'
            ),
            'realisedAnnualTotalsModelled' => true,
            'dependenceModel' => 'shared-parameter-draw+independent-poisson',
            'parameterUncertaintyBasis' => 'evidence-anchored reference ensemble with assumption-only scenario and treatment dispersion',
            'posteriorTerminologyNote' => 'Only the prevalence and materiality components are Bayesian posterior updates from source evidence; scenario allocation, severity offsets and treatment effects are declared uncertainty assumptions rather than inferred posteriors.',
            // The stream contract, not just the generator name (M-10): a reader can reproduce the
            // per-scenario streams from the seed, the algorithm version and this specification.
            'rng' => 'mt19937/31',
            'rngStreams' => [
                'basis' => 'sha256',
                'spec' => '{seed}|scenario|{code}|{algorithmVersion}',
                'streams' => ['evidence', ...$model->scenarioOrder(), ...array_map(static fn ($code): string => ((string) $code) . '|secondary-magnitude', $model->scenarioOrder())],
            ],
            'algorithmVersion' => self::algorithmVersion($model),
            'packageDigest' => (string) ($inference->metadata()['packageDigest'] ?? ''),
            // Runtime parameters are part of the identity: a clamp or a floor change moves the numbers
            // without touching the package files. `parametersHash` remains the complete artifact hash;
            // the calculation and provenance projections are separate so a citation or evidence-label
            // correction does not masquerade as a numerical-model change or reseed the stream.
            'parametersHash' => qk_parameter_artifact_hash($parameters),
            'parametersCalculationHash' => qk_parameter_calculation_hash($parameters),
            'parametersProvenanceHash' => qk_parameter_provenance_hash($parameters),
            'parameterHashBasis' => [
                'parametersHash' => 'canonical-complete-parameters-artifact',
                'parametersCalculationHash' => QK_PARAMETER_CALCULATION_HASH_SCHEMA,
                'parametersProvenanceHash' => QK_PARAMETER_PROVENANCE_HASH_SCHEMA,
                'deterministicSeedUses' => 'parametersCalculationHash',
            ],
            'digestScope' => [
                'replayDigest' => 'rounded-to-6-decimals-summary',
                'replayDigestExact' => 'full-precision-deterministic-subset',
                'excludedFields' => ['calculatedAt'],
            ],
            'volatileFields' => ['calculatedAt'],
            'annualisationLimitation' => (string) (
                $parameters['annualisation']['limitation']
                ?? 'Posterior predictive annual losses are model simulations, not guarantees.'
            ),
            'calibrationStatus' => (string) ($model->manifest()['releaseStatus'] ?? 'provisional-release'),
            'inference' => [
                ...$inference->metadata(),
                'evidenceUpdate' => $evidenceMetadata,
            ],
        ];
    }

    /**
     * Stable digest over the deterministic part of a response, scoped explicitly.
     *
     * Covered: the validated input (profile answers, scenario answers, evidence count), the seed,
     * the iteration count, the engine identity, the evidence status, the model/calibration/package
     * versions, the reference package hash, the distinct-particle count, and the rounded statistics
     * of the portfolio and every scenario (including threshold probabilities and the uncertainty
     * decomposition).
     *
     * Not covered: `calculatedAt` (declared volatile), the histogram bins, the confidence reasons,
     * the driver narratives and the sensitivity factor list, which are derived text or presentation
     * rather than the identity of the simulated result. A digest is therefore a replay tripwire for
     * the numbers and the inputs, not a whole-response checksum.
     *
     * @param array<string,mixed> $metadata
     * @param array<int,array<string,mixed>> $scenarios
     * @param array<string,mixed> $portfolio
     * @param array<string,mixed> $payload validated profileAnswers/scenarioAnswers/organisationEvidence
     */
    private static function replayDigest(array $metadata, array $scenarios, array $portfolio, array $payload): string
    {
        $round = static fn ($value): float => is_numeric($value) ? round((float) $value, 6) : 0.0;
        $thresholds = static function (array $values) use ($round): array {
            $output = [];
            foreach ($values as $key => $value) {
                $output[(string) $key] = $round($value);
            }
            ksort($output, SORT_STRING);

            return $output;
        };

        $uncertainty = (array) ($portfolio['uncertainty'] ?? []);
        $digestPayload = [
            'input' => [
                'profileAnswers' => (array) ($payload['profileAnswers'] ?? []),
                'scenarioAnswers' => (array) ($payload['scenarioAnswers'] ?? []),
                'organisationEvidence' => (array) ($payload['organisationEvidence'] ?? []),
            ],
            'engine' => (string) ($metadata['engine'] ?? ''),
            'evidenceStatus' => (string) ($metadata['evidenceStatus'] ?? ''),
            'seed' => (int) ($metadata['simulationSeed'] ?? 0),
            'iterations' => (int) ($metadata['iterations'] ?? 0),
            'distinctParameterDraws' => (int) ($metadata['distinctParameterDraws'] ?? 0),
            'modelVersion' => (string) ($metadata['modelVersion'] ?? ''),
            'calibrationVersion' => (string) ($metadata['calibrationVersion'] ?? ''),
            'packageVersion' => (string) ($metadata['inference']['packageVersion'] ?? ''),
            'referencePackageHash' => (string) ($metadata['inference']['referencePackageHash'] ?? ''),
            'portfolio' => [
                'expectedAnnualLoss' => $round($portfolio['expectedAnnualLoss'] ?? 0.0),
                'p10' => $round($portfolio['p10'] ?? 0.0),
                'p25' => $round($portfolio['p25'] ?? 0.0),
                'p50' => $round($portfolio['p50'] ?? 0.0),
                'p75' => $round($portfolio['p75'] ?? 0.0),
                'p90' => $round($portfolio['p90'] ?? 0.0),
                'minimum' => $round($portfolio['minimum'] ?? 0.0),
                'maximum' => $round($portfolio['maximum'] ?? 0.0),
                'standardDeviation' => $round($portfolio['standardDeviation'] ?? 0.0),
                'meanStandardError' => $round($portfolio['meanStandardError'] ?? 0.0),
                'thresholdProbabilities' => $thresholds((array) ($portfolio['thresholdProbabilities'] ?? [])),
                'uncertainty' => [
                    'conditionalMeanAnnualLoss' => $round($uncertainty['conditionalMeanAnnualLoss'] ?? 0.0),
                    'epistemicStandardDeviation' => $round($uncertainty['epistemicStandardDeviation'] ?? 0.0),
                    'epistemicP10' => $round($uncertainty['epistemicP10'] ?? 0.0),
                    'epistemicP90' => $round($uncertainty['epistemicP90'] ?? 0.0),
                ],
            ],
            'scenarios' => [],
        ];
        foreach ($scenarios as $scenario) {
            $statistics = (array) ($scenario['statistics'] ?? []);
            $digestPayload['scenarios'][] = [
                'code' => (string) ($scenario['code'] ?? ''),
                'expectedAnnualLoss' => $round($statistics['expectedAnnualLoss'] ?? 0.0),
                'p10' => $round($statistics['p10'] ?? 0.0),
                'p50' => $round($statistics['p50'] ?? 0.0),
                'p90' => $round($statistics['p90'] ?? 0.0),
                'standardDeviation' => $round($statistics['standardDeviation'] ?? 0.0),
                'thresholdProbabilities' => $thresholds((array) ($statistics['thresholdProbabilities'] ?? [])),
            ];
        }

        return hash('sha256', qk_canonical_json($digestPayload));
    }

    /** @return array<string,mixed> */
    /**
     * Exact-scope replay digest (M-10).
     *
     * `replayDigest` rounds every amount to six decimals, so it identifies a summary rather than the
     * response. This digest covers the same deterministic content at full precision and binds the
     * runtime parameter hash and the package digest, so two runs can be compared exactly.
     */
    private static function replayDigestExact(array $metadata, array $scenarios, array $portfolio, array $payload): string
    {
        $uncertainty = (array) ($portfolio['uncertainty'] ?? []);
        $content = [
            'input' => [
                'profileAnswers' => (array) ($payload['profileAnswers'] ?? []),
                'scenarioAnswers' => (array) ($payload['scenarioAnswers'] ?? []),
                'organisationEvidence' => (array) ($payload['organisationEvidence'] ?? []),
            ],
            'engine' => (string) ($metadata['engine'] ?? ''),
            'algorithmVersion' => (string) ($metadata['algorithmVersion'] ?? ''),
            'modelVersion' => (string) ($metadata['modelVersion'] ?? ''),
            'calibrationVersion' => (string) ($metadata['calibrationVersion'] ?? ''),
            'packageVersion' => (string) ($metadata['inference']['packageVersion'] ?? ''),
            'packageDigest' => (string) ($metadata['inference']['packageDigest'] ?? ''),
            'parametersHash' => (string) ($metadata['parametersHash'] ?? ''),
            'seed' => (int) ($metadata['simulationSeed'] ?? 0),
            'iterations' => (int) ($metadata['iterations'] ?? 0),
            'evidenceStatus' => (string) ($metadata['evidenceStatus'] ?? ''),
            'portfolio' => [
                'expectedAnnualLoss' => (float) ($portfolio['expectedAnnualLoss'] ?? 0.0),
                'p10' => (float) ($portfolio['p10'] ?? 0.0),
                'p25' => (float) ($portfolio['p25'] ?? 0.0),
                'p50' => (float) ($portfolio['p50'] ?? 0.0),
                'p75' => (float) ($portfolio['p75'] ?? 0.0),
                'p90' => (float) ($portfolio['p90'] ?? 0.0),
                'minimum' => (float) ($portfolio['minimum'] ?? 0.0),
                'maximum' => (float) ($portfolio['maximum'] ?? 0.0),
                'standardDeviation' => (float) ($portfolio['standardDeviation'] ?? 0.0),
                'thresholdProbabilities' => (array) ($portfolio['thresholdProbabilities'] ?? []),
                'aleatoryVariancePerYear' => (float) ($uncertainty['aleatoryVariancePerYear'] ?? 0.0),
                'epistemicVariance' => (float) ($uncertainty['epistemicVariance'] ?? 0.0),
            ],
            'scenarios' => [],
        ];
        foreach ($scenarios as $scenario) {
            $statistics = (array) ($scenario['statistics'] ?? []);
            $content['scenarios'][] = [
                'code' => (string) ($scenario['code'] ?? ''),
                'expectedAnnualLoss' => (float) ($statistics['expectedAnnualLoss'] ?? 0.0),
                'p10' => (float) ($statistics['p10'] ?? 0.0),
                'p50' => (float) ($statistics['p50'] ?? 0.0),
                'p90' => (float) ($statistics['p90'] ?? 0.0),
                'standardDeviation' => (float) ($statistics['standardDeviation'] ?? 0.0),
                'thresholdProbabilities' => (array) ($statistics['thresholdProbabilities'] ?? []),
            ];
        }

        return hash('sha256', qk_canonical_json($content));
    }

    /**
     * Estimator basis for the reported Monte Carlo error (M-3).
     *
     * When the evidence update resampled the particles, the simulated years contain duplicated
     * ancestors, so an independent-years standard error understates the error and the block must say
     * so instead of presenting an IID figure.
     */
    private static function monteCarloBasis(array $metadata): string
    {
        $update = (array) ($metadata['evidenceUpdate'] ?? []);

        return ($update['resampled'] ?? false) === true
            ? 'systematic-resample-duplicates'
            : 'conditional-iid-years';
    }

    private static function scenarioResult(
        QkModel $model,
        QkInferenceRepository $inference,
        array $scenario,
        array $metadata,
        ?array $exactSummary = null
    ): array {
        $losses = array_values(array_map('floatval', (array) $scenario['losses']));
        $iterations = count($losses);
        $sorted = QkPercentile::sorted($losses);
        $probabilities = [];
        $counts = [];
        $intervals = [];
        foreach ($model->lossThresholds() as $threshold) {
            $key = (string) (int) $threshold;
            $count = QkPercentile::countGreaterThan($sorted, (float) $threshold);
            $counts[$key] = $count;
            $probabilities[$key] = $iterations > 0 ? $count / $iterations : 0.0;
            $intervals[$key] = QkPercentile::exceedanceDiagnostics($count, $iterations);
        }
        $simulatedExpected = QkPercentile::mean($losses);
        // Rank-2 headline estimator: the scenario mean is the deterministic weighted-particle
        // expectation. Monte Carlo remains the basis for percentiles, exceedance probabilities and
        // the joint event paths consumed by Decision Lab; the raw sampled mean is disclosed beside it.
        $expected = (float) ($exactSummary['expectedAnnualLoss'] ?? $simulatedExpected);
        $coefficient = QkPercentile::coefficientOfVariation($losses);
        $standardError = QkPercentile::standardError($losses);
        $monteCarloThreshold = (float) (
            $model->parameters()['engineLimits']['monteCarloErrorThreshold'] ?? 0.05
        );
        $materialFrequency = (float) ($exactSummary['materialRateMean'] ?? $scenario['materialRateMean'] ?? 0.0);
        $expectedPrimary = (float) ($exactSummary['primaryExpectedAnnualLoss'] ?? $scenario['primaryMean'] ?? 0.0);
        $expectedSecondary = (float) ($exactSummary['secondaryExpectedAnnualLoss'] ?? $scenario['secondaryMean'] ?? 0.0);
        $exactSecondaryFrequency = $materialFrequency > 0.0 && isset($exactSummary['secondaryEventIntensityMean'])
            ? (float) $exactSummary['secondaryEventIntensityMean'] / $materialFrequency
            : null;
        $scenarioData = $model->scenario((string) $scenario['code']);
        $answers = [
            self::answerEntry(
                $model,
                (array) $scenarioData['likelihoodQuestion'],
                (string) $scenario['parameters']['likelihoodCode']
            ),
            self::answerEntry(
                $model,
                (array) $scenarioData['impactQuestion'],
                (string) $scenario['parameters']['impactCode']
            ),
        ];
        $confidence = QkConfidence::scenario(
            [
                'frequencyUnknown' => (string) $scenario['parameters']['likelihoodCode'] === $model->unknownCode(),
                'impactUnknown' => (string) $scenario['parameters']['impactCode'] === $model->unknownCode(),
                'profileUnknownCount' => (int) ($scenario['profileUnknownCount'] ?? 0),
                'disruptionCostUnknown' => (bool) ($scenario['disruptionCostUnknown'] ?? false),
                'coefficientOfVariation' => $coefficient,
                'releaseStatus' => (string) ($model->manifest()['releaseStatus'] ?? ''),
            ],
            $model->parameters()
        );
        $histogramUpper = QkPercentile::percentile(
            $sorted,
            (float) ($model->parameters()['engineLimits']['histogramUpperPercentile'] ?? 0.99)
        );
        $distribution = QkPercentile::histogram(
            $losses,
            $histogramUpper,
            (int) ($model->parameters()['engineLimits']['histogramBins'] ?? 40)
        );
        $statistics = [
            'minimum' => $sorted === [] ? 0.0 : (float) $sorted[0],
            'p10' => QkPercentile::percentile($sorted, 0.10),
            'p25' => QkPercentile::percentile($sorted, 0.25),
            'p50' => QkPercentile::percentile($sorted, 0.50),
            'p75' => QkPercentile::percentile($sorted, 0.75),
            'p90' => QkPercentile::percentile($sorted, 0.90),
            'maximum' => $sorted === [] ? 0.0 : (float) $sorted[$iterations - 1],
            'expectedAnnualLoss' => $expected,
            'exactExpectedAnnualLoss' => $exactExpectedAnnualLoss ?? $expected,
            'simulatedAnnualLossMean' => $simulatedExpected,
            'headlineMeanEstimator' => 'exact-weighted-particle-mean',
            'standardDeviation' => QkPercentile::standardDeviation($losses),
            'coefficientOfVariation' => $coefficient,
            'meanStandardError' => $standardError,
            // Numerical precision of this run, reported as its own block so it cannot be read as
            // parameter uncertainty or as predictive spread (audit D-16).
            'monteCarlo' => QkPercentile::monteCarloError($simulatedExpected, $standardError, $iterations, $monteCarloThreshold, self::monteCarloBasis($metadata)),
            'expectedThreatEventFrequency' => (float) $scenario['expectedAttackRate'],
            'meanSusceptibility' => (float) $scenario['expectedMaterialProbability'],
            'expectedLossEventFrequency' => $materialFrequency,
            'expectedLossMagnitude' => $materialFrequency > 0.0 ? $expected / $materialFrequency : 0.0,
            'expectedPrimaryLossMagnitude' => $materialFrequency > 0.0
                ? $expectedPrimary / $materialFrequency
                : 0.0,
            'expectedSecondaryLossMagnitude' => $materialFrequency > 0.0
                ? $expectedSecondary / $materialFrequency
                : 0.0,
            // SLEF is a per-material-event probability (CAL-2.3). It is reported next to the
            // consequential magnitude so the FAIR decomposition is explicit.
            'expectedSecondaryLossFrequency' => $exactSecondaryFrequency
                ?? (float) ($scenario['expectedSecondaryLossFrequency'] ?? 0.0),
            'expectedSecondaryLossPerSecondaryEvent' => (float) ($scenario['expectedSecondaryEventSeverity'] ?? 0.0),
            'secondaryLossShare' => $expected > 0.0 ? $expectedSecondary / $expected : 0.0,
            'secondaryLossOccurrenceRate' => $iterations > 0
                ? ((int) $scenario['secondaryYears']) / $iterations
                : 0.0,
            'iterations' => $iterations,
            'thresholdProbabilities' => $probabilities,
            'thresholdExceedanceCounts' => $counts,
            'thresholdIntervals' => $intervals,
            // A component that hit the documented min/max clamp is reported, because the sampled
            // tail is then censored and the analytic expectation must use the clipped mean.
            'clampedPrimaryCount' => (int) ($scenario['clampedPrimaryCount'] ?? 0),
            'clampedSecondaryCount' => (int) ($scenario['clampedSecondaryCount'] ?? 0),
        ];

        $exactMean = $exactExpectedAnnualLoss ?? $expected;
        $calculationTrace = [
            [
                'step' => 'scenario-threat-event-frequency',
                'value' => (float) $scenario['expectedAttackRate'],
                'unit' => 'events/year',
                'formula' => 'reference attack rate x exposure adjustment x allocated scenario share',
                'provenance' => 'transported evidence combined with elicitation and fixed allocation assumptions',
            ],
            [
                'step' => 'mean-susceptibility',
                'value' => (float) $scenario['expectedMaterialProbability'],
                'unit' => 'probability',
                'formula' => 'reference material-loss probability with scenario and control-maturity adjustments',
                'provenance' => 'transported evidence combined with assumption-only offsets and elicited control maturity',
            ],
            [
                'step' => 'material-loss-event-frequency',
                'value' => $materialFrequency,
                'unit' => 'events/year',
                'formula' => '-ln(1 - (1 - exp(-scenario threat-event rate)) x material probability), evaluated per particle',
                'provenance' => 'declared organisation-level probability-scale approximation',
            ],
            [
                'step' => 'primary-loss-magnitude-per-material-event',
                'value' => (float) $statistics['expectedPrimaryLossMagnitude'],
                'unit' => 'currency',
                'formula' => 'daily disruption-cost anchor x equivalent-duration/impact answer x scenario scale x dependency/recovery adjustments',
                'provenance' => 'elicited input combined with fixed scaling assumptions',
            ],
            [
                'step' => 'secondary-loss-expectation-per-material-event',
                'value' => (float) $statistics['expectedSecondaryLossMagnitude'],
                'unit' => 'currency',
                'formula' => 'secondary-event probability x secondary consequence magnitude',
                'provenance' => 'elicited sensitive-information exposure combined with fixed secondary-loss assumptions',
            ],
            [
                'step' => 'expected-annual-loss',
                'value' => $exactMean,
                'unit' => 'currency/year',
                'formula' => 'weighted-particle sum of material frequency x (primary magnitude + secondary expectation)',
                'provenance' => 'deterministic integration over the evidence-weighted parameter ensemble',
            ],
        ];

        return [
            'code' => (string) $scenario['code'],
            'order' => (int) ($scenarioData['order'] ?? 0),
            'name' => (string) $scenario['name'],
            'shortLabel' => (string) $scenario['shortLabel'],
            'shortDescription' => (string) ($scenarioData['shortDescription'] ?? ''),
            'statement' => (string) ($scenarioData['statement'] ?? ''),
            'answers' => $answers,
            'inputs' => $scenario['inputs'],
            'appliedModifiers' => [],
            'lossAnchorSource' => (bool) ($scenario['disruptionCostUnknown'] ?? false)
                ? 'derived-from-profile'
                : 'reported-daily-disruption-cost',
            'severitySummaryTruncated' => (bool) ($scenario['severitySummaryTruncated'] ?? false),
            'statistics' => $statistics,
            'calculationTrace' => $calculationTrace,
            'distribution' => $distribution,
            'confidence' => $confidence,
            'drivers' => self::drivers($expected, $scenario, $expectedSecondary),
            'driverIndex' => ['frequency' => 100, 'magnitude' => 100, 'secondary' => 0],
            'interpretation' => [
                'summary' => 'The posterior-predictive model estimates an indicative annual exposure of '
                    . QkFormatting::money($expected) . ' for ' . (string) $scenario['shortLabel'] . '.',
                'rangeStatement' => 'The P10 to P90 interval describes simulated annual total losses.',
                'thresholdStatement' => 'Threshold probabilities are posterior-predictive shares of simulated years.',
                'annualisationStatement' => 'Percentiles describe realised annual loss totals simulated from annual event counts and per-event severities.',
                'unknownStatement' => ((string) $scenario['parameters']['likelihoodCode'] === $model->unknownCode())
                    ? 'The likelihood answer was Unknown, so this scenario keeps the reference-class rate as its centre and widens its dispersion instead of being treated as Possible. The widening is mean-preserving for the scenario multiplier before the shared-denominator division, so the level is preserved only in expectation over the particle set: the portfolio total can move while the other scenario rates remain unchanged.'
                    : '',
                'doesNotMean' => (string) ($scenarioData['doesNotMean'] ?? ''),
                'investigationPromptNote' => 'Evidence-informed estimates are not organisation-specific validation.',
            ],
            'investigationPrompts' => array_values((array) ($scenarioData['investigationPrompts'] ?? [])),
        ];
    }

    /** @return array<string,mixed> */
    private static function portfolioSummary(
        QkModel $model,
        QkInferenceRepository $inference,
        array $simulation,
        array $scenarioResults,
        array $confidenceScores,
        array $metadata,
        ?float $exactExpectedAnnualLoss = null
    ): array {
        $losses = array_values(array_map('floatval', (array) $simulation['portfolioLosses']));
        $sorted = QkPercentile::sorted($losses);
        $iterations = count($losses);
        $simulatedExpected = QkPercentile::mean($losses);
        $expected = $exactExpectedAnnualLoss ?? $simulatedExpected;
        $standardError = QkPercentile::standardError($losses);
        $monteCarloThreshold = (float) (
            $model->parameters()['engineLimits']['monteCarloErrorThreshold'] ?? 0.05
        );
        $thresholds = $model->lossThresholds();
        $probabilities = [];
        $counts = [];
        $intervals = [];
        foreach ($thresholds as $threshold) {
            $key = (string) (int) $threshold;
            $count = QkPercentile::countGreaterThan($sorted, (float) $threshold);
            $counts[$key] = $count;
            $probabilities[$key] = $iterations > 0 ? $count / $iterations : 0.0;
            $intervals[$key] = QkPercentile::exceedanceDiagnostics($count, $iterations);
        }
        $ranked = [];
        foreach ($scenarioResults as $scenario) {
            $ranked[] = [
                'code' => $scenario['code'],
                'name' => $scenario['name'],
                'shortLabel' => $scenario['shortLabel'],
                'expectedAnnualLoss' => $scenario['statistics']['expectedAnnualLoss'],
                'confidence' => $scenario['confidence']['level'],
            ];
        }
        usort($ranked, static fn (array $left, array $right): int =>
            $right['expectedAnnualLoss'] <=> $left['expectedAnnualLoss']);
        foreach ($ranked as $index => $entry) {
            $ranked[$index]['rank'] = $index + 1;
        }
        $highestP90 = null;
        $highestThreshold = null;
        $million = 1000000.0;
        foreach ($scenarioResults as $scenario) {
            if ($highestP90 === null || $scenario['statistics']['p90'] > $highestP90['p90']) {
                $highestP90 = [
                    'code' => $scenario['code'],
                    'name' => $scenario['name'],
                    'shortLabel' => $scenario['shortLabel'],
                    'p90' => $scenario['statistics']['p90'],
                ];
            }
            $probability = (float) ($scenario['statistics']['thresholdProbabilities'][(string) (int) $million] ?? 0.0);
            if ($highestThreshold === null || $probability > $highestThreshold['probability']) {
                $highestThreshold = [
                    'code' => $scenario['code'],
                    'name' => $scenario['name'],
                    'shortLabel' => $scenario['shortLabel'],
                    'threshold' => $million,
                    'probability' => $probability,
                ];
            }
        }

        return [
            'label' => 'Posterior-predictive annual total loss',
            'expectedAnnualLoss' => $expected,
            'exactExpectedAnnualLoss' => $exactExpectedAnnualLoss ?? $expected,
            'simulatedAnnualLossMean' => $simulatedExpected,
            'headlineMeanEstimator' => 'exact-weighted-particle-mean',
            'standardDeviation' => QkPercentile::standardDeviation($losses),
            'meanStandardError' => $standardError,
            'monteCarlo' => QkPercentile::monteCarloError($simulatedExpected, $standardError, $iterations, $monteCarloThreshold, self::monteCarloBasis($metadata)),
            'p10' => QkPercentile::percentile($sorted, 0.10),
            'p25' => QkPercentile::percentile($sorted, 0.25),
            'p50' => QkPercentile::percentile($sorted, 0.50),
            'p75' => QkPercentile::percentile($sorted, 0.75),
            'p90' => QkPercentile::percentile($sorted, 0.90),
            'minimum' => $sorted === [] ? 0.0 : $sorted[0],
            'maximum' => $sorted === [] ? 0.0 : $sorted[$iterations - 1],
            'iterations' => $iterations,
            'thresholdProbabilities' => $probabilities,
            'thresholdExceedanceCounts' => $counts,
            'thresholdIntervals' => $intervals,
            'scenarioContributions' => array_map(
                static fn (array $entry): array => [
                    'code' => $entry['code'],
                    'name' => $entry['name'],
                    'shortLabel' => $entry['shortLabel'],
                    'expectedAnnualLoss' => $entry['statistics']['expectedAnnualLoss'],
                    'factor' => 1.0,
                ],
                $scenarioResults
            ),
            'annualisationNote' => 'P10/P50/P90 describe simulated annual total losses, including years with no material event. Because counts are zero-inflated and severities are heavy-tailed, the mean can exceed P90. These are posterior-predictive intervals, not confidence intervals or guarantees.',
            'topScenarios' => array_slice($ranked, 0, 3),
            'highestP90' => $highestP90,
            'highestProbabilityAboveThreshold' => $highestThreshold,
            'confidence' => QkConfidence::overall(
                $confidenceScores,
                $model->parameters(),
                (string) ($model->manifest()['releaseStatus'] ?? '')
            ),
            'summary' => 'The joint posterior-predictive mean annual loss is '
                . QkFormatting::money($expected) . '.',
            'jointPercentilesNote' => 'Scenario losses share the same posterior parameter draw and are simulated jointly; joint percentiles are available under the documented dependence model.',
            // The attribution rule travels with the number it governs, so a reader of the response
            // knows the portfolio total assumes one incident belongs to exactly one scenario (P0-7).
            'attribution' => [
                'policy' => (string) ($model->content()['portfolioAttribution']['policy'] ?? ''),
                'statement' => (string) ($model->content()['portfolioAttribution']['statement'] ?? ''),
            ],
            'sensitivity' => self::emptySensitivity(),
            'inference' => $metadata['inference'],
        ];
    }

    /**
     * @param array<string,string> $profile
     * @param array<string,array<string,string>> $answers
     * @return array<string,mixed>
     */
    private static function sensitivity(
        QkModel $model,
        QkInferenceRepository $inference,
        array $profile,
        array $answers,
        array $draws = [],
        array $evidence = [],
        array $weights = [],
        ?QkProgressReporter $progress = null
    ): array {
        // One integration path for the baseline and for every option (M-4). The reported value is the
        // weighted expectation over every post-evidence particle, so a same-answer alternative
        // reproduces the baseline exactly and a warm worker cannot differ from a cold one.
        // The assessed class is derived once, from the unmodified profile, and passed explicitly:
        // deriving it inside the integration would compare a class override against a profile that
        // already carries the override (M-4).
        $assessedClass = $inference->referenceClass((string) ($profile['QP9'] ?? 'UNKNOWN'));
        $baselineParticles = null;
        // Request-local pure memoisation. The cache key is the complete numeric input to a moment,
        // never a particle position or a request identity, so a warm worker cannot return a value a
        // cold worker would not compute exactly.
        $integrationCache = [
            'K' => hash('sha256', qk_canonical_json(qk_parameter_calculation_projection($model->parameters())) . '|' . qk_canonical_json($inference->questionnaireModel())),
        ];
        $unusedIntegrated = null;
        // Deterministic work model for streamed progress. The baseline costs one portfolio
        // integration. Profile and scenario-likelihood alternatives cost one; scenario-impact
        // alternatives cost one quarter because the exact structural reuse above integrates one of
        // five scenarios. QP9 costs more because it reconstructs and reconditions a class package.
        $sensitivityWork = 1.0;
        foreach ($model->profileQuestions() as $progressQuestion) {
            $progressQuestionCode = (string) ($progressQuestion['code'] ?? '');
            $progressOptionSet = (string) ($progressQuestion['optionSet'] ?? '');
            if ($progressQuestionCode === '' || $progressOptionSet === '') {
                continue;
            }
            $optionCount = count($model->optionSet($progressOptionSet));
            $currentPresent = false;
            foreach ($model->optionSet($progressOptionSet) as $progressOption) {
                if ((string) ($progressOption['code'] ?? '') === (string) ($profile[$progressQuestionCode] ?? $model->unknownCode())) {
                    $currentPresent = true;
                    break;
                }
            }
            $sensitivityWork += max(0, $optionCount - ($currentPresent ? 1 : 0)) * ($progressQuestionCode === 'QP9' ? 1.5 : 1.0);
        }
        foreach ($model->scenarioOrder() as $progressScenarioCode) {
            $progressScenario = $model->scenario((string) $progressScenarioCode);
            foreach (['likelihoodQuestion' => 1.0, 'impactQuestion' => 0.25] as $progressKey => $progressWeight) {
                $progressScenarioQuestion = (array) ($progressScenario[$progressKey] ?? []);
                $progressQuestionCode = (string) ($progressScenarioQuestion['code'] ?? '');
                $progressOptionSet = (string) ($progressScenarioQuestion['optionSet'] ?? '');
                if ($progressQuestionCode === '' || $progressOptionSet === '') {
                    continue;
                }
                $optionCount = count($model->optionSet($progressOptionSet));
                $currentPresent = false;
                foreach ($model->optionSet($progressOptionSet) as $progressOption) {
                    if ((string) ($progressOption['code'] ?? '') === (string) ($answers[$progressScenarioCode][$progressQuestionCode] ?? '')) {
                        $currentPresent = true;
                        break;
                    }
                }
                $sensitivityWork += max(0, $optionCount - ($currentPresent ? 1 : 0)) * $progressWeight;
            }
        }
        $progressUnit = $sensitivityWork > 0.0 ? 75.0 / $sensitivityWork : 0.0;
        // Baseline scenario components are integrated once and retained. Expected annual loss is
        // additive across scenarios, so their sum is exactly the portfolio baseline. Retaining the
        // components lets a scenario-impact alternative reintegrate only that scenario: impact answers
        // do not enter scenarioRateFactors, so all other scenario components are mathematically
        // invariant. This is exact structural reuse, not a quadrature approximation.
        $baselineByScenario = [];
        $baseline = 0.0;
        foreach ($model->scenarioOrder() as $baselineScenarioCode) {
            $integratedForScenario = null;
            $scenarioBaseline = self::posteriorExpectedLoss(
                $model,
                $inference,
                $profile,
                $answers,
                $draws,
                $weights,
                null,
                $evidence,
                $assessedClass,
                $integratedForScenario,
                $integrationCache,
                true,
                (string) $baselineScenarioCode,
                'assessed'
            );
            $baselineByScenario[(string) $baselineScenarioCode] = $scenarioBaseline;
            $baseline += $scenarioBaseline;
            $baselineParticles = $integratedForScenario;
        }
        $particlesUsed = (int) ($baselineParticles ?? count($draws));
        $progress?->add($progressUnit, 'sensitivity-baseline', 'Exact sensitivity baseline integrated');
        $factors = [];
        foreach ($model->profileQuestions() as $question) {
            $questionCode = (string) ($question['code'] ?? '');
            $optionSet = (string) ($question['optionSet'] ?? '');
            if ($questionCode === '' || $optionSet === '') {
                continue;
            }
            // QP9 selects the reference class, so its alternatives must be evaluated on their own
            // particles. Every other profile answer only changes the current particle set's mapping.
            $isReferenceClass = $questionCode === 'QP9';
            $evaluated = [];
            foreach ($model->optionSet($optionSet) as $option) {
                $optionCode = (string) ($option['code'] ?? '');
                if ($optionCode === (string) ($profile[$questionCode] ?? $model->unknownCode())) {
                    // The current answer is the baseline by definition. Reusing that exact value is
                    // not an approximation; it eliminates one duplicated full-particle integration
                    // for every sensitivity question.
                    $evaluated[$optionCode] = $baseline;
                    continue;
                }
                $variant = $profile;
                $variant[$questionCode] = $optionCode;
                $evaluated[$optionCode] = self::posteriorExpectedLoss(
                    $model,
                    $inference,
                    $variant,
                    $answers,
                    $draws,
                    $weights,
                    $isReferenceClass ? $inference->referenceClass($optionCode) : null,
                    $isReferenceClass ? $evidence : [],
                    $assessedClass,
                    $unusedIntegrated,
                    $integrationCache,
                    false,
                    null,
                    $isReferenceClass ? 'class:' . $optionCode : 'assessed'
                );
                $progress?->add(
                    $progressUnit * ($isReferenceClass ? 1.5 : 1.0),
                    'sensitivity-profile',
                    'Evaluating organisation-profile sensitivity'
                );
            }
            $factors[] = self::sensitivityFactor(
                'profile',
                $questionCode,
                null,
                (string) ($question['shortLabel'] ?? $question['text'] ?? $questionCode),
                $evaluated,
                $baseline
            );
        }
        foreach ($model->scenarioOrder() as $scenarioCode) {
            $scenario = $model->scenario($scenarioCode);
            foreach (['likelihoodQuestion', 'impactQuestion'] as $key) {
                $question = (array) ($scenario[$key] ?? []);
                $questionCode = (string) ($question['code'] ?? '');
                $optionSet = (string) ($question['optionSet'] ?? '');
                $evaluated = [];
                foreach ($model->optionSet($optionSet) as $option) {
                    $optionCode = (string) ($option['code'] ?? '');
                    if ($optionCode === (string) ($answers[$scenarioCode][$questionCode] ?? '')) {
                        $evaluated[$optionCode] = $baseline;
                        continue;
                    }
                    $variant = $answers;
                    $variant[$scenarioCode][$questionCode] = $optionCode;
                    if ($key === 'impactQuestion') {
                        $variantScenarioLoss = self::posteriorExpectedLoss(
                            $model,
                            $inference,
                            $profile,
                            $variant,
                            $draws,
                            $weights,
                            null,
                            [],
                            null,
                            $unusedIntegrated,
                            $integrationCache,
                            false,
                            (string) $scenarioCode,
                            'assessed'
                        );
                        $evaluated[$optionCode] = $baseline
                            - (float) ($baselineByScenario[(string) $scenarioCode] ?? 0.0)
                            + $variantScenarioLoss;
                    } else {
                        // Likelihood answers alter the normalised scenario-rate allocation shared by
                        // the portfolio, so they correctly require the full portfolio integration.
                        $evaluated[$optionCode] = self::posteriorExpectedLoss(
                            $model,
                            $inference,
                            $profile,
                            $variant,
                            $draws,
                            $weights,
                            null,
                            [],
                            null,
                            $unusedIntegrated,
                            $integrationCache,
                            false,
                            null,
                            'assessed'
                        );
                    }
                    $progress?->add(
                        $progressUnit * ($key === 'impactQuestion' ? 0.25 : 1.0),
                        'sensitivity-scenario',
                        'Evaluating scenario sensitivity'
                    );
                }
                $factors[] = self::sensitivityFactor(
                    'scenario',
                    $questionCode,
                    $scenarioCode,
                    (string) ($scenario['shortLabel'] ?? '') . ': ' . (string) ($question['text'] ?? ''),
                    $evaluated,
                    $baseline
                );
            }
        }
        $factorCount = count($factors);
        // Total ordering: equal spread ratios are broken by the factor label, so the reported order
        // never depends on hash or insertion order (M-4).
        usort($factors, static fn (array $left, array $right): int =>
            ($right['spreadRatio'] <=> $left['spreadRatio'])
            ?: strcmp(
                (string) $left['questionCode'] . '|' . (string) ($left['scenarioCode'] ?? ''),
                (string) $right['questionCode'] . '|' . (string) ($right['scenarioCode'] ?? '')
            ));
        $maximum = max(1, (int) ($model->parameters()['sensitivity']['maxFactors'] ?? 10));
        $truncated = $factorCount > $maximum;

        return [
            'factors' => array_slice($factors, 0, $maximum),
            'factorCount' => $factorCount,
            'baselineExpectedAnnualLoss' => $baseline,
            'baselineMethod' => $draws === [] ? 'package-particle-mean' : 'weighted-posterior-expected-value',
            'particleCount' => count($draws),
            // The particle count actually integrated, so the quadrature scope is disclosed rather than
            // asserted. When `sensitivity.maxParticles` is 0 (the default) this equals the full
            // post-evidence particle set.
            'particlesUsed' => $particlesUsed,
            'integrationMethod' => ($particlesUsed === count($draws) && count($draws) > 0)
                ? 'exact-weighted-all-particles'
                : 'stratified-subsample',
            'iterationCount' => (int) ($evidence['iterations'] ?? 0),
            'includesSecondaryLoss' => true,
            'ignoresEvidence' => (int) ($evidence['iterations'] ?? 0) <= 0,
            'mode' => 'fixed-posterior-intervention',
            'referenceClassAlternatives' => 'reassessed-on-own-particles-and-reconditioned',
            'method' => 'Expected annual loss is integrated over every post-evidence posterior draw with its exact likelihood weight, holding other answers fixed and applying the documented component clamps. Alternatives to QP9 are not re-weightings of the same particles: each employee-count class is reassessed on its own package and reconditioned on the same incident count. This is a model sensitivity, not a causal effect.',
            'note' => 'Factors are ranked by spread. Questionnaire multipliers and scenario weights remain assumptions.',
            'truncated' => $truncated,
        ];
    }

    /**
     * @param array<string,float> $evaluated
     * @return array<string,mixed>
     */
    private static function sensitivityFactor(
        string $kind,
        string $questionCode,
        ?string $scenarioCode,
        string $label,
        array $evaluated,
        float $baseline
    ): array {
        $lowOption = '';
        $highOption = '';
        $low = INF;
        $high = -INF;
        foreach ($evaluated as $option => $value) {
            if ($value < $low) {
                $low = $value;
                $lowOption = (string) $option;
            }
            if ($value > $high) {
                $high = $value;
                $highOption = (string) $option;
            }
        }
        $low = is_finite($low) ? $low : 0.0;
        $high = is_finite($high) ? $high : 0.0;

        return [
            'kind' => $kind,
            'questionCode' => $questionCode,
            'scenarioCode' => $scenarioCode,
            'label' => $label,
            'lowOption' => $lowOption,
            'lowExpectedAnnualLoss' => $low,
            'highOption' => $highOption,
            'highExpectedAnnualLoss' => $high,
            'spreadRatio' => $low > 0.0 ? $high / $low : ($high > 0.0 ? 9999.0 : 1.0),
            'baselineExpectedAnnualLoss' => $baseline,
        ];
    }

    /**
     * Order particle indices by a scalar risk proxy so a fixed-size subsample covers the whole
     * range instead of an arbitrary slice of it (audit P1-6).
     *
     * The proxy combines only the fields the magnitude chain actually consumes: the attack rate,
     * material probability, scenario weights and the four offset vectors. Fields the runtime does
     * not price — the packaged reference severity and the primary share — are excluded, so editing
     * an unused particle value cannot change which draws the sensitivity quadrature selects
     * (audit D-11). Equal keys are broken by index so the order is deterministic.
     *
     * @param array<int,array<string,mixed>> $draws
     * @return array<int,int>
     */
    private static function stratifiedDrawOrder(array $draws): array
    {
        $count = count($draws);
        if ($count < 2) {
            return array_keys($draws);
        }
        $keys = [];
        foreach ($draws as $index => $draw) {
            $keys[$index] = self::drawRiskKey((array) $draw);
        }
        $order = array_keys($keys);
        usort($order, static function (int $left, int $right) use ($keys): int {
            return ($keys[$left] <=> $keys[$right]) ?: ($left <=> $right);
        });

        return $order;
    }

    /**
     * @param array<string,mixed> $draw
     */
    private static function drawRiskKey(array $draw): float
    {
        $total = (float) ($draw['attackRate'] ?? 0.0)
            + (float) ($draw['materialProbability'] ?? 0.0);
        foreach (
            [
                'scenarioWeights',
                'scenarioFrequencyLogOffsets',
                'scenarioSeverityLogOffsets',
                'scenarioMaterialityLogitOffsets',
                'scenarioSecondaryLogitOffsets',
            ] as $field
        ) {
            foreach ((array) ($draw[$field] ?? []) as $inner) {
                if (is_numeric($inner)) {
                    $total += (float) $inner;
                }
            }
        }

        return $total;
    }

    /**
     * Expected annual loss under the same posterior particles, scenario shares and component
     * clamps the simulator uses, so the sensitivity baseline reconciles with the Monte Carlo mean.
     *
     * The posterior draws arrive after the evidence update. Re-reading the raw package here made
     * the sensitivity blind to the evidence (measured: counts 0 and 1000 gave an identical
     * baseline of 415839.9535971966).
     *
     * Exact weighted expectation over the post-evidence particles, so the sensitivity baseline and
     * every alternative share one integration path (M-4).
     *
     * @param array<int,array<string,mixed>> $draws posterior particles, pre-resample
     * @param array<int,float> $weights posterior weights over the same particles
     * @param array{count?:int|null,seed?:int,iterations?:int} $evidence observation and stream used
     *        by the assessment, so a reference-class alternative is reconditioned on the same data
     */
    private static function posteriorExpectedLoss(
        QkModel $model,
        QkInferenceRepository $inference,
        array $profile,
        array $answers,
        array $draws = [],
        array $weights = [],
        ?string $classOverride = null,
        array $evidence = [],
        ?string $assessedClass = null,
        ?int &$integrated = null,
        ?array &$integrationCache = null,
        bool $integrationCacheWrite = false,
        ?string $onlyScenario = null,
        ?string $particleSetKey = null
    ): float {
        if ($classOverride !== null) {
            // A reference class carries its own particles, so its alternatives are rebuilt from that
            // class's package and reconditioned on the observation the assessment used (audit D-13).
            // There is no process-scoped cache: a warm worker must not be able to differ from a cold
            // one (M-4).
            $classCount = $inference->drawCount($classOverride);
            if ($classCount === 0) {
                return 0.0;
            }
            // Same-class identity (M-4): when the alternative class is the class the assessment
            // selected, the alternative must be the assessed particles and weights themselves.
            // `$assessedClass` comes from the *unmodified* profile at the call site. Deriving it here
            // from `$profile` compared the override with a profile that already carried the override,
            // so every QP9 alternative looked like the assessed class and silently reused the
            // assessed particles instead of its own (M-4).
            if ($assessedClass !== null && $classOverride === $assessedClass && $draws !== []) {
                return self::weightedExpectedLoss(
                    $model,
                    $inference,
                    $profile,
                    $answers,
                    $draws,
                    $weights,
                    $integrated,
                    $integrationCache,
                    $integrationCacheWrite,
                    $onlyScenario,
                    $particleSetKey
                );
            }
            // No process-scoped cache. The previous `static` maps outlived the repository and keyed on
            // a count/seed/iterations triple that two different answer sets could share, so a warm
            // worker returned a different number from a cold one (measured +68291.04502636718).
            $classDraws = [];
            for ($index = 0; $index < $classCount; $index++) {
                $classDraws[$index] = $inference->draw($classOverride, $index);
            }
            $classWeights = array_fill(0, $classCount, 1.0 / $classCount);
            $evidenceCount = $evidence === [] ? null : ($evidence['count'] ?? null);
            if ($evidenceCount !== null) {
                $rateValues = [];
                foreach ($classDraws as $classDraw) {
                    $classDraw = (array) $classDraw;
                    $factors = self::scenarioRateFactors($model, $inference, $profile, $answers, $classDraw);
                    $observable = 0.0;
                    foreach ($model->scenarioOrder() as $scenarioCode) {
                        $parameters = self::scenarioParameters(
                            $model,
                            $inference,
                            $profile,
                            (array) ($answers[$scenarioCode] ?? []),
                            (string) $scenarioCode,
                            $classDraw,
                            $factors
                        );
                        $observable += (float) $parameters['materialRate'];
                    }
                    $rateValues[] = $observable;
                }
                $updated = QkBayesianUpdater::update(
                    $classDraws,
                    (int) $evidenceCount,
                    max(1, (int) ($evidence['iterations'] ?? $classCount)),
                    new QkDistributions(max(1, (int) ($evidence['seed'] ?? 1))),
                    $rateValues,
                    (float) ($evidence['observationWindowYears'] ?? 1.0),
                    self::evidenceReliabilityWeight($model, $evidence),
                    (string) ($evidence['incidentCountBasis'] ?? 'confirmed-material-loss'),
                    (string) ($evidence['detectionMaturity'] ?? 'unknown')
                );
                // Keep the *original* class particles and pair them with the exact posterior weights
                // the updater returned. `$updated['draws']` is the systematic resample: it carries
                // `outputCount` entries while the weights are indexed over the original particles, so
                // pairing the resample with those weights mixes two different indexes (M-3/M-4).
                $returned = array_values((array) ($updated['metadata']['weights'] ?? []));
                if (count($returned) === count($classDraws)) {
                    $classWeights = array_map('floatval', $returned);
                }
            }
            $draws = $classDraws;
            $weights = $classWeights;
        } elseif ($draws === []) {
            $class = $inference->referenceClass((string) ($profile['QP9'] ?? 'UNKNOWN'));
            $drawCount = $inference->drawCount($class);
            for ($index = 0; $index < $drawCount; $index++) {
                $draws[] = $inference->draw($class, $index);
            }
        }
        $drawCount = count($draws);
        if ($drawCount === 0) {
            return 0.0;
        }

        return self::weightedExpectedLoss($model, $inference, $profile, $answers, $draws, $weights, $integrated, $integrationCache, $integrationCacheWrite, $onlyScenario, $particleSetKey);
    }

    /**
     * Exact weighted expectation over a particle set: `Σ_i w_i · m(θ_i)`.
     *
     * This is the single integration path used by the sensitivity baseline and by every alternative
     * (M-4). It replaces the 48-point risk-ordered subsample, which approximated the particle set and
     * therefore could not reproduce the baseline for a same-answer alternative.
     *
     * @param array<int,array<string,mixed>> $draws
     * @param array<int,float> $weights
     */
    private static function weightedExpectedLoss(
        QkModel $model,
        QkInferenceRepository $inference,
        array $profile,
        array $answers,
        array $draws,
        array $weights,
        ?int &$integrated = null,
        ?array &$integrationCache = null,
        bool $integrationCacheWrite = false,
        ?string $onlyScenario = null,
        ?string $particleSetKey = null
    ): float {
        $count = count($draws);
        if ($count === 0) {
            $integrated = 0;

            return 0.0;
        }
        $normalised = self::normaliseWeights($weights, $count);

        // Exact integration is the default: every supplied particle is evaluated with its own
        // posterior weight, so a same-answer alternative reproduces the baseline and no silently
        // chosen quadrature node can move a reported figure (M-4). A subsample is used only when the
        // package explicitly enables one (`maxParticles > 1`); `0` means "no approximation".
        $limit = (int) ($model->parameters()['sensitivity']['maxParticles'] ?? 0);
        if ($limit >= 2 && $count > $limit) {
            $order = self::stratifiedDrawOrder($draws);
            $selected = [];
            $selectedWeights = [];
            for ($index = 0; $index < $limit; $index++) {
                $position = (int) floor((($index + 0.5) / $limit) * $count);
                $source = (int) ($order[$position] ?? $position);
                $selected[] = $draws[$source];
                $selectedWeights[] = $normalised[$source] ?? 0.0;
            }
            $draws = $selected;
            $normalised = $selectedWeights;
        }
        $integrated = count($draws);

        $total = 0.0;
        $weightTotal = 0.0;
        foreach ($draws as $index => $draw) {
            $weight = $normalised[$index] ?? 0.0;
            if ($weight <= 0.0) {
                continue;
            }
            $weightTotal += $weight;
            $total += $weight * self::conditionalExpectedLoss($model, $inference, $profile, $answers, (array) $draw, $integrationCache, $integrationCacheWrite, $onlyScenario, $particleSetKey, is_int($index) ? $index : null);
        }
        if ($weightTotal <= 0.0) {
            return 0.0;
        }
        $expected = $total / $weightTotal;

        return is_finite($expected) ? $expected : 0.0;
    }

    /**
     * Exact weighted-particle means by scenario for the fixed assessment inputs.
     *
     * These are deterministic conditional expectations integrated over the posterior particle set;
     * no event-count or severity sampling noise enters them. They are emitted alongside the sampled
     * means so the headline simulation can remain reconcilable with the joint annual-loss paths used
     * by Decision Lab while users can see the seed-independent mean explicitly.
     *
     * @param array<string,string> $profile
     * @param array<string,array<string,string>> $answers
     * @param array<int,array<string,mixed>> $particles
     * @param array<int,float> $weights
     * @return array<string,array{expectedAnnualLoss:float,primaryExpectedAnnualLoss:float,secondaryExpectedAnnualLoss:float,materialRateMean:float,secondaryEventIntensityMean:float}>
     */
    private static function exactScenarioMeans(
        QkModel $model,
        QkInferenceRepository $inference,
        array $profile,
        array $answers,
        array $particles,
        array $weights
    ): array {
        $parameters = $model->parameters();
        $clamp = (array) ($parameters['sampling']['clamps']['lossMagnitude'] ?? []);
        $clampMin = (float) ($clamp['min'] ?? 1000.0);
        $clampMax = (float) ($clamp['max'] ?? 500000000.0);
        $normalised = self::normaliseWeights($weights, count($particles));
        $totals = [];
        foreach ($model->scenarioOrder() as $scenarioCode) {
            $totals[(string) $scenarioCode] = [
                'expectedAnnualLoss' => 0.0,
                'primaryExpectedAnnualLoss' => 0.0,
                'secondaryExpectedAnnualLoss' => 0.0,
                'materialRateMean' => 0.0,
                'secondaryEventIntensityMean' => 0.0,
            ];
        }
        $weightTotal = 0.0;

        foreach (array_values($particles) as $index => $draw) {
            $weight = (float) ($normalised[$index] ?? 0.0);
            if ($weight <= 0.0) {
                continue;
            }
            $weightTotal += $weight;
            $draw = (array) $draw;
            $rateFactors = self::scenarioRateFactors($model, $inference, $profile, $answers, $draw);
            foreach ($model->scenarioOrder() as $scenarioCode) {
                $scenario = self::scenarioParameters(
                    $model,
                    $inference,
                    $profile,
                    (array) ($answers[$scenarioCode] ?? []),
                    (string) $scenarioCode,
                    $draw,
                    $rateFactors
                );
                $primaryMean = QkDistributions::clampedLognormalMean(
                    (float) $scenario['severityMu'],
                    (float) $scenario['severitySigma'],
                    $clampMin,
                    $clampMax
                );
                $secondaryMean = QkDistributions::clampedLognormalMean(
                    (float) $scenario['secondaryLossMu'],
                    (float) $scenario['secondaryLossSigma'],
                    $clampMin,
                    $clampMax
                );
                $materialRate = (float) $scenario['materialRate'];
                $secondaryProbability = (float) $scenario['secondaryLossProbability'];
                $primaryAnnual = $materialRate * $primaryMean;
                $secondaryAnnual = $materialRate * $secondaryProbability * $secondaryMean;
                $totals[(string) $scenarioCode]['expectedAnnualLoss'] += $weight * ($primaryAnnual + $secondaryAnnual);
                $totals[(string) $scenarioCode]['primaryExpectedAnnualLoss'] += $weight * $primaryAnnual;
                $totals[(string) $scenarioCode]['secondaryExpectedAnnualLoss'] += $weight * $secondaryAnnual;
                $totals[(string) $scenarioCode]['materialRateMean'] += $weight * $materialRate;
                $totals[(string) $scenarioCode]['secondaryEventIntensityMean'] += $weight * $materialRate * $secondaryProbability;
            }
        }

        if ($weightTotal > 0.0 && abs($weightTotal - 1.0) > 0.000001) {
            foreach ($totals as $code => $values) {
                foreach ($values as $key => $value) {
                    $totals[$code][$key] = $value / $weightTotal;
                }
            }
        }

        return $totals;
    }

    /**
     * Portfolio total of the exact scenario summaries.
     *
     * @param array<string,array<string,float>> $exactMeans
     */
    private static function exactPortfolioTotal(array $exactMeans): float
    {
        $total = 0.0;
        foreach ($exactMeans as $summary) {
            $total += (float) ($summary['expectedAnnualLoss'] ?? 0.0);
        }

        return $total;
    }

    /**
     * Request-local pure memoisation for an exact clamped-lognormal moment.
     *
     * The key contains every numeric argument at full double precision. This is not a quadrature or
     * process-scoped model cache: it only avoids recomputing the same deterministic function during
     * the 115 one-at-a-time sensitivity evaluations in one request.
     *
     * @param array<string,float>|null $cache
     */
    private static function memoisedClampedMean(
        float $mu,
        float $sigma,
        float $minimum,
        float $maximum,
        ?array &$cache = null,
        bool $write = false
    ): float {
        if ($cache === null) {
            return QkDistributions::clampedLognormalMean($mu, $sigma, $minimum, $maximum);
        }
        // Exact binary IEEE-754 representation: compact, collision-free for the numeric inputs and
        // independent of locale or floating-point print precision.
        $key = pack('EEEE', $mu, $sigma, $minimum, $maximum);
        if (array_key_exists($key, $cache)) {
            return (float) $cache[$key];
        }
        $value = QkDistributions::clampedLognormalMean($mu, $sigma, $minimum, $maximum);
        // Only the baseline evaluation populates the request-local cache. Variant-only values are
        // computed exactly but not retained: they are used once, while retaining them exhausted the
        // PHP memory limit before the sensitivity sweep finished.
        if ($write) {
            $cache[$key] = $value;
        }

        return $value;
    }

    /**
     * Conditional expectation of one year's annual loss for one parameter particle.
     *
     * `E(L | θ) = Σ_s λ_s · (E[clip(X_p) | θ] + q_s · E[clip(X_s) | θ])`, with the same component
     * clamps the simulator applies, so a deterministic expectation and the simulation describe one
     * model.
     *
     * @param array<string,mixed> $draw
     */
    private static function conditionalExpectedLoss(
        QkModel $model,
        QkInferenceRepository $inference,
        array $profile,
        array $answers,
        array $draw,
        ?array &$integrationCache = null,
        bool $integrationCacheWrite = false,
        ?string $onlyScenario = null,
        ?string $particleSetKey = null,
        ?int $drawIndex = null
    ): float {
        $parameters = $model->parameters();
        $clamp = (array) ($parameters['sampling']['clamps']['lossMagnitude'] ?? []);
        $clampMin = (float) ($clamp['min'] ?? 1000.0);
        $clampMax = (float) ($clamp['max'] ?? 500000000.0);
        $rateFactors = self::memoisedScenarioRateFactors(
            $model,
            $inference,
            $profile,
            $answers,
            $draw,
            $integrationCache,
            $integrationCacheWrite,
            $particleSetKey,
            $drawIndex
        );

        $total = 0.0;
        foreach ($model->scenarioOrder() as $scenarioCode) {
            if ($onlyScenario !== null && (string) $scenarioCode !== $onlyScenario) {
                continue;
            }
            $scenario = self::scenarioParameters(
                $model,
                $inference,
                $profile,
                (array) ($answers[$scenarioCode] ?? []),
                (string) $scenarioCode,
                $draw,
                $rateFactors,
                $integrationCache
            );
            $meanSeverity = self::memoisedClampedMean(
                (float) $scenario['severityMu'],
                (float) $scenario['severitySigma'],
                $clampMin,
                $clampMax,
                $integrationCache,
                $integrationCacheWrite
            );
            $meanSecondary = self::memoisedClampedMean(
                (float) $scenario['secondaryLossMu'],
                (float) $scenario['secondaryLossSigma'],
                $clampMin,
                $clampMax,
                $integrationCache,
                $integrationCacheWrite
            );
            $total += (float) $scenario['materialRate']
                * ($meanSeverity + (float) $scenario['secondaryLossProbability'] * $meanSecondary);
        }

        return is_finite($total) ? $total : 0.0;
    }

    /**
     * Normalises a weight vector to sum to one, falling back to equal weights when none was supplied
     * or when the supplied vector does not describe the particle set.
     *
     * @param array<int,float> $weights
     * @return array<int,float>
     */
    private static function normaliseWeights(array $weights, int $count): array
    {
        $values = array_values($weights);
        if (count($values) !== $count) {
            return array_fill(0, $count, 1.0 / $count);
        }
        $total = 0.0;
        foreach ($values as $value) {
            if (!is_finite((float) $value) || (float) $value < 0.0) {
                return array_fill(0, $count, 1.0 / $count);
            }
            $total += (float) $value;
        }
        if ($total <= 0.0 || !is_finite($total)) {
            return array_fill(0, $count, 1.0 / $count);
        }
        $normalised = [];
        foreach ($values as $value) {
            $normalised[] = (float) $value / $total;
        }

        return $normalised;
    }

    /**
     * Conditional predictive variance of one year at fixed parameters.
     *
     * The per-event loss is `Y = X_p + B·X_s` with `B ~ Bernoulli(q)` independent of the positive
     * severities, so
     *
     *   E[Y]   = E[X_p] + q·E[X_s]
     *   E[Y²]  = E[X_p²] + 2·q·E[X_p]·E[X_s] + q·E[X_s²]
     *
     * and, for a compound Poisson count of rate λ with independent events,
     * `Var(L | θ) = λ·E[Y²]`. The cross term `2·q·E[X_p]·E[X_s]` is what makes `E[Y²]` the second
     * moment of the sum of two non-negative components; omitting it understates the per-year
     * variance whenever both components are active (M-2/M-8).
     *
     * @param array<string,mixed> $draw
     */
    private static function conditionalAleatoryVariance(
        QkModel $model,
        QkInferenceRepository $inference,
        array $profile,
        array $answers,
        array $draw,
        float $clampMin,
        float $clampMax
    ): float {
        $rateFactors = self::scenarioRateFactors($model, $inference, $profile, $answers, $draw);

        $total = 0.0;
        foreach ($model->scenarioOrder() as $scenarioCode) {
            $scenario = self::scenarioParameters(
                $model,
                $inference,
                $profile,
                (array) ($answers[$scenarioCode] ?? []),
                (string) $scenarioCode,
                $draw,
                $rateFactors
            );
            $primaryMean = QkDistributions::clampedLognormalMean(
                (float) $scenario['severityMu'],
                (float) $scenario['severitySigma'],
                $clampMin,
                $clampMax
            );
            $secondaryMean = QkDistributions::clampedLognormalMean(
                (float) $scenario['secondaryLossMu'],
                (float) $scenario['secondaryLossSigma'],
                $clampMin,
                $clampMax
            );
            $secondPrimary = QkDistributions::clampedLognormalSecondMoment(
                (float) $scenario['severityMu'],
                (float) $scenario['severitySigma'],
                $clampMin,
                $clampMax
            );
            $secondSecondary = QkDistributions::clampedLognormalSecondMoment(
                (float) $scenario['secondaryLossMu'],
                (float) $scenario['secondaryLossSigma'],
                $clampMin,
                $clampMax
            );
            $secondaryProbability = (float) $scenario['secondaryLossProbability'];
            $eventSecondMoment = $secondPrimary
                + (2.0 * $secondaryProbability * $primaryMean * $secondaryMean)
                + ($secondaryProbability * $secondSecondary);
            $total += (float) $scenario['materialRate'] * $eventSecondMoment;
        }

        return is_finite($total) ? $total : 0.0;
    }

    /**
     * Decomposes uncertainty into epistemic and predictive parts (audit P1-5, P1-9).
     *
     * The simulation cycles a finite particle set, so the same parameter draw can appear many
     * times. Averaging over drawn iterations would overstate the information in the package, so
     * each selected particle is hashed, every distinct value is weighted by how often the run used
     * it, and the conditional expected annual loss `m(theta)` is evaluated on the distinct set only.
     *
     * @param array<string,string> $profile
     * @param array<string,array<string,string>> $answers
     * @param array<int,array<string,mixed>> $draws
     * @return array{report:array<string,mixed>,distinctParticles:int}
     */
    private static function uncertainty(
        QkModel $model,
        QkInferenceRepository $inference,
        array $profile,
        array $answers,
        array $draws,
        array $weights,
        int $iterations,
        float $predictiveMean,
        float $simulationStandardError
    ): array {
        $clamp = (array) ($model->parameters()['sampling']['clamps']['lossMagnitude'] ?? []);
        $clampMin = (float) ($clamp['min'] ?? 1000.0);
        $clampMax = (float) ($clamp['max'] ?? 500000000.0);

        $distinct = [];
        $keys = [];
        foreach ($draws as $draw) {
            $key = hash('sha256', qk_canonical_json((array) $draw));
            $keys[] = $key;
            if (!isset($distinct[$key])) {
                $distinct[$key] = (array) $draw;
            }
        }

        // Exact posterior weight per distinct particle, taken from the updater's weights rather than
        // from how often the resample happened to duplicate an ancestor (M-3).
        $posterior = self::normaliseWeights($weights, count($draws));
        $byKey = [];
        foreach ($keys as $index => $key) {
            $byKey[$key] = ($byKey[$key] ?? 0.0) + ($posterior[$index] ?? 0.0);
        }

        $values = [];
        foreach ($distinct as $key => $draw) {
            $values[] = [
                'value' => self::conditionalExpectedLoss($model, $inference, $profile, $answers, $draw),
                'aleatory' => self::conditionalAleatoryVariance(
                    $model,
                    $inference,
                    $profile,
                    $answers,
                    $draw,
                    $clampMin,
                    $clampMax
                ),
                'weight' => (float) ($byKey[$key] ?? 0.0),
            ];
        }

        $totalWeight = 0.0;
        $weightedSum = 0.0;
        $aleatoryTotal = 0.0;
        $secondMomentTotal = 0.0;
        foreach ($values as $entry) {
            $totalWeight += $entry['weight'];
            $weightedSum += $entry['weight'] * $entry['value'];
            $aleatoryTotal += $entry['weight'] * $entry['aleatory'];
            // Law of total second moment: E[L²] = Eθ[Var(L | θ) + E(L | θ)²]. Kept as raw moment so
            // the total variance can be derived independently of the decomposition.
            $secondMomentTotal += $entry['weight'] * ($entry['aleatory'] + ($entry['value'] * $entry['value']));
        }
        $conditionalMean = $totalWeight > 0.0 ? $weightedSum / $totalWeight : 0.0;

        // Law of total variance (M-2):
        //   Var(L) = Eθ[Var(L | θ)] + Varθ[E(L | θ)]
        $variance = 0.0;
        foreach ($values as $entry) {
            $delta = $entry['value'] - $conditionalMean;
            $variance += $entry['weight'] * $delta * $delta;
        }
        $epistemicVariance = $totalWeight > 0.0 ? $variance / $totalWeight : 0.0;
        $aleatoryPerYear = $totalWeight > 0.0 ? $aleatoryTotal / $totalWeight : 0.0;
        $decomposed = $aleatoryPerYear + $epistemicVariance;

        // Independent total: E[L²] − E[L]². This is a different arithmetic route to the same
        // quantity, so comparing it with the decomposition is a real reconciliation. The previous
        // check defined the total as the decomposition's own sum and then verified that the total
        // equalled itself, which could never fail.
        $rawSecondMoment = $totalWeight > 0.0 ? $secondMomentTotal / $totalWeight : 0.0;
        $totalPerYear = max(0.0, $rawSecondMoment - ($conditionalMean * $conditionalMean));
        $epistemicSd = sqrt(max(0.0, $epistemicVariance));

        $tolerance = (float) (
            $model->parameters()['posteriorInference']['varianceDecomposition']['tolerance']
            ?? $model->parameters()['varianceDecomposition']['tolerance']
            ?? 1.0e-6
        );
        $denominator = max(abs($totalPerYear), abs($decomposed), 1.0e-12);
        $identityError = abs($decomposed - $totalPerYear) / $denominator;
        if (!is_finite($identityError) || $identityError > max($tolerance, 0.0)) {
            throw new RuntimeException('The predictive variance decomposition did not reconcile.');
        }

        usort($values, static fn (array $left, array $right): int => $left['value'] <=> $right['value']);
        $quantile = static function (float $probability) use ($values, $totalWeight): float {
            if ($values === [] || $totalWeight <= 0.0) {
                return 0.0;
            }
            $target = $probability * $totalWeight;
            $cumulative = 0.0;
            foreach ($values as $entry) {
                $cumulative += $entry['weight'];
                if ($cumulative >= $target) {
                    return (float) $entry['value'];
                }
            }

            return (float) $values[count($values) - 1]['value'];
        };

        return [
            'distinctParticles' => count($distinct),
            'report' => [
                'conditionalMeanAnnualLoss' => $conditionalMean,
                'epistemicStandardDeviation' => $epistemicSd,
                'epistemicP10' => $quantile(0.10),
                'epistemicP90' => $quantile(0.90),
                'predictiveMeanAnnualLoss' => $predictiveMean,
                'simulationStandardError' => $simulationStandardError,
                // Law-of-total-variance split (M-2). Aleatory variance is the year-to-year variance at
                // fixed parameters; epistemic variance is the spread of the conditional mean across
                // particles. Their sum is the per-year predictive variance.
                'aleatoryVariancePerYear' => $aleatoryPerYear,
                'epistemicVariance' => $epistemicVariance,
                'totalVariancePerYear' => $totalPerYear,
                'varianceIdentityError' => $identityError,
                'varianceMethod' => 'law-of-total-variance-weighted-particles',
                'weightsBasis' => $weights === [] ? 'occurrence-count' : 'posterior-likelihood-weights',
                'distinctParticles' => count($distinct),
                'iterationsSimulated' => $iterations,
                'particlesEvaluated' => count($draws),
                'method' => 'weighted-distinct-particles-plus-posterior-predictive',
                'note' => 'Epistemic spread describes parameter uncertainty in the package; the predictive percentiles describe event randomness; simulationStandardError describes Monte Carlo error only. None of them is a confidence interval.',
            ],
        ];
    }

    /** @return array<string,mixed> */
    private static function emptySensitivity(): array
    {
        return [
            'factors' => [],
            'factorCount' => 0,
            'baselineExpectedAnnualLoss' => 0.0,
            'baselineMethod' => 'posterior-predictive-expected-value',
            'mode' => 'not-computed',
            'referenceClassAlternatives' => 'not-computed',
            'method' => 'Posterior sensitivity is reported in the audit and calibration report.',
            'note' => 'One-at-a-time questionnaire sensitivity is not used to claim causal effects.',
            'truncated' => false,
        ];
    }

    /**
     * @param array<string,mixed> $scenario
     * @return array<int,array<string,mixed>>
     */
    private static function drivers(float $expected, array $scenario, float $expectedSecondary): array
    {
        return [
            [
                'code' => 'threatEventFrequency',
                'label' => 'Expected scenario event rate',
                'value' => (float) $scenario['expectedAttackRate'],
                'unit' => 'events/year',
                'detail' => 'Posterior mean annual scenario event rate after questionnaire evidence.',
            ],
            [
                'code' => 'susceptibility',
                'label' => 'Material-loss probability',
                'value' => (float) $scenario['expectedMaterialProbability'],
                'unit' => 'probability',
                'detail' => 'Probability that an identified event carries a material financial cost.',
            ],
            [
                'code' => 'lossEventFrequency',
                'label' => 'Expected material loss events per year',
                'value' => (float) ($scenario['materialRateMean'] ?? 0.0),
                'unit' => 'events/year',
                'detail' => 'Posterior mean Poisson rate used to draw each simulated year.',
            ],
            [
                'code' => 'primaryLossMagnitude',
                'label' => 'Expected primary loss per event',
                'value' => (float) ($scenario['materialRateMean'] ?? 0.0) > 0.0
                    ? (float) ($scenario['primaryMean'] ?? 0.0) / (float) $scenario['materialRateMean']
                    : 0.0,
                'unit' => 'currency',
                'detail' => 'Allocated direct-loss share of the simulated material event magnitude.',
            ],
            [
                'code' => 'secondaryLossProbability',
                'label' => 'Secondary-loss event probability (SLEF)',
                'value' => (float) ($scenario['expectedSecondaryLossFrequency'] ?? 0.0),
                'unit' => 'probability',
                'detail' => 'Share of material events that trigger a consequential loss, from the scenario prior and the sensitive-information answer.',
            ],
            [
                'code' => 'secondaryLossMagnitude',
                'label' => 'Expected secondary loss per event',
                'value' => (float) ($scenario['materialRateMean'] ?? 0.0) > 0.0
                    ? $expectedSecondary / (float) $scenario['materialRateMean']
                    : 0.0,
                'unit' => 'currency',
                'detail' => 'SLEF × SLM: the consequential magnitude is its own lognormal, not a fixed share of the primary loss.',
            ],
            [
                'code' => 'secondaryLossShare',
                'label' => 'Share of expected annual loss from secondary loss',
                'value' => $expected > 0.0 ? $expectedSecondary / $expected : 0.0,
                'unit' => 'probability',
                'detail' => 'Modelled secondary share of annual total loss.',
            ],
        ];
    }

    /**
     * @param array<string,mixed> $question
     * @return array<string,mixed>
     */
    private static function answerEntry(QkModel $model, array $question, string $optionCode): array
    {
        $optionSet = (string) ($question['optionSet'] ?? '');

        return [
            'questionCode' => (string) ($question['code'] ?? ''),
            'questionText' => (string) ($question['text'] ?? ''),
            'optionCode' => $optionCode,
            'label' => $model->optionLabel($optionSet, $optionCode),
            'unknown' => $model->isUnknownOption($optionSet, $optionCode),
        ];
    }

    /**
     * @param array<string,mixed> $scenario
     * @return array<string,array<string,mixed>>
     */
    private static function posteriorInputSummaries(QkInferenceRepository $inference, array $scenario): array
    {
        $evidenceIds = array_map(
            static fn (array $source): string => (string) ($source['id'] ?? ''),
            (array) ($inference->metadata()['evidenceSources'] ?? [])
        );

        return [
            'threatEventFrequency' => self::posteriorInput(
                'scenarioEventRate',
                (array) $scenario['rateValues'],
                $evidenceIds
            ),
            'susceptibility' => self::posteriorInput(
                'materialLossProbability',
                (array) $scenario['materialProbabilityValues'],
                $evidenceIds
            ),
            'lossMagnitudeAnchor' => self::posteriorInput(
                'positiveEventSeverity',
                (array) $scenario['eventSeverityValues'],
                $evidenceIds
            ),
            'secondaryLossMagnitude' => self::posteriorInput(
                'secondaryLossSeverity',
                (array) ($scenario['secondarySeverityValues'] ?? []),
                $evidenceIds
            ),
        ];
    }

    /**
     * @param array<int,float> $values
     * @param array<int,string> $evidenceIds
     * @return array<string,mixed>
     */
    private static function posteriorInput(string $parameter, array $values, array $evidenceIds): array
    {
        $values = array_values(array_map('floatval', $values));
        $sorted = QkPercentile::sorted($values);

        return [
            'kind' => 'posterior',
            'parameter' => $parameter,
            'min' => $sorted === [] ? 0.0 : $sorted[0],
            'mode' => QkPercentile::percentile($sorted, 0.5),
            'max' => $sorted === [] ? 0.0 : $sorted[count($sorted) - 1],
            'components' => [],
            'mean' => QkPercentile::mean($values),
            'standardDeviation' => QkPercentile::standardDeviation($values),
            'q025' => QkPercentile::percentile($sorted, 0.025),
            'q500' => QkPercentile::percentile($sorted, 0.5),
            'q975' => QkPercentile::percentile($sorted, 0.975),
            'draws' => count($values),
            'evidenceIds' => array_values(array_filter($evidenceIds)),
        ];
    }
}
