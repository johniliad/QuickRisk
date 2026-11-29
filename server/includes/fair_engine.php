<?php

declare(strict_types=1);

/**
 * QuickRisk — simplified risk engine inspired by FAIR.
 *
 * Conceptual chain implemented per Monte Carlo iteration:
 *
 *   TEF (threat event frequency)  x  Susceptibility  =  LEF (loss event frequency)
 *   Primary Loss  +  Secondary Loss (Bernoulli draw)  =  Loss Magnitude
 *   Annualised Exposure Estimate  =  LEF  x  Loss Magnitude
 *
 * Both frequency and susceptibility are sampled per iteration, so uncertainty in
 * event frequency and in event success is preserved. The engine is independent of
 * HTML generation and of the HTTP layer, holds everything in memory and never
 * writes assessment data anywhere.
 */
final class FairEngine
{
    /**
     * Builds every distribution used by one scenario.
     *
     * This is the single place where the model's inputs are assembled, so the Monte Carlo
     * path, the analytic expectation and the sensitivity analysis cannot diverge.
     *
     * Each returned range is either:
     *   ['kind' => 'triangular', 'min' => .., 'mode' => .., 'max' => .., 'components' => []]
     * or, for an Unknown answer:
     *   ['kind' => 'mixture', 'min' => .., 'mode' => .., 'max' => .., 'components' => [
     *        ['optionCode' => .., 'weight' => .., 'min' => .., 'mode' => .., 'max' => ..], ...
     *   ]]
     * where 'mode' of a mixture is the weighted average of the component modes, a
     * representative central value rather than a true mode.
     *
     * @param array<string,string> $profileAnswers
     * @return array<string,mixed>
     */
    private static function buildScenarioInputs(
        QkModel $model,
        string $code,
        array $profileAnswers,
        string $likelihoodOption,
        string $impactOption
    ): array {
        $parameters = $model->parameters();
        $unknown = $model->unknownCode();
        $scaling = (array) $parameters['scenarioScaling']['scenarios'][$code];
        $clamps = (array) $parameters['sampling']['clamps'];
        $modifiers = (array) $parameters['modifiers'];
        // Widening may not inflate a central estimate beyond the documented bound.
        $cap = (float) ($parameters['sampling']['wideningMeanShiftCap'] ?? 1.0);

        $frequencyUnknown = $likelihoodOption === $unknown;
        $impactUnknown = $impactOption === $unknown;

        // 1. Threat event frequency. The likelihood answer is interpreted as threat event
        //    frequency (attempts or contact), so control effectiveness is applied once, as
        //    susceptibility, and never inside this answer.
        $frequencyModifiers = QkModifiers::apply(
            $modifiers,
            $profileAnswers,
            $code,
            QkModifiers::TARGET_FREQUENCY,
            $unknown
        );
        $tefRange = $frequencyUnknown
            ? self::buildUnknownMixture(
                (array) $parameters['frequency'],
                (float) $scaling['frequencyScale'],
                $frequencyModifiers['multiplier'],
                $frequencyModifiers['widen'],
                $clamps['threatEventFrequency']
,
                $cap
            )
            : self::triangularInput(
                self::applyRange(
                    self::scaleRange(
                        (array) $parameters['frequency']['bands'][$likelihoodOption],
                        (float) $scaling['frequencyScale']
                    ),
                    $frequencyModifiers['multiplier'],
                    $frequencyModifiers['widen'],
                    $clamps['threatEventFrequency']
,
                    $cap
                )
            );

        // 2. Susceptibility: the single place where control effectiveness enters the model.
        $susceptibilityModifiers = QkModifiers::apply(
            $modifiers,
            $profileAnswers,
            $code,
            QkModifiers::TARGET_SUSCEPTIBILITY,
            $unknown
        );
        $susceptibilityRange = self::triangularInput(
            self::applyRange(
                (array) $scaling['susceptibility'],
                $susceptibilityModifiers['multiplier'],
                $susceptibilityModifiers['widen'],
                $clamps['susceptibility']
,
                    $cap
            )
        );

        // 3. Loss-magnitude anchor (daily disruption cost) and its modifiers.
        $anchorQuestionCode = (string) ($parameters['disruptionCostAnchor']['questionCode'] ?? 'QP8');
        $anchorAnswer = $profileAnswers[$anchorQuestionCode] ?? $unknown;
        $anchorFromFallback = !isset($parameters['disruptionCostAnchor']['bands'][$anchorAnswer]);
        $anchorModifiers = [];
        if ($anchorFromFallback) {
            $fallbackModifiers = QkModifiers::apply(
                $modifiers,
                $profileAnswers,
                $code,
                QkModifiers::TARGET_ANCHOR_FALLBACK,
                $unknown
            );
            $anchorRange = self::triangularInput(
                self::applyRange(
                    (array) $parameters['disruptionCostAnchor']['fallback'],
                    $fallbackModifiers['multiplier'],
                    $fallbackModifiers['widen'],
                    $clamps['lossMagnitude']
,
                    $cap
                )
            );
            $anchorModifiers = array_merge($anchorModifiers, $fallbackModifiers['applied']);
        } else {
            $anchorRange = self::triangularInput((array) $parameters['disruptionCostAnchor']['bands'][$anchorAnswer]);
        }

        $lossMagnitudeModifiers = QkModifiers::apply(
            $modifiers,
            $profileAnswers,
            $code,
            QkModifiers::TARGET_PRIMARY_LOSS,
            $unknown
        );
        // CAL-2.6: the anchor before the primary-loss modifiers. Secondary loss is a separate FAIR
        // factor (SLEF x SLM) and must not inherit QP2/QP6, which describe primary consequence only.
        // Keeping the pristine anchor also stops a primary-only answer from moving the modelled
        // consequential loss (measured before this change: QP2 LOW -> EXTREME moved the secondary
        // lognormal mu from 12.038 to 13.019).
        $baseAnchorRange = $anchorRange;
        $anchorRange = self::triangularInput(
            self::applyRange(
                $anchorRange,
                $lossMagnitudeModifiers['multiplier'],
                $lossMagnitudeModifiers['widen'],
                $clamps['lossMagnitude']
,
                    $cap
            )
        );
        $anchorModifiers = array_merge($anchorModifiers, $lossMagnitudeModifiers['applied']);

        // 4. Impact multiplier. An Unknown answer is an equal-weight mixture over the
        //    available impact answers, so it widens without assuming an adverse extreme.
        $impactRange = $impactUnknown
            ? self::buildUnknownMixture(
                (array) $parameters['impactMultiplier'],
                (float) $scaling['impactScale'],
                1.0,
                1.0,
                $clamps['impactMultiplier']
,
                $cap
            )
            : self::triangularInput(
                self::applyRange(
                    self::scaleRange(
                        (array) $parameters['impactMultiplier']['bands'][$impactOption],
                        (float) $scaling['impactScale']
                    ),
                    1.0,
                    1.0,
                    $clamps['impactMultiplier']
,
                    $cap
                )
            );

        // 5. Secondary-loss probability, widened by unknown scenario/control answers.
        $secondaryWiden = 1.0;
        if ($impactUnknown) {
            $secondaryWiden *= (float) ($parameters['secondaryLoss']['probabilityWideningWhenImpactUnknown'] ?? 1.0);
        }
        if (($profileAnswers['QP7'] ?? $unknown) === $unknown) {
            $secondaryWiden *= (float) ($parameters['secondaryLoss']['probabilityWideningWhenControlMaturityUnknown'] ?? 1.0);
        }
        $secondaryProbabilityModifiers = QkModifiers::apply(
            $modifiers,
            $profileAnswers,
            $code,
            QkModifiers::TARGET_SECONDARY_PROBABILITY,
            $unknown
        );
        $secondaryProbabilityRange = self::triangularInput(
            self::applyRange(
                (array) $scaling['secondaryLossProbability'],
                $secondaryProbabilityModifiers['multiplier'],
                $secondaryProbabilityModifiers['widen'] * $secondaryWiden,
                $clamps['secondaryLossProbability']
,
                    $cap
            )
        );

        $secondaryMultiplierRange = self::triangularInput(
            self::applyRange(
                (array) $scaling['secondaryLossMultiplier'],
                1.0,
                1.0,
                $clamps['impactMultiplier']
,
                    $cap
            )
        );

        // CAL-3.4 concrete decomposition: impact is a disruption-duration answer, so the
        // anchor x duration product is only the downtime component. Response/recovery cost is
        // elicited separately in QP10; secondary consequence cost is elicited separately in QP11.
        // Unknown cost answers use the documented organisation-size heuristic fallbacks.
        $responseCostRange = self::triangularInput(
            self::applyRange(
                self::incidentCostRange($parameters, $profileAnswers, 'responseRecoveryCost'),
                $lossMagnitudeModifiers['multiplier'],
                $lossMagnitudeModifiers['widen'],
                $clamps['lossMagnitude'],
                $cap
            )
        );
        $secondaryConsequenceRange = self::triangularInput(
            self::incidentCostRange($parameters, $profileAnswers, 'secondaryConsequenceCost')
        );
        $downtimeRange = QkModifiers::multiplyRanges($anchorRange, $impactRange, $clamps['lossMagnitude']);
        $primaryLossRange = self::triangularInput(
            self::applyRange(
                [
                    'min' => (float) $downtimeRange['min'] + (float) $responseCostRange['min'],
                    'mode' => (float) $downtimeRange['mode'] + (float) $responseCostRange['mode'],
                    'max' => (float) $downtimeRange['max'] + (float) $responseCostRange['max'],
                ],
                1.0,
                1.0,
                $clamps['lossMagnitude'],
                $cap
            )
        );
        $secondaryLossRange = self::triangularInput(
            QkModifiers::multiplyRanges($secondaryConsequenceRange, $secondaryMultiplierRange, $clamps['lossMagnitude'])
        );
        $downtimeLognormal = self::buildLognormalProduct($anchorRange, $impactRange, 0.0);
        $responseLognormal = QkDistributions::triangularToLognormalParameters(
            (float) $responseCostRange['min'],
            (float) $responseCostRange['mode'],
            (float) $responseCostRange['max']
        );
        $primarySum = QkDistributions::sumIndependentLognormals(
            (float) $downtimeLognormal['mu'],
            (float) $downtimeLognormal['sigma'],
            (float) $responseLognormal['mu'],
            (float) $responseLognormal['sigma']
        );
        $primaryFloor = (float) ($parameters['sampling']['lossMagnitudeSigmaFloor'] ?? 0.0);
        $primaryBounded = QkDistributions::applySigmaFloor(
            (float) $primarySum['mu'],
            min(3.0, (float) $primarySum['sigma']),
            $primaryFloor
        );
        $secondaryLognormal = self::buildLognormalProduct(
            $secondaryConsequenceRange,
            $secondaryMultiplierRange,
            (float) ($parameters['sampling']['lossMagnitudeSigmaFloor'] ?? 0.0)
        );

        return [
            'ranges' => [
                'threatEventFrequency' => $tefRange,
                'susceptibility' => $susceptibilityRange,
                'lossMagnitudeAnchor' => $anchorRange,
                'impactMultiplier' => $impactRange,
                'primaryLossMagnitude' => $primaryLossRange,
                'secondaryLossProbability' => $secondaryProbabilityRange,
                'secondaryLossMagnitude' => $secondaryLossRange,
                'secondaryLossMultiplier' => $secondaryMultiplierRange,
                // Lognormal moment-matched to the exact product moments of the triangular ranges
                // above (CAL-2.3: the previous mode-matched product biased the mean low by
                // mode/mean of the second factor), with the documented severity sigma floor.
                'primaryLossMagnitudeLognormal' => ['mu' => $primaryBounded['mu'], 'sigma' => $primaryBounded['sigma']],
                'secondaryLossMagnitudeLognormal' => $secondaryLognormal,
                'responseRecoveryCost' => $responseCostRange,
                'secondaryConsequenceCost' => $secondaryConsequenceRange,
                // The anchor before primary-loss modifiers, exposed so the analytic expectation and
                // the Decision Lab magnitude factor use the same basis as the sampler (CAL-2.6).
                'baseAnchor' => $baseAnchorRange,
                // The declared severity sigma floor, so the analytic expectation rebuilds exactly the
                // lognormal the sampler draws instead of reading a stale precomputed product.
                'sigmaFloor' => (float) ($parameters['sampling']['lossMagnitudeSigmaFloor'] ?? 0.0),
                // Per-iteration relative uncertainty for distribution-valued modifiers. The base
                // ranges above already carry the mode multiplier; these chains add only the
                // sampled deviation around that mode so the central estimate is preserved.
                'modifierRelative' => [
                    'frequency' => self::relativeChain($frequencyModifiers['applied']),
                    'susceptibility' => self::relativeChain($susceptibilityModifiers['applied']),
                    // $anchorModifiers already contains $lossMagnitudeModifiers['applied'] (merged
                    // above). Merging them a second time here sampled every QP2/QP6 modifier twice
                    // and squared its effect, so the chain is built from the merged list only.
                    'primaryLoss' => self::relativeChain($anchorModifiers),
                    'secondaryProbability' => self::relativeChain($secondaryProbabilityModifiers['applied']),
                    // The secondary magnitude used to reuse the primary loss factor, which applied
                    // QP2/QP6 to consequential loss as well. It now has its own (empty) chain.
                    'secondaryMagnitude' => self::relativeChain([]),
                ],
                // Relative-modifier sampling may not push susceptibility out of its documented
                // clamp, so the clamp travels with the sampled inputs.
                'susceptibilityClamp' => [
                    'min' => (float) ($clamps['susceptibility']['min'] ?? 0.005),
                    'max' => (float) ($clamps['susceptibility']['max'] ?? 0.99),
                ],
            ],
            'appliedModifiers' => array_merge(
                $frequencyModifiers['applied'],
                $susceptibilityModifiers['applied'],
                $anchorModifiers,
                $secondaryProbabilityModifiers['applied']
            ),
            'anchorFromFallback' => $anchorFromFallback,
            'frequencyUnknown' => $frequencyUnknown,
            'impactUnknown' => $impactUnknown,
        ];
    }

