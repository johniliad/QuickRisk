<?php

declare(strict_types=1);

/**
 * Heuristic consistency checks for directly elicited cost combinations.
 *
 * These warnings are input-quality review prompts only. They never reject an answer, never change
 * the calculation and never claim that an unusual cost combination is impossible.
 */
final class QkInputQuality
{
    /**
     * @param array<string,string> $profileAnswers
     * @param array<string,array<string,string>> $scenarioAnswers
     * @return array<int,array<string,mixed>>
     */
    public static function costCombinationWarnings(
        QkModel $model,
        array $profileAnswers,
        array $scenarioAnswers
    ): array {
        $parameters = $model->parameters();
        $unknown = $model->unknownCode();
        $warnings = [];

        $anchor = self::bandMode(
            (array) ($parameters['disruptionCostAnchor']['bands'] ?? []),
            (string) ($profileAnswers['QP8'] ?? $unknown),
            $unknown
        );
        $response = self::componentMode($parameters, $profileAnswers, 'responseRecoveryCost', $unknown);
        $secondary = self::componentMode($parameters, $profileAnswers, 'secondaryConsequenceCost', $unknown);

        self::addScaleWarnings($warnings, $profileAnswers, 'QP8', $anchor, 'daily disruption cost', $unknown);
        self::addScaleWarnings($warnings, $profileAnswers, 'QP10', $response, 'response/recovery cost', $unknown);
        self::addScaleWarnings($warnings, $profileAnswers, 'QP11', $secondary, 'secondary consequence cost', $unknown);

        if ($anchor !== null && $response !== null && $anchor > 0.0) {
            $ratio = $response / $anchor;
            if ($ratio > 100.0) {
                $warnings[] = self::warning(
                    'response-cost-much-higher-than-daily-disruption',
                    ['QP8', 'QP10'],
                    $ratio,
                    100.0,
                    'The response/recovery estimate is more than 100 times the cost of one full-disruption day. Check whether downtime/output loss or secondary consequences were also included in QP10.'
                );
            } elseif ($ratio < 0.02) {
                $warnings[] = self::warning(
                    'response-cost-much-lower-than-daily-disruption',
                    ['QP8', 'QP10'],
                    $ratio,
                    0.02,
                    'The response/recovery estimate is below 2% of the cost of one full-disruption day. Check whether internal effort, external response, forensics, restoration or recovery testing was omitted.'
                );
            }
        }

        $durationModes = self::durationModes($model, $parameters, $scenarioAnswers);
        if ($anchor !== null && $response !== null && $secondary !== null && $durationModes !== []) {
            $minimumDowntime = $anchor * min($durationModes);
            $maximumDowntime = $anchor * max($durationModes);
            if ($response > 5.0 * $maximumDowntime) {
                $warnings[] = self::warning(
                    'response-cost-exceeds-modelled-downtime-cost',
                    ['QP8', 'QP10'],
                    $maximumDowntime > 0.0 ? $response / $maximumDowntime : 0.0,
                    5.0,
                    'The response/recovery estimate is more than five times even the longest modelled downtime-cost component. Check whether operational interruption or stakeholder consequences were included in QP10.'
                );
            }
            if ($response < 0.01 * $minimumDowntime) {
                $warnings[] = self::warning(
                    'response-cost-unusually-low-for-modelled-downtime',
                    ['QP8', 'QP10'],
                    $minimumDowntime > 0.0 ? $response / $minimumDowntime : 0.0,
                    0.01,
                    'The response/recovery estimate is below 1% of even the shortest modelled downtime-cost component. Check whether response work was underestimated or already counted only as downtime.'
                );
            }

            $minimumPrimary = $minimumDowntime + $response;
            $maximumPrimary = $maximumDowntime + $response;
            if ($secondary > 10.0 * $maximumPrimary) {
                $warnings[] = self::warning(
                    'secondary-cost-far-above-primary-cost',
                    ['QP8', 'QP10', 'QP11'],
                    $maximumPrimary > 0.0 ? $secondary / $maximumPrimary : 0.0,
                    10.0,
                    'The secondary consequence estimate is more than ten times the modelled primary event cost. Check whether downtime or response/recovery costs were repeated in QP11.'
                );
            } elseif ($secondary < 0.01 * $minimumPrimary) {
                $warnings[] = self::warning(
                    'secondary-cost-far-below-primary-cost',
                    ['QP8', 'QP10', 'QP11'],
                    $minimumPrimary > 0.0 ? $secondary / $minimumPrimary : 0.0,
                    0.01,
                    'The secondary consequence estimate is below 1% of the modelled primary event cost. Check whether notification, compensation, contractual or crisis-management costs were omitted, or whether secondary consequences are genuinely negligible.'
                );
            }
        }

        return $warnings;
    }

