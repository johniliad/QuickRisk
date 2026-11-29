<?php

declare(strict_types=1);

/**
 * QuickRisk — shared test helpers and fixtures.
 */

function qk_test_model(): QkModel
{
    static $model = null;
    if (!$model instanceof QkModel) {
        $model = qk_load_model(qk_config());
    }

    return $model;
}

/**
 * Baseline organisation profile used by most tests: a medium organisation with
 * moderate dependency, significant exposure and moderate controls.
 *
 * @return array<string,string>
 */
function qk_test_profile(array $overrides = []): array
{
    $profile = [
        'QP1' => '50_250M',
        // CAL-3.1: the reference class is selected by employee count, not revenue.
        'QP9' => 'MEDIUM_50_249',
        'QP2' => 'HIGH',
        'QP3' => 'SIGNIFICANT',
        'QP4' => 'SIGNIFICANT',
        'QP5' => 'MODERATE',
        'QP6' => 'MODERATE',
        'QP7' => 'MODERATE',
        'QP8' => '100_500K',
    'QP10' => '50_250K',
    'QP11' => '50_250K',
    ];

    return array_replace($profile, $overrides);
}

/**
 * @param array<string,string> $profileAnswers
 * @param array<string,array<string,string>>|null $scenarioAnswers
 * @return array<string,mixed>
 */
function qk_test_payload(array $profileAnswers = [], ?array $scenarioAnswers = null): array
{
    $model = qk_test_model();

    $scenarioAnswers = $scenarioAnswers ?? qk_test_scenario_answers();

    $organisationAnswers = [];
    foreach ($profileAnswers as $questionCode => $optionCode) {
        $organisationAnswers[] = ['questionCode' => $questionCode, 'optionCode' => $optionCode];
    }

    $scenarios = [];
    foreach ($model->scenarioOrder() as $scenarioCode) {
        $answers = [];
        foreach ($scenarioAnswers[$scenarioCode] ?? [] as $questionCode => $optionCode) {
            $answers[] = ['questionCode' => $questionCode, 'optionCode' => $optionCode];
        }
        $scenarios[] = ['scenarioCode' => $scenarioCode, 'answers' => $answers];
    }

    return [
        'schemaVersion' => (string) $model->manifest()['schemaVersion'],
        'modelId' => $model->modelId(),
        'disclaimer' => [
            'acknowledged' => true,
            'version' => (string) $model->manifest()['disclaimerVersion'],
        ],
        'organisationAnswers' => $organisationAnswers,
        'scenarioAnswers' => $scenarios,
    ];
}

/**
 * Default scenario answers: "Possible" likelihood and "Significant" impact for all
 * five scenarios.
 *
 * @return array<string,array<string,string>>
 */
function qk_test_scenario_answers(string $likelihood = 'POSSIBLE', string $impact = 'SIGNIFICANT'): array
{
    $model = qk_test_model();
    $answers = [];

    foreach ($model->scenarioOrder() as $scenarioCode) {
        $scenario = $model->scenario($scenarioCode);
        $answers[$scenarioCode] = [
            (string) $scenario['likelihoodQuestion']['code'] => $likelihood,
            (string) $scenario['impactQuestion']['code'] => $impact,
        ];
    }

    return $answers;
}

/**
 * Runs a calculation with a fixed seed so that results are reproducible.
 *
 * @param array<string,mixed> $payload
 * @return array<string,mixed>
 */
function qk_test_calculate(array $payload, int $seed = 20261029, int $iterations = 5000): array
{
    // Test-process memoisation of immutable calculation fixtures. The key contains the complete
    // payload and numeric stream contract, so no test can observe another test's input. Responses
    // are pure arrays and PHP copy-on-write prevents a test that edits its copy from mutating the
    // cached fixture. This shortens the serial suite without reducing iteration counts or coverage.
    static $cache = [];
    $key = hash('sha256', qk_canonical_json($payload) . '|' . $seed . '|' . $iterations);
    if (!array_key_exists($key, $cache)) {
        $cache[$key] = qk_handle_calculation(qk_config(), $payload, $iterations, $seed);
    }

    return $cache[$key];
}

/**
 * Copies the active inference package into a temporary directory and corrupts it, so the
 * fail-closed contract can be exercised without touching the repository copy.
 *
 * @return array{0:QkModel,1:QkInferenceRepository,2:string}
 */
function qk_test_broken_inference(string $fallback): array
{
    $model = qk_test_model();
    $source = $model->modelPath() . '/inference';
    $target = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qk-inference-' . bin2hex(random_bytes(4));
    mkdir($target, 0777, true);
    foreach (glob($source . '/*.json') ?: [] as $file) {
        copy($file, $target . DIRECTORY_SEPARATOR . basename($file));
    }
    file_put_contents($target . DIRECTORY_SEPARATOR . 'reference-classes.json', "\n");
    $config = qk_config();
    $config['inferencePath'] = $target;
    $config['inferenceFallback'] = $fallback;

    return [$model, QkInferenceRepository::load($config, $model), $target];
}

/** Removes a temporary inference package created by qk_test_broken_inference(). */
function qk_test_cleanup_inference(string $directory): void
{
    foreach (glob($directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    if (is_dir($directory)) {
        rmdir($directory);
    }
}

/**
 * @param array<string,mixed> $response
 * @return array<string,mixed>
 */
function qk_test_scenario(array $response, string $code): array
{
    foreach ($response['scenarios'] as $scenario) {
        if ($scenario['code'] === $code) {
            return $scenario;
        }
    }

    qk_fail('Scenario ' . $code . ' was not present in the response');
}

/**
 * @param array<string,mixed> $response
 */
function qk_test_sum_expected(array $response): float
{
    $total = 0.0;
    foreach ($response['scenarios'] as $scenario) {
        $total += (float) $scenario['statistics']['expectedAnnualLoss'];
    }

    return $total;
}

/**
 * Recursively scans a directory for files with one of the supplied extensions.
 *
 * @param array<int,string> $extensions
 * @return array<int,string>
 */
function qk_test_files(string $directory, array $extensions): array
{
    $matches = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        if (!$file->isFile()) {
            continue;
        }
        if (in_array(strtolower($file->getExtension()), $extensions, true)) {
            $matches[] = $file->getPathname();
        }
    }

    sort($matches);

    return $matches;
}

function qk_test_repository_root(): string
{
    return dirname(__DIR__);
}