    private static function applyRange(
        array $range,
        float $multiplier,
        float $widen,
        array $clamp,
        float $meanShiftCap
    ): array {
        return QkModifiers::applyRange($range, $multiplier, $widen, $clamp, $meanShiftCap);
    }

    /**
     * Wraps a (min, mode, max) range as a triangular input.
     *
     * @param array<string,mixed> $range
     * @return array<string,mixed>
     */
    private static function triangularInput(array $range): array
    {
        [$min, $mode, $max] = QkDistributions::normaliseRange(
            (float) $range['min'],
            (float) $range['mode'],
            (float) $range['max']
        );

        return ['kind' => 'triangular', 'min' => $min, 'mode' => $mode, 'max' => $max, 'components' => []];
    }

    /**
     * Builds the equal-weight mixture used for an Unknown answer.
     *
     * The mixture keeps the central estimate inside the range of the answers the user could
     * have chosen, so an Unknown answer widens the distribution without being treated as
     * either a favourable answer or an adverse extreme.
     *
     * @param array<string,mixed> $group Frequency or impact parameter group
     * @param array{min:float,max:float} $clamp
     * @return array<string,mixed>
     */
    private static function buildUnknownMixture(
        array $group,
        float $scale,
        float $multiplier,
        float $widen,
        array $clamp,
        float $meanShiftCap
    ): array {
        $policy = (array) ($group['unknownPolicy'] ?? []);
        $weights = (array) ($policy['weights'] ?? []);
        $bands = (array) ($group['bands'] ?? []);

        $components = [];
        $minimum = INF;
        $maximum = -INF;
        $modeTotal = 0.0;
        $weightTotal = 0.0;

        foreach ($weights as $optionCode => $weight) {
            if (!isset($bands[$optionCode])) {
                continue;
            }
            $componentWeight = (float) $weight;
            if ($componentWeight <= 0.0) {
                continue;
            }

            $adjusted = self::applyRange(
                self::scaleRange((array) $bands[$optionCode], $scale),
                $multiplier,
                $widen,
                $clamp
,
                $meanShiftCap
            );

            $components[] = [
                'optionCode' => (string) $optionCode,
                'weight' => $componentWeight,
                'min' => $adjusted['min'],
                'mode' => $adjusted['mode'],
                'max' => $adjusted['max'],
            ];

            $minimum = min($minimum, $adjusted['min']);
            $maximum = max($maximum, $adjusted['max']);
            $modeTotal += $componentWeight * $adjusted['mode'];
            $weightTotal += $componentWeight;
        }

        if ($components === []) {
            // A model without usable mixture weights is rejected by the model loader, so this
            // can only be reached by a corrupt model; fall back to a degenerate range.
            return self::triangularInput(['min' => 0.0, 'mode' => 0.0, 'max' => 0.0]);
        }

        return [
            'kind' => 'mixture',
            'min' => $minimum,
            'mode' => $weightTotal > 0.0 ? $modeTotal / $weightTotal : $minimum,
            'max' => $maximum,
            'components' => $components,
        ];
    }

