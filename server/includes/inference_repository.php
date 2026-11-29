<?php

declare(strict_types=1);

require_once __DIR__ . '/model_loader.php';
require_once __DIR__ . '/canonical_json.php';

final class QkInferenceException extends RuntimeException
{
}

/** Read-only access to a validated, versioned Bayesian posterior package. */
final class QkInferenceRepository
{
    private const REQUIRED_CLASSES = ['micro', 'small', 'medium', 'large', 'large_enterprise', 'unknown'];

    /** @var array<string,mixed> */
    private array $manifest;

    /** @var array<string,mixed> */
    private array $reference;

    /** @var array<string,mixed> */
    private array $report;

    private bool $active;

    private string $path;

    /** Fail-closed policy for an enabled but unusable package: 'error' or 'legacy'. */
    private string $fallbackPolicy;

    /** Stable code for why an enabled package could not be used, or '' when it was usable. */
    private string $loadError;

    /** @var array<string,array<int,array<string,mixed>>> */
    private array $classDrawCache = [];

    /** @var array<string,mixed>|null */
    private ?array $treatmentPackage = null;

    /**
     * @param array<string,mixed> $manifest
     * @param array<string,mixed> $reference
     * @param array<string,mixed> $report
     */
    private function __construct(
        string $path,
        array $manifest,
        array $reference,
        array $report,
        bool $active,
        string $fallbackPolicy = 'error',
        string $loadError = ''
    ) {
        $this->path = $path;
        $this->manifest = $manifest;
        $this->reference = $reference;
        $this->report = $report;
        $this->active = $active;
        $this->fallbackPolicy = $fallbackPolicy === 'legacy' ? 'legacy' : 'error';
        $this->loadError = $loadError;
    }

