<?php

declare(strict_types=1);

require_once __DIR__ . '/mt19937.php';

/**
 * QuickRisk — probability distribution utilities.
 *
 * Deliberately small, explicit and inspectable. Triangular is the v1 default;
 * PERT is provided for later calibration revisions. All samplers are bounded and
 * can never return NaN or INF.
 */
final class QkDistributions
{
    /**
     * One representable-range contract for every lognormal path (M-8).
     *
     * `MAX_LOGNORMAL` is the largest magnitude any lognormal function may return, and
     * `LOG_SATURATE = log(MAX_LOGNORMAL)` is the smallest exponent that maps to it. The sampler, the
     * quantile function, the moments and the clipped expectation all delegate to `boundedExp`, so the
     * map is monotone non-decreasing for every finite input. Returning the float maximum above
     * `LOG_MAX` while saturating at `1.0e307` elsewhere made the returned magnitude *fall* as the
     * exponent rose (`exp(709) = 8.2e307` against `exp(710) = 1.0e307`).
     */
    private const MAX_LOGNORMAL = 1.0e307;
    private const LOG_SATURATE = 706.893623549172048;
    private const MIN_LOGNORMAL = 1.0e-12;
    private const LOG_MIN = -27.631021115928547;
    /**
     * Saturation for a **second** moment.
     *
     * `MAX_LOGNORMAL * MAX_LOGNORMAL` overflows to `INF`, so the previous bound returned infinity
     * from a function documented as finite and poisoned every caller that subtracted the squared
     * mean from it. A second moment is capped at the same representable contract as a first moment:
     * once `E[X²]` exceeds `1.0e307` the quantity is saturated and reported as saturated (M-8).
     */
    private const MAX_SECOND_MOMENT = 1.0e307;

    private bool $seeded = false;

    private QkMt19937 $generator;

    /**
     * Seeds the generator. A seed lives only in process memory for the duration
     * of one calculation and is never persisted.
     */
    public function __construct(?int $seed = null)
    {
        $this->seed($seed ?? random_int(1, 2147483646));
    }

    public function seed(int $seed): void
    {
        $this->generator = new QkMt19937($seed);
        $this->seeded = true;
    }

    public function isSeeded(): bool
    {
        return $this->seeded;
    }

    /**
     * Uniform draw on [0, 1).
     */
    public function uniform(): float
    {
        return $this->generator->nextInt31() / 2147483648.0;
    }

    /**
     * Inverse-transform sample from a triangular distribution.
     *
     * Degenerate cases are handled explicitly so that a zero-width or
     * mode-equals-bound range cannot produce NaN or a division by zero.
     */
    public function sampleTriangular(float $min, float $mode, float $max): float
    {
        [$a, $m, $b] = self::normaliseRange($min, $mode, $max);

        if ($b - $a <= 1e-12) {
            return $a;
        }

        $u = $this->uniform();
        $split = ($m - $a) / ($b - $a);

        if ($u < $split) {
            $value = $a + sqrt($u * ($b - $a) * ($m - $a));
        } else {
            $value = $b - sqrt((1.0 - $u) * ($b - $a) * ($b - $m));
        }

        if (!is_finite($value)) {
            return $m;
        }

        return self::clamp($value, $a, $b);
    }

    /**
     * Sample from a lognormal distribution whose underlying normal has mean
     * $mu and standard deviation $sigma. The result is always positive and
     * finite. Used for heavy-tailed loss magnitudes.
     *
     * Overflow note: when mu + sigma*z lies beyond the float range the draw saturates at
     * MAX_LOGNORMAL, so an extreme tail draw stays a tail draw instead of collapsing to the central
     * value. Underflow saturates at MIN_LOGNORMAL. A saturated draw is evidence that the tail
     * occurred, not a usable loss size, so callers that need a bounded magnitude still clamp.
     */
    public function sampleLognormal(float $mu, float $sigma): float
    {
        if (!is_finite($mu)) {
            $mu = 0.0;
        }
        // Degenerate dispersion: the distribution is the point exp(mu). Routing it through the same
        // bounded map keeps the sampler continuous in sigma, so no branch can jump orders of
        // magnitude as sigma crosses zero (M-8).
        if (!is_finite($sigma) || $sigma <= 0.0) {
            return self::boundedExp($mu);
        }

        $u1 = max(1.0e-12, $this->uniform());
        $u2 = $this->uniform();
        $z = sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);