    /**
     * Samples one complete Monte Carlo iteration for a scenario.
     *
     * This is the single place where one simulated year is produced. Both the assessment
     * path (`calculateScenario`) and the Decision Lab path (`lossVectors`) call it, so the
     * treatment analysis can never drift from the model it is analysing.
     *
     * The draw order is fixed: TEF, susceptibility, anchor, impact multiplier, secondary
     * probability, Bernoulli, and — only when the secondary event occurs — the secondary
     * multiplier.
     *
     * @param array<string,mixed> $ranges
     * @param array{min:float,max:float} $lossClamp
     * @return array<string,float|bool>
     */
    private static function simulateIteration(QkDistributions $rng, array $ranges, array $lossClamp): array
    {
        // Sample per-iteration calibration uncertainty for distribution-valued modifiers.
        $modifierRelative = (array) ($ranges['modifierRelative'] ?? []);
        $susceptibilityClamp = (array) ($ranges['susceptibilityClamp'] ?? ['min' => 0.005, 'max' => 0.99]);
        $frequencyFactor = self::sampleRelativeChain($rng, (array) ($modifierRelative['frequency'] ?? []));
        $susceptibilityFactor = self::sampleRelativeChain($rng, (array) ($modifierRelative['susceptibility'] ?? []));
        $primaryLossFactor = self::sampleRelativeChain($rng, (array) ($modifierRelative['primaryLoss'] ?? []));
        $secondaryMagnitudeFactor = self::sampleRelativeChain($rng, (array) ($modifierRelative['secondaryMagnitude'] ?? []));
        $secondaryProbabilityFactor = self::sampleRelativeChain($rng, (array) ($modifierRelative['secondaryProbability'] ?? []));

        $tef = max(0.0, self::sampleInput($rng, $ranges['threatEventFrequency']) * $frequencyFactor);
        // Control effectiveness is a probability: a distribution-valued modifier may not push it
        // above one or below its documented floor.
        $susceptibility = QkDistributions::clamp(
            self::sampleInput($rng, $ranges['susceptibility']) * $susceptibilityFactor,
            (float) $susceptibilityClamp['min'],
            (float) $susceptibilityClamp['max']
        );
        $lossEventFrequency = $tef * $susceptibility;

        $anchor = self::sampleInput($rng, $ranges['lossMagnitudeAnchor']);
        $impactMultiplier = self::sampleInput($rng, $ranges['impactMultiplier']);
        // The documented loss-magnitude clamp applies to each sampled primary and secondary
        // component. Loss magnitudes are sampled from moment-matched lognormal distributions
        // (heavy right tails) when available, falling back to the triangular product otherwise.
        if (isset($ranges['primaryLossMagnitudeLognormal'])) {
            $primaryLoss = self::clampLossComponent(
                $rng->sampleLognormal(
                    (float) $ranges['primaryLossMagnitudeLognormal']['mu'],
                    (float) $ranges['primaryLossMagnitudeLognormal']['sigma']
                ),
                $lossClamp
            );
        } else {
            $primaryLoss = self::clampLossComponent($anchor * $impactMultiplier, $lossClamp);
        }
        $primaryLoss = self::clampLossComponent($primaryLoss * $primaryLossFactor, $lossClamp);

        $secondaryLoss = 0.0;
        $secondaryProbability = self::sampleInput($rng, $ranges['secondaryLossProbability']) * $secondaryProbabilityFactor;
        $secondaryProbability = max(0.0, min(1.0, $secondaryProbability));
        if ($rng->sampleBernoulli($secondaryProbability)) {
            if (isset($ranges['secondaryLossMagnitudeLognormal'])) {
                $secondaryLoss = self::clampLossComponent(
                    $rng->sampleLognormal(
                        (float) $ranges['secondaryLossMagnitudeLognormal']['mu'],
                        (float) $ranges['secondaryLossMagnitudeLognormal']['sigma']
                    ),
                    $lossClamp
                );
            } else {
                $secondaryLoss = self::clampLossComponent(
                    $anchor * self::sampleInput($rng, $ranges['secondaryLossMultiplier']),
                    $lossClamp
                );
            }
            $secondaryLoss = self::clampLossComponent($secondaryLoss * $secondaryMagnitudeFactor, $lossClamp);
        }

        $lossMagnitude = $primaryLoss + $secondaryLoss;

        return [
            'threatEventFrequency' => $tef,
            'susceptibility' => $susceptibility,
            'lossEventFrequency' => $lossEventFrequency,
            'lossMagnitudeAnchor' => $anchor,
            'impactMultiplier' => $impactMultiplier,
            'primaryLoss' => $primaryLoss,
            'secondaryLoss' => $secondaryLoss,
            'lossMagnitude' => $lossMagnitude,
            'annualLoss' => $lossEventFrequency * $lossMagnitude,
            'secondaryOccurred' => $secondaryLoss > 0.0,
        ];
    }

    /**
     * Applies the documented component-level loss-magnitude clamp.
     *
     * @param array{min:float,max:float} $clamp
     */
    private static function clampLossComponent(float $value, array $clamp): float
    {
        return QkDistributions::clamp($value, (float) $clamp['min'], (float) $clamp['max']);
    }

    /**
     * Moment-matches the product of two independent triangular ranges to a
     * lognormal (mu, sigma), so loss magnitudes can be sampled with heavy tails.
     *
     * CAL-2.3: the product is matched on its exact mean and variance
     * (E[AB] = E[A]E[B]; Var(AB) = Var(A)Var(B) + Var(A)E[B]² + Var(B)E[A]²), so the central
     * estimate is no longer biased low by mode/mean of the second factor. The documented
     * severity sigma floor is applied so the modelled tail cannot be narrower than the model
     * declares.
     *
     * @param array<string,mixed> $left
     * @param array<string,mixed> $right
     * @return array{mu:float,sigma:float}
     */
    /**
     * Direct incident-cost answer range, or its documented QP1-size fallback when unknown.
     *
     * @param array<string,mixed> $parameters
     * @param array<string,string> $profileAnswers
     * @return array{min:float,mode:float,max:float}
     */
    private static function incidentCostRange(array $parameters, array $profileAnswers, string $component): array
    {
        $definition = (array) ($parameters['incidentCostComponents'][$component] ?? []);
        $questionCode = (string) ($definition['questionCode'] ?? '');
        $answer = (string) ($profileAnswers[$questionCode] ?? 'UNKNOWN');
        $bands = (array) ($definition['bands'] ?? []);
        $band = $bands[$answer] ?? null;
        if (!is_array($band)) {
            $size = (string) ($profileAnswers['QP1'] ?? 'UNKNOWN');
            $fallbacks = (array) ($definition['fallbackByOrganisationSize'] ?? []);
            $band = (array) ($fallbacks[$size] ?? $fallbacks['UNKNOWN'] ?? ['min' => 1000.0, 'mode' => 50000.0, 'max' => 500000.0]);
        }
        $minimum = max(1.0, (float) ($band['min'] ?? 1000.0));
        $mode = max($minimum, (float) ($band['mode'] ?? $minimum));
        $maximum = max($mode, (float) ($band['max'] ?? $mode));

        return ['min' => $minimum, 'mode' => $mode, 'max' => $maximum];
    }

    private static function buildLognormalProduct(array $left, array $right, float $sigmaFloor = 0.0): array
    {
        $product = QkDistributions::triangularProductToLognormalParameters(
            (float) $left['min'],
            (float) $left['mode'],
            (float) $left['max'],
            (float) $right['min'],
            (float) $right['mode'],
            (float) $right['max']
        );
        $mu = $product['mu'];
        $sigma = $product['sigma'];
        if (!is_finite($mu)) {
            $mu = 0.0;
        }
        if (!is_finite($sigma) || $sigma <= 0.0) {
            $sigma = 0.01;
        }
        $floor = is_finite($sigmaFloor) && $sigmaFloor > 0.0 ? $sigmaFloor : 0.0;
        // Mean-preserving: raising sigma would otherwise lift the lognormal mean.
        $bounded = QkDistributions::applySigmaFloor($mu, min(3.0, $sigma), $floor);

        return ['mu' => $bounded['mu'], 'sigma' => $bounded['sigma']];
    }

    /**
     * Collects the normalised relative distributions from a chain of applied modifiers.
     *
     * @param array<int,array<string,mixed>> $applied
     * @return array<int,array{min:float,mode:float,max:float}>
     */
    private static function relativeChain(array $applied): array
    {
        $chain = [];
        foreach ($applied as $entry) {
            if (isset($entry['relativeDistribution']) && is_array($entry['relativeDistribution'])) {
                $chain[] = $entry['relativeDistribution'];
            }
        }

        return $chain;
    }

    /**
     * Samples the product of a chain of relative modifier distributions.
     *
     * @param array<int,array{min:float,mode:float,max:float}> $chain
     */
    private static function sampleRelativeChain(QkDistributions $rng, array $chain): float
    {
        $product = 1.0;
        foreach ($chain as $distribution) {
            $product *= $rng->sampleTriangular(
                (float) $distribution['min'],
                (float) $distribution['mode'],
                (float) $distribution['max']
            );
        }

        return is_finite($product) && $product > 0.0 ? $product : 1.0;
    }

    /**
     * Builds the scenario inputs for one scenario.
     *
     * Exposed so that the Decision Lab treatment adapter reads exactly the inputs the model
     * samples, instead of recreating them.
     *
     * @param array<string,string> $profileAnswers
     * @return array<string,mixed>
     */
    public static function scenarioInputs(
        QkModel $model,
        string $scenarioCode,
        array $profileAnswers,
        string $likelihoodOption,
        string $impactOption
    ): array {
        return self::buildScenarioInputs($model, $scenarioCode, $profileAnswers, $likelihoodOption, $impactOption);
    }

    /**
     * Analytic mean of one built input (triangular or equal-weight mixture).
     *
     * @param array<string,mixed> $input
     */
    public static function inputExpectation(array $input): float
    {
        return self::inputMean($input);
    }

    /**
     * Clamps a requested iteration count to the model's documented limits.
     */
    public static function resolveIterations(QkModel $model, int $iterations): int
    {
        $minimum = (int) ($model->parameters()['engineLimits']['minimumIterations'] ?? 1000);
        $maximum = min(
            $model->maximumIterations(),
            (int) ($model->parameters()['engineLimits']['maximumIterations'] ?? 50000)
        );

        return max($minimum, min($maximum, $iterations));
    }

