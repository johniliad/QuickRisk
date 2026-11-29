<?php

declare(strict_types=1);

/**
 * Model improvements 6 — regression tests for Part A (M-2, M-3, M-4, M-8, M-9, M-10).
 *
 * M-5 (production predictive validation) is deliberately out of scope. Each test pins the behaviour
 * the register requires, against the shipped package rather than a fixture that could drift from it.
 */

require_once dirname(__DIR__) . '/server/includes/decision/treatment_adapter.php';

/**
 * One shared assessment, so the expensive paths (simulation plus sensitivity) run once.
 *
 * @return array<string,mixed>
 */
$qkImprov6Assessment = static function (): array {
    static $response = null;
    if ($response === null) {
        $response = qk_test_calculate(qk_test_payload(qk_test_profile()), 20261029, 1000);
    }

    return $response;
};

return [
    'improvements 6: the lognormal map is monotone and its moments stay finite' => function (): void {
        $sampler = new QkDistributions(7);
        $previous = 0.0;
        $descending = 0;
        foreach ([600.0, 700.0, 706.0, 706.9, 707.0, 709.0, 710.0, 720.0, 800.0] as $mu) {
            $value = $sampler->sampleLognormal($mu, 0.0);
            if ($value < $previous) {
                $descending++;
            }
            $previous = $value;
        }
        assertSame(0, $descending, 'The saturated lognormal map must never fall as the exponent rises (M-8)');

        assertSame(1.0e307, $sampler->sampleLognormal(800.0, 0.0), 'An exponent beyond the range must saturate');
        $mean = QkDistributions::lognormalMean(800.0, 1.0);
        assertTrue(is_finite($mean) && $mean <= 1.0e307, 'A moment must never be infinite (M-8)');
        assertTrue(
            is_finite(QkDistributions::lognormalVariance(800.0, 1.0)),
            'A variance must never be infinite (M-8)'
        );

        $clippedMean = QkDistributions::clampedLognormalMean(12.0, 0.6, 1000.0, 5.0e8);
        $clippedSecond = QkDistributions::clampedLognormalSecondMoment(12.0, 0.6, 1000.0, 5.0e8);
        assertGreaterThan(
            $clippedMean * $clippedMean,
            $clippedSecond,
            'The clipped second moment must exceed the squared clipped mean'
        );
    },

    'improvements 6: the updater returns exact weights, not only resampled draws' => function (): void {
        $draws = [];
        for ($index = 0; $index < 12; $index++) {
            $draws[] = ['attackRate' => 0.1 * ($index + 1), 'materialProbability' => 0.5];
        }
        $rates = [];
        foreach ($draws as $draw) {
            $rates[] = $draw['attackRate'] * $draw['materialProbability'];
        }

        $metadata = (array) QkBayesianUpdater::update($draws, 2, 40, new QkDistributions(11), $rates)['metadata'];

        assertSame(count($draws), count((array) $metadata['weights']), 'One weight per supplied particle');
        assertClose(1.0, array_sum((array) $metadata['weights']), 1.0e-12, 'Posterior weights must sum to one');
        assertSame(40, count((array) $metadata['ancestorIndexes']), 'One ancestor per requested output draw');
        assertTrue(is_finite((float) $metadata['logEvidence']), 'The likelihood evidence must be reported');
        assertSame(true, $metadata['resampled'], 'A weighted update is a resampling update');
        assertTrue(
            (int) $metadata['supportParticles'] <= count($draws),
            'Support cannot exceed the supplied particle count'
        );
        assertSame(
            'declared-observation-window-years',
            $metadata['observationWindowBasis'],
            'The declared observation-window basis must be disclosed'
        );

        $noEvidence = QkBayesianUpdater::update($draws, null, 5, new QkDistributions(3));
        assertClose(
            1.0,
            array_sum((array) $noEvidence['metadata']['weights']),
            1.0e-12,
            'Equal weights must still sum to one when no evidence is supplied'
        );
    },

    'improvements 6: Monte Carlo error never hides a duplicated-ancestor sample' => function (): void {
        $informative = QkPercentile::monteCarloError(1000.0, 10.0, 5000, 0.05, 'conditional-iid-years');
        assertSame(true, $informative['informative'], 'A small IID standard error is informative');
        assertSame(5000, $informative['iterations'], 'The block must name simulated years, not effective draws');
        assertSame(
            'standard-error-of-the-reported-mean',
            $informative['interpretation'],
            'The interpretation must match the estimator'
        );

        $resampled = QkPercentile::monteCarloError(1000.0, 10.0, 5000, 0.05, 'systematic-resample-duplicates');
        assertSame(
            false,
            $resampled['informative'],
            'A standard error over duplicated ancestors must never be described as informative (M-3)'
        );
        assertSame(
            'upper-bound-on-numerical-error',
            $resampled['interpretation'],
            'The duplicated-ancestor figure must be labelled a bound'
        );
        assertTrue(
            !array_key_exists('effectiveDraws', $informative),
            'The iteration count must not be relabelled as an independent-sample size'
        );

        $undefined = QkPercentile::monteCarloError(0.0, 10.0, 5000, 0.05, 'weighted-particles');
        assertSame(null, $undefined['relativeError'], 'A relative error is undefined without a positive mean');
    },

    'improvements 6: predictive variance decomposes into aleatory and epistemic parts' => function () use ($qkImprov6Assessment): void {
        $response = $qkImprov6Assessment();
        $uncertainty = (array) ($response['portfolio']['uncertainty'] ?? []);

        assertTrue(isset($uncertainty['aleatoryVariancePerYear']), 'The aleatory component must be reported');
        assertTrue(isset($uncertainty['epistemicVariance']), 'The epistemic component must be reported');
        assertGreaterThan(0.0, (float) $uncertainty['aleatoryVariancePerYear'], 'Aleatory variance must be positive');
        assertGreaterThan(0.0, (float) $uncertainty['epistemicVariance'], 'Epistemic variance must be positive');

        $sum = (float) $uncertainty['aleatoryVariancePerYear'] + (float) $uncertainty['epistemicVariance'];
        assertRelativeClose(
            (float) $uncertainty['totalVariancePerYear'],
            $sum,
            1.0e-9,
            'The law of total variance must reconcile (M-2)'
        );
        assertClose(0.0, (float) $uncertainty['varianceIdentityError'], 1.0e-12, 'The identity error must be zero');
        assertSame(
            'posterior-likelihood-weights',
            $uncertainty['weightsBasis'],
            'The decomposition must use the exact posterior weights'
        );
        assertSame(
            (int) $response['meta']['iterations'],
            (int) $uncertainty['iterationsSimulated'],
            'The reported iteration count must be the simulated years'
        );
        assertSame(
            (int) $response['meta']['distinctParameterDraws'],
            (int) $uncertainty['distinctParticles'],
            'Distinct particles must agree with the metadata'
        );
    },

    'improvements 6: the sensitivity is request-history independent and same-answer exact' => function () use ($qkImprov6Assessment): void {
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);
        $profile = qk_test_profile();
        $answers = qk_test_scenario_answers();

        $draws = [];
        // The identity assertion needs the assessed particles, not the whole package, so the fixture
        // stays cheap: the engine caps its own integration at sensitivity.maxParticles anyway.
        $available = min(256, $inference->drawCount('medium'));
        for ($index = 0; $index < $available; $index++) {
            $draws[] = $inference->draw('medium', $index);
        }
        $weights = array_fill(0, count($draws), 1.0 / count($draws));

        $method = new ReflectionMethod(QkPosteriorEngine::class, 'posteriorExpectedLoss');
        $baseline = (float) $method->invoke(null, $model, $inference, $profile, $answers, $draws, $weights, null);
        // The assessed class is passed explicitly, because the integration must not derive it from a
        // profile that already carries the override (M-4).
        $sameAnswer = (float) $method->invoke(
            null,
            $model,
            $inference,
            $profile,
            $answers,
            $draws,
            $weights,
            'medium',
            [],
            'medium'
        );

        assertGreaterThan(0.0, $baseline, 'The baseline must be positive');
        assertRelativeClose(
            $baseline,
            $sameAnswer,
            1.0e-12,
            'Overriding the class to the assessed class must reproduce the baseline exactly (M-4)'
        );

        $sensitivity = (array) $qkImprov6Assessment()['portfolio']['sensitivity'];
        assertSame(
            'fixed-posterior-intervention',
            $sensitivity['mode'],
            'The mode must describe a fixed-posterior intervention'
        );
        assertSame(
            'weighted-posterior-expected-value',
            $sensitivity['baselineMethod'],
            'The baseline method must name the estimator that produced it'
        );
        assertTrue(
            (int) $sensitivity['particlesUsed'] <= (int) $sensitivity['particleCount'],
            'The integrated count cannot exceed the particle set'
        );
        // `sensitivity.maxParticles` is 0, which means "no approximation": the reported integration
        // must cover every post-evidence particle (M-4).
        assertSame(
            0,
            (int) $model->parameters()['sensitivity']['maxParticles'],
            'The shipped package must not enable the sensitivity subsample'
        );
        assertSame(
            (int) $sensitivity['particleCount'],
            (int) $sensitivity['particlesUsed'],
            'The sensitivity must integrate the whole post-evidence particle set'
        );
        assertSame(
            'exact-weighted-all-particles',
            (string) $sensitivity['integrationMethod'],
            'The integration method must be declared'
        );
        assertTrue(
            !str_contains((string) $sensitivity['method'], '48-point'),
            'The method must not describe the retired 48-point quadrature'
        );
    },

    'improvements 6: a treatment is evaluated on the latent component, not the capped loss' => function (): void {
        $vectors = [
            'meta' => ['iterations' => 2, 'thresholds' => []],
            'scenarios' => [[
                'code' => 'S1',
                'name' => 'Ransomware',
                'shortLabel' => 'Ransomware',
                'losses' => [600000000.0, 600000000.0],
                'events' => [
                    [['loss' => 6.0e8, 'primary' => 5.0e8, 'secondary' => 0.0, 'primaryRaw' => 6.0e8, 'secondaryRaw' => 0.0]],
                    [['loss' => 6.0e8, 'primary' => 5.0e8, 'secondary' => 0.0, 'primaryRaw' => 6.0e8, 'secondaryRaw' => 0.0]],
                ],
                'materialRates' => [100.0, 100.0],
                'frequencyUniforms' => [0.5, 0.5],
                'clamps' => ['lossMagnitude' => ['min' => 1000.0, 'max' => 5.0e8]],
            ]],
        ];
        $treatments = [[
            'id' => 'latent-clip',
            'mechanismGroup' => 'endpoint',
            'applicableScenarios' => ['S1'],
            'interactionDefaults' => ['sameGroupIndependentCoverage' => 1.0],
        ]];
        $effects = ['effects' => ['latent-clip' => ['frequency' => null, 'magnitude' => 0.5]], 'series' => []];

        $scenario = (array) qk_decision_scenario_factors($vectors, $treatments, $effects, [])['byScenario']['S1'];

        assertSame('latent-component', $scenario['latentBasis'], 'The latent component must be used when present');
        // clip(0.5 x 6.0e8) = 3.0e8 against a booked baseline of 6.0e8, so kappa = 0.5. Applying the
        // factor to the already capped 5.0e8 would have produced 0.4167 instead.
        assertRelativeClose(
            0.5,
            (float) $scenario['kappa'],
            1.0e-9,
            'The counterfactual must be clip(f x latent), not f x clip(latent) (M-9)'
        );

        $legacy = $vectors;
        unset(
            $legacy['scenarios'][0]['events'][0][0]['primaryRaw'],
            $legacy['scenarios'][0]['events'][1][0]['primaryRaw']
        );
        $legacyFactors = qk_decision_scenario_factors($legacy, $treatments, $effects, []);
        assertSame(
            'factor-on-capped-component',
            $legacyFactors['byScenario']['S1']['latentBasis'],
            'A missing latent value must be disclosed as an approximation'
        );
        assertTrue($legacyFactors['notes'] !== [], 'A missing latent value must produce a disclosure note');
    },

    'improvements 6: a treatment stream cannot be shifted by another treatment' => function (): void {
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);
        $definition = static fn (string $id): array => [
            'id' => $id,
            'version' => '1.0',
            'causalEffects' => ['magnitude' => ['min' => 0.1, 'mostLikely' => 0.3, 'max' => 0.6]],
        ];

        $alone = qk_decision_realise_effects([$definition('alpha')], 424242, 8, $inference);
        $together = qk_decision_realise_effects(
            [$definition('alpha'), $definition('beta'), $definition('gamma')],
            424242,
            8,
            $inference
        );

        assertSame(
            $alone['series']['alpha']['magnitude'],
            $together['series']['alpha']['magnitude'],
            'Adding another treatment must not change an existing realised effect (M-9)'
        );
        assertTrue(
            $alone['draws'][0]['seed'] !== $together['draws'][1]['seed'],
            'Each treatment must own a distinct stream seed'
        );
    },

    'improvements 6: secondary component levers use the recorded uniform and latent magnitude' => function (): void {
        $event = [
            'loss' => 150000.0,
            'primary' => 100000.0,
            'secondary' => 50000.0,
            'primaryRaw' => 100000.0,
            'secondaryRaw' => 60000.0,
            'secondaryUniform' => 0.4,
            'secondaryProbability' => 0.5,
        ];
        $vectors = [
            'meta' => ['iterations' => 2, 'thresholds' => []],
            'scenarios' => [[
                'code' => 'S1',
                'name' => 'Ransomware',
                'shortLabel' => 'Ransomware',
                'losses' => [150000.0, 150000.0],
                'events' => [[$event], [$event]],
                'materialRates' => [100.0, 100.0],
                'frequencyUniforms' => [0.5, 0.5],
                'inputExpectations' => ['secondaryLossProbability' => 0.5],
                'clamps' => ['lossMagnitude' => ['min' => 1000.0, 'max' => 5.0e8]],
            ]],
        ];
        $treatment = static fn (string $id): array => [[
            'id' => $id,
            'mechanismGroup' => 'response',
            'applicableScenarios' => ['S1'],
            'interactionDefaults' => ['sameGroupIndependentCoverage' => 1.0],
        ]];
        $effects = static fn (string $id, array $effect): array => [
            'effects' => [$id => $effect],
            'series' => [],
        ];

        $secondaryProbability = (array) qk_decision_scenario_factors(
            $vectors,
            $treatment('secondary-probability'),
            $effects('secondary-probability', [
                'frequency' => null,
                'primaryMagnitude' => null,
                'secondaryProbability' => 0.5,
                'secondaryMagnitude' => null,
            ]),
            []
        )['byScenario']['S1'];
        // q is halved from 0.5 to 0.25; the recorded uniform 0.4 therefore removes the secondary
        // component instead of drawing a new uncorrelated occurrence.
        assertRelativeClose(100000.0 / 150000.0, (float) $secondaryProbability['kappa'], 1.0e-12, 'A secondary-probability lever must reuse the recorded Bernoulli uniform');
        assertSame(
            'common-bernoulli-uniform-and-latent-secondary-magnitude',
            $secondaryProbability['secondaryCounterfactualBasis'],
            'The secondary counterfactual basis must be disclosed'
        );

        $secondaryMagnitude = (array) qk_decision_scenario_factors(
            $vectors,
            $treatment('secondary-magnitude'),
            $effects('secondary-magnitude', [
                'frequency' => null,
                'primaryMagnitude' => null,
                'secondaryProbability' => null,
                'secondaryMagnitude' => 0.5,
            ]),
            []
        )['byScenario']['S1'];
        // The latent magnitude is 60000, so a 50% reduction leaves 30000 rather than scaling the
        // booked 50000 component or moving primary loss.
        assertRelativeClose(130000.0 / 150000.0, (float) $secondaryMagnitude['kappa'], 1.0e-12, 'A secondary-magnitude lever must scale only the latent secondary component');

        $frequencyOnly = (array) qk_decision_scenario_factors(
            $vectors,
            $treatment('frequency-only'),
            $effects('frequency-only', [
                'frequency' => 0.5,
                'primaryMagnitude' => null,
                'secondaryProbability' => null,
                'secondaryMagnitude' => null,
            ]),
            []
        )['byScenario']['S1'];
        assertTrue(
            abs((float) $frequencyOnly['kappa'] - (float) $secondaryMagnitude['kappa']) > 1.0e-12,
            'Frequency-only and secondary-only treatments must produce distinct kappa values'
        );

        $noopEffect = [
            'frequency' => 0.0,
            'primaryMagnitude' => 0.0,
            'secondaryProbability' => 0.0,
            'secondaryMagnitude' => 0.0,
        ];
        $first = qk_decision_scenario_factors($vectors, $treatment('noop'), $effects('noop', $noopEffect), []);
        $second = qk_decision_scenario_factors($vectors, $treatment('noop'), $effects('noop', $noopEffect), []);
        assertSame($first, $second, 'A no-op treatment must leave every factor and kappa bit-identical');
        assertRelativeClose(1.0, (float) $first['byScenario']['S1']['kappa'], 1.0e-12, 'A no-op treatment must not change loss');
    },

    'improvements 6: replay identity covers the whole package and the runtime parameters' => function () use ($qkImprov6Assessment): void {
        $meta = (array) $qkImprov6Assessment()['meta'];

        assertSame(
            1,
            preg_match('/^[0-9a-f]{64}$/', (string) $meta['replayDigestExact']),
            'The exact digest must be a SHA-256 hex string'
        );
        assertSame(
            1,
            preg_match('/^[0-9a-f]{64}$/', (string) $meta['parametersHash']),
            'The complete parameter artifact hash must be a SHA-256 hex string'
        );
        assertSame(
            1,
            preg_match('/^[0-9a-f]{64}$/', (string) $meta['parametersCalculationHash']),
            'The calculation-relevant parameter hash must be a SHA-256 hex string'
        );
        assertSame(
            1,
            preg_match('/^[0-9a-f]{64}$/', (string) $meta['parametersProvenanceHash']),
            'The provenance parameter hash must be a SHA-256 hex string'
        );
        assertSame(
            'parametersCalculationHash',
            (string) ($meta['parameterHashBasis']['deterministicSeedUses'] ?? ''),
            'The deterministic seed must declare that it uses the calculation projection'
        );
        assertNotSame(
            (string) $meta['parametersHash'],
            (string) $meta['parametersCalculationHash'],
            'The complete artifact hash and calculation projection hash must be distinct concepts'
        );
        assertSame(
            1,
            preg_match('/^[0-9a-f]{64}$/', (string) $meta['inference']['packageDigest']),
            'The package digest must be a SHA-256 hex string'
        );
        assertTrue(
            $meta['inference']['packageDigest'] !== $meta['inference']['referencePackageHash'],
            'The package digest must not be the single-file reference hash (M-10)'
        );
        assertSame('all-manifest-hashes', $meta['inference']['packageHashBasis'], 'The digest basis must be explicit');
        assertSame('QKE-2.5.0', $meta['algorithmVersion'], 'The algorithm version must be part of the identity');
        assertSame(
            '{seed}|scenario|{code}|{algorithmVersion}',
            $meta['rngStreams']['spec'],
            'The stream specification must travel with the response'
        );
        assertSame(
            [
                'evidence',
                'S1', 'S2', 'S3', 'S4', 'S5',
                'S1|secondary-magnitude', 'S2|secondary-magnitude', 'S3|secondary-magnitude',
                'S4|secondary-magnitude', 'S5|secondary-magnitude',
            ],
            $meta['rngStreams']['streams'],
            'Every stream the engine uses must be declared'
        );
        assertSame(
            'full-precision-deterministic-subset',
            $meta['digestScope']['replayDigestExact'],
            'The exact digest scope must be documented in the payload'
        );
    },
];
