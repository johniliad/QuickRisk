<?php

declare(strict_types=1);

/**
 * Distribution utility tests (development plan phase 4).
 *
 * Required behaviour: every result lies between the bounds, the empirical
 * distribution is concentrated around the mode, the empirical mean approaches the
 * theoretical expectation, and no NaN/INF values are produced.
 */

return [
    'distributions: triangular(0,5,10) stays within bounds and is always finite' => function (): void {
        $rng = new QkDistributions(12345);
        $count = 0;
        $minimum = INF;
        $maximum = -INF;

        for ($i = 0; $i < 200000; $i++) {
            $value = $rng->sampleTriangular(0.0, 5.0, 10.0);
            if (!is_finite($value)) {
                qk_fail('A triangular sample was not finite.');
            }
            if ($value < 0.0 || $value > 10.0) {
                qk_fail('A triangular sample fell outside [0, 10]: ' . $value);
            }
            $minimum = min($minimum, $value);
            $maximum = max($maximum, $value);
            $count++;
        }

        assertSame(200000, $count, 'Every draw should be counted');
        assertBetween($minimum, 0.0, 10.0, 'Minimum sample must be in range');
        assertBetween($maximum, 0.0, 10.0, 'Maximum sample must be in range');
    },

    'distributions: triangular mean approaches the theoretical expectation' => function (): void {
        $rng = new QkDistributions(777);
        $total = 0.0;
        $draws = 200000;

        for ($i = 0; $i < $draws; $i++) {
            $total += $rng->sampleTriangular(0.0, 5.0, 10.0);
        }

        $mean = $total / $draws;
        $theoretical = QkDistributions::triangularMean(0.0, 5.0, 10.0);

        assertClose(5.0, $theoretical, 1e-9, 'Theoretical mean should be 5.0');
        assertClose($theoretical, $mean, 0.03, 'Empirical mean should approach the theoretical mean');
    },

    'distributions: triangular dispersion matches the theoretical variance' => function (): void {
        $rng = new QkDistributions(4242);
        $draws = 200000;
        $values = [];

        for ($i = 0; $i < $draws; $i++) {
            $values[] = $rng->sampleTriangular(0.0, 5.0, 10.0);
        }

        $theoreticalVariance = QkDistributions::triangularVariance(0.0, 5.0, 10.0);
        $empiricalSd = QkPercentile::standardDeviation($values);

        assertClose(sqrt($theoreticalVariance), $empiricalSd, 0.05, 'Empirical dispersion should match the theoretical value');
    },

    'distributions: draws are concentrated around the mode' => function (): void {
        $rng = new QkDistributions(2024);
        $draws = 100000;
        $nearMode = 0;

        for ($i = 0; $i < $draws; $i++) {
            $value = $rng->sampleTriangular(0.0, 5.0, 10.0);
            if ($value >= 3.0 && $value <= 7.0) {
                $nearMode++;
            }
        }

        // Theoretical P(3 <= X <= 7) for triangular(0, 5, 10) is 0.64.
        $proportion = $nearMode / $draws;
        assertClose(0.64, $proportion, 0.02, 'Most draws should be near the mode');
        assertGreaterThan(0.55, $proportion, 'Mode concentration should be visible');
    },

    'distributions: degenerate and boundary-mode ranges cannot produce invalid values' => function (): void {
        $rng = new QkDistributions(99);

        foreach ([
            [5.0, 5.0, 5.0],
            [0.0, 0.0, 10.0],
            [0.0, 10.0, 10.0],
            [10.0, 0.0, 0.0],
        ] as $range) {
            for ($i = 0; $i < 5000; $i++) {
                $value = $rng->sampleTriangular($range[0], $range[1], $range[2]);
                $low = min($range);
                $high = max($range);
                if (!is_finite($value) || $value < $low || $value > $high) {
                    qk_fail('A degenerate triangular range produced an invalid value: ' . var_export($value, true));
                }
            }
        }
    },

    'distributions: a fixed seed reproduces the same sequence and a different seed does not' => function (): void {
        $drawSequence = static function (int $seed, int $count): array {
            $rng = new QkDistributions($seed);
            $sequence = [];
            for ($i = 0; $i < $count; $i++) {
                $sequence[] = $rng->sampleTriangular(0.0, 5.0, 10.0);
            }

            return $sequence;
        };

        $first = $drawSequence(555, 25);
        $second = $drawSequence(555, 25);
        $third = $drawSequence(556, 25);

        assertSame($first, $second, 'The same seed must reproduce the same sequence');
        assertTrue($first !== $third, 'A different seed must produce a different sequence');
        assertSame($first, $drawSequence(555, 25), 'Re-seeding must reset the sequence deterministically');
    },

    'distributions: bernoulli honours its probability and its boundaries' => function (): void {
        $rng = new QkDistributions(31337);
        $draws = 100000;
        $hits = 0;

        for ($i = 0; $i < $draws; $i++) {
            if ($rng->sampleBernoulli(0.35)) {
                $hits++;
            }
        }

        assertClose(0.35, $hits / $draws, 0.01, 'Bernoulli draws should match the supplied probability');

        for ($i = 0; $i < 100; $i++) {
            assertFalse($rng->sampleBernoulli(0.0), 'A zero probability must never draw true');
            assertTrue($rng->sampleBernoulli(1.0), 'A probability of one must always draw true');
        }

        assertFalse($rng->sampleBernoulli(NAN), 'A non-finite probability must not draw true');
    },

    'distributions: PERT sampler is bounded, finite and centred on its mode' => function (): void {
        $rng = new QkDistributions(8080);
        $draws = 50000;
        $total = 0.0;

        for ($i = 0; $i < $draws; $i++) {
            $value = $rng->samplePert(0.0, 5.0, 10.0, 4.0);
            if (!is_finite($value) || $value < 0.0 || $value > 10.0) {
                qk_fail('A PERT sample was invalid: ' . var_export($value, true));
            }
            $total += $value;
        }

        // Modified PERT mean is (min + lambda * mode + max) / (lambda + 2).
        assertClose(5.0, $total / $draws, 0.06, 'PERT mean should approach the theoretical value');
    },

    'distributions: clamping and range normalisation are stable' => function (): void {
        assertSame(2.0, QkDistributions::clamp(5.0, 1.0, 2.0), 'Clamp should cap at the maximum');
        assertSame(1.0, QkDistributions::clamp(0.0, 1.0, 2.0), 'Clamp should raise to the minimum');

        [$min, $mode, $max] = QkDistributions::normaliseRange(10.0, 3.0, 0.0);
        assertSame(0.0, $min, 'Reversed bounds should be swapped');
        assertSame(10.0, $max, 'Reversed bounds should be swapped');
        assertBetween($mode, 0.0, 10.0, 'The mode must be clamped into the bounds');

        assertThrows(
            static fn () => QkDistributions::normaliseRange(NAN, 1.0, 2.0),
            InvalidArgumentException::class,
            'A non-finite range must be rejected'
        );
    },

    'distributions: lognormal sampler is always positive and finite' => function (): void {
        $rng = new QkDistributions(54321);
        for ($i = 0; $i < 100000; $i++) {
            $value = $rng->sampleLognormal(10.0, 0.8);
            if (!is_finite($value) || $value <= 0.0) {
                qk_fail('A lognormal sample was not positive and finite: ' . var_export($value, true));
            }
        }
    },

    'distributions: lognormal mean approaches the theoretical expectation' => function (): void {
        $rng = new QkDistributions(11111);
        $mu = 10.0;
        $sigma = 0.8;
        $draws = 200000;
        $total = 0.0;

        for ($i = 0; $i < $draws; $i++) {
            $total += $rng->sampleLognormal($mu, $sigma);
        }

        $empiricalMean = $total / $draws;
        $theoreticalMean = QkDistributions::lognormalMean($mu, $sigma);

        assertRelativeClose($theoreticalMean, $empiricalMean, 0.03, 'Empirical lognormal mean should approach the theoretical mean within 3%');
    },

    'distributions: triangularToLognormalParameters preserves mean and variance' => function (): void {
        $params = QkDistributions::triangularToLognormalParameters(100.0, 200.0, 500.0);
        $triMean = QkDistributions::triangularMean(100.0, 200.0, 500.0);
        $triVariance = QkDistributions::triangularVariance(100.0, 200.0, 500.0);

        assertRelativeClose($triMean, QkDistributions::lognormalMean($params['mu'], $params['sigma']), 0.01, 'Lognormal mean should match the triangular mean');
        assertRelativeClose($triVariance, QkDistributions::lognormalVariance($params['mu'], $params['sigma']), 0.01, 'Lognormal variance should match the triangular variance');
    },

    'distributions: the triangular product matches its exact mean and variance' => function (): void {
        // E[AB] = E[A]E[B]; Var(AB) = VarA·VarB + VarA·E[B]² + VarB·E[A]².
        $a = [5000.0, 12000.0, 25000.0];
        $b = [1.0, 2.2, 5.0];
        $meanProduct = QkDistributions::triangularMean(...$a) * QkDistributions::triangularMean(...$b);
        $varianceProduct = (QkDistributions::triangularVariance(...$a) * QkDistributions::triangularVariance(...$b))
            + (QkDistributions::triangularVariance(...$a) * QkDistributions::triangularMean(...$b) ** 2)
            + (QkDistributions::triangularVariance(...$b) * QkDistributions::triangularMean(...$a) ** 2);

        $params = QkDistributions::triangularProductToLognormalParameters(...$a, ...$b);

        assertRelativeClose(
            $meanProduct,
            QkDistributions::lognormalMean($params['mu'], $params['sigma']),
            0.01,
            'The product lognormal mean must equal the product of the triangular means'
        );
        assertRelativeClose(
            $varianceProduct,
            QkDistributions::lognormalVariance($params['mu'], $params['sigma']),
            0.01,
            'The product lognormal variance must equal the exact product variance'
        );
    },

    'distributions: the product match is not the biased mode match' => function (): void {
        // The pre-CAL-2.3 helper used mu_A + ln(mode_B) and sigma² = sigma_A² + Var(B)/mode_B².
        // For a low anchor and SIGNIFICANT impact that mean sits about 13% below the exact
        // product mean, so the two means must differ measurably in the documented direction.
        $a = [5000.0, 12000.0, 25000.0];
        $b = [1.0, 2.2, 5.0];
        $exact = QkDistributions::triangularProductToLognormalParameters(...$a, ...$b);
        $left = QkDistributions::triangularToLognormalParameters(...$a);
        $rightMode = $b[1];
        $oldSigma = sqrt(
            $left['sigma'] * $left['sigma']
            + QkDistributions::triangularVariance(...$b) / ($rightMode * $rightMode)
        );
        $oldMu = $left['mu'] + log($rightMode);
        $oldMean = QkDistributions::lognormalMean($oldMu, $oldSigma);
        $exactMean = QkDistributions::lognormalMean($exact['mu'], $exact['sigma']);

        assertGreaterThan($oldMean * 1.10, $exactMean, 'The exact product mean must exceed the mode-matched mean');
    },
    'distributions: the sigma floor widens the tail without moving the mean' => function (): void {
        $mu = 12.0;
        $sigma = 0.4;
        $floored = QkDistributions::applySigmaFloor($mu, $sigma, 0.75);

        assertRelativeClose(
            QkDistributions::lognormalMean($mu, $sigma),
            QkDistributions::lognormalMean($floored['mu'], $floored['sigma']),
            0.001,
            'The sigma floor must preserve the lognormal mean'
        );
        assertTrue($floored['sigma'] > $sigma, 'The floor must widen sigma');
        assertTrue($floored['mu'] < $mu, 'mu must fall so the mean is preserved');

        $unchanged = QkDistributions::applySigmaFloor($mu, 1.2, 0.75);
        assertSame(1.2, $unchanged['sigma'], 'A sigma above the floor must pass through');
    },

    'distributions: lognormal quantile is monotonic and positive' => function (): void {
        $mu = 10.0;
        $sigma = 0.5;
        $previous = 0.0;
        for ($p = 0.01; $p <= 0.99; $p += 0.01) {
            $value = QkDistributions::lognormalQuantile($mu, $sigma, $p);
            if (!is_finite($value) || $value <= 0.0) {
                qk_fail('A lognormal quantile was not positive and finite at p=' . $p);
            }
            if ($value < $previous) {
                qk_fail('A lognormal quantile was not monotonic at p=' . $p);
            }
            $previous = $value;
        }
    },

    'distributions: Poisson quantile is exact at large lambda' => function (): void {
        // The pre-CAL-2.5 recurrence started at exp(-lambda), which underflows to zero for
        // lambda above about 745; the loop then returned its own search limit as if it were a
        // count (1109 for lambda=750, 1410 for lambda=1000). The median of Poisson(lambda) is
        // floor(lambda + 1/3), so both probes pin the exact answer.
        assertSame(750, QkDistributions::poissonQuantile(0.5, 750.0), 'lambda=750 median must be 750');
        assertSame(1000, QkDistributions::poissonQuantile(0.5, 1000.0), 'lambda=1000 median must be 1000');
        assertSame(700, QkDistributions::poissonQuantile(0.5, 700.0), 'lambda=700 median must be 700');
        assertSame(30, QkDistributions::poissonQuantile(0.5, 30.0), 'lambda=30 median must be 30');
        assertSame(0, QkDistributions::poissonQuantile(0.5, 0.1), 'A small lambda must quantise to zero');
        assertSame(1, QkDistributions::poissonQuantile(0.5, 1.0), 'lambda=1 median must be 1');
        assertSame(0, QkDistributions::poissonQuantile(0.01, 4.5), 'p=0.01 must stay at zero for lambda=4.5');
        assertSame(10, QkDistributions::poissonQuantile(0.99, 4.5), 'p=0.99 must be 10 for lambda=4.5');
    },

    'distributions: Poisson quantile is monotone in p and lambda' => function (): void {
        foreach ([0.0, 0.1, 1.0, 30.0, 700.0, 1000.0] as $lambda) {
            $previous = -1;
            foreach ([0.01, 0.1, 0.5, 0.9, 0.99] as $probability) {
                $value = QkDistributions::poissonQuantile($probability, $lambda);
                if ($value < 0) {
                    qk_fail('A Poisson quantile was negative for lambda=' . $lambda);
                }
                if ($value < $previous) {
                    qk_fail('The Poisson quantile was not monotone in p for lambda=' . $lambda);
                }
                $previous = $value;
            }
        }
        $previous = -1;
        foreach ([0.1, 1.0, 30.0, 700.0, 1000.0] as $lambda) {
            $value = QkDistributions::poissonQuantile(0.9, $lambda);
            if ($value < $previous) {
                qk_fail('The Poisson quantile was not monotone in lambda at ' . $lambda);
            }
            $previous = $value;
        }
    },

    'distributions: Poisson quantile rejects an invalid probability' => function (): void {
        // p = 1 is rejected rather than answered with the search limit: the limit is a truncation
        // bound, not a quantile, and returning it would present a censored value as a draw (P2-4).
        foreach ([-0.1, 1.0, 1.1, NAN, INF] as $probability) {
            $threw = false;
            try {
                QkDistributions::poissonQuantile($probability, 4.5);
            } catch (InvalidArgumentException $exception) {
                $threw = true;
                assertTrue(
                    str_contains($exception->getMessage(), '[0, 1)'),
                    'The error must state the half-open interval it accepts'
                );
            }
            assertTrue($threw, 'An invalid Poisson probability must be rejected: ' . var_export($probability, true));
        }
    },

    'distributions: a lognormal draw beyond the float range saturates instead of collapsing to the centre' => function (): void {
        $rng = new QkDistributions(20261029);

        // mu is far beyond log(DBL_MAX), so every draw overflows. The pre-P2-4 fallback returned
        // exp(clamp(mu)) = exp(50), i.e. a central value, which reads as "the tail did not happen".
        for ($index = 0; $index < 64; $index++) {
            $value = $rng->sampleLognormal(2000.0, 1.0);
            assertTrue(is_finite($value), 'A saturated draw must stay finite');
            assertTrue($value > 1.0e300, 'An overflowing draw must saturate in the tail, not the centre');
        }

        // A zero or non-finite sigma keeps the documented degenerate behaviour.
        assertTrue(
            abs($rng->sampleLognormal(2.0, 0.0) - exp(2.0)) < 1.0e-9,
            'sigma = 0 must return exp(mu)'
        );
    },

    'distributions: clamped lognormal mean matches a Monte Carlo sample' => function (): void {
        $mu = 12.0;
        $sigma = 1.6;
        $minimum = 1000.0;
        $maximum = 500000000.0;
        $rng = new QkDistributions(9001);
        $total = 0.0;
        $draws = 200000;
        for ($index = 0; $index < $draws; $index++) {
            $total += QkDistributions::clamp($rng->sampleLognormal($mu, $sigma), $minimum, $maximum);
        }
        $empirical = $total / $draws;
        $analytic = QkDistributions::clampedLognormalMean($mu, $sigma, $minimum, $maximum);

        assertRelativeClose($empirical, $analytic, 0.03, 'The clipped expectation must match the clipped sample');
        assertTrue(
            $analytic < QkDistributions::lognormalMean($mu, $sigma),
            'The clipped expectation must sit below the unclipped mean when the cap binds'
        );
    },

    'distributions: the normal CDF matches known values' => function (): void {
        assertClose(0.5, QkDistributions::normalCdf(0.0), 1e-9, 'Phi(0) must be 0.5');
        assertClose(0.9750021048517795, QkDistributions::normalCdf(1.959963984540054), 1e-4, 'Phi(1.96) must be 0.975');
        assertClose(0.15865525393145707, QkDistributions::normalCdf(-1.0), 1e-4, 'Phi(-1) must be 0.1587');
        assertClose(1.0 - QkDistributions::normalCdf(2.5), QkDistributions::normalCdf(-2.5), 1e-6, 'Phi must be symmetric');
    },
];