    /**
     * Per-iteration annual-loss vectors for every scenario, without summary statistics.
     *
     * Decision Lab uses these vectors to evaluate treatments and portfolios as exact linear
     * transformations of the same simulated years (common random numbers by construction):
     * a frequency/magnitude driver effect scales the annual loss of every iteration by the
     * same factor, so no second simulation and no second engine is needed.
     *
     * The vectors are held in server memory for one request and are never persisted or sent
     * to the browser.
     *
     * @param array<string,mixed> $payload profileAnswers + scenarioAnswers
     * @return array<string,mixed>
     */
    public static function lossVectors(QkModel $model, array $payload, int $seed, int $iterations): array
    {
        $iterations = self::resolveIterations($model, $iterations);
        $profileAnswers = (array) ($payload['profileAnswers'] ?? []);
        $scenarioAnswers = (array) ($payload['scenarioAnswers'] ?? []);
        $parameters = $model->parameters();
        $clamps = (array) ($parameters['sampling']['clamps'] ?? []);

        $scenarios = [];
        $index = 0;
        foreach ($model->scenarioOrder() as $code) {
            $index++;
            $scenario = $model->scenario($code);
            $answers = (array) ($scenarioAnswers[$code] ?? []);
            $scenarioSeed = ($seed + ($index * 104729)) % 2147483647;

            $inputs = self::buildScenarioInputs(
                $model,
                $code,
                $profileAnswers,
                (string) ($answers[(string) $scenario['likelihoodQuestion']['code']] ?? $model->unknownCode()),
                (string) ($answers[(string) $scenario['impactQuestion']['code']] ?? $model->unknownCode())
            );
            $ranges = $inputs['ranges'];
            $lossClamp = [
                'min' => (float) ($clamps['lossMagnitude']['min'] ?? 1000.0),
                'max' => (float) ($clamps['lossMagnitude']['max'] ?? 500000000.0),
            ];

            $rng = new QkDistributions($scenarioSeed);
            $losses = [];
            for ($iteration = 0; $iteration < $iterations; $iteration++) {
                $losses[] = (float) self::simulateIteration($rng, $ranges, $lossClamp)['annualLoss'];
            }

            $scenarios[] = [
                'code' => $code,
                'name' => (string) $scenario['name'],
                'shortLabel' => (string) $scenario['shortLabel'],
                'losses' => $losses,
                'inputExpectations' => [
                    'threatEventFrequency' => self::inputMean($ranges['threatEventFrequency']),
                    'susceptibility' => self::inputMean($ranges['susceptibility']),
                    'lossMagnitudeAnchor' => self::inputMean($ranges['lossMagnitudeAnchor']),
                    'lossMagnitude' => self::expectedLossMagnitude(
                        $ranges,
                        [
                            'min' => (float) ($clamps['lossMagnitude']['min'] ?? 1000.0),
                            'max' => (float) ($clamps['lossMagnitude']['max'] ?? 500000000.0),
                        ]
                    ),
                ],
                'clamps' => [
                    'susceptibility' => (array) ($clamps['susceptibility'] ?? ['min' => 0.0, 'max' => 1.0]),
                    'lossMagnitude' => (array) ($clamps['lossMagnitude'] ?? ['min' => 0.0, 'max' => 1.0e12]),
                ],
                'ranges' => $ranges,
            ];
        }

        return [
            'scenarios' => $scenarios,
            'meta' => [
                'seed' => $seed,
                'iterations' => $iterations,
                'scenarioOrder' => $model->scenarioOrder(),
                'thresholds' => $model->lossThresholds(),
            ],
        ];
    }

    /**
     * Samples one input, handling both triangular and mixture inputs.
     *
     * @param array<string,mixed> $input
     */
    private static function sampleInput(QkDistributions $rng, array $input): float
    {
        if (($input['kind'] ?? 'triangular') !== 'mixture') {
            return $rng->sampleTriangular(
                (float) $input['min'],
                (float) $input['mode'],
                (float) $input['max']
            );
        }

        $components = array_values((array) ($input['components'] ?? []));
        if ($components === []) {
            return (float) $input['mode'];
        }

        $draw = $rng->uniform();
        $cumulative = 0.0;
        foreach ($components as $component) {
            $cumulative += (float) $component['weight'];
            if ($draw < $cumulative) {
                return $rng->sampleTriangular(
                    (float) $component['min'],
                    (float) $component['mode'],
                    (float) $component['max']
                );
            }
        }

        $last = $components[count($components) - 1];

        return $rng->sampleTriangular(
            (float) $last['min'],
            (float) $last['mode'],
            (float) $last['max']
        );
    }

    /**
     * Analytic mean of a triangular or mixture input.
     *
     * @param array<string,mixed> $input
     */
    private static function inputMean(array $input): float
    {
        if (($input['kind'] ?? 'triangular') !== 'mixture') {
            return QkDistributions::triangularMean(
                (float) $input['min'],
                (float) $input['mode'],
                (float) $input['max']
            );
        }

        $total = 0.0;
        $weightTotal = 0.0;
        foreach ((array) ($input['components'] ?? []) as $component) {
            $weight = (float) $component['weight'];
            $total += $weight * QkDistributions::triangularMean(
                (float) $component['min'],
                (float) $component['mode'],
                (float) $component['max']
            );
            $weightTotal += $weight;
        }

        return $weightTotal > 0.0 ? $total / $weightTotal : 0.0;
    }

