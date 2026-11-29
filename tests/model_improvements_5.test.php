<?php

declare(strict_types=1);

/**
 * Model improvements 5 — regression tests for audit findings D-1…D-17.
 *
 * Each test pins one correction from requirements/MODELIMPROVEMENTS5.md, so a later refactor cannot
 * silently reintroduce the defect. Measurements are taken from the shipped package, not from
 * fixtures that could drift with it.
 */

require_once dirname(__DIR__) . '/server/includes/decision/treatment_adapter.php';
require_once dirname(__DIR__) . '/server/includes/decision/decision_engine.php';

$qkImprovTreatment = static fn (string $id, float $coverage): array => [
    'id' => $id,
    'mechanismGroup' => 'endpoint',
    'applicableScenarios' => ['S1'],
    'interactionDefaults' => ['sameGroupIndependentCoverage' => $coverage],
];

$qkImprovEffects = static fn (array $magnitude): array => [
    'effects' => array_map(
        static fn (float $value): array => ['frequency' => null, 'magnitude' => $value],
        $magnitude
    ),
    'series' => [],
];

/** One scenario with a single realised event, so the treatment path is exercised directly. */
$qkImprovVectors = static fn (float $loss, float $primary): array => [
    'meta' => ['iterations' => 1, 'thresholds' => []],
    'scenarios' => [[
        'code' => 'S1',
        'name' => 'Ransomware',
        'shortLabel' => 'Ransomware',
        'losses' => [$loss],
        'events' => [[['loss' => $primary, 'primary' => $primary, 'secondary' => 0.0]]],
        'materialRates' => [100.0],
        'frequencyUniforms' => [0.5],
        'clamps' => ['lossMagnitude' => ['min' => 1000.0, 'max' => 500000000.0]],
    ]],
];

