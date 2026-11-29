<?php

declare(strict_types=1);

/**
 * QuickRisk — calculation orchestration.
 *
 * Separated from the HTTP entry point so that the same code path can be executed
 * from the command line by the test suite and the release tools. Nothing in this
 * file writes assessment data to any storage medium.
 */

/**
 * Loads the active model once per request.
 *
 * @param array<string,mixed> $config
 */
function qk_load_model(array $config): QkModel
{
    static $model = null;

    if (!$model instanceof QkModel) {
        $model = QkModel::load($config);
    }

    return $model;
}

/** Loads the version-matched posterior package once per request. */
function qk_load_inference(array $config, QkModel $model): QkInferenceRepository
{
    static $inference = null;

    if (!$inference instanceof QkInferenceRepository) {
        $inference = QkInferenceRepository::load($config, $model);
    }

    return $inference;
}

/**
 * Derives the default calculation seed from the complete validated assessment and the exact
 * numerical identity of the model artefacts.
 *
 * Identical answers under an identical calculation configuration therefore produce identical output
 * on every request, while a changed answer, calculation-relevant parameter, algorithm contract or
 * iteration count selects a different deterministic stream. Provenance corrections inside
 * `parameters.json` are hashed separately and deliberately do not reseed an otherwise identical
 * calculation. The seed is still disclosed in the transient response but is never stored. A seed
 * explicitly supplied by an internal replay/test harness continues to take precedence.
 *
 * @param array<string,mixed> $validated
 * @param array<string,mixed> $config
 */
function qk_deterministic_seed(array $validated, QkModel $model, QkInferenceRepository $inference, array $config, int $iterations): int
{
    $parameters = $model->parameters();
    $digest = hash('sha256', qk_canonical_json([
        'input' => $validated,
        'iterations' => $iterations,
        'algorithmVersion' => (string) ($parameters['engineLimits']['algorithmVersion'] ?? 'QKE-2.5.0'),
        'modelVersion' => (string) ($model->versionMeta()['modelVersion'] ?? ''),
        'schemaVersion' => (string) ($model->versionMeta()['schemaVersion'] ?? ''),
        'parametersCalculationHash' => qk_parameter_calculation_hash($parameters),
        'packageDigest' => (string) ($inference->metadata()['packageDigest'] ?? ''),
        'schema' => 'quickrisk-deterministic-seed-v2',
    ]), true);
    $parts = unpack('N', substr($digest, 0, 4));

    return ((int) ($parts[1] ?? 0) % 2147483646) + 1;
}

/**
 * Validates a payload, runs the simulation and returns the response array.
 *
 * @param array<string,mixed> $config
 * @param array<string,mixed> $payload
 * @return array<string,mixed>
 */
function qk_handle_calculation(array $config, array $payload, ?int $iterations = null, ?int $seed = null, ?QkProgressReporter $progress = null): array
{
    $model = qk_load_model($config);

    $validated = QkValidation::validatePayload($model, $payload);
    unset($payload);
    $progress?->add(2.0, 'validation', 'Assessment validated');
    $inference = qk_load_inference($config, $model);
    $resolvedIterations = $iterations ?? $model->defaultIterations();
    $actualSeed = $seed ?? qk_deterministic_seed($validated, $model, $inference, $config, $resolvedIterations);

    $response = QkRiskEngine::calculateAssessment(
        $model,
        $inference,
        $validated,
        $actualSeed,
        $iterations,
        $progress
    );

    unset($validated, $seed);

    return $response;
}

/**
 * Streams one calculation as newline-delimited JSON.
 *
 * The transport is still one stateless POST: no job id, queue, session, file or stored assessment
 * is created. Progress events use a deterministic 100-unit work model. Validation/security failures
 * that occur after streaming begins are emitted as terminal `error` events rather than exposing
 * internals or pretending that a partial result exists.
 *
 * @param array<string,mixed> $config
 * @param array<string,mixed> $server
 */