    /**
     * Calculates one scenario by Monte Carlo simulation.
     *
     * Inputs are built by buildScenarioInputs(); this method samples them, calculates the
     * annualised exposure approximation for each trial and summarises the result.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function calculateScenario(
        QkModel $model,
        array $input,
        int $seed,
        int $iterations
    ): array {
        $parameters = $model->parameters();
        $code = (string) $input['scenarioCode'];
        $scenario = $model->scenario($code);
        $unknown = $model->unknownCode();
        $profileAnswers = (array) $input['profileAnswers'];

        $likelihoodOption = (string) $input['likelihoodOption'];
        $impactOption = (string) $input['impactOption'];
        $frequencyUnknown = $likelihoodOption === $unknown;
        $impactUnknown = $impactOption === $unknown;

        // Inputs are built once, in a single place, so that the Monte Carlo path and the
        // analytic sensitivity path can never diverge.
        $inputs = self::buildScenarioInputs($model, $code, $profileAnswers, $likelihoodOption, $impactOption);
        $ranges = $inputs['ranges'];
        $appliedModifiers = $inputs['appliedModifiers'];
        $anchorFromFallback = $inputs['anchorFromFallback'];
        $tefRange = $ranges['threatEventFrequency'];
        $susceptibilityRange = $ranges['susceptibility'];
        $anchorRange = $ranges['lossMagnitudeAnchor'];
        $impactRange = $ranges['impactMultiplier'];
        $secondaryProbabilityRange = $ranges['secondaryLossProbability'];
        $secondaryMultiplierRange = $ranges['secondaryLossMultiplier'];
        $clamps = (array) ($parameters['sampling']['clamps'] ?? []);
        $lossClamp = [
            'min' => (float) ($clamps['lossMagnitude']['min'] ?? 1000.0),
            'max' => (float) ($clamps['lossMagnitude']['max'] ?? 500000000.0),
        ];

        // 6. Monte Carlo simulation, entirely in server memory.
        $rng = new QkDistributions($seed);
        $annualLoss = [];
        $tefValues = [];
        $susceptibilityValues = [];
        $lefValues = [];
        $primaryLossValues = [];
        $secondaryLossValues = [];
        $lossMagnitudeValues = [];
        $secondaryOccurrences = 0;

        for ($iteration = 0; $iteration < $iterations; $iteration++) {
            $draw = self::simulateIteration($rng, $ranges, $lossClamp);
            $tef = (float) $draw['threatEventFrequency'];
            $susceptibility = (float) $draw['susceptibility'];

            $tefValues[] = $tef;
            $susceptibilityValues[] = $susceptibility;
            $lefValues[] = (float) $draw['lossEventFrequency'];
            $primaryLossValues[] = (float) $draw['primaryLoss'];
            $secondaryLossValues[] = (float) $draw['secondaryLoss'];
            $lossMagnitudeValues[] = (float) $draw['lossMagnitude'];
            $annualLoss[] = (float) $draw['annualLoss'];
            if ($draw['secondaryOccurred'] === true) {
                $secondaryOccurrences++;
            }
        }

        // 7. Summary statistics.
        $sorted = QkPercentile::sorted($annualLoss);
        $thresholds = $model->lossThresholds();
        $probabilities = [];
        $exceedanceCounts = [];
        foreach ($thresholds as $threshold) {
            $key = (string) (int) $threshold;
            $probability = QkPercentile::probabilityGreaterThan($sorted, $threshold);
            $probabilities[$key] = $probability;
            // Reported as an explicit count so that a zero can be read as "no trial exceeded
            // this threshold in this run" rather than as an impossibility.
            $exceedanceCounts[$key] = (int) round($probability * $iterations);
        }

        $expectedAnnualLoss = QkPercentile::mean($annualLoss);
        $coefficientOfVariation = QkPercentile::coefficientOfVariation($annualLoss);
        $expectedPrimaryLoss = QkPercentile::mean($primaryLossValues);
        $expectedSecondaryLoss = QkPercentile::mean($secondaryLossValues);
        $expectedLossMagnitude = QkPercentile::mean($lossMagnitudeValues);
        $secondaryLossShare = $expectedLossMagnitude > 0.0 ? $expectedSecondaryLoss / $expectedLossMagnitude : 0.0;

        $statistics = [
            'minimum' => $sorted === [] ? 0.0 : (float) $sorted[0],
            'p10' => QkPercentile::percentile($sorted, 0.10),
            'p25' => QkPercentile::percentile($sorted, 0.25),
            'p50' => QkPercentile::percentile($sorted, 0.50),
            'p75' => QkPercentile::percentile($sorted, 0.75),
            'p90' => QkPercentile::percentile($sorted, 0.90),
            'maximum' => $sorted === [] ? 0.0 : (float) $sorted[count($sorted) - 1],
            'expectedAnnualLoss' => $expectedAnnualLoss,
            'standardDeviation' => QkPercentile::standardDeviation($annualLoss),
            'coefficientOfVariation' => $coefficientOfVariation,
            'expectedThreatEventFrequency' => QkPercentile::mean($tefValues),
            'meanSusceptibility' => QkPercentile::mean($susceptibilityValues),
            'expectedLossEventFrequency' => QkPercentile::mean($lefValues),
            'expectedLossMagnitude' => $expectedLossMagnitude,
            'expectedPrimaryLossMagnitude' => $expectedPrimaryLoss,
            'expectedSecondaryLossMagnitude' => $expectedSecondaryLoss,
            'secondaryLossShare' => $secondaryLossShare,
            'secondaryLossOccurrenceRate' => $iterations > 0 ? $secondaryOccurrences / $iterations : 0.0,
            'iterations' => $iterations,
            'thresholdProbabilities' => $probabilities,
            'thresholdExceedanceCounts' => $exceedanceCounts,
        ];

        // 8. Loss distribution for charting. The final bin is an overflow bin.
        $histogramBins = (int) ($parameters['engineLimits']['histogramBins'] ?? 40);
        $histogramUpper = QkPercentile::percentile($sorted, (float) ($parameters['engineLimits']['histogramUpperPercentile'] ?? 0.99));
        $distribution = QkPercentile::histogram($annualLoss, $histogramUpper, $histogramBins);

        // 9. Confidence.
        $profileUnknownCount = 0;
        foreach ($profileAnswers as $answer) {
            if ($answer === $unknown) {
                $profileUnknownCount++;
            }
        }
        $confidence = QkConfidence::scenario(
            [
                'frequencyUnknown' => $frequencyUnknown,
                'impactUnknown' => $impactUnknown,
                'profileUnknownCount' => $profileUnknownCount,
                'disruptionCostUnknown' => $anchorFromFallback,
                'coefficientOfVariation' => $coefficientOfVariation,
                'releaseStatus' => (string) ($model->manifest()['releaseStatus'] ?? ''),
            ],
            $parameters
        );

        // 10. Presentation of the answers, drivers and plain-language interpretation.
        $answers = [
            self::answerEntry($model, (array) $scenario['likelihoodQuestion'], $likelihoodOption),
            self::answerEntry($model, (array) $scenario['impactQuestion'], $impactOption),
        ];

        $drivers = [
            [
                'code' => 'threatEventFrequency',
                'label' => 'Expected threat events per year',
                'value' => $statistics['expectedThreatEventFrequency'],
                'unit' => 'events/year',
                'detail' => 'How often threat activity is modelled to reach your environment.',
            ],
            [
                'code' => 'susceptibility',
                'label' => 'Susceptibility',
                'value' => $statistics['meanSusceptibility'],
                'unit' => 'probability',
                'detail' => 'Modelled probability that a threat event becomes a loss event.',
            ],
            [
                'code' => 'lossEventFrequency',
                'label' => 'Expected loss events per year',
                'value' => $statistics['expectedLossEventFrequency'],
                'unit' => 'events/year',
                'detail' => 'Threat event frequency multiplied by susceptibility.',
            ],
            [
                'code' => 'primaryLossMagnitude',
                'label' => 'Expected primary loss per event',
                'value' => $statistics['expectedPrimaryLossMagnitude'],
                'unit' => 'currency',
                'detail' => 'Direct response and recovery cost of one event.',
            ],
            [
                'code' => 'secondaryLossProbability',
                'label' => 'Secondary-loss occurrence rate',
                'value' => $statistics['secondaryLossOccurrenceRate'],
                'unit' => 'probability',
                'detail' => 'Share of simulated trials in which a consequential loss was drawn.',
            ],
            [
                'code' => 'secondaryLossMagnitude',
                'label' => 'Expected secondary loss per event',
                'value' => $statistics['expectedSecondaryLossMagnitude'],
                'unit' => 'currency',
                'detail' => 'Consequential loss when it materialises. Modelled as a generic financial loss, not a legal estimate.',
            ],
            [
                'code' => 'secondaryLossShare',
                'label' => 'Share of expected annual loss from secondary loss',
                'value' => $secondaryLossShare,
                'unit' => 'probability',
                'detail' => 'How much of the expected annual loss comes from consequential rather than direct cost.',
            ],
        ];

        $templates = (array) ($parameters['interpretation']['templates'] ?? []);
        $shortLabel = (string) ($scenario['shortLabel'] ?? $scenario['name'] ?? $code);
        $replace = static function (string $template, array $values): string {
            return str_replace(array_keys($values), array_values($values), $template);
        };

        $spreadStatement = $replace((string) ($templates['spread'] ?? ''), [
            '{scenario}' => $shortLabel,
            '{p10}' => QkFormatting::money($statistics['p10']),
            '{p90}' => QkFormatting::money($statistics['p90']),
        ]);

        $p10 = $statistics['p10'];
        $p90 = $statistics['p90'];
        $spreadRatio = $p10 > 0.0 ? ($p90 / $p10) : ($p90 > 0.0 ? INF : 1.0);
        if ($spreadRatio >= (float) ($parameters['interpretation']['spreadRatioWide'] ?? 20)) {
            $spreadStatement = trim($spreadStatement . ' ' . (string) ($templates['spreadWide'] ?? ''));
        }

        $thresholdStatement = '';
        $materialThreshold = null;
        foreach (array_reverse($thresholds) as $threshold) {
            if (($probabilities[(string) (int) $threshold] ?? 0.0) >= 0.10) {
                $materialThreshold = $threshold;
                break;
            }
        }
        if ($materialThreshold === null && $thresholds !== []) {
            $materialThreshold = $thresholds[0];
        }
        if ($materialThreshold !== null) {
            $materialProbability = $probabilities[(string) (int) $materialThreshold] ?? 0.0;
            $thresholdStatement = $materialProbability <= 0.0
                ? $replace((string) ($templates['zeroExceedance'] ?? ''), [
                    '{threshold}' => QkFormatting::money($materialThreshold),
                    '{iterations}' => number_format($iterations),
                ])
                : $replace((string) ($templates['threshold'] ?? ''), [
                    '{scenario}' => $shortLabel,
                    '{threshold}' => QkFormatting::money($materialThreshold),
                    '{probability}' => QkFormatting::percent($materialProbability),
                ]);
        }

        $annualisationStatement = (string) ($templates['annualisation'] ?? '');
        $unknownStatement = ($frequencyUnknown || $impactUnknown)
            ? (string) ($templates['unknownMixture'] ?? '')
            : '';

        return [
            'code' => $code,
            'order' => (int) ($scenario['order'] ?? 0),
            'name' => (string) ($scenario['name'] ?? $code),
            'shortLabel' => $shortLabel,
            'shortDescription' => (string) ($scenario['shortDescription'] ?? ''),
            'statement' => (string) ($scenario['statement'] ?? ''),
            'answers' => $answers,
            'inputs' => $ranges,
            'appliedModifiers' => $appliedModifiers,
            'lossAnchorSource' => $anchorFromFallback ? 'derived-from-profile' : 'reported-daily-disruption-cost',
            'statistics' => $statistics,
            'distribution' => $distribution,
            'confidence' => $confidence,
            'drivers' => $drivers,
            'interpretation' => [
                'summary' => 'The model estimates an indicative annual exposure of '
                    . QkFormatting::money($expectedAnnualLoss) . ' for ' . $shortLabel . '.',
                'rangeStatement' => $spreadStatement,
                'thresholdStatement' => $thresholdStatement,
                'annualisationStatement' => $annualisationStatement,
                'unknownStatement' => $unknownStatement,
                'doesNotMean' => (string) ($scenario['doesNotMean'] ?? ''),
                'investigationPromptNote' => (string) ($model->content()['limitations']['investigationPromptNote'] ?? ''),
            ],
            'investigationPrompts' => array_values((array) ($scenario['investigationPrompts'] ?? [])),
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
     * Calculates all scenarios and the portfolio summary.
     *
     * The portfolio figure is deliberately limited to the sum of scenario expected
     * annual losses. No joint percentile is produced because scenario dependencies
     * are not modelled in v1.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function calculateAssessment(
        QkModel $model,
        array $payload,
        int $seed,
        ?int $iterations = null
    ): array {
        $iterations = $iterations ?? $model->defaultIterations();
        $minimum = (int) ($model->parameters()['engineLimits']['minimumIterations'] ?? 1000);
        $maximum = min(
            $model->maximumIterations(),
            (int) ($model->parameters()['engineLimits']['maximumIterations'] ?? 50000)
        );
        $iterations = max($minimum, min($maximum, $iterations));

        $profileAnswers = (array) ($payload['profileAnswers'] ?? []);
        $scenarioAnswers = (array) ($payload['scenarioAnswers'] ?? []);

        $results = [];
        $confidenceScores = [];
        $index = 0;

        foreach ($model->scenarioOrder() as $code) {
            $index++;
            $scenario = $model->scenario($code);
            $answers = (array) ($scenarioAnswers[$code] ?? []);
            $scenarioSeed = ($seed + ($index * 104729)) % 2147483647;

            $result = self::calculateScenario(
                $model,
                [
                    'scenarioCode' => $code,
                    'likelihoodOption' => (string) ($answers[(string) $scenario['likelihoodQuestion']['code']] ?? $model->unknownCode()),
                    'impactOption' => (string) ($answers[(string) $scenario['impactQuestion']['code']] ?? $model->unknownCode()),
                    'profileAnswers' => $profileAnswers,
                ],
                $scenarioSeed,
                $iterations
            );

            $confidenceScores[] = [
                'score' => (int) $result['confidence']['score'],
                'level' => (string) $result['confidence']['level'],
            ];
            $results[] = $result;
        }

        // Relative driver indices, normalised across the scenarios for charting.
        $frequencyMax = 0.0;
        $magnitudeMax = 0.0;
        $secondaryMax = 0.0;
        foreach ($results as $result) {
            $frequencyMax = max($frequencyMax, (float) $result['statistics']['expectedLossEventFrequency']);
            $magnitudeMax = max($magnitudeMax, (float) $result['statistics']['expectedLossMagnitude']);
            $secondaryMax = max($secondaryMax, (float) $result['statistics']['secondaryLossShare']);
        }
        foreach ($results as $position => $result) {
            $results[$position]['driverIndex'] = [
                'frequency' => self::relativeIndex((float) $result['statistics']['expectedLossEventFrequency'], $frequencyMax),
                'magnitude' => self::relativeIndex((float) $result['statistics']['expectedLossMagnitude'], $magnitudeMax),
                'secondary' => self::relativeIndex((float) $result['statistics']['secondaryLossShare'], $secondaryMax),
            ];
        }

        return self::portfolioSummary(
            $model,
            $results,
            $confidenceScores,
            $iterations,
            $profileAnswers,
            $scenarioAnswers,
            $seed
        );
    }

    /**
     * Builds the portfolio summary, rankings and response metadata.
     *
     * @param array<int,array<string,mixed>> $results
     * @param array<int,array{score:int,level:string}> $confidenceScores
     * @return array<string,mixed>
     */
    /**
     * Analytic expected annualised exposure for one scenario under the exact model above.
     *
     * Because the sampled inputs are independent, the expectation factorises, and for a
     * mixture input the mean is the weighted average of the component means. This gives a
     * deterministic reference that the Monte Carlo mean can be checked against, and it is
     * the basis of the sensitivity analysis.
     *
     * @param array<string,string> $profileAnswers
     * @param array<string,string> $answers likelihood and impact option codes
     */
    public static function analyticExpectedAnnualLoss(
        QkModel $model,
        string $scenarioCode,
        array $profileAnswers,
        array $answers
    ): float {
        $scenario = $model->scenario($scenarioCode);
        $likelihoodCode = (string) $scenario['likelihoodQuestion']['code'];
        $impactCode = (string) $scenario['impactQuestion']['code'];
        // The HTTP validator returns answers keyed by the model's question codes (S1A/S1B).
        // Internal sensitivity variants use the semantic keys. Accept both here, with the
        // semantic key taking precedence for the factor currently being varied.
        $likelihood = (string) (
            $answers['likelihood']
            ?? $answers[$likelihoodCode]
            ?? $model->unknownCode()
        );
        $impact = (string) (
            $answers['impact']
            ?? $answers[$impactCode]
            ?? $model->unknownCode()
        );

        $ranges = self::buildScenarioInputs(
            $model,
            $scenarioCode,
            $profileAnswers,
            $likelihood,
            $impact
        )['ranges'];
        $parameters = $model->parameters();
        $clamps = (array) ($parameters['sampling']['clamps'] ?? []);
        $lossClamp = [
            'min' => (float) ($clamps['lossMagnitude']['min'] ?? 1000.0),
            'max' => (float) ($clamps['lossMagnitude']['max'] ?? 500000000.0),
        ];

        // CAL-2.6: the same relative modifier chains the simulator samples, so the analytic and
        // simulated expectations describe one model rather than two.
        $relative = (array) ($ranges['modifierRelative'] ?? []);
        $tef = self::inputMean($ranges['threatEventFrequency'])
            * self::relativeChainMean((array) ($relative['frequency'] ?? []));
        $susceptibility = self::inputMean($ranges['susceptibility'])
            * self::relativeChainMean((array) ($relative['susceptibility'] ?? []));
        $value = $tef * $susceptibility * self::expectedLossMagnitude($ranges, $lossClamp);

        return is_finite($value) ? $value : 0.0;
    }