    /** @param array<string,mixed> $config */
    public static function load(array $config, QkModel $model): self
    {
        $default = $model->modelPath() . DIRECTORY_SEPARATOR . 'inference';
        $configured = $config['inferencePath'] ?? null;
        $path = is_string($configured) && $configured !== '' ? $configured : $default;
        $enabled = ($config['inferenceEnabled'] ?? true) === true;
        $policy = strtolower((string) ($config['inferenceFallback'] ?? 'error')) === 'legacy'
            ? 'legacy'
            : 'error';

        if (!$enabled) {
            // Explicitly disabled: the legacy engine is the configured choice, not a fallback.
            return new self($path, [], [], [], false, 'legacy', '');
        }

        if (!is_dir($path)) {
            return new self($path, [], [], [], false, $policy, 'INFERENCE_PACKAGE_MISSING');
        }

        try {
            $manifest = self::readObject($path . DIRECTORY_SEPARATOR . 'manifest.json');
            $reference = self::readObject($path . DIRECTORY_SEPARATOR . 'reference-classes.json');
            $reportFile = (string) ($manifest['validationReport'] ?? 'calibration-report.json');
            $report = self::readObject($path . DIRECTORY_SEPARATOR . $reportFile);
            self::validatePackage($manifest, $reference, $report, $model, $path);
            $active = ($manifest['active'] ?? false) === true;
            if (($manifest['synthetic'] ?? true) !== false) {
                $active = false;
            }

            return new self($path, $manifest, $reference, $report, $active, $policy, '');
        } catch (Throwable $exception) {
            // The reason is reduced to a stable code: exception messages can contain filesystem
            // paths, and this value is published in the response metadata.
            return new self($path, [], [], ['status' => 'invalid'], false, $policy, 'INFERENCE_PACKAGE_INVALID');
        }
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Whether an unusable package may fall back to the legacy engine.
     *
     * With the default 'error' policy an enabled-but-invalid package must fail closed, because the
     * legacy engine answers a different question (annualised exposure, not realised annual totals).
     */
    public function allowsLegacyFallback(): bool
    {
        return $this->fallbackPolicy === 'legacy';
    }

    /** Stable code for the load failure, or '' when the package was usable. */
    public function loadError(): string
    {
        return $this->loadError;
    }

    /** @return array<string,mixed> */
    public function metadata(): array
    {
        return [
            'mode' => $this->active ? 'posterior-reference-class' : 'legacy-heuristic',
            'active' => $this->active,
            'fallbackPolicy' => $this->fallbackPolicy,
            'loadError' => $this->loadError,
            'packageVersion' => (string) ($this->manifest['packageVersion'] ?? ''),
            'evidencePackageVersion' => (string) ($this->manifest['evidencePackageVersion'] ?? ''),
            'status' => (string) ($this->manifest['status'] ?? ($this->report['status'] ?? 'inactive')),
            'drawCount' => (int) ($this->manifest['drawCount'] ?? 0),
            'referencePackageHash' => (string) ($this->manifest['hashes']['reference-classes.json'] ?? ''),
            // Replay identity (M-10). `referencePackageHash` covers a single file, so a mutation to a
            // posterior draw file, the treatment posteriors or the calibration report left the
            // reported identity unchanged. This digest covers every hashed runtime file.
            'packageDigest' => $this->packageDigest(),
            'packageHashBasis' => 'all-manifest-hashes',
            'validationScope' => (array) ($this->report['validationScope'] ?? []),
            'knownValidationGap' => (string) ($this->report['knownValidationGap'] ?? ''),
            'evidenceSources' => (array) ($this->report['evidenceSources'] ?? []),
        ];
    }

    /**
     * Replay identity over every hashed runtime file (M-10).
     *
     * The manifest hash map already covers the reference classes, the calibration report, the
     * treatment posteriors and every `posterior-*.json` file. Hashing that map gives one value that
     * changes whenever any file the runtime reads changes, which a single-file hash cannot do.
     */
    public function packageDigest(): string
    {
        $hashes = (array) ($this->manifest['hashes'] ?? []);
        if ($hashes === []) {
            return '';
        }
        ksort($hashes, SORT_STRING);

        return hash('sha256', qk_canonical_json($hashes));
    }

    public function referenceClass(string $organisationSizeCode): string
    {
        foreach (self::REQUIRED_CLASSES as $class) {
            // CAL-3.1 selects by employee count (QP9). Older packages exposed the same mapping as
            // qp1Codes (revenue), which is kept as a fallback so a historical package still loads
            // and is labelled by its own version.
            $codes = (array) (
                $this->reference['classes'][$class]['qp9Codes']
                ?? $this->reference['classes'][$class]['qp1Codes']
                ?? []
            );
            if (in_array($organisationSizeCode, $codes, true)) {
                return $class;
            }
        }

        return 'unknown';
    }

    /**
     * Accepts either a reference-class name ("medium") or a QP1 size code ("50_250M").
     *
     * referenceClass() maps a size code to a class. The draw and class-model accessors take a
     * class, so re-running them through referenceClass() turned every class back into "unknown"
     * and every organisation silently shared one posterior file.
     */
    private function normaliseClass(string $classOrSizeCode): string
    {
        if (in_array($classOrSizeCode, self::REQUIRED_CLASSES, true)) {
            return $classOrSizeCode;
        }

        return $this->referenceClass($classOrSizeCode);
    }

    /** @return array<string,mixed> */
    public function referenceClassModel(string $class): array
    {
        $class = $this->normaliseClass($class);
        if (!isset($this->reference['classes'][$class])) {
            throw new QkInferenceException('Unknown reference class.');
        }

        return (array) $this->reference['classes'][$class];
    }

    public function drawCount(string $class): int
    {
        $class = $this->normaliseClass($class);
        $file = $this->classFile($class);
        $data = self::readObject($this->path . DIRECTORY_SEPARATOR . $file);

        return (int) ($data['drawCount'] ?? 0);
    }

    /** @return array<string,mixed> */
    public function draw(string $class, int $index): array
    {
        $class = $this->normaliseClass($class);
        if (!isset($this->classDrawCache[$class])) {
            $file = $this->classFile($class);
            $data = self::readObject($this->path . DIRECTORY_SEPARATOR . $file);
            if ((string) ($data['class'] ?? '') !== $class || !is_array($data['draws'] ?? null)) {
                throw new QkInferenceException('Posterior class package is malformed.');
            }
            $this->classDrawCache[$class] = array_values($data['draws']);
        }
        $draws = $this->classDrawCache[$class];
        if ($draws === []) {
            throw new QkInferenceException('Posterior class package is empty.');
        }
        $count = count($draws);

        return (array) $draws[(($index % $count) + $count) % $count];
    }

    /** @return array<string,array<string,mixed>|null>|null */
    public function treatmentEffect(string $treatmentId, string $version, int $index): ?array
    {
        if (!$this->active) {
            return null;
        }
        if ($this->treatmentPackage === null) {
            $file = (string) ($this->manifest['files']['treatmentPosteriors'] ?? 'treatment-posteriors.json');
            $path = $this->path . DIRECTORY_SEPARATOR . $file;
            $expected = (string) ($this->manifest['hashes'][$file] ?? '');
            if ($expected === '' || !is_file($path) || !hash_equals($expected, hash_file('sha256', $path))) {
                throw new QkInferenceException('Treatment posterior file failed integrity validation.');
            }
            $this->treatmentPackage = self::readObject($path);
        }
        $treatment = $this->treatmentPackage['treatments'][$treatmentId] ?? null;
        if (!is_array($treatment) || (string) ($treatment['version'] ?? '') !== $version) {
            return null;
        }

        $result = [];
        foreach (['frequency', 'magnitude'] as $lever) {
            $entry = $treatment[$lever] ?? null;
            if (!is_array($entry) || !is_array($entry['draws'] ?? null) || $entry['draws'] === []) {
                $result[$lever] = null;
                continue;
            }
            $draws = array_values($entry['draws']);
            $count = count($draws);
            $result[$lever] = [
                'value' => (float) $draws[(($index % $count) + $count) % $count],
                'mean' => (float) ($entry['mean'] ?? 0.0),
                'q025' => (float) ($entry['q025'] ?? 0.0),
                'q975' => (float) ($entry['q975'] ?? 0.0),
                'status' => (string) ($treatment['status'] ?? 'assumption-only'),
            ];
        }

        return $result;
    }

    /** @return array<string,mixed> */
    public function questionnaireModel(): array
    {
        return (array) ($this->reference['questionnaireModel'] ?? []);
    }

    /** @return array<int,string> */
    public function scenarioOrder(): array
    {
        return array_values((array) ($this->reference['scenarioOrder'] ?? []));
    }

    /**
     * Dispersion of the package's scenario frequency log-offsets.
     *
     * The engine needs it to widen an Unknown likelihood answer without moving the expected
     * *multiplier*: exp(k·δ) has mean exp(k²σ²/2), so the mean-preserving form subtracts
     * (k²−1)·σ²/2. Once the widened numerator is divided by the shared, random reference
     * denominator the resulting scenario rate and the portfolio total are not exactly
     * invariant on every draw; only the finite-package expectation is approximately preserved.
     * Reading sigma from the package keeps the correction versioned.
     */
    public function frequencyLogSigma(): float
    {
        $value = (float) ($this->reference['scenarioFrequencyLogSigma'] ?? 0.0);

        return is_finite($value) && $value > 0.0 ? $value : 0.0;
    }

    /**
     * Dispersion of the per-scenario secondary-loss logit offsets (CAL-2.6).
     *
     * The runtime needs sigma to remove the mean shift of the logit-normal transform: the
     * expectation of `logistic(logit(q) + eps)` is not exactly `q`, so `sigma^2 / 2` is subtracted
     * before the transform. Reading sigma from the package keeps the value versioned with the
     * particles it describes.
     */
    public function secondaryLogitSigma(): float
    {
        $value = (float) ($this->reference['scenarioSecondaryLogitSigma'] ?? 0.0);

        return is_finite($value) && $value > 0.0 ? $value : 0.0;
    }

    private function classFile(string $class): string
    {
        $safe = preg_replace('/[^a-z_]/', '', strtolower($class));
        if (!in_array($safe, self::REQUIRED_CLASSES, true)) {
            throw new QkInferenceException('Unknown posterior class file.');
        }
        $files = (array) ($this->manifest['files']['posteriorDraws'] ?? []);
        $file = (string) ($files[$safe] ?? '');
        if ($file === '' || basename($file) !== $file) {
            throw new QkInferenceException('Posterior draw file is missing.');
        }
        $path = $this->path . DIRECTORY_SEPARATOR . $file;
        $expected = (string) ($this->manifest['hashes'][$file] ?? '');
        if ($expected === '' || !is_file($path) || !hash_equals($expected, hash_file('sha256', $path))) {
            throw new QkInferenceException('Posterior draw file failed integrity validation.');
        }

        return $file;
    }

    /** @return array<string,mixed> */
    private static function readObject(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new QkInferenceException('Inference file is unreadable.');
        }
        $raw = file_get_contents($path);
        if ($raw === false || $raw === '') {
            throw new QkInferenceException('Inference file is empty.');
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new QkInferenceException('Inference file is invalid JSON.');
        }
        if (!is_array($decoded)) {
            throw new QkInferenceException('Inference file must contain an object.');
        }

        return $decoded;
    }

