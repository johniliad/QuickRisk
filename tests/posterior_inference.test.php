<?php

declare(strict_types=1);

/** Posterior inference, evidence update and integrity tests for FAIR-QK-2.0. */

return [
    'posterior: object-local MT19937 matches PHP reference output' => function (): void {
        $generator = new QkMt19937(20261029);
        assertSame(1564096012, $generator->nextInt31(), 'The first MT19937 value must match PHP');
        assertSame(139650638, $generator->nextInt31(), 'The second MT19937 value must match PHP');

        mt_srand(20261029, MT_RAND_MT19937);
        $reference = [mt_rand(), mt_rand()];
        $local = new QkMt19937(20261029);
        assertSame($reference, [$local->nextInt31(), $local->nextInt31()], 'The sequence must remain compatible');
    },

    'posterior: Poisson sampler has the configured mean and ordered quantiles' => function (): void {
        $rng = new QkDistributions(4242);
        $total = 0;
        for ($draw = 0; $draw < 20000; $draw++) {
            $total += $rng->samplePoisson(4.5);
        }
        assertRelativeClose(4.5, $total / 20000, 0.04, 'The Poisson mean must converge');
        $previous = -1;
        foreach ([0.01, 0.1, 0.5, 0.9, 0.99] as $probability) {
            $value = QkDistributions::poissonQuantile($probability, 4.5);
            assertTrue($value >= $previous, 'The Poisson quantile must be monotone');
            $previous = $value;
        }
    },

    'posterior: the organisation-size answer selects its own reference-class posterior' => function (): void {
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);

        $classes = [
            'MICRO_1_9' => 'micro',
            'SMALL_10_49' => 'small',
            'MEDIUM_50_249' => 'medium',
            'LARGE_250_999' => 'large',
            'VERY_LARGE_1000_PLUS' => 'large_enterprise',
            'UNKNOWN' => 'unknown',
        ];

        $attackRates = [];
        foreach ($classes as $sizeCode => $class) {
            assertSame(
                $class,
                $inference->referenceClass($sizeCode),
                'The size answer must map to its reference class (' . $sizeCode . ')'
            );

            // The draw accessors take a class. Passing a class name must not be re-mapped through
            // referenceClass(), which only understands the QP9 employee codes and would answer "unknown".
            $byClass = $inference->draw($class, 0);
            $byCode = $inference->draw($sizeCode, 0);
            assertSame(
                (float) $byCode['attackRate'],
                (float) $byClass['attackRate'],
                'draw() must honour a class name as well as a size code (' . $class . ')'
            );
            assertSame(
                (float) $inference->referenceClassModel($sizeCode)['prevalence']['mean'],
                (float) $inference->referenceClassModel($class)['prevalence']['mean'],
                'referenceClassModel() must honour a class name and a size code alike'
            );
            assertSame(
                $inference->drawCount($class),
                $inference->drawCount($sizeCode),
                'drawCount() must honour a class name as well as a size code'
            );

            $attackRates[$class] = round((float) $byClass['attackRate'], 9);
        }

        assertGreaterThan(
            1,
            count(array_unique($attackRates)),
            'Different reference classes must not collapse onto a single posterior file'
        );
    },

    'posterior: a larger organisation does not inherit the smallest class posterior' => function (): void {
        $seed = 20261126;
        $iterations = 1000;
        $micro = qk_test_calculate(qk_test_payload(qk_test_profile(['QP9' => 'MICRO_1_9'])), $seed, $iterations);
        $enterprise = qk_test_calculate(qk_test_payload(qk_test_profile(['QP9' => 'VERY_LARGE_1000_PLUS'])), $seed, $iterations);

        assertGreaterThan(
            (float) $micro['portfolio']['expectedAnnualLoss'],
            (float) $enterprise['portfolio']['expectedAnnualLoss'],
            'An organisation above EUR1bn must be priced above the smallest reference class'
        );
        assertGreaterThan(
            (float) $micro['scenarios'][0]['inputs']['threatEventFrequency']['mean'],
            (float) $enterprise['scenarios'][0]['inputs']['threatEventFrequency']['mean'],
            'The threat-event rate must follow the selected reference class'
        );
    },

    'posterior: the validated package activates with version and evidence provenance' => function (): void {
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);
        assertTrue($inference->isActive(), 'The generated reference package must activate');
        $metadata = $inference->metadata();
        assertSame('posterior-reference-class', (string) $metadata['mode'], 'The posterior mode must be declared');
        assertSame('reference-fit-checks-passed', (string) $metadata['status'], 'The validation status must be declared');
        assertTrue((string) $metadata['evidencePackageVersion'] !== '', 'The evidence package must be versioned');
        assertTrue((array) $metadata['evidenceSources'] !== [], 'The evidence sources must be listed');
        assertTrue((string) $metadata['knownValidationGap'] !== '', 'The validation gap must be disclosed');
    },

    'posterior: likelihood weighting reports effective sample size' => function (): void {
        $draws = [
            ['attackRate' => 0.1, 'materialProbability' => 0.2],
            ['attackRate' => 0.5, 'materialProbability' => 0.4],
            ['attackRate' => 1.0, 'materialProbability' => 0.6],
            ['attackRate' => 2.0, 'materialProbability' => 0.8],
        ];
        $rng = new QkDistributions(9);
        $unchanged = QkBayesianUpdater::update($draws, null, 10, $rng);
        assertFalse((bool) $unchanged['metadata']['evidenceUsed'], 'No count must mean no likelihood update');
        $updated = QkBayesianUpdater::update($draws, 3, 10, $rng);
        assertTrue((bool) $updated['metadata']['evidenceUsed'], 'A supplied count must update the posterior');
        assertSame(3, (int) $updated['metadata']['materialLossEventCount'], 'The supplied count must be reported');
        assertTrue((float) $updated['metadata']['effectiveSampleSize'] > 0.0, 'ESS must be positive');
        assertCount(10, $updated['draws'], 'The update must resample the requested number of draws');
    },

    'posterior: optional evidence changes the reported posterior and discloses ESS' => function (): void {
        $payload = qk_test_payload(qk_test_profile());
        $payload['organisationEvidence'] = ['materialLossEventCount' => 5];
        $response = qk_test_calculate($payload, 1234, 1000);
        $update = $response['meta']['inference']['evidenceUpdate'];
        assertTrue((bool) $update['evidenceUsed'], 'The evidence update must be declared');
        assertSame(5, (int) $update['materialLossEventCount'], 'The evidence count must be returned');
        assertTrue((float) $update['effectiveSampleSize'] > 0.0, 'The ESS must be returned');
        assertTrue(is_finite((float) $response['portfolio']['expectedAnnualLoss']), 'The updated loss must be finite');
    },

    'posterior: zero material events is accepted as evidence' => function (): void {
        $payload = qk_test_payload(qk_test_profile());
        $payload['organisationEvidence'] = ['materialLossEventCount' => 0];
        $response = qk_test_calculate($payload, 1234, 1000);
        assertTrue(
            (bool) $response['meta']['inference']['evidenceUpdate']['evidenceUsed'],
            'A zero count must be treated as observed evidence'
        );
        assertSame(
            0,
            (int) $response['meta']['inference']['evidenceUpdate']['materialLossEventCount'],
            'The zero count must be preserved'
        );
    },

    'posterior: joint portfolio percentiles are simulated from annual totals' => function (): void {
        $response = qk_test_calculate(qk_test_payload(qk_test_profile()), 5678, 1000);
        assertTrue((bool) $response['meta']['jointPercentilesAvailable'], 'Joint percentiles must be available');
        assertTrue((float) $response['portfolio']['p90'] >= 0.0, 'The portfolio P90 must be finite');
        assertTrue(
            (float) $response['portfolio']['p90'] <= (float) $response['portfolio']['maximum'],
            'The portfolio P90 must lie inside the simulated maximum'
        );
        assertTrue(isset($response['portfolio']['thresholdIntervals']), 'Portfolio threshold intervals must be reported');
    },

    'posterior: Wilson diagnostics describe small exceedance counts' => function (): void {
        $zero = QkPercentile::exceedanceDiagnostics(0, 1000);
        assertTrue((float) $zero['lower'] >= 0.0 && (float) $zero['lower'] < 1.0e-12, 'Zero successes must have a zero lower bound');
        assertTrue((float) $zero['upper'] > 0.0, 'Zero successes must have a positive upper bound');
        assertFalse((bool) $zero['sufficientCount'], 'Zero successes must warn about precision');
        $ten = QkPercentile::exceedanceDiagnostics(10, 1000);
        assertTrue((bool) $ten['sufficientCount'], 'Ten successes must meet the warning threshold');
        assertSame('iid-bernoulli-simulated-years', (string) ($ten['intervalBasis'] ?? ''), 'Wilson intervals must declare their sampling basis');
        assertTrue((float) $ten['lower'] <= (float) $ten['estimate'], 'The interval must contain the estimate');
        assertTrue((float) $ten['estimate'] <= (float) $ten['upper'], 'The interval must contain the estimate');
    },

    'posterior: treatment effects are integrated across iteration series' => function (): void {
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);
        $treatments = [qk_decision_curated_treatment('edr')];
        $realised = qk_decision_realise_effects($treatments, 20261124, 20, $inference);
        assertCount(20, $realised['series']['edr']['frequency'], 'A frequency effect series must be retained');
        assertCount(20, $realised['series']['edr']['magnitude'], 'A magnitude effect series must be retained');
        assertTrue(
            count(array_unique($realised['series']['edr']['frequency'])) > 1,
            'The treatment effect must not be one fixed draw'
        );
        $public = qk_decision_public_effects($realised);
        assertFalse(isset($public['series']), 'Server-only effect series must not be published');
    },

    'posterior: scenario impact scale differentiates ransomware from denial-of-service' => function (): void {
        $response = qk_test_calculate(qk_test_payload(qk_test_profile(['QP1' => '10_50M', 'QP8' => '25_100K'])));
        $ransomware = (float) qk_test_scenario($response, 'S1')['statistics']['expectedLossMagnitude'];
        $ddos = (float) qk_test_scenario($response, 'S5')['statistics']['expectedLossMagnitude'];

        assertGreaterThan(
            $ddos * 1.3,
            $ransomware,
            'Ransomware must carry its documented higher consequence than denial-of-service'
        );
    },

    'posterior: per-event severity is the mean over material events, not the annual total' => function (): void {
        $response = qk_test_calculate(qk_test_payload(qk_test_profile(['QP1' => '10_50M', 'QP8' => '25_100K'])));
        $scenario = qk_test_scenario($response, 'S1');
        $perEvent = (float) $scenario['statistics']['expectedLossMagnitude'];
        $annual = (float) $scenario['statistics']['expectedAnnualLoss'];
        $rate = (float) $scenario['statistics']['expectedLossEventFrequency'];

        assertGreaterThan(
            $annual,
            $perEvent,
            'One material event must cost more than the expected annual total when fewer than one event occurs per year'
        );
        assertRelativeClose(
            $perEvent,
            $rate > 0.0 ? $annual / $rate : 0.0,
            0.05,
            'The per-event mean must equal the annual mean divided by the material event rate'
        );
        assertRelativeClose(
            $perEvent,
            (float) $scenario['inputs']['lossMagnitudeAnchor']['mean'],
            0.10,
            'The event-severity input summary must report the per-event mean'
        );
    },

    'posterior: the disruption-cost anchor enters with the published elasticity' => function (): void {
        $inference = QkInferenceRepository::load(qk_config(), qk_test_model());
        $questionnaire = $inference->questionnaireModel();
        assertSame(1.0, (float) ($questionnaire['qp8Elasticity'] ?? 0.0), 'CAL-3.4 must continue publishing a linear QP8 elasticity');

        $low = qk_test_calculate(qk_test_payload(qk_test_profile(['QP1' => '10_50M', 'QP8' => 'LT25K'])));
        $high = qk_test_calculate(qk_test_payload(qk_test_profile(['QP1' => '10_50M', 'QP8' => '25_100K'])));
        $lowLoss = (float) $low['portfolio']['expectedAnnualLoss'];
        $highLoss = (float) $high['portfolio']['expectedAnnualLoss'];
        $ratio = $lowLoss > 0.0 ? $highLoss / $lowLoss : INF;

        assertGreaterThan($lowLoss, $highLoss, 'A higher reported daily cost must still raise exposure');
        assertGreaterThan(1.0, $ratio, 'The higher daily-cost band must raise total exposure');
        assertGreaterThan($ratio, 3.75, 'CAL-3.4 additive response and secondary-consequence costs mean total exposure must rise by less than the raw anchor-mode ratio');
    },

    'posterior: an unknown anchor follows the disclosed size-derived fallback mean' => function (): void {
        $reported = qk_test_calculate(qk_test_payload(qk_test_profile(['QP1' => '10_50M', 'QP8' => 'LT25K'])));
        $derived = qk_test_calculate(qk_test_payload(qk_test_profile(['QP1' => '10_50M', 'QP8' => 'UNKNOWN'])));
        $reportedLoss = (float) $reported['portfolio']['expectedAnnualLoss'];
        $derivedLoss = (float) $derived['portfolio']['expectedAnnualLoss'];
        $ratio = $reportedLoss > 0.0 ? $derivedLoss / $reportedLoss : INF;

        assertGreaterThan($reportedLoss, $derivedLoss, 'An unknown anchor must not price below the lowest reported band');
        assertGreaterThan(1.0, $ratio, 'The size-derived fallback must raise total exposure relative to the lowest reported band');
        assertGreaterThan($ratio, 22.4, 'CAL-3.4 additive response and secondary-consequence costs mean total exposure must rise by less than the raw fallback-anchor ratio');
    },

    'posterior: an unknown anchor follows the organisation-size modifier' => function (): void {
        $small = qk_test_calculate(qk_test_payload(qk_test_profile(['QP1' => 'LT10M', 'QP8' => 'UNKNOWN'])));
        $large = qk_test_calculate(qk_test_payload(qk_test_profile(['QP1' => 'GT1B', 'QP8' => 'UNKNOWN'])));

        assertGreaterThan(
            (float) $small['portfolio']['expectedAnnualLoss'],
            (float) $large['portfolio']['expectedAnnualLoss'],
            'The derived anchor must grow with the organisation-size band'
        );
    },

    'posterior: the evidence count moves the posterior in the right direction' => function (): void {
        $zeroPayload = qk_test_payload(qk_test_profile());
        $zeroPayload['organisationEvidence'] = ['materialLossEventCount' => 0];
        $fivePayload = qk_test_payload(qk_test_profile());
        $fivePayload['organisationEvidence'] = ['materialLossEventCount' => 5];
        $seed = 4321;
        $iterations = 2000;
        $zero = qk_test_calculate($zeroPayload, $seed, $iterations);
        $five = qk_test_calculate($fivePayload, $seed, $iterations);

        assertGreaterThan(
            (float) $zero['portfolio']['expectedAnnualLoss'],
            (float) $five['portfolio']['expectedAnnualLoss'],
            'Five observed material events must price above a reported zero'
        );
    },
    'posterior: secondary loss is an independent per-event SLEF and SLM draw' => function (): void {
        $response = qk_test_calculate(qk_test_payload(qk_test_profile(['QP1' => '10_50M', 'QP8' => '25_100K'])), 20261126, 5000);
        $statistics = qk_test_scenario($response, 'S1')['statistics'];
        $slef = (float) $statistics['expectedSecondaryLossFrequency'];
        $slm = (float) $statistics['expectedSecondaryLossPerSecondaryEvent'];
        $perEvent = (float) $statistics['expectedLossMagnitude'];

        assertTrue($slef > 0.2 && $slef < 0.6, 'S1 SLEF must sit inside the documented scenario band (got ' . $slef . ')');
        assertGreaterThan(0.0, $slm, 'The secondary magnitude must be positive when SLEF is positive');
        assertGreaterThan($slm, $perEvent * 2.0, 'SLM must stay within twice the whole-event magnitude');
        assertTrue(
            (float) $statistics['secondaryLossShare'] > 0.0 && (float) $statistics['secondaryLossShare'] < 0.8,
            'The secondary share must be a genuine share of annual loss'
        );
    },

    'posterior: SLEF follows the sensitive-information answer' => function (): void {
        $previous = -1.0;
        foreach (['LIMITED', 'SIGNIFICANT', 'CRITICAL'] as $answer) {
            $response = qk_test_calculate(
                qk_test_payload(qk_test_profile(['QP1' => '10_50M', 'QP8' => '25_100K', 'QP4' => $answer])),
                20261126,
                4000
            );
            $slef = (float) qk_test_scenario($response, 'S1')['statistics']['expectedSecondaryLossFrequency'];
            assertGreaterThan($previous, $slef, 'Higher sensitive-information exposure must raise SLEF (' . $answer . ')');
            $previous = $slef;
        }
    },

    'posterior: the severity tail is not thinner than the declared sigma floor' => function (): void {
        $response = qk_test_calculate(qk_test_payload(qk_test_profile(['QP1' => '10_50M', 'QP8' => 'LT25K'])), 20261126, 4000);
        $summary = qk_test_scenario($response, 'S1')['inputs']['lossMagnitudeAnchor'];
        $mean = (float) $summary['mean'];
        $deviation = (float) $summary['standardDeviation'];

        assertGreaterThan(0.0, $mean, 'The per-event severity mean must be positive');
        // sigma = 0.75 corresponds to a coefficient of variation near 0.85; the pre-CAL-2.3
        // magnitude sat near 0.5, so a 0.6 floor distinguishes the two behaviours.
        assertGreaterThan(0.6, $deviation / $mean, 'The severity coefficient of variation must respect the sigma floor');
    },

    'posterior: the portfolio rate is preserved on every posterior draw' => function (): void {
        // Every frequency factor is at its neutral value (QP3 SIGNIFICANT = 1.00, QP5 HIGH = 1.00,
        // every likelihood POSSIBLE = 1.00), so the five scenario rates must add up to exactly
        // attackRate x exposure on every draw. The pre-CAL-2.5 arithmetic-mean normalisation left
        // the ratio anywhere between 0.42 and 2.06.
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);
        $profile = qk_test_profile(['QP3' => 'SIGNIFICANT', 'QP5' => 'HIGH']);
        $answers = qk_test_scenario_answers('POSSIBLE', 'SIGNIFICANT');
        $rates = new ReflectionMethod(QkPosteriorEngine::class, 'scenarioRateFactors');
        $parameters = new ReflectionMethod(QkPosteriorEngine::class, 'scenarioParameters');
        $class = $inference->referenceClass($profile['QP9']);

        for ($index = 0; $index < 50; $index++) {
            $draw = $inference->draw($class, $index);
            $factors = $rates->invoke(null, $model, $inference, $profile, $answers, $draw);
            $total = 0.0;
            foreach ($model->scenarioOrder() as $code) {
                $scenario = $parameters->invoke(
                    null,
                    $model,
                    $inference,
                    $profile,
                    (array) ($answers[$code] ?? []),
                    $code,
                    $draw,
                    $factors
                );
                $total += (float) $scenario['attackRate'];
            }
            $ratio = $total / (float) $draw['attackRate'];
            assertRelativeClose(1.0, $ratio, 1.0e-9, 'The portfolio rate must equal attackRate on every draw');
        }
    },

    'posterior: an unknown likelihood widens without moving the total rate' => function (): void {
        // Mean-preserving widening in log space: the scenario level keeps its expectation while
        // the tail widens, and the portfolio total is untouched.
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);
        $profile = qk_test_profile(['QP3' => 'SIGNIFICANT', 'QP5' => 'HIGH']);
        $known = qk_test_scenario_answers('POSSIBLE', 'SIGNIFICANT');
        $unknown = $known;
        $unknown['S1'][(string) $model->scenario('S1')['likelihoodQuestion']['code']] = 'UNKNOWN';
        $rates = new ReflectionMethod(QkPosteriorEngine::class, 'scenarioRateFactors');
        $parameters = new ReflectionMethod(QkPosteriorEngine::class, 'scenarioParameters');
        $class = $inference->referenceClass($profile['QP9']);

        $knownLevel = 0.0;
        $unknownLevel = 0.0;
        $knownTotal = 0.0;
        $unknownTotal = 0.0;
        for ($index = 0; $index < 200; $index++) {
            $draw = $inference->draw($class, $index);
            $knownFactors = $rates->invoke(null, $model, $inference, $profile, $known, $draw);
            $unknownFactors = $rates->invoke(null, $model, $inference, $profile, $unknown, $draw);
            foreach ($model->scenarioOrder() as $code) {
                $k = $parameters->invoke(null, $model, $inference, $profile, (array) $known[$code], $code, $draw, $knownFactors);
                $u = $parameters->invoke(null, $model, $inference, $profile, (array) $unknown[$code], $code, $draw, $unknownFactors);
                $knownTotal += (float) $k['attackRate'];
                $unknownTotal += (float) $u['attackRate'];
                if ($code === 'S1') {
                    $knownLevel += (float) $k['attackRate'];
                    $unknownLevel += (float) $u['attackRate'];
                }
            }
        }

        assertRelativeClose(
            1.0,
            $unknownTotal / $knownTotal,
            // The widening is mean-preserving in expectation; over a finite particle set the
            // average carries sampling error, so the assertion is statistical, not exact.
            0.01,
            'An Unknown likelihood must not move the expected portfolio total rate'
        );
        assertRelativeClose(
            1.0,
            $unknownLevel / $knownLevel,
            0.02,
            'The mean-preserving widening must keep the scenario level within 2%'
        );
    },

    'posterior: the sensitivity analysis responds to the incident evidence' => function (): void {
        // Re-reading the raw package made the sensitivity blind to the evidence: counts 0 and 1000
        // returned an identical baseline of 415839.9535971966.
        $model = qk_test_model();
        $inference = QkInferenceRepository::load(qk_config(), $model);
        $payload = QkValidation::validatePayload($model, qk_test_payload(qk_test_profile()));
        $zero = $payload;
        $zero['organisationEvidence'] = ['materialLossEventCount' => 0];
        $high = $payload;
        $high['organisationEvidence'] = ['materialLossEventCount' => 1000];

        $zeroResponse = QkPosteriorEngine::calculateAssessment($model, $inference, $zero, 4242, 2000);
        $highResponse = QkPosteriorEngine::calculateAssessment($model, $inference, $high, 4242, 2000);
        $zeroBaseline = (float) $zeroResponse['portfolio']['sensitivity']['baselineExpectedAnnualLoss'];
        $highBaseline = (float) $highResponse['portfolio']['sensitivity']['baselineExpectedAnnualLoss'];

        assertTrue($zeroBaseline > 0.0, 'The sensitivity baseline must be positive');
        assertGreaterThan($zeroBaseline * 1.05, $highBaseline, 'A high incident count must raise the baseline');
        assertFalse(
            (bool) $highResponse['portfolio']['sensitivity']['ignoresEvidence'],
            'The sensitivity must declare that it uses the evidence update'
        );
    },

    'posterior: a reference-class alternative is reassessed on its own particles' => function (): void {
        // QP9 selects the employee-count class. Re-weighting the current class's particles made every
        // option identical (spread ratio 1), which read as "employee count does not matter" (P1-6).
        $response = qk_test_calculate(qk_test_payload(qk_test_profile()), 20261124, 2000);
        $sensitivity = (array) $response['portfolio']['sensitivity'];

        assertSame(
            'fixed-posterior-intervention',
            (string) $sensitivity['mode'],
            'The sensitivity must declare its mode'
        );
        assertSame(
            'reassessed-on-own-particles-and-reconditioned',
            (string) $sensitivity['referenceClassAlternatives'],
            'The reference-class alternatives must be declared as reassessments'
        );

        $classFactor = null;
        foreach ((array) $sensitivity['factors'] as $factor) {
            if ((string) $factor['questionCode'] === 'QP9') {
                $classFactor = $factor;
                break;
            }
        }

        // The class factor may fall outside the reported top-N truncation, so it is checked when
        // present; the declared mode above holds either way.
        if ($classFactor !== null) {
            assertGreaterThan(
                1.0,
                (float) $classFactor['spreadRatio'],
                'Different employee-count classes must not give an identical expected loss'
            );
            assertTrue(
                (float) $classFactor['lowExpectedAnnualLoss'] !== (float) $classFactor['highExpectedAnnualLoss'],
                'The class alternatives must produce distinct values'
            );
        }
    },

    'posterior: the sensitivity baseline reconciles with the simulated mean' => function (): void {
        $response = qk_test_calculate(qk_test_payload(qk_test_profile()), 20261124, 20000);
        $baseline = (float) $response['portfolio']['sensitivity']['baselineExpectedAnnualLoss'];
        $mean = (float) $response['portfolio']['expectedAnnualLoss'];

        assertGreaterThan(0.0, $baseline, 'The baseline must be positive');
        assertRelativeClose(
            $mean,
            $baseline,
            0.10,
            'The analytic baseline must reconcile with the simulated portfolio mean'
        );
    },

    'posterior: the replay digest is stable while the timestamp is declared volatile' => function (): void {
        $payload = qk_test_payload(qk_test_profile());
        $first = qk_test_calculate($payload, 20261201, 1000);
        $second = qk_test_calculate($payload, 20261201, 1000);

        assertSame(
            (string) $first['meta']['replayDigest'],
            (string) $second['meta']['replayDigest'],
            'The same inputs and seed must produce the same replay digest'
        );
        assertSame(
            ['calculatedAt'],
            array_values((array) $first['meta']['volatileFields']),
            'The wall-clock field must be declared volatile'
        );
        assertSame(
            (int) $first['meta']['inference']['drawCount'],
            (int) $first['meta']['distinctParameterDraws'],
            'The distinct particle count must be the package particle set, not the iteration count (M-3)'
        );
        $different = qk_test_calculate($payload, 20261202, 1000);
        assertTrue(
            (string) $different['meta']['replayDigest'] !== (string) $first['meta']['replayDigest'],
            'A different seed must change the replay digest'
        );
    },

    'posterior: a fixed seed reproduces the posterior assessment exactly' => function (): void {
        $payload = qk_test_payload(qk_test_profile(['QP1' => '10_50M', 'QP8' => '25_100K']));
        $first = qk_test_calculate($payload, 777001, 2000);
        $second = qk_test_calculate($payload, 777001, 2000);

        assertSame(
            (float) $first['portfolio']['expectedAnnualLoss'],
            (float) $second['portfolio']['expectedAnnualLoss'],
            'The same seed and inputs must reproduce the portfolio mean exactly'
        );
        assertSame(
            (float) $first['scenarios'][0]['statistics']['p90'],
            (float) $second['scenarios'][0]['statistics']['p90'],
            'The same seed and inputs must reproduce the scenario P90 exactly'
        );
    },

    'posterior: an unusable inference package fails closed by default' => function (): void {
        [$model, $inference, $target] = qk_test_broken_inference('error');
        $payload = QkValidation::validatePayload($model, qk_test_payload(qk_test_profile()));

        assertFalse($inference->isActive(), 'A tampered package must not activate');
        assertSame(
            'INFERENCE_PACKAGE_INVALID',
            $inference->loadError(),
            'The failure must be reported as a stable code, not a path or exception message'
        );
        assertFalse($inference->allowsLegacyFallback(), 'The default policy must not allow a silent fallback');

        $threw = false;
        try {
            QkRiskEngine::calculateAssessment($model, $inference, $payload, 1234, 1000);
        } catch (QkModelException $exception) {
            $threw = true;
            assertSame(
                'INFERENCE_UNAVAILABLE',
                $exception->getMessage(),
                'The failure must be a model-unavailable error, which the handler maps to 503'
            );
        }
        assertTrue($threw, 'An unusable package must not silently produce a different quantity');

        qk_test_cleanup_inference($target);
    },

    'posterior: the legacy engine is reachable only when the deployment asks for it' => function (): void {
        [$model, $inference, $target] = qk_test_broken_inference('legacy');
        $payload = QkValidation::validatePayload($model, qk_test_payload(qk_test_profile()));

        assertTrue($inference->allowsLegacyFallback(), 'The explicit policy must permit the documented fallback');
        $response = QkRiskEngine::calculateAssessment($model, $inference, $payload, 1234, 1000);

        assertSame('legacy-heuristic', (string) $response['meta']['engine'], 'The response must state the engine');
        assertSame(
            'legacy-heuristic',
            (string) $response['meta']['inference']['mode'],
            'The fallback must remain explicit in the response'
        );
        assertFalse(
            (bool) $response['meta']['realisedAnnualTotalsModelled'],
            'The fallback must not claim realised annual totals'
        );

        qk_test_cleanup_inference($target);
    },

    'posterior: the response states which engine produced it and how evidence was used' => function (): void {
        $reference = qk_test_calculate(qk_test_payload(qk_test_profile()), 20261205, 1000);
        assertSame('posterior-reference-class', (string) $reference['meta']['engine'], 'The engine must be stated');
        assertSame(
            'reference-posterior',
            (string) $reference['meta']['evidenceStatus'],
            'Without evidence the reference posterior must be declared'
        );

        $compatiblePayload = qk_test_payload(qk_test_profile());
        $compatiblePayload['organisationEvidence'] = ['materialLossEventCount' => 3];
        $compatible = qk_test_calculate($compatiblePayload, 20261205, 1000);
        assertSame(
            'evidence-updated',
            (string) $compatible['meta']['evidenceStatus'],
            'Compatible evidence must be labelled as an update'
        );

        $collapsedPayload = qk_test_payload(qk_test_profile());
        $collapsedPayload['organisationEvidence'] = ['materialLossEventCount' => 1000];
        $collapsed = qk_test_calculate($collapsedPayload, 20261205, 1000);
        assertSame(
            'evidence-incompatible',
            (string) $collapsed['meta']['evidenceStatus'],
            'Collapsed weights must be disclosed, not only flagged in a nested boolean'
        );
    },

    'posterior: a supplied zero material rate is authoritative, not replaced' => function (): void {
        $draws = [['attackRate' => 2.0, 'materialProbability' => 0.5]];
        $compatible = QkBayesianUpdater::update($draws, 0, 1, new QkDistributions(1), [0.0]);
        assertSame(
            'evidence-updated',
            (string) $compatible['metadata']['evidenceStatus'],
            'A zero rate with a zero count is a compatible observation'
        );

        $threw = false;
        try {
            QkBayesianUpdater::update($draws, 3, 1, new QkDistributions(2), [0.0]);
        } catch (RuntimeException $exception) {
            $threw = true;
        }
        assertTrue(
            $threw,
            'A zero rate must not be silently replaced by attackRate x materiality when the count is positive'
        );
    },

    'posterior: the updater rejects a rate array that does not describe every draw' => function (): void {
        $threw = false;
        try {
            QkBayesianUpdater::update(
                [
                    ['attackRate' => 1.0, 'materialProbability' => 0.5],
                    ['attackRate' => 1.0, 'materialProbability' => 0.5],
                ],
                1,
                2,
                new QkDistributions(3),
                [0.4]
            );
        } catch (InvalidArgumentException $exception) {
            $threw = true;
        }
        assertTrue($threw, 'A supplied rate array must contain one rate per posterior draw');
    },

    'posterior: uncertainty is reported as separate epistemic and predictive quantities' => function (): void {
        $response = qk_test_calculate(qk_test_payload(qk_test_profile()), 20261203, 2000);
        $uncertainty = (array) ($response['portfolio']['uncertainty'] ?? []);

        assertTrue($uncertainty !== [], 'The uncertainty decomposition must be reported');
        foreach (
            [
                'conditionalMeanAnnualLoss',
                'epistemicStandardDeviation',
                'epistemicP10',
                'epistemicP90',
                'predictiveMeanAnnualLoss',
                'simulationStandardError',
                'distinctParticles',
            ] as $key
        ) {
            assertTrue(array_key_exists($key, $uncertainty), 'The decomposition must report ' . $key);
            assertTrue(is_finite((float) $uncertainty[$key]), $key . ' must be finite');
        }

        assertGreaterThan(
            0.0,
            (float) $uncertainty['conditionalMeanAnnualLoss'],
            'The conditional mean must be positive'
        );
        assertTrue(
            (float) $uncertainty['epistemicStandardDeviation'] >= 0.0,
            'The epistemic spread cannot be negative'
        );
        assertTrue(
            (float) $uncertainty['epistemicP10'] <= (float) $uncertainty['epistemicP90'],
            'The epistemic interval must be ordered'
        );
        assertSame(
            (int) $response['meta']['distinctParameterDraws'],
            (int) $uncertainty['distinctParticles'],
            'The reported distinct count must be the one the decomposition computed'
        );
        assertTrue(
            (int) $uncertainty['distinctParticles'] <= (int) $response['meta']['iterations'],
            'Distinct particles cannot exceed the iteration count'
        );
        assertRelativeClose(
            (float) $response['portfolio']['simulatedAnnualLossMean'],
            (float) $uncertainty['predictiveMeanAnnualLoss'],
            1.0e-12,
            'The predictive mean must be the raw simulated mean, distinct from the exact headline mean'
        );
        assertRelativeClose(
            (float) $uncertainty['conditionalMeanAnnualLoss'],
            (float) $uncertainty['predictiveMeanAnnualLoss'],
            0.10,
            'The conditional mean must reconcile with the simulated mean within Monte Carlo and particle-integration error'
        );
    },

    'posterior: the replay digest covers the validated input' => function (): void {
        $base = qk_test_calculate(qk_test_payload(qk_test_profile()), 20261204, 1000);
        $changed = qk_test_calculate(qk_test_payload(qk_test_profile(['QP3' => 'LIMITED'])), 20261204, 1000);

        assertTrue(
            (string) $base['meta']['replayDigest'] !== (string) $changed['meta']['replayDigest'],
            'A changed answer must change the replay digest, so the digest identifies the input'
        );
        assertSame($base['meta']['engine'], $changed['meta']['engine'], 'The engine identity must be stable');
    },
];