function qk_dispatch_calculation_stream(
    array $config,
    array $server,
    ?string $rawBody = null,
    ?int $iterations = null,
    ?int $seed = null
): void {
    $emit = null;
    $streamStarted = false;
    try {
        QkHttp::requirePost($server);
        QkCsrf::assertTrustedRequest($config, $server);
        QkRateLimiter::assertWithinLimit($config, QkHttp::clientIp($config, $server));
        $payload = QkHttp::readJsonBody($config, $server, $rawBody);

        QkHttp::securityHeaders($config, $server);
        QkHttp::setHeader('Content-Type', 'application/x-ndjson; charset=utf-8');
        QkHttp::setHeader('Cache-Control', 'no-store, no-transform');
        QkHttp::setHeader('X-Accel-Buffering', 'no');
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            http_response_code(200);
        }
        @ini_set('zlib.output_compression', '0');
        while (PHP_SAPI !== 'cli' && ob_get_level() > 0) {
            @ob_end_flush();
        }

        $emit = static function (array $event): void {
            echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            if (PHP_SAPI !== 'cli') {
                @flush();
            }
        };
        $streamStarted = true;
        $emit([
            'type' => 'start',
            'progress' => 0,
            'totalUnits' => 100,
            'unitBasis' => 'deterministic-weighted-calculation-work-units',
            'streamFormat' => 'quickrisk-calculation-ndjson-v1',
        ]);
        $progress = new QkProgressReporter($emit);
        $concurrencyLocks = QkRateLimiter::acquireConcurrency($config, QkHttp::clientIp($config, $server));
        try {
            $response = qk_handle_calculation($config, $payload, $iterations, $seed, $progress);
        } finally {
            QkRateLimiter::releaseConcurrency($concurrencyLocks);
        }
        unset($payload);
        $progress->complete('finalising', 'Finalising response');
        $emit(['type' => 'result', 'payload' => $response]);
        QkLog::event('CALCULATION_COMPLETED', $config);
        return;
    } catch (Throwable $exception) {
        if ($exception instanceof QkRequestException) {
            $status = $exception->httpStatus();
            $error = ['code' => $exception->errorCode(), 'message' => $exception->getMessage()];
            if ($exception->errorCode() === 'RATE_LIMITED') {
                $error['retryAfter'] = (int) ($config['rateLimit']['windowSeconds'] ?? 300);
            }
        } elseif ($exception instanceof QkValidationException) {
            $status = 422;
            $error = ['code' => $exception->errorCode(), 'message' => $exception->getMessage()];
        } elseif ($exception instanceof QkModelException) {
            $status = 503;
            $error = [
                'code' => 'MODEL_UNAVAILABLE',
                'message' => 'The risk model is temporarily unavailable. Please try again later.',
            ];
        } else {
            $status = 500;
            $error = [
                'code' => 'CALCULATION_FAILED',
                'message' => 'The calculation could not be completed. Please try again.',
            ];
        }

        if ($streamStarted && $emit !== null) {
            $emit(['type' => 'error', 'httpStatus' => $status, 'error' => $error]);
            return;
        }

        QkLog::event((string) ($error['code'] ?? 'CALCULATION_FAILED'), $config);
        QkHttp::sendJson(['status' => 'error', 'error' => $error], $status, $config);
    }
}

/**
 * Full request decision path for the calculation endpoint.
 *
 * Returns the HTTP status and the JSON payload that should be sent, so that the same
 * decisions can be exercised by the automated test suite without a web server. The
 * entry point itself (api/calculate.php) only sends what this function returns.
 *
 * @param array<string,mixed> $config
 * @param array<string,mixed> $server Request server variables
 * @param string|null $rawBody Pre-read body; null reads php://input
 * @return array{status:int,payload:array<string,mixed>}
 */
function qk_dispatch_calculation(
    array $config,
    array $server,
    ?string $rawBody = null,
    ?int $iterations = null,
    ?int $seed = null
): array {
    try {
        QkHttp::requirePost($server);
        QkCsrf::assertTrustedRequest($config, $server);
        QkRateLimiter::assertWithinLimit($config, QkHttp::clientIp($config, $server));

        $payload = QkHttp::readJsonBody($config, $server, $rawBody);
        $concurrencyLocks = QkRateLimiter::acquireConcurrency($config, QkHttp::clientIp($config, $server));
        try {
            $response = qk_handle_calculation($config, $payload, $iterations, $seed);
        } finally {
            QkRateLimiter::releaseConcurrency($concurrencyLocks);
        }
        unset($payload);

        QkLog::event('CALCULATION_COMPLETED', $config);

        return ['status' => 200, 'payload' => $response];
    } catch (QkRequestException $exception) {
        QkLog::event($exception->errorCode(), $config);

        $error = ['code' => $exception->errorCode(), 'message' => $exception->getMessage()];
        if ($exception->errorCode() === 'RATE_LIMITED') {
            $error['retryAfter'] = (int) ($config['rateLimit']['windowSeconds'] ?? 300);
        }

        return [
            'status' => $exception->httpStatus(),
            'payload' => ['status' => 'error', 'error' => $error],
        ];
    } catch (QkValidationException $exception) {
        QkLog::event('VALIDATION_FAILED', $config);

        return [
            'status' => 422,
            'payload' => [
                'status' => 'error',
                'error' => ['code' => $exception->errorCode(), 'message' => $exception->getMessage()],
            ],
        ];
    } catch (QkModelException $exception) {
        QkLog::event('MODEL_INVALID', $config);

        return [
            'status' => 503,
            'payload' => [
                'status' => 'error',
                'error' => [
                    'code' => 'MODEL_UNAVAILABLE',
                    'message' => 'The risk model is temporarily unavailable. Please try again later.',
                ],
            ],
        ];
    } catch (Throwable $exception) {
        QkLog::event('CALCULATION_FAILED', $config);

        return [
            'status' => 500,
            'payload' => [
                'status' => 'error',
                'error' => [
                    'code' => 'CALCULATION_FAILED',
                    'message' => 'The calculation could not be completed. Please try again.',
                ],
            ],
        ];
    }
}