    /**
     * @param array<string,mixed> $manifest
     * @param array<string,mixed> $reference
     * @param array<string,mixed> $report
     */
    private static function validatePackage(
        array $manifest,
        array $reference,
        array $report,
        QkModel $model,
        string $path
    ): void {
        foreach (['modelId', 'modelVersion', 'calibrationVersion', 'methodologyVersion'] as $key) {
            if ((string) ($manifest[$key] ?? '') === '') {
                throw new QkInferenceException('Inference manifest is incomplete.');
            }
        }
        if ((string) $manifest['modelId'] !== $model->modelId()) {
            throw new QkInferenceException('Inference package model mismatch.');
        }
        if ((string) $manifest['modelVersion'] !== (string) $model->manifest()['modelVersion']) {
            throw new QkInferenceException('Inference package version mismatch.');
        }
        if ((string) $manifest['calibrationVersion'] !== (string) $model->manifest()['calibrationVersion']) {
            throw new QkInferenceException('Inference calibration mismatch.');
        }
        if (!is_array($reference['classes'] ?? null)) {
            throw new QkInferenceException('Reference classes are missing.');
        }
        foreach (self::REQUIRED_CLASSES as $class) {
            if (!isset($reference['classes'][$class]) || !is_array($reference['classes'][$class])) {
                throw new QkInferenceException('Reference class is missing: ' . $class);
            }
        }
        if ((int) ($manifest['drawCount'] ?? 0) < 100) {
            throw new QkInferenceException('Posterior draw count is too small.');
        }
        if ((string) ($manifest['status'] ?? '') !== (string) ($report['status'] ?? '')) {
            throw new QkInferenceException('Inference validation status mismatch.');
        }
        // Every hashed runtime file is verified, not only the two read during activation: a mutated
        // posterior draw file must fail closed at load rather than on first use (M-10).
        foreach ((array) ($manifest['hashes'] ?? []) as $file => $expected) {
            $expected = (string) $expected;
            $actual = hash_file('sha256', $path . DIRECTORY_SEPARATOR . basename((string) $file));
            if ($expected === '' || $actual === false || !hash_equals($expected, $actual)) {
                throw new QkInferenceException('Inference file failed integrity validation: ' . $file);
            }
        }
        if (($manifest['active'] ?? false) === true
            && (string) ($report['status'] ?? '') !== 'reference-fit-checks-passed') {
            throw new QkInferenceException('An unvalidated package cannot be active.');
        }
    }
}