return [
    'improvements: a zero-dispersion lognormal draw is the point exp(mu)' => function (): void {
        $sampler = new QkDistributions(7);
        assertRelativeClose(exp(20.0), $sampler->sampleLognormal(20.0, 0.0), 1.0e-12, 'sigma = 0 must return exp(mu)');
        assertRelativeClose(
            exp(20.0),
            $sampler->sampleLognormal(20.0, 1.0e-12),
            1.0e-9,
            'The sampler must be continuous as sigma approaches zero'
        );
        assertSame(
            QkDistributions::clamp(exp(20.0), 1.0e-12, 1.0e307),
            $sampler->sampleLognormal(20.0, 0.0),
            'A zero-dispersion draw must be the clamped point value'
        );
        assertSame(1.0e307, $sampler->sampleLognormal(800.0, 0.0), 'A point beyond the float range saturates');
    },

    'improvements: the logit-normal centring reproduces the declared probability' => function (): void {
        $centre = new ReflectionMethod(QkPosteriorEngine::class, 'secondaryLogitCentre');
        $base = 0.35;
        $sigma = 0.35;
        $constant = (float) $centre->invoke(null, $base, $sigma);

        $values = [];
        $count = 2001;
        for ($index = 0; $index < $count; $index++) {
            $z = QkDistributions::normalQuantile(($index + 0.5) / $count);
            $values[] = 1.0 / (1.0 + exp(-($constant + $sigma * $z)));
        }
        $mean = array_sum($values) / $count;
        $variance = 0.0;
        foreach ($values as $value) {
            $variance += ($value - $mean) * ($value - $mean);
        }
        $sd = sqrt($variance / $count);

        assertClose(
            $base,
            $mean,
            0.01,
            'The centred logit-normal mean must equal the declared secondary-loss probability'
        );
        assertGreaterThan(0.0, $sd, 'The centring constant must still produce dispersion');
    },

    'improvements: an unknown answer widens dispersion instead of shifting the level' => function (): void {
        $centre = new ReflectionMethod(QkPosteriorEngine::class, 'secondaryLogitCentre');
        $base = 0.35;
        $measure = static function (float $sigma) use ($centre, $base): array {
            $constant = (float) $centre->invoke(null, $base, $sigma);
            $values = [];
            $count = 2001;
            for ($index = 0; $index < $count; $index++) {
                $z = QkDistributions::normalQuantile(($index + 0.5) / $count);
                $values[] = 1.0 / (1.0 + exp(-($constant + $sigma * $z)));
            }
            $mean = array_sum($values) / $count;
            $variance = 0.0;
            foreach ($values as $value) {
                $variance += ($value - $mean) * ($value - $mean);
            }

            return ['mean' => $mean, 'sd' => sqrt($variance / $count)];
        };

        $narrow = $measure(0.35);
        $wide = $measure(0.525);

        assertClose($base, $wide['mean'], 0.01, 'Widening must not move the level');
        assertGreaterThan(
            $narrow['sd'] * 1.15,
            $wide['sd'],
            'Widening by 1.5 must widen the dispersion, not the level (audit D-2)'
        );
    },

    'improvements: a zero secondary probability removes the secondary expectation' => function (): void {
        $unit = ['kind' => 'triangular', 'min' => 1.0, 'mode' => 1.0, 'max' => 1.0, 'components' => []];
        $ranges = [
            'lossMagnitudeAnchor' => $unit,
            'baseAnchor' => $unit,
            'impactMultiplier' => $unit,
            'secondaryLossMultiplier' => $unit,
            'secondaryLossProbability' => ['kind' => 'triangular', 'min' => 0.0, 'mode' => 0.0, 'max' => 0.0, 'components' => []],
            'sigmaFloor' => 0.0,
            'modifierRelative' => [],
        ];
        $clamp = ['min' => 1000.0, 'max' => 500000000.0];

        $value = FairEngine::expectedLossMagnitude($ranges, $clamp);
        assertSame(
            1000.0,
            $value,
            'A zero secondary probability must contribute nothing; the primary alone clamps to 1000 (audit D-3)'
        );

        $ranges['secondaryLossProbability'] = ['kind' => 'triangular', 'min' => 0.5, 'mode' => 0.5, 'max' => 0.5, 'components' => []];
        $withSecondary = FairEngine::expectedLossMagnitude($ranges, $clamp);
        assertGreaterThan(
            $value,
            $withSecondary,
            'A positive secondary probability must add a secondary expectation'
        );
    },

    'improvements: a zero-effect treatment cannot change an overlap group' => function () use ($qkImprovVectors, $qkImprovTreatment, $qkImprovEffects): void {
        $vectors = $qkImprovVectors(10000.0, 10000.0);
        $pair = [$qkImprovTreatment('a', 0.65), $qkImprovTreatment('b', 0.65)];
        $withZero = array_merge($pair, [$qkImprovTreatment('zero', 0.0)]);

        $without = qk_decision_scenario_factors($vectors, $pair, $qkImprovEffects(['a' => 0.4, 'b' => 0.2]), []);
        $including = qk_decision_scenario_factors(
            $vectors,
            $withZero,
            $qkImprovEffects(['a' => 0.4, 'b' => 0.2, 'zero' => 0.0]),
            []
        );

        assertSame(
            $without['byScenario']['S1']['kappa'],
            $including['byScenario']['S1']['kappa'],
            'Adding a treatment with a zero effect must not change the residual factor (audit D-4)'
        );
        assertSame(
            $without['byScenario']['S1']['magnitudeFactor'],
            $including['byScenario']['S1']['magnitudeFactor'],
            'The overlap factor itself must be unchanged'
        );
    },

    'improvements: a treatment that reaches the clamp raises the aggregate warning' => function () use ($qkImprovVectors, $qkImprovTreatment, $qkImprovEffects): void {
        // A 1000 primary scaled by 0.5 falls to 500 and is clamped back to the documented floor.
        $vectors = $qkImprovVectors(1000.0, 1000.0);
        $factors = qk_decision_scenario_factors(
            $vectors,
            [$qkImprovTreatment('a', 0.65)],
            $qkImprovEffects(['a' => 0.5]),
            []
        );

        assertSame(true, $factors['byScenario']['S1']['clampBound'], 'The scenario must disclose that a component hit the clamp');
        assertSame(
            true,
            $factors['clampWarning'],
            'A clamped component must reach the aggregate warning, not only the scenario flag (audit D-5)'
        );
        assertTrue(count((array) $factors['notes']) > 0, 'The clamp must be explained in the notes');
    },

    'improvements: resampling never emits a zero-weight ancestor' => function (): void {
        $resample = new ReflectionMethod(QkBayesianUpdater::class, 'systematicResample');

        $impossible = [['id' => 'impossible'], ['id' => 'possible']];
        $output = $resample->invoke(null, [0.0, 1.0], $impossible, 4, 0.0);
        foreach ($output as $draw) {
            assertSame('possible', $draw['id'], 'A zero-likelihood particle must never be resampled (audit D-6)');
        }

        $middle = [['id' => 'a'], ['id' => 'b'], ['id' => 'c']];
        $mixed = $resample->invoke(null, [0.5, 0.0, 0.5], $middle, 4, 0.0);
        foreach ($mixed as $draw) {
            assertTrue($draw['id'] !== 'b', 'A zero-weight particle in the middle must also be excluded');
        }
    },

    'improvements: the sensitivity ordering key ignores unpriced particle fields' => function (): void {
        $key = new ReflectionMethod(QkPosteriorEngine::class, 'drawRiskKey');
        $inference = QkInferenceRepository::load(qk_config(), qk_test_model());
        $draw = $inference->draw('medium', 0);

        $mutated = $draw;
        $mutated['severityMu'] = 100.0;
        $mutated['severitySigma'] = 0.1;
        $mutated['primaryShare'] = 0.01;

        assertSame(
            $key->invoke(null, $draw),
            $key->invoke(null, $mutated),
            'A field the runtime does not price must not change the stratification key (audit D-11)'
        );
    },

    'improvements: the package carries no unpriced particle fields' => function (): void {
        $inference = QkInferenceRepository::load(qk_config(), qk_test_model());
        $draw = $inference->draw('medium', 0);

        foreach (['severityMu', 'severitySigma', 'primaryShare'] as $field) {
            assertFalse(
                array_key_exists($field, $draw),
                'The package must not carry a field that no runtime path prices: ' . $field . ' (audit D-12)'
            );
        }
        assertTrue(array_key_exists('scenarioSecondaryLogitOffsets', $draw), 'The priced offsets must remain');
    },

    'improvements: a reference-class alternative reproduces the current class' => function (): void {
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);
        $method = new ReflectionMethod(QkPosteriorEngine::class, 'posteriorExpectedLoss');
        $profile = qk_test_profile();
        $answers = qk_test_scenario_answers();

        $current = (float) $method->invoke(null, $model, $inference, $profile, $answers, [], [], null);
        $sameClass = (float) $method->invoke(null, $model, $inference, $profile, $answers, [], [], 'medium');

        assertGreaterThan(0.0, $current, 'The current class must produce a positive expected loss');
        assertRelativeClose(
            $current,
            $sameClass,
            1.0e-12,
            'Evaluating the selected employee-count class as an alternative must reproduce the baseline (audit D-13)'
        );
    },

    'improvements: the class cache is scoped to the particles actually loaded' => function (): void {
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);
        $method = new ReflectionMethod(QkPosteriorEngine::class, 'posteriorExpectedLoss');
        $profile = qk_test_profile();
        $answers = qk_test_scenario_answers();
        $baseline = (float) $method->invoke(null, $model, $inference, $profile, $answers, [], [], 'medium');

        $source = $model->modelPath() . '/inference';
        $target = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qk-package-' . bin2hex(random_bytes(4));
        mkdir($target, 0777, true);
        foreach (glob($source . '/*.json') ?: [] as $file) {
            copy($file, $target . DIRECTORY_SEPARATOR . basename($file));
        }

        try {
            $path = $target . DIRECTORY_SEPARATOR . 'posterior-medium.json';
            $package = json_decode((string) file_get_contents($path), true);
            foreach ($package['draws'] as $index => $draw) {
                $package['draws'][$index]['attackRate'] = (float) $draw['attackRate'] * 2.0;
            }
            file_put_contents($path, json_encode($package, JSON_UNESCAPED_SLASHES));
            $manifestPath = $target . DIRECTORY_SEPARATOR . 'manifest.json';
            $manifest = json_decode((string) file_get_contents($manifestPath), true);
            $manifest['hashes']['posterior-medium.json'] = hash_file('sha256', $path);
            file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $config = qk_config();
            $config['inferencePath'] = $target;
            $mutated = QkInferenceRepository::load($config, $model);
            $changed = (float) $method->invoke(null, $model, $mutated, $profile, $answers, [], [], 'medium');

            assertTrue(
                abs($changed - $baseline) > 1.0,
                'A second package with different particles must not reuse the first package cache (audit D-14)'
            );
        } finally {
            foreach (glob($target . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($target)) {
                rmdir($target);
            }
        }
    },

    'improvements: Monte Carlo error is reported as its own quantity' => function (): void {
        $response = qk_test_calculate(qk_test_payload(qk_test_profile()), 20261130, 1000);
        $portfolio = (array) ($response['portfolio']['monteCarlo'] ?? []);

        foreach (['relativeError', 'informative', 'threshold', 'basis', 'iterations', 'interpretation', 'reason'] as $key) {
            assertTrue(array_key_exists($key, $portfolio), 'The portfolio must report monteCarlo.' . $key);
        }
        assertSame('conditional-iid-years', $portfolio['basis'], 'The precision basis must be explicit');
        assertGreaterThan(0.0, (float) $portfolio['threshold'], 'The configured threshold must be reported');
        assertSame(
            (int) $response['meta']['iterations'],
            (int) $portfolio['iterations'],
            'The precision statement must name the iteration count it describes'
        );

        $scenario = qk_test_scenario($response, 'S1');
        assertTrue(
            isset($scenario['statistics']['monteCarlo']['relativeError']),
            'Each scenario must report its own Monte Carlo precision (audit D-16)'
        );
    },

    'improvements: a loss series of the wrong length is rejected' => function () use ($qkImprovVectors, $qkImprovTreatment, $qkImprovEffects): void {
        $vectors = $qkImprovVectors(1000.0, 1000.0);
        // Two simulated years, so a one-value paired series is genuinely the wrong length.
        $vectors['meta']['iterations'] = 2;
        $vectors['scenarios'][0]['losses'] = [1000.0, 1000.0];
        $vectors['scenarios'][0]['events'] = [
            [['loss' => 1000.0, 'primary' => 1000.0, 'secondary' => 0.0]],
            [['loss' => 1000.0, 'primary' => 1000.0, 'secondary' => 0.0]],
        ];
        $vectors['scenarios'][0]['materialRates'] = [100.0, 100.0];
        $vectors['scenarios'][0]['frequencyUniforms'] = [0.5, 0.5];
        $factors = qk_decision_scenario_factors(
            $vectors,
            [$qkImprovTreatment('a', 0.65)],
            $qkImprovEffects(['a' => 0.2]),
            []
        );
        $kappa = $factors['byScenario'];
        $kappa['S1']['lossSeries'] = [1.0];

        assertThrows(
            static fn () => qk_decision_portfolio_metrics($vectors, $kappa, []),
            InvalidArgumentException::class,
            'A truncated paired loss series must raise instead of being filled with zero (audit D-17)'
        );
    },
];