    /**
     * Expected per-event loss magnitude under the component cap.
     *
     * @param array<string,mixed> $ranges
     * @param array{min:float,max:float} $clamp
     */
    public static function expectedLossMagnitude(array $ranges, array $clamp): float
    {
        $minimum = (float) ($clamp['min'] ?? 1000.0);
        $maximum = (float) ($clamp['max'] ?? 500000000.0);
        $relative = (array) ($ranges['modifierRelative'] ?? []);
        $anchor = (array) ($ranges['lossMagnitudeAnchor'] ?? ['min' => 0.0, 'mode' => 0.0, 'max' => 0.0]);
        $baseAnchor = (array) ($ranges['baseAnchor'] ?? $anchor);
        $impact = (array) ($ranges['impactMultiplier'] ?? ['min' => 1.0, 'mode' => 1.0, 'max' => 1.0]);
        $secondaryMultiplier = (array) ($ranges['secondaryLossMultiplier'] ?? ['min' => 1.0, 'mode' => 1.0, 'max' => 1.0]);
        $floor = (float) ($ranges['sigmaFloor'] ?? 0.0);

        // CAL-2.6/CAL-3.4: the analytic expectation rebuilds the same sigma-floored component
        // lognormals the sampler draws and multiplies by the mean of the relative modifier chain,
        // instead of integrating triangular products the simulation never samples. Rebuilding
        // (rather than reading a precomputed product) also means a treated anchor flows through.
        if (isset($ranges['responseRecoveryCost']) && is_array($ranges['responseRecoveryCost'])) {
            // Since CAL-3.4 primary loss is the sum of downtime and response/recovery cost.
            // Moment-match that sum exactly as the sampler does: the downtime product is built
            // without a floor, summed with the response-cost component, and the documented sigma
            // floor is applied to the sum mean-preservingly.
            $response = (array) $ranges['responseRecoveryCost'];
            $downtimeLognormal = self::buildLognormalProduct($anchor, $impact, 0.0);
            $responseLognormal = QkDistributions::triangularToLognormalParameters(
                (float) ($response['min'] ?? 1.0),
                (float) ($response['mode'] ?? 1.0),
                (float) ($response['max'] ?? 1.0)
            );
            $primarySum = QkDistributions::sumIndependentLognormals(
                (float) $downtimeLognormal['mu'],
                (float) $downtimeLognormal['sigma'],
                (float) $responseLognormal['mu'],
                (float) $responseLognormal['sigma']
            );
            $primaryBounded = QkDistributions::applySigmaFloor(
                (float) $primarySum['mu'],
                min(3.0, (float) $primarySum['sigma']),
                $floor
            );
            $primaryLognormal = ['mu' => $primaryBounded['mu'], 'sigma' => $primaryBounded['sigma']];
        } else {
            $primaryLognormal = self::buildLognormalProduct($anchor, $impact, $floor);
        }
        $secondaryBase = isset($ranges['secondaryConsequenceCost']) && is_array($ranges['secondaryConsequenceCost'])
            ? (array) $ranges['secondaryConsequenceCost']
            : $baseAnchor;
        $secondaryLognormal = self::buildLognormalProduct($secondaryBase, $secondaryMultiplier, $floor);

        $primary = QkDistributions::clampedLognormalMean(
            (float) $primaryLognormal['mu'],
            (float) $primaryLognormal['sigma'],
            $minimum,
            $maximum
        ) * self::relativeChainMean((array) ($relative['primaryLoss'] ?? []));

        $secondaryProbability = self::inputMean(
            (array) ($ranges['secondaryLossProbability'] ?? ['min' => 0.0, 'mode' => 0.0, 'max' => 0.0])
        );
        // The sampler draws a secondary event with probability SLEF and only then samples SLM, so the
        // expectation is q * E[clamp(SLM)]. Multiplying by q outside the clamp is what makes a zero
        // secondary probability mean no secondary loss; clamping the product charged the floor even
        // when q was zero (measured: a 1000 primary with q = 0 returned 2000), so a treatment that
        // removed consequential loss completely could not be represented (audit D-3).
        $secondaryExpected = QkDistributions::clamp(
            QkDistributions::clampedLognormalMean(
                (float) $secondaryLognormal['mu'],
                (float) $secondaryLognormal['sigma'],
                $minimum,
                $maximum
            ) * self::relativeChainMean((array) ($relative['secondaryMagnitude'] ?? [])),
            $minimum,
            $maximum
        );
        $secondary = $secondaryProbability > 0.0 ? $secondaryProbability * $secondaryExpected : 0.0;

        // The sampler clamps each component after the chain, so the analytic value clamps the
        // product. The residual approximation — E[clamp(X·C)] vs clamp(E[X]·E[C]) — is disclosed.
        $value = QkDistributions::clamp($primary, $minimum, $maximum) + $secondary;

        return is_finite($value) ? $value : 0.0;
    }

