<?php

declare(strict_types=1);

/**
 * CAL-2.6 acceptance tests.
 *
 * These pin the four changes the release makes, written against measured behaviour: the declared
 * secondary-loss band contributes per-particle dispersion, every configured secondary-loss modifier
 * applies, primary-only answers no longer move consequential loss, and the analytic legacy
 * expectation uses the same chain the sampler draws.
 */

require_once dirname(__DIR__) . '/server/includes/fair_engine.php';
require_once dirname(__DIR__) . '/server/includes/decision/treatment_adapter.php';

return [
    'CAL-2.6: the declared secondary-loss band contributes per-particle dispersion' => function (): void {
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);
        $profile = qk_test_profile();
        $class = $inference->referenceClass((string) $profile['QP9']);
        $index = (int) array_search('S1', $inference->scenarioOrder(), true);
        $method = new ReflectionMethod(QkPosteriorEngine::class, 'secondaryLossProbability');

        $values = [];
        for ($draw = 0; $draw < 200; $draw++) {
            $values[] = (float) $method->invoke(
                null,
                $model,
                $inference,
                $profile,
                'S1',
                $inference->draw($class, $draw),
                $index
            );
        }

        $distinct = count(array_unique(array_map(
            static fn (float $value): string => (string) round($value, 4),
            $values
        )));
        $mean = array_sum($values) / count($values);
        $band = (array) $model->parameters()['scenarioScaling']['scenarios']['S1']['secondaryLossProbability'];

        assertTrue(
            $distinct > 150,
            'The band must vary with the particle, not repeat one mode (distinct values: ' . $distinct . ')'
        );
        assertTrue(
            max($values) > min($values) * 1.5,
            'The SLEF spread must be material, not a rounding artefact'
        );
        assertTrue(
            $mean >= (float) $band['min'] && $mean <= (float) $band['max'],
            'The mean SLEF must stay inside the declared band (got ' . $mean . ')'
        );
        assertTrue(
            (float) $inference->secondaryLogitSigma() > 0.0,
            'The dispersion sigma must come from the versioned package'
        );
    },

    'CAL-2.6: the supplier modifier changes the S4 secondary-loss probability' => function (): void {
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);
        $class = $inference->referenceClass('MEDIUM_50_249');
        $index = (int) array_search('S4', $inference->scenarioOrder(), true);
        $method = new ReflectionMethod(QkPosteriorEngine::class, 'secondaryLossProbability');

        $meanFor = static function (string $answer) use ($model, $inference, $class, $index, $method): float {
            $profile = qk_test_profile(['QP5' => $answer]);
            $total = 0.0;
            for ($draw = 0; $draw < 200; $draw++) {
                $total += (float) $method->invoke(
                    null,
                    $model,
                    $inference,
                    $profile,
                    'S4',
                    $inference->draw($class, $draw),
                    $index
                );
            }

            return $total / 200;
        };

        $low = $meanFor('LOW');
        $moderate = $meanFor('MODERATE');
        $extreme = $meanFor('EXTREME');

        assertTrue($moderate > $low, 'Dependency must raise S4 SLEF (' . $low . ' -> ' . $moderate . ')');
        assertTrue($extreme > $moderate, 'Higher dependency must raise S4 SLEF (' . $moderate . ' -> ' . $extreme . ')');
        assertTrue(
            $extreme > $low * 1.5,
            'The configured supplier band must be visible, not ignored (measured ' . $low . ' vs ' . $extreme . ')'
        );
    },

    'CAL-2.6: a primary-only answer no longer moves secondary magnitude' => function (): void {
        $model = qk_test_model();
        $low = FairEngine::scenarioInputs(
            $model,
            'S1',
            qk_test_profile(['QP2' => 'LOW', 'QP8' => '100_500K']),
            'POSSIBLE',
            'SIGNIFICANT'
        )['ranges'];
        $high = FairEngine::scenarioInputs(
            $model,
            'S1',
            qk_test_profile(['QP2' => 'EXTREME', 'QP8' => '100_500K']),
            'POSSIBLE',
            'SIGNIFICANT'
        )['ranges'];

        $lowSecondary = round((float) $low['secondaryLossMagnitudeLognormal']['mu'], 9);
        $highSecondary = round((float) $high['secondaryLossMagnitudeLognormal']['mu'], 9);
        $lowPrimary = round((float) $low['primaryLossMagnitudeLognormal']['mu'], 9);
        $highPrimary = round((float) $high['primaryLossMagnitudeLognormal']['mu'], 9);

        assertSame(
            $lowSecondary,
            $highSecondary,
            'QP2 describes primary consequence only, so it must not change the secondary magnitude'
        );
        assertTrue(
            $highPrimary > $lowPrimary,
            'QP2 must still raise the primary magnitude (measured ' . $lowPrimary . ' -> ' . $highPrimary . ')'
        );
        assertTrue(
            isset($low['baseAnchor']),
            'The pristine anchor must be exposed so the Decision Lab can scale both components'
        );
    },

    'CAL-2.6: the analytic expectation reconciles with the sampled mean' => function (): void {
        $model = qk_test_model();
        $profile = qk_test_profile(['QP2' => 'EXTREME', 'QP6' => 'VERY_LOW', 'QP8' => '100_500K']);
        $answers = ['likelihood' => 'POSSIBLE', 'impact' => 'SIGNIFICANT'];
        $ranges = FairEngine::scenarioInputs($model, 'S1', $profile, 'POSSIBLE', 'SIGNIFICANT')['ranges'];
        $clamp = ['min' => 1000.0, 'max' => 500000000.0];

        $analytic = FairEngine::analyticExpectedAnnualLoss($model, 'S1', $profile, $answers);
        $simulate = new ReflectionMethod(FairEngine::class, 'simulateIteration');
        $rng = new QkDistributions(99);
        $total = 0.0;
        $iterations = 4000;
        for ($iteration = 0; $iteration < $iterations; $iteration++) {
            $draw = (array) $simulate->invoke(null, $rng, $ranges, $clamp);
            $total += (float) $draw['annualLoss'];
        }
        $sampled = $total / $iterations;

        assertTrue($analytic > 0.0, 'The analytic expectation must be positive');
        // Measured gap with the modifier chains and the sigma floor active: about 2.3%. The
        // tolerance covers Monte Carlo error and the E[clamp(X*C)] approximation.
        assertRelativeClose(
            $sampled,
            $analytic,
            0.06,
            'The analytic expectation must describe the chain the sampler draws (analytic '
                . $analytic . ', sampled ' . $sampled . ')'
        );
    },

    'CAL-2.6: a custom treatment effect uses the PERT shape, not a triangle' => function (): void {
        $treatments = [[
            'id' => 'custom-cal26',
            'version' => '1.0',
            'causalEffects' => [
                'frequency' => ['min' => 0.20, 'mostLikely' => 0.30, 'max' => 0.50],
            ],
        ]];
        $realised = qk_decision_realise_effects($treatments, 4242, 4000, null);
        $mean = (float) $realised['effects']['custom-cal26']['frequency'];

        $pertMean = (0.20 + (4.0 * 0.30) + 0.50) / 6.0;
        $triangularMean = (0.20 + 0.30 + 0.50) / 3.0;

        assertRelativeClose($pertMean, $mean, 0.05, 'A custom effect must be a Beta-PERT draw like a curated one');
        assertTrue(
            abs($mean - $triangularMean) > 0.008,
            'The PERT mean must be distinguishable from the triangular mean (' . $mean . ')'
        );
        assertSame(
            'assumption-only',
            (string) $realised['draws'][0]['frequency']['status'],
            'An effect without a package posterior must stay labelled assumption-only'
        );
    },
];