        return self::boundedExp($mu + $sigma * $z);
    }

    /**
     * Monotone map from a log-space exponent to a representable positive magnitude.
     *
     * Non-decreasing by construction: every exponent at or above `LOG_SATURATE` returns exactly
     * `MAX_LOGNORMAL`, every exponent at or below `LOG_MIN` returns exactly `MIN_LOGNORMAL`, and the
     * interior uses `exp`. NaN is rejected rather than silently becoming a loss of zero or one.
     */
    private static function boundedExp(float $exponent): float
    {
        if (is_nan($exponent)) {
            throw new InvalidArgumentException('A loss-magnitude exponent must be a number, not NaN.');
        }
        if ($exponent >= self::LOG_SATURATE) {
            return self::MAX_LOGNORMAL;
        }
        if ($exponent <= self::LOG_MIN) {
            return self::MIN_LOGNORMAL;
        }
        $value = exp($exponent);

        return is_finite($value) ? max(self::MIN_LOGNORMAL, $value) : self::MAX_LOGNORMAL;
    }

    /**
     * Modified-PERT (beta-PERT) sample. Provided for later calibration
     * revisions; not used by the v1 default model.
     */
    public function samplePert(float $min, float $mode, float $max, float $lambda = 4.0): float
    {
        [$a, $m, $b] = self::normaliseRange($min, $mode, $max);

        if ($b - $a <= 1e-12) {
            return $a;
        }
        if ($lambda <= 0.0) {
            $lambda = 4.0;
        }

        $alpha = 1.0 + $lambda * (($m - $a) / ($b - $a));
        $beta = 1.0 + $lambda * (($b - $m) / ($b - $a));

        $value = $a + $this->sampleBeta($alpha, $beta) * ($b - $a);

        if (!is_finite($value)) {
            return $m;
        }

        return self::clamp($value, $a, $b);
    }

    /**
     * Bernoulli draw. Returns true with probability $probability.
     */
    public function sampleBernoulli(float $probability): bool
    {
        if (!is_finite($probability)) {
            return false;
        }
        if ($probability <= 0.0) {
            return false;
        }
        if ($probability >= 1.0) {
            return true;
        }

        return $this->uniform() < $probability;
    }

    /**
     * Beta sample via two Gamma samples (Marsaglia–Tsang). Used only by PERT.
     */
    private function sampleBeta(float $alpha, float $beta): float
    {
        $x = $this->sampleGamma($alpha);
        $y = $this->sampleGamma($beta);

        $sum = $x + $y;

        if ($sum <= 0.0 || !is_finite($sum)) {
            return 0.5;
        }

        return self::clamp($x / $sum, 0.0, 1.0);
    }

    private function sampleGamma(float $shape): float
    {
        if ($shape < 1.0) {
            $u = max($this->uniform(), 1e-12);

            return $this->sampleGamma($shape + 1.0) * ($u ** (1.0 / $shape));
        }

        $d = $shape - (1.0 / 3.0);
        $c = 1.0 / sqrt(9.0 * $d);

        for ($attempt = 0; $attempt < 64; $attempt++) {
            $x = self::standardNormal($this->uniform());
            $v = (1.0 + $c * $x) ** 3;
            if ($v <= 0.0) {
                continue;
            }
            $u = max($this->uniform(), 1e-12);
            if (log($u) < (0.5 * $x * $x) + ($d - ($d * $v)) + ($d * log($v))) {
                return max($d * $v, 1e-12);
            }
        }

        throw new RuntimeException('Gamma sampler did not converge.');
    }

    /**
     * Inverse standard normal CDF (Acklam's rational approximation).
     */
    private static function standardNormal(float $p): float
    {
        $p = self::clamp($p, 1e-12, 1.0 - 1e-12);

        $a = [-3.969683028665376e+01, 2.209460984245205e+02, -2.759285104469687e+02,
            1.383577518672690e+02, -3.066479806614716e+01, 2.506628277459239e+00];
        $b = [-5.447609879822406e+01, 1.615858368580409e+02, -1.556989798598866e+02,
            6.680131188771972e+01, -1.328068155288572e+01];
        $c = [-7.784894002430293e-03, -3.223964580411365e-01, -2.400758277161838e+00,
            -2.549732539343734e+00, 4.374664141464968e+00, 2.938163982698783e+00];
        $d = [7.784695709041462e-03, 3.224671290700398e-01, 2.445134137142996e+00,
            3.754408661907416e+00];

        $plow = 0.02425;
        $phigh = 1.0 - $plow;

        if ($p < $plow) {
            $q = sqrt(-2.0 * log($p));
            $value = ((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1.0);
        } elseif ($p <= $phigh) {
            $q = $p - 0.5;
            $r = $q * $q;
            $value = (((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q)
                / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1.0);
        } else {
            $q = sqrt(-2.0 * log(1.0 - $p));
            $value = -((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1.0);
        }

        return is_finite($value) ? $value : 0.0;
    }

    /**
     * Inverse standard normal CDF, exposed so callers can centre a logit-normal quantity on a
     * deterministic probability grid instead of using the lognormal `-sigma^2/2` correction.
     */
    public static function normalQuantile(float $probability): float
    {
        return self::standardNormal($probability);
    }

    /**
     * Normalises a (min, mode, max) triple so that min <= mode <= max and the
     * ordering invariant always holds.
     *
     * @return array{0:float,1:float,2:float}
     */
    public static function normaliseRange(float $min, float $mode, float $max): array
    {
        if (!is_finite($min) || !is_finite($mode) || !is_finite($max)) {
            throw new InvalidArgumentException('Distribution range contains a non-finite value.');
        }

        if ($max < $min) {
            [$min, $max] = [$max, $min];
        }
        $mode = self::clamp($mode, $min, $max);

        return [$min, $mode, $max];
    }

    public static function clamp(float $value, float $min, float $max): float
    {
        if ($value < $min) {
            return $min;
        }
        if ($value > $max) {
            return $max;
        }

        return $value;
    }

    /**
     * Exact Poisson draw for small and large rates.
     */
    public function samplePoisson(float $lambda): int
    {
        if (!is_finite($lambda) || $lambda < 0.0) {
            throw new InvalidArgumentException('Poisson lambda must be finite and non-negative.');
        }
        if ($lambda === 0.0) {
            return 0;
        }

        return $lambda < 30.0
            ? $this->samplePoissonKnuth($lambda)
            : $this->samplePoissonPtrs($lambda);
    }

    /**
     * Deterministic inverse-CDF Poisson count on the passed probability.
     *
     * The recurrence is centred on the mode and evaluated in log space, because the naive
     * start at exp(-lambda) underflows to zero for lambda above about 745 and the loop then
     * fails to find the quantile (it used to return the search limit as if it were a count).
     *
     * Domain note: a finite integer quantile does not exist at probability 1. The function
     * currently returns the search limit ceil(lambda + 40*sqrt(lambda) + 50) in that case,
     * which is a truncation bound rather than the quantile of the distribution. Callers that
     * draw a Poisson count sample the uniform on [0,1), so they never request it; a caller
     * that passes 1.0 explicitly receives a censored count and must disclose that.
     */
    public static function poissonQuantile(float $probability, float $lambda): int
    {
        if (!is_finite($lambda) || $lambda < 0.0) {
            throw new InvalidArgumentException('Poisson lambda must be finite and non-negative.');
        }
        if (!is_finite($probability) || $probability < 0.0 || $probability >= 1.0) {
            // p = 1 is not a quantile of an unbounded support: returning the search limit would
            // present a truncation bound as a draw (audit P2-4). Callers use uniforms on [0, 1).
            throw new InvalidArgumentException('Poisson probability must lie in [0, 1).');
        }
        if ($lambda === 0.0 || $probability <= 0.0) {
            return 0;
        }
        $limit = (int) ceil($lambda + 40.0 * sqrt($lambda) + 50.0);

        $mode = (int) floor($lambda);

        // Pass 1: normalising constant (total mass relative to the mode term).
        $total = 1.0;
        $term = 1.0;
        for ($count = $mode; $count > 0; $count--) {
            $term *= $count / $lambda;
            if ($term < 1.0e-18) {
                break;
            }
            $total += $term;
        }
        $term = 1.0;
        for ($count = $mode; $count < $limit; $count++) {
            $term *= $lambda / ($count + 1);
            if ($term < 1.0e-18) {
                break;
            }
            $total += $term;
        }

        // Pass 2: cumulative mass up to and including the mode.
        $cumulative = 1.0;
        $term = 1.0;
        for ($count = $mode; $count > 0; $count--) {
            $term *= $count / $lambda;
            if ($term < 1.0e-18) {
                break;
            }
            $cumulative += $term;
        }
        $target = $probability * $total;

        if ($target <= $cumulative) {
            // The quantile is at or below the mode: walk down until F(k - 1) < target <= F(k).
            $upToMode = $cumulative;
            $weight = 1.0;
            for ($count = $mode; $count > 0; $count--) {
                $upToMode -= $weight;
                $weight *= $count / $lambda;
                if ($upToMode < $target) {
                    return $count;
                }
            }

            return 0;
        }

        $weight = 1.0;
        for ($count = $mode; $count < $limit; $count++) {
            $weight *= $lambda / ($count + 1);
            $cumulative += $weight;
            if ($cumulative >= $target) {
                return $count + 1;
            }
            if ($weight < 1.0e-18) {
                break;
            }
        }

        throw new RuntimeException('Poisson quantile did not converge.');
    }

    private function samplePoissonKnuth(float $lambda): int
    {
        $threshold = exp(-$lambda);
        $product = 1.0;
        $count = 0;
        do {
            $count++;
            $product *= max($this->uniform(), 1.0e-15);
            if ($count >= 10000) {
                throw new RuntimeException('Poisson sampler did not converge.');
            }
        } while ($product > $threshold);

        return max(0, $count - 1);
    }

    private function samplePoissonPtrs(float $lambda): int
    {
        $sqrt = sqrt($lambda);
        $b = 0.931 + 2.53 * $sqrt;
        $a = -0.059 + 0.02483 * $b;
        $inverseAlpha = 1.1239 + 1.1328 / ($b - 3.4);
        $vR = 0.9277 - 3.6224 / ($b - 2.0);

        for ($attempt = 0; $attempt < 10000; $attempt++) {
            $u = $this->uniform() - 0.5;
            $v = max($this->uniform(), 1.0e-15);
            $us = 0.5 - abs($u);
            if ($us <= 0.0) {
                continue;
            }
            $k = (int) floor(((2.0 * $a / $us) + $b) * $u + $lambda + 0.43);
            if ($us >= 0.07 && $v <= $vR) {
                return max(0, $k);
            }
            if ($k < 0 || ($us < 0.013 && $v > $us)) {
                continue;
            }
            $left = log($v * $inverseAlpha / (($a / ($us * $us)) + $b));
            $right = (-$lambda + $k * log($lambda)) - self::logFactorial($k);
            if ($left <= $right) {
                return $k;
            }
        }

        return self::poissonQuantile($this->uniform(), $lambda);
    }

    public static function logFactorial(int $value): float
    {
        static $cache = [0 => 0.0];
        if (isset($cache[$value])) {
            return $cache[$value];
        }
        $maximum = max(array_keys($cache));
        for ($index = $maximum + 1; $index <= $value; $index++) {
            $cache[$index] = $cache[$index - 1] + log($index);
        }

        return $cache[$value];
    }

    /**
     * Theoretical mean of a triangular distribution.
     */
    public static function triangularMean(float $min, float $mode, float $max): float
    {
        [$a, $m, $b] = self::normaliseRange($min, $mode, $max);

        return ($a + $m + $b) / 3.0;
    }

    /**
     * Theoretical variance of a triangular distribution.
     */
    public static function triangularVariance(float $min, float $mode, float $max): float
    {
        [$a, $m, $b] = self::normaliseRange($min, $mode, $max);

        return (($a * $a) + ($m * $m) + ($b * $b) - ($a * $m) - ($a * $b) - ($m * $b)) / 18.0;
    }

    /**
     * Theoretical mean of a lognormal distribution, saturated to the representable range.
     *
     * The moments describe the **bounded** variable the sampler produces, `min(X, 1.0e307)`, so an
     * expectation that touches the tail stays usable instead of returning `INF` while the sampler
     * returns a finite number (M-8):
     *
     *   E[min(X, M)] = E[X]·Φ((ln M − μ − σ²)/σ) + M·(1 − Φ((ln M − μ)/σ))
     */
    public static function lognormalMean(float $mu, float $sigma): float
    {
        $safeMu = is_finite($mu) ? $mu : 0.0;
        $safeSigma = is_finite($sigma) && $sigma > 0.0 ? $sigma : 0.0;
        if ($safeSigma === 0.0) {
            return self::boundedExp($safeMu);
        }

        $sigmaSquared = $safeSigma * $safeSigma;
        $upperArgument = (self::LOG_SATURATE - $safeMu) / $safeSigma;
        if ($upperArgument >= 8.0) {
            return self::boundedExp($safeMu + 0.5 * $sigmaSquared);
        }
        if ($upperArgument <= -8.0) {
            return self::MAX_LOGNORMAL;
        }

        $tail = 1.0 - self::normalCdf($upperArgument);
        $shifted = self::normalCdf((self::LOG_SATURATE - $safeMu - $sigmaSquared) / $safeSigma);
        $value = (self::MAX_LOGNORMAL * $tail) + (self::boundedExp($safeMu + 0.5 * $sigmaSquared) * $shifted);

        return is_finite($value) ? max(self::MIN_LOGNORMAL, $value) : self::MAX_LOGNORMAL;
    }

    /**
     * Theoretical variance of the bounded lognormal the sampler produces.
     *
     * `Var = E[min(X, M)²] − E[min(X, M)]²`, saturated at `MAX_LOGNORMAL` when the true variance
     * exceeds the representable range, so no caller receives `INF`.
     */
    public static function lognormalVariance(float $mu, float $sigma): float
    {
        $safeSigma = is_finite($sigma) && $sigma > 0.0 ? $sigma : 0.0;
        if ($safeSigma === 0.0) {
            return 0.0;
        }

        $safeMu = is_finite($mu) ? $mu : 0.0;
        $sigmaSquared = $safeSigma * $safeSigma;
        $mean = self::lognormalMean($safeMu, $safeSigma);
        $secondMoment = self::boundedSecondMoment($safeMu, $safeSigma);
        $variance = $secondMoment - ($mean * $mean);

        if (!is_finite($variance)) {
            return self::MAX_LOGNORMAL;
        }

        return $variance > 0.0 ? $variance : 0.0;
    }

    /**
     * `E[min(X, M)²]` for the bounded lognormal, used by the variance decomposition (M-2).
     */
    private static function boundedSecondMoment(float $mu, float $sigma): float
    {
        $sigmaSquared = $sigma * $sigma;
        $upperArgument = (self::LOG_SATURATE - $mu) / $sigma;
        if ($upperArgument >= 8.0) {
            return self::boundedExp((2.0 * $mu) + (2.0 * $sigmaSquared));
        }
        if ($upperArgument <= -8.0) {
            return self::MAX_SECOND_MOMENT;
        }

        $tail = 1.0 - self::normalCdf($upperArgument);
        $shifted = self::normalCdf((self::LOG_SATURATE - $mu - (2.0 * $sigmaSquared)) / $sigma);
        $value = (self::MAX_SECOND_MOMENT * $tail)
            + (self::boundedExp((2.0 * $mu) + (2.0 * $sigmaSquared)) * $shifted);

        return is_finite($value) ? min($value, self::MAX_SECOND_MOMENT) : self::MAX_SECOND_MOMENT;
    }

    /**
     * Moment-matches a triangular (min, mode, max) to lognormal (mu, sigma).
     *
     * The resulting lognormal shares the triangular's mean and variance but has
     * heavier right tails, reflecting the empirically heavy-tailed nature of
     * cyber-loss costs.
     *
     * @return array{mu:float,sigma:float}
     */
    public static function triangularToLognormalParameters(float $min, float $mode, float $max): array
    {
        [$a, $m, $b] = self::normaliseRange($min, $mode, $max);
        $mean = ($a + $m + $b) / 3.0;
        $variance = (($a * $a) + ($m * $m) + ($b * $b) - ($a * $m) - ($a * $b) - ($m * $b)) / 18.0;

        if ($mean <= 0.0 || !is_finite($mean)) {
            return ['mu' => log(1.0e-12), 'sigma' => 0.0];
        }
        if ($variance <= 0.0 || !is_finite($variance)) {
            return ['mu' => log($mean), 'sigma' => 0.0];
        }

        $sigmaSquared = log(1.0 + $variance / ($mean * $mean));
        $sigma = sqrt(max(0.0, $sigmaSquared));
        $mu = log($mean) - 0.5 * $sigmaSquared;

        return ['mu' => $mu, 'sigma' => $sigma];
    }

    /**
     * Moment-matches the product of two independent triangular ranges to a lognormal.
     *
     * Unlike a mode-matched approximation, this preserves the product's mean and variance:
     *
     *   E[A·B]   = E[A]·E[B]
     *   Var(A·B) = Var(A)·Var(B) + Var(A)·E[B]² + Var(B)·E[A]²
     *   sigma²   = ln(1 + Var/m²),   mu = ln(m) − sigma²/2
     *
     * A mode-matched product (mu = mu_A + ln(mode_B)) understates the mean by mode/mean of the
     * right factor, which is why the legacy magnitude path was biased low (CAL-2.3 correction).
     *
     * @return array{mu:float,sigma:float}
     */
    public static function triangularProductToLognormalParameters(
        float $aMin,
        float $aMode,
        float $aMax,
        float $bMin,
        float $bMode,
        float $bMax
    ): array {
        $meanA = self::triangularMean($aMin, $aMode, $aMax);
        $meanB = self::triangularMean($bMin, $bMode, $bMax);
        $meanProduct = $meanA * $meanB;
        if ($meanProduct <= 0.0 || !is_finite($meanProduct)) {
            return ['mu' => log(1.0e-12), 'sigma' => 0.0];
        }

        $varianceA = self::triangularVariance($aMin, $aMode, $aMax);
        $varianceB = self::triangularVariance($bMin, $bMode, $bMax);
        $varianceProduct = ($varianceA * $varianceB)
            + ($varianceA * $meanB * $meanB)
            + ($varianceB * $meanA * $meanA);

        if ($varianceProduct <= 0.0 || !is_finite($varianceProduct)) {
            return ['mu' => log($meanProduct), 'sigma' => 0.0];
        }

        $sigmaSquared = log(1.0 + $varianceProduct / ($meanProduct * $meanProduct));

        return [
            'mu' => log($meanProduct) - 0.5 * $sigmaSquared,
            'sigma' => sqrt(max(0.0, $sigmaSquared)),
        ];
    }

    /**
     * Raises a lognormal sigma to a declared floor while preserving the distribution mean.
     *
     * Raising sigma with mu held fixed would increase the mean by exp(Δσ²/2), which would turn
     * a tail-width floor into a silent uplift of the central estimate. The mean-preserving form
     * lowers mu by the same amount:
     *
     *   mu' = mu + 0.5·(σ² − σ'²),   σ' = max(σ, floor)
     *
     * @return array{mu:float,sigma:float}
     */
    public static function applySigmaFloor(float $mu, float $sigma, float $floor): array
    {
        if (!is_finite($mu) || !is_finite($sigma) || !is_finite($floor) || $floor <= 0.0 || $sigma >= $floor) {
            return ['mu' => $mu, 'sigma' => $sigma];
        }

        return ['mu' => $mu + 0.5 * (($sigma * $sigma) - ($floor * $floor)), 'sigma' => $floor];
    }

    /**
     * Moment-matched lognormal approximation to the sum of two independent lognormal components.
     *
     * The exact sum of lognormals is not lognormal, but its first two moments are exact for
     * independent components. Matching those moments preserves the component means and variances
     * while retaining the single-lognormal representation used throughout the loss engine. Any
     * common deterministic multiplier applied afterwards remains exact because scaling a lognormal
     * only shifts mu by log(multiplier).
     *
     * @return array{mu:float,sigma:float,mean:float,variance:float,approximation:string}
     */
    public static function sumIndependentLognormals(
        float $muA,
        float $sigmaA,
        float $muB,
        float $sigmaB
    ): array {
        $meanA = self::lognormalMean($muA, max(0.0, $sigmaA));
        $meanB = self::lognormalMean($muB, max(0.0, $sigmaB));
        $varianceA = self::lognormalVariance($muA, max(0.0, $sigmaA));
        $varianceB = self::lognormalVariance($muB, max(0.0, $sigmaB));
        $mean = $meanA + $meanB;
        $variance = max(0.0, $varianceA + $varianceB);
        if (!is_finite($mean) || $mean <= 0.0) {
            return ['mu' => 0.0, 'sigma' => 0.05, 'mean' => 0.0, 'variance' => 0.0, 'approximation' => 'fallback-degenerate'];
        }
        $sigmaSquared = log(1.0 + ($variance / ($mean * $mean)));
        if (!is_finite($sigmaSquared) || $sigmaSquared <= 0.0) {
            return ['mu' => log($mean), 'sigma' => 0.0, 'mean' => $mean, 'variance' => $variance, 'approximation' => 'independent-moment-matched'];
        }
        $sigma = sqrt($sigmaSquared);

        return [
            'mu' => log($mean) - (0.5 * $sigmaSquared),
            'sigma' => $sigma,
            'mean' => $mean,
            'variance' => $variance,
            'approximation' => 'independent-moment-matched',
        ];
    }

    /**
     * Quantile function of a lognormal distribution.
     */
    public static function lognormalQuantile(float $mu, float $sigma, float $probability): float
    {
        $p = self::clamp($probability, 1.0e-12, 1.0 - 1.0e-12);
        $safeSigma = is_finite($sigma) && $sigma > 0.0 ? $sigma : 0.0;

        // An upper-tail quantile beyond the representable range saturates at the documented bound;
        // collapsing it to exp(mu) would report a median as if it were the requested quantile.
        return self::boundedExp($mu + $safeSigma * self::standardNormal($p));
    }

    /**
     * Standard normal CDF (Abramowitz–Stegun 7.1.26 via the complementary error function).
     */
    public static function normalCdf(float $z): float
    {
        if (is_nan($z)) {
            return 0.5;
        }
        if ($z === INF) {
            return 1.0;
        }
        if ($z === -INF) {
            return 0.0;
        }

        $x = abs($z) / M_SQRT2;
        $t = 1.0 / (1.0 + 0.3275911 * $x);
        $series = (((((1.061405429 * $t) - 1.453152027) * $t) + 1.421413741) * $t - 0.284496736) * $t + 0.254829592;
        $erf = 1.0 - $series * $t * exp(-$x * $x);
        $cdf = 0.5 * (1.0 + ($z >= 0.0 ? $erf : -$erf));

        return is_finite($cdf) ? self::clamp($cdf, 0.0, 1.0) : ($z >= 0.0 ? 1.0 : 0.0);
    }

    /**
     * Expectation of a lognormal variable clipped to [minimum, maximum].
     *
     * E[clip(X)] = a·F(a) + E[X·1(a < X < b)] + b·(1 − F(b)), with
     * E[X·1(a < X < b)] = E[X]·(Φ((ln b − μ − σ²)/σ) − Φ((ln a − μ − σ²)/σ)).
     *
     * Both engines clip each primary and secondary loss component at the documented bounds, so
     * any analytic expectation compared with the simulation must clip the same way.
     */
    public static function clampedLognormalMean(float $mu, float $sigma, float $minimum, float $maximum): float
    {
        $safeMu = is_finite($mu) ? $mu : 0.0;
        $safeSigma = is_finite($sigma) && $sigma > 0.0 ? $sigma : 0.0;
        $lower = is_finite($minimum) ? $minimum : 0.0;
        $upper = is_finite($maximum) ? $maximum : $lower;
        if ($upper < $lower) {
            [$lower, $upper] = [$upper, $lower];
        }
        $mean = $safeSigma === 0.0 ? exp($safeMu) : self::lognormalMean($safeMu, $safeSigma);
        if ($safeSigma === 0.0 || $upper <= $lower) {
            return self::clamp($mean, $lower, $upper);
        }

        $logLower = $lower > 0.0 ? log($lower) : null;
        $logUpper = $upper > 0.0 ? log($upper) : null;
        $sigmaSquared = $safeSigma * $safeSigma;

        $cdfLower = $logLower === null ? 0.0 : self::normalCdf(($logLower - $safeMu) / $safeSigma);
        $cdfUpper = $logUpper === null ? 1.0 : self::normalCdf(($logUpper - $safeMu) / $safeSigma);
        $shiftedLower = $logLower === null ? 0.0 : self::normalCdf(($logLower - $safeMu - $sigmaSquared) / $safeSigma);
        $shiftedUpper = $logUpper === null ? 1.0 : self::normalCdf(($logUpper - $safeMu - $sigmaSquared) / $safeSigma);

        $value = ($logLower === null ? 0.0 : $lower * $cdfLower)
            + $mean * max(0.0, $shiftedUpper - $shiftedLower)
            + ($logUpper === null ? 0.0 : $upper * (1.0 - $cdfUpper));

        if (!is_finite($value)) {
            return self::clamp($mean, $lower, $upper);
        }

        return self::clamp($value, $lower, $upper);
    }

    /**
     * Expectation of a lognormal variable clipped to `[minimum, maximum]`, squared.
     *
     *   E[clip(X)²] = a²·F(a) + E[X²·1(a < X < b)] + b²·(1 − F(b))
     *   E[X²·1(a < X < b)] = E[X²]·(Φ((ln b − μ − 2σ²)/σ) − Φ((ln a − μ − 2σ²)/σ))
     *
     * The posterior engine needs this second moment to split predictive variance into its aleatory
     * and epistemic parts through the law of total variance (M-2):
     *
     *   Var(L | θ) = λ·(E[clip(Xp)²] + q·E[clip(Xs)²])
     */
    public static function clampedLognormalSecondMoment(
        float $mu,
        float $sigma,
        float $minimum,
        float $maximum
    ): float {
        $safeMu = is_finite($mu) ? $mu : 0.0;
        $safeSigma = is_finite($sigma) && $sigma > 0.0 ? $sigma : 0.0;
        $lower = is_finite($minimum) ? $minimum : 0.0;
        $upper = is_finite($maximum) ? $maximum : $lower;
        if ($upper < $lower) {
            [$lower, $upper] = [$upper, $lower];
        }
        if ($safeSigma === 0.0 || $upper <= $lower) {
            $point = self::boundedExp($safeMu);

            return self::clamp($point, $lower, $upper) ** 2;
        }

        $logLower = $lower > 0.0 ? log($lower) : null;
        $logUpper = $upper > 0.0 ? log($upper) : null;
        $sigmaSquared = $safeSigma * $safeSigma;
        $secondMoment = self::boundedSecondMoment($safeMu, $safeSigma);

        $cdfLower = $logLower === null ? 0.0 : self::normalCdf(($logLower - $safeMu) / $safeSigma);
        $cdfUpper = $logUpper === null ? 1.0 : self::normalCdf(($logUpper - $safeMu) / $safeSigma);
        $shiftedLower = $logLower === null
            ? 0.0
            : self::normalCdf(($logLower - $safeMu - (2.0 * $sigmaSquared)) / $safeSigma);
        $shiftedUpper = $logUpper === null
            ? 1.0
            : self::normalCdf(($logUpper - $safeMu - (2.0 * $sigmaSquared)) / $safeSigma);

        $value = ($logLower === null ? 0.0 : ($lower * $lower) * $cdfLower)
            + $secondMoment * max(0.0, $shiftedUpper - $shiftedLower)
            + ($logUpper === null ? 0.0 : ($upper * $upper) * (1.0 - $cdfUpper));

        // `clip(X)²` is bounded by `upper²` and by `lower²` from below, so the clipped moment must
        // live inside that interval. The saturation branch above returns `MAX_SECOND_MOMENT` for an
        // unbounded tail; without this projection a fully capped variable reported a saturated
        // second moment and therefore a variance of about 1e307 instead of the true value of zero
        // (M-8). Bounding after the tail integral is exact, not an approximation.
        $floor = $lower * $lower;
        $ceiling = $upper * $upper;
        if (!is_finite($floor) || !is_finite($ceiling) || $ceiling < $floor) {
            $point = self::clamp(self::boundedExp($safeMu), $lower, $upper);

            return $point * $point;
        }
        if (!is_finite($value)) {
            return $ceiling;
        }

        return self::clamp($value, $floor, $ceiling);
    }
}
