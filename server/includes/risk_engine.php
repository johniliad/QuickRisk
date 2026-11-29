<?php

declare(strict_types=1);

require_once __DIR__ . '/fair_engine.php';
require_once __DIR__ . '/posterior_engine.php';
require_once __DIR__ . '/inference_repository.php';
require_once __DIR__ . '/input_quality.php';

/**
 * Selects the validated posterior engine, or the legacy engine only when that is the configured
 * choice.
 *
 * Fail-closed by default (audit P0-6): an enabled-but-invalid package throws QkModelException,
 * which the handler maps to 503 MODEL_UNAVAILABLE. The legacy engine answers a different question
 * (annualised exposure, not realised annual totals), so silently substituting it would change the
 * meaning of the published number. A deployment that genuinely wants the legacy engine sets
 * `inferenceFallback = 'legacy'` or `inferenceEnabled = false`; either way `meta.engine` states it.
 */
final class QkRiskEngine
{
    /** @param array<string,mixed> $payload */
    public static function calculateAssessment(
        QkModel $model,
        QkInferenceRepository $inference,
        array $payload,
        int $seed,
        ?int $iterations = null,
        ?QkProgressReporter $progress = null
    ): array {
        if (self::usesPosterior($inference)) {
            $response = QkPosteriorEngine::calculateAssessment($model, $inference, $payload, $seed, $iterations, $progress);
        } else {
            self::assertLegacyAllowed($inference);
            $response = FairEngine::calculateAssessment($model, $payload, $seed, $iterations);
        }

        $warnings = QkInputQuality::costCombinationWarnings(
            $model,
            (array) ($payload['profileAnswers'] ?? []),
            (array) ($payload['scenarioAnswers'] ?? [])
        );
        if ($warnings !== []) {
            $response['portfolio']['inputQualityWarnings'] = $warnings;
        }
        foreach ($warnings as $warning) {
            $response['portfolio']['confidence']['reasons'][] = 'Cost input review: ' . (string) $warning['message'];
        }

        return $response;
    }

    /** @param array<string,mixed> $payload */
    public static function lossVectors(
        QkModel $model,
        QkInferenceRepository $inference,
        array $payload,
        int $seed,
        int $iterations
    ): array {
        if (self::usesPosterior($inference)) {
            return QkPosteriorEngine::lossVectors($model, $inference, $payload, $seed, $iterations);
        }

        self::assertLegacyAllowed($inference);

        return FairEngine::lossVectors($model, $payload, $seed, $iterations);
    }

    public static function usesPosterior(QkInferenceRepository $inference): bool
    {
        return $inference->isActive();
    }

    private static function assertLegacyAllowed(QkInferenceRepository $inference): void
    {
        if ($inference->allowsLegacyFallback()) {
            return;
        }

        throw new QkModelException('INFERENCE_UNAVAILABLE');
    }
}