    /**
     * Mean of the product of the relative modifier distributions in a chain.
     *
     * @param array<int,array{min:float,mode:float,max:float}> $chain
     */
    private static function relativeChainMean(array $chain): float
    {
        $mean = 1.0;
        foreach ($chain as $distribution) {
            $mean *= QkDistributions::triangularMean(
                (float) $distribution['min'],
                (float) $distribution['mode'],
                (float) $distribution['max']
            );
        }

        return is_finite($mean) && $mean > 0.0 ? $mean : 1.0;
    }

    /**
     * Expectation of clamp(X * Y) for two independent model inputs.
     *
     * A deterministic 24 by 24 midpoint integration over the inputs' quantile functions keeps
     * the analytic sensitivity path aligned with the sampled component clamp. Sixteen-bit
     * precision is not required: this is a sensitivity and reconciliation value, while the
     * reported assessment statistics come from the Monte Carlo sample.
     *
     * @param array<string,mixed> $left
     * @param array<string,mixed> $right
     * @param array{min:float,max:float} $clamp
     */
    private static function expectedClampedProduct(
        array $left,
        array $right,
        array $clamp,
        float $relativeTolerance = 1.0e-4,
        int $maxPoints = 384
    ): float {
        $minimumProduct = self::inputMinimum($left) * self::inputMinimum($right);
        $maximumProduct = self::inputMaximum($left) * self::inputMaximum($right);
        if ($minimumProduct >= (float) $clamp['min'] && $maximumProduct <= (float) $clamp['max']) {
            return self::inputMean($left) * self::inputMean($right);
        }

        $tolerance = max(1.0e-9, $relativeTolerance);
        $maximumPoints = max(24, $maxPoints);
        $previous = null;
        for ($points = 24; $points <= $maximumPoints; $points *= 2) {
            $current = self::midpointClampedProduct($left, $right, $clamp, $points);
            if ($previous !== null) {
                $scale = max(1.0, abs($current));
                if (abs($current - $previous) <= $tolerance * $scale) {
                    return $current;
                }
            }
            $previous = $current;
            if ($points * 2 > $maximumPoints) {
                break;
            }
        }

        return $previous ?? 0.0;
    }

    /**
     * @param array<string,mixed> $left
     * @param array<string,mixed> $right
     * @param array{min:float,max:float} $clamp
     */
    private static function midpointClampedProduct(array $left, array $right, array $clamp, int $points): float
    {
        $points = max(2, $points);
        $total = 0.0;
        for ($leftIndex = 0; $leftIndex < $points; $leftIndex++) {
            $leftValue = self::inputQuantile($left, ($leftIndex + 0.5) / $points);
            for ($rightIndex = 0; $rightIndex < $points; $rightIndex++) {
                $rightValue = self::inputQuantile($right, ($rightIndex + 0.5) / $points);
                $total += self::clampLossComponent($leftValue * $rightValue, $clamp);
            }
        }

        return $total / ($points * $points);
    }

    /** @param array<string,mixed> $input */
    private static function inputMinimum(array $input): float
    {
        if (($input['kind'] ?? 'triangular') !== 'mixture') {
            return (float) $input['min'];
        }
        $minimum = INF;
        foreach ((array) ($input['components'] ?? []) as $component) {
            $minimum = min($minimum, (float) $component['min']);
        }

        return is_finite($minimum) ? $minimum : 0.0;
    }

    /** @param array<string,mixed> $input */
    private static function inputMaximum(array $input): float
    {
        if (($input['kind'] ?? 'triangular') !== 'mixture') {
            return (float) $input['max'];
        }
        $maximum = -INF;
        foreach ((array) ($input['components'] ?? []) as $component) {
            $maximum = max($maximum, (float) $component['max']);
        }

        return is_finite($maximum) ? $maximum : 0.0;
    }

    /**
     * Quantile function for a triangular or weighted-mixture input.
     *
     * @param array<string,mixed> $input
     */
    private static function inputQuantile(array $input, float $probability): float
    {
        $u = QkDistributions::clamp($probability, 1.0e-12, 1.0 - 1.0e-12);
        $components = array_values((array) ($input['components'] ?? []));
        if (($input['kind'] ?? 'triangular') !== 'mixture' || $components === []) {
            return self::triangularQuantile(
                (float) $input['min'],
                (float) $input['mode'],
                (float) $input['max'],
                $u
            );
        }

        $cumulative = 0.0;
        $selected = $components[count($components) - 1];
        $componentProbability = $u;
        foreach ($components as $component) {
            $weight = (float) ($component['weight'] ?? 0.0);
            if ($weight <= 0.0) {
                continue;
            }
            $next = $cumulative + $weight;
            if ($u < $next) {
                $selected = $component;
                $componentProbability = ($u - $cumulative) / $weight;
                break;
            }
            $cumulative = $next;
        }

        return self::triangularQuantile(
            (float) $selected['min'],
            (float) $selected['mode'],
            (float) $selected['max'],
            QkDistributions::clamp($componentProbability, 0.0, 1.0 - 1.0e-12)
        );
    }

    private static function triangularQuantile(float $min, float $mode, float $max, float $u): float
    {
        [$a, $m, $b] = QkDistributions::normaliseRange($min, $mode, $max);
        if ($b - $a <= 1.0e-12) {
            return $a;
        }
        $split = ($m - $a) / ($b - $a);
        if ($u < $split) {
            return $a + sqrt($u * ($b - $a) * ($m - $a));
        }

        return $b - sqrt((1.0 - $u) * ($b - $a) * ($b - $m));
    }

    /**
     * Analytic expected annualised exposure for a whole assessment (sum of scenarios).
     *
     * @param array<string,string> $profileAnswers
     * @param array<string,array<string,string>> $scenarioAnswers
     */
    private static function analyticPortfolioExpectedAnnualLoss(
        QkModel $model,
        array $profileAnswers,
        array $scenarioAnswers
    ): float {
        $total = 0.0;
        foreach ($model->scenarioOrder() as $code) {
            $total += self::analyticExpectedAnnualLoss(
                $model,
                $code,
                $profileAnswers,
                (array) ($scenarioAnswers[$code] ?? [])
            );
        }

        return $total;
    }

    /**
     * Deterministic one-at-a-time sensitivity of the expected annualised exposure.
     *
     * For every answer option of every factor the model is re-evaluated with that option
     * substituted and all other answers held fixed. The factor's spread is the ratio of its
     * highest to its lowest expected exposure. This is a sensitivity of the expected value:
     * it is not a variance-based attribution, not a causal analysis and not a guarantee that
     * changing a control will produce the modelled change.
     *
     * @param array<string,string> $profileAnswers
     * @param array<string,array<string,string>> $scenarioAnswers
     * @return array<string,mixed>
     */
    public static function sensitivity(
        QkModel $model,
        array $profileAnswers,
        array $scenarioAnswers
    ): array {
        $parameters = $model->parameters();
        $settings = (array) ($parameters['sensitivity'] ?? []);
        $maximum = max(1, (int) ($settings['maxFactors'] ?? 10));
        $baseline = self::analyticPortfolioExpectedAnnualLoss($model, $profileAnswers, $scenarioAnswers);

        $factors = [];

        foreach ($model->profileQuestions() as $question) {
            $questionCode = (string) $question['code'];
            $optionSet = (string) $question['optionSet'];
            $values = [];
            foreach ($model->optionSet($optionSet) as $option) {
                $optionCode = (string) $option['code'];
                $variant = $profileAnswers;
                $variant[$questionCode] = $optionCode;
                $values[$optionCode] = self::analyticPortfolioExpectedAnnualLoss($model, $variant, $scenarioAnswers);
            }
            $factor = self::summariseSensitivityFactor(
                'profile',
                $questionCode,
                null,
                (string) ($question['shortLabel'] ?? $questionCode),
                $values,
                $baseline
            );
            if ($factor !== null) {
                $factors[] = $factor;
            }
        }

        foreach ($model->scenarioOrder() as $code) {
            $scenario = $model->scenario($code);
            $shortLabel = (string) ($scenario['shortLabel'] ?? $code);
            foreach ([
                'likelihood' => (array) $scenario['likelihoodQuestion'],
                'impact' => (array) $scenario['impactQuestion'],
            ] as $kind => $question) {
                $optionSet = (string) $question['optionSet'];
                $values = [];
                foreach ($model->optionSet($optionSet) as $option) {
                    $optionCode = (string) $option['code'];
                    $variant = $scenarioAnswers;
                    $variant[$code] = array_merge((array) ($variant[$code] ?? []), [$kind => $optionCode]);
                    $values[$optionCode] = self::analyticPortfolioExpectedAnnualLoss($model, $profileAnswers, $variant);
                }
                $factor = self::summariseSensitivityFactor(
                    'scenario',
                    (string) $question['code'],
                    $code,
                    $shortLabel . ' — ' . $kind,
                    $values,
                    $baseline
                );
                if ($factor !== null) {
                    $factors[] = $factor;
                }
            }
        }

        usort($factors, static function (array $left, array $right): int {
            return $right['spreadRatio'] <=> $left['spreadRatio'];
        });

        return [
            'factors' => array_slice($factors, 0, $maximum),
            'factorCount' => count($factors),
            'baselineExpectedAnnualLoss' => $baseline,
            'baselineMethod' => 'analytic-expected-value',
            'method' => (string) ($settings['method'] ?? ''),
            'note' => (string) ($settings['note'] ?? ''),
            'truncated' => count($factors) > $maximum,
        ];
    }