    /**
     * @param array<int,array<string,mixed>> $warnings
     */
    private static function addScaleWarnings(
        array &$warnings,
        array $profileAnswers,
        string $questionCode,
        ?float $costMode,
        string $label,
        string $unknown
    ): void {
        if ($costMode === null) {
            return;
        }
        $sizeRanks = [
            'LT10M' => 1,
            '10_50M' => 2,
            '50_250M' => 3,
            '250M_1B' => 4,
            'GT1B' => 5,
        ];
        $costRanks = [
            'LT25K' => 1,
            '25_100K' => 2,
            '100_500K' => 3,
            '500K_2M' => 4,
            '2_10M' => 5,
            'GT10M' => 6,
            'LT10K' => 1,
            '10_50K' => 2,
            '50_250K' => 3,
            '250K_1M' => 4,
            '1_5M' => 5,
            'GT5M' => 6,
        ];
        $size = (string) ($profileAnswers['QP1'] ?? $unknown);
        $answer = (string) ($profileAnswers[$questionCode] ?? $unknown);
        $sizeRank = $sizeRanks[$size] ?? null;
        $costRank = $costRanks[$answer] ?? null;
        if ($sizeRank === null || $costRank === null) {
            return;
        }
        $distance = $costRank - $sizeRank;
        if ($distance >= 4) {
            $warnings[] = self::warning(
                'cost-scale-far-above-organisation-size',
                ['QP1', $questionCode],
                (float) $distance,
                4.0,
                'The selected ' . $label . ' band is exceptionally high for the selected organisation-size band. Check whether the amount represents a multi-year, group-wide or worst-case cumulative cost rather than one incident or one disruption day.'
            );
        } elseif ($distance <= -4) {
            $warnings[] = self::warning(
                'cost-scale-far-below-organisation-size',
                ['QP1', $questionCode],
                (float) abs($distance),
                4.0,
                'The selected ' . $label . ' band is exceptionally low for the selected organisation-size band. Check whether only one narrow cost category was included.'
            );
        }
    }

    /**
     * @param array<string,mixed> $parameters
     * @param array<string,string> $profileAnswers
     */
    private static function componentMode(array $parameters, array $profileAnswers, string $component, string $unknown): ?float
    {
        $definition = (array) ($parameters['incidentCostComponents'][$component] ?? []);
        $questionCode = (string) ($definition['questionCode'] ?? '');

        return self::bandMode(
            (array) ($definition['bands'] ?? []),
            (string) ($profileAnswers[$questionCode] ?? $unknown),
            $unknown
        );
    }

    /**
     * @param array<string,mixed> $bands
     */
    private static function bandMode(array $bands, string $answer, string $unknown): ?float
    {
        if ($answer === $unknown || !isset($bands[$answer]) || !is_array($bands[$answer])) {
            return null;
        }
        $mode = (float) ($bands[$answer]['mode'] ?? 0.0);

        return is_finite($mode) && $mode > 0.0 ? $mode : null;
    }

    /**
     * Returns scenario-scaled most-likely duration multipliers for answered impact questions.
     *
     * @param array<string,mixed> $parameters
     * @param array<string,array<string,string>> $scenarioAnswers
     * @return array<int,float>
     */
    private static function durationModes(QkModel $model, array $parameters, array $scenarioAnswers): array
    {
        $modes = [];
        $bands = (array) ($parameters['impactMultiplier']['bands'] ?? []);
        $scaling = (array) ($parameters['scenarioScaling']['scenarios'] ?? []);
        foreach ($model->scenarioOrder() as $scenarioCode) {
            $scenarioCode = (string) $scenarioCode;
            $scenario = $model->scenario($scenarioCode);
            $questionCode = (string) ($scenario['impactQuestion']['code'] ?? '');
            $answer = (string) ($scenarioAnswers[$scenarioCode][$questionCode] ?? $model->unknownCode());
            if (!isset($bands[$answer]) || !is_array($bands[$answer])) {
                continue;
            }
            $mode = (float) ($bands[$answer]['mode'] ?? 0.0)
                * (float) ($scaling[$scenarioCode]['impactScale'] ?? 1.0);
            if (is_finite($mode) && $mode > 0.0) {
                $modes[] = $mode;
            }
        }

        return $modes;
    }

    /**
     * @param array<int,string> $questionCodes
     * @return array<string,mixed>
     */
    private static function warning(
        string $code,
        array $questionCodes,
        float $observedRatio,
        float $threshold,
        string $message
    ): array {
        return [
            'code' => $code,
            'severity' => 'review',
            'questionCodes' => $questionCodes,
            'observedRatio' => is_finite($observedRatio) ? $observedRatio : 0.0,
            'threshold' => $threshold,
            'basis' => 'heuristic-consistency-check-not-validation-error',
            'affectsCalculation' => false,
            'message' => $message,
        ];
    }
}