    /**
     * @param array<string,float> $values optionCode => expected annualised exposure
     * @return array<string,mixed>|null
     */
    private static function summariseSensitivityFactor(
        string $kind,
        string $questionCode,
        ?string $scenarioCode,
        string $label,
        array $values,
        float $baseline
    ): ?array {
        if ($values === []) {
            return null;
        }

        $lowOption = null;
        $lowValue = INF;
        $highOption = null;
        $highValue = -INF;
        foreach ($values as $optionCode => $value) {
            if ($value < $lowValue) {
                $lowValue = $value;
                $lowOption = $optionCode;
            }
            if ($value > $highValue) {
                $highValue = $value;
                $highOption = $optionCode;
            }
        }

        $spreadRatio = $lowValue > 0.0 ? $highValue / $lowValue : ($highValue > 0.0 ? INF : 1.0);

        return [
            'kind' => $kind,
            'questionCode' => $questionCode,
            'scenarioCode' => $scenarioCode,
            'label' => $label,
            'lowOption' => $lowOption,
            'lowExpectedAnnualLoss' => $lowValue,
            'highOption' => $highOption,
            'highExpectedAnnualLoss' => $highValue,
            'spreadRatio' => is_finite($spreadRatio) ? round($spreadRatio, 3) : 9999.0,
            'baselineExpectedAnnualLoss' => $baseline,
        ];
    }

    /**
     * Builds the portfolio summary, sensitivity analysis, rankings and response metadata.
     *
     * @param array<int,array<string,mixed>> $results
     * @param array<int,array{score:int,level:string}> $confidenceScores
     * @param array<string,string> $profileAnswers
     * @param array<string,array<string,string>> $scenarioAnswers
     * @return array<string,mixed>
     */
    private static function portfolioSummary(
        QkModel $model,
        array $results,
        array $confidenceScores,
        int $iterations,
        array $profileAnswers,
        array $scenarioAnswers,
        int $seed
    ): array {
        $parameters = $model->parameters();
        $annualisation = (array) ($parameters['annualisation'] ?? []);

        $ranked = $results;
        usort($ranked, static function (array $left, array $right): int {
            return $right['statistics']['expectedAnnualLoss'] <=> $left['statistics']['expectedAnnualLoss'];
        });

        $topCount = max(1, (int) ($model->parameters()['interpretation']['topScenarioCount'] ?? 3));
        $topScenarios = [];
        foreach (array_slice($ranked, 0, $topCount) as $position => $result) {
            $topScenarios[] = [
                'rank' => $position + 1,
                'code' => $result['code'],
                'name' => $result['name'],
                'shortLabel' => $result['shortLabel'],
                'expectedAnnualLoss' => $result['statistics']['expectedAnnualLoss'],
                'confidence' => $result['confidence']['level'],
            ];
        }

        $highestP90 = $results[0] ?? null;
        foreach ($results as $result) {
            if ($highestP90 === null || $result['statistics']['p90'] > $highestP90['statistics']['p90']) {
                $highestP90 = $result;
            }
        }

        $thresholds = $model->lossThresholds();
        $millionThreshold = null;
        foreach ($thresholds as $threshold) {
            if ($threshold === 1000000.0) {
                $millionThreshold = $threshold;
                break;
            }
        }
        if ($millionThreshold === null) {
            $millionThreshold = $thresholds[count($thresholds) - 1] ?? 1000000.0;
        }

        $highestThresholdProbability = null;
        $highestProbability = -1.0;
        foreach ($results as $result) {
            $probability = (float) ($result['statistics']['thresholdProbabilities'][(string) (int) $millionThreshold] ?? 0.0);
            if ($probability > $highestProbability) {
                $highestProbability = $probability;
                $highestThresholdProbability = $result;
            }
        }

        $sumExpected = 0.0;
        foreach ($results as $result) {
            $sumExpected += (float) $result['statistics']['expectedAnnualLoss'];
        }

        $templates = (array) ($model->parameters()['interpretation']['templates'] ?? []);
        $top = $ranked[0] ?? null;
        $summarySentence = $top === null ? '' : str_replace(
            ['{scenario}'],
            [(string) $top['shortLabel']],
            (string) ($templates['topScenario'] ?? '')
        );

        $versionMeta = $model->versionMeta();

        return [
            'status' => 'ok',
            'meta' => [
                'applicationVersion' => $versionMeta['applicationVersion'],
                'modelId' => $versionMeta['modelId'],
                'modelVersion' => $versionMeta['modelVersion'],
                'schemaVersion' => $versionMeta['schemaVersion'],
                'calibrationVersion' => $versionMeta['calibrationVersion'],
                'methodologyVersion' => $versionMeta['methodologyVersion'],
                'disclaimerVersion' => $versionMeta['disclaimerVersion'],
                'privacyNoticeVersion' => $versionMeta['privacyNoticeVersion'],
                'releaseStatus' => $versionMeta['releaseStatus'],
                'retentionMode' => $versionMeta['retentionMode'],
                'currency' => $versionMeta['currency'],
                'currencySymbol' => $versionMeta['currencySymbol'],
                'iterations' => $iterations,
                // Legacy engine identity. It answers a different question from the posterior engine
                // (annualised exposure, not realised annual totals), so the response states which
                // one produced the numbers (audit P0-6).
                'engine' => 'legacy-heuristic',
                'evidenceStatus' => 'not-applicable',
                'scenarioCount' => count($results),
                'calculatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                'seedPersisted' => false,
                'seedDisclosed' => true,
                'simulationSeed' => $seed,
                'jointPercentilesAvailable' => false,
                'annualisationMethod' => (string) (
                    $annualisation['legacyMethod'] ?? 'frequency-times-severity-annualised-exposure'
                ),
                'realisedAnnualTotalsModelled' => false,
                'annualisationLimitation' => 'Legacy annualised exposure: loss-event frequency multiplied by one sampled magnitude per trial; not realised annual totals.',
                'calibrationStatus' => (string) ($parameters['plausibilityReview']['status'] ?? ''),
                'inference' => [
                    'mode' => 'legacy-heuristic',
                    'active' => false,
                    'packageVersion' => '',
                    'evidencePackageVersion' => '',
                    'status' => 'fallback',
                    'drawCount' => 0,
                    'referencePackageHash' => '',
                    'validationScope' => [],
                    'knownValidationGap' => 'Legacy heuristic fallback; no posterior package was active.',
                    'evidenceSources' => [],
                ],
            ],
            'portfolio' => [
                'label' => 'Sum of scenario indicative annual exposure estimates',
                'expectedAnnualLoss' => $sumExpected,
                'annualisationNote' => (string) ($templates['annualisation'] ?? ''),
                'topScenarios' => $topScenarios,
                'highestP90' => $highestP90 === null ? null : [
                    'code' => $highestP90['code'],
                    'name' => $highestP90['name'],
                    'shortLabel' => $highestP90['shortLabel'],
                    'p90' => $highestP90['statistics']['p90'],
                ],
                'highestProbabilityAboveThreshold' => $highestThresholdProbability === null ? null : [
                    'code' => $highestThresholdProbability['code'],
                    'name' => $highestThresholdProbability['name'],
                    'shortLabel' => $highestThresholdProbability['shortLabel'],
                    'threshold' => $millionThreshold,
                    'probability' => $highestProbability,
                ],
                'confidence' => QkConfidence::overall(
                    $confidenceScores,
                    $model->parameters(),
                    (string) ($model->manifest()['releaseStatus'] ?? '')
                ),
                'summary' => $summarySentence,
                'jointPercentilesNote' => (string) ($templates['noJointPercentiles'] ?? ''),
                // The legacy figure is a sum of scenario exposures too, so it carries the same
                // attribution rule (audit P0-7).
                'attribution' => [
                    'policy' => (string) ($model->content()['portfolioAttribution']['policy'] ?? ''),
                    'statement' => (string) ($model->content()['portfolioAttribution']['statement'] ?? ''),
                ],
                'sensitivity' => self::sensitivity($model, $profileAnswers, $scenarioAnswers),
            ],
            'scenarios' => $results,
        ];
    }

    private static function relativeIndex(float $value, float $maximum): int
    {
        if ($maximum <= 0.0 || $value <= 0.0) {
            return 0;
        }

        return (int) round(100.0 * $value / $maximum);
    }

    /**
     * Multiplies every element of a range by a scalar.
     *
     * @param array<string,mixed> $range
     * @return array{min:float,mode:float,max:float}
     */
    private static function scaleRange(array $range, float $scale): array
    {
        if ($scale <= 0.0 || !is_finite($scale)) {
            $scale = 1.0;
        }

        return [
            'min' => (float) $range['min'] * $scale,
            'mode' => (float) $range['mode'] * $scale,
            'max' => (float) $range['max'] * $scale,
        ];
    }
}
