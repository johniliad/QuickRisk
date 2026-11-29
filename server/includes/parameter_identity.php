<?php

declare(strict_types=1);

/**
 * QuickRisk — parameter identity partitioning.
 *
 * `parameters.json` mixes three kinds of information:
 *   - numeric and structural values that determine calculation output;
 *   - methodological declarations;
 *   - provenance, source, rationale and audit annotations.
 *
 * The deterministic seed must change when calculation-relevant values change, but must not be
 * reseeded merely because a source citation, evidence-package label or explanatory note is
 * corrected. The split below is deliberately conservative: every numeric or structural runtime
 * value remains in the calculation projection unless it is explicitly declared as provenance.
 * The complete-file hash remains available separately for artifact identity.
 */

require_once __DIR__ . '/canonical_json.php';

const QK_PARAMETER_CALCULATION_HASH_SCHEMA = 'quickrisk-parameter-calculation-v1';
const QK_PARAMETER_PROVENANCE_HASH_SCHEMA = 'quickrisk-parameter-provenance-v1';

/**
 * Returns the calculation and provenance projections of the parameter file.
 *
 * @param array<string,mixed> $parameters
 * @return array{calculation:array<string,mixed>,provenance:array<string,mixed>}
 */
function qk_parameter_identity_partition(array $parameters): array
{
    [$calculation, $provenance] = qk_parameter_identity_split_node($parameters, '');

    return [
        'calculation' => $calculation,
        'provenance' => $provenance,
    ];
}

/** @param array<string,mixed> $parameters */
function qk_parameter_calculation_projection(array $parameters): array
{
    return qk_parameter_identity_partition($parameters)['calculation'];
}

/** @param array<string,mixed> $parameters */
function qk_parameter_provenance_projection(array $parameters): array
{
    return qk_parameter_identity_partition($parameters)['provenance'];
}

/**
 * Hash of the values allowed to influence deterministic calculation identity.
 *
 * @param array<string,mixed> $parameters
 */
function qk_parameter_calculation_hash(array $parameters): string
{
    return hash('sha256', qk_canonical_json([
        'schema' => QK_PARAMETER_CALCULATION_HASH_SCHEMA,
        'parameters' => qk_parameter_calculation_projection($parameters),
    ]));
}

/**
 * Hash of declared provenance, source and explanatory metadata removed from the seed input.
 *
 * @param array<string,mixed> $parameters
 */
function qk_parameter_provenance_hash(array $parameters): string
{
    return hash('sha256', qk_canonical_json([
        'schema' => QK_PARAMETER_PROVENANCE_HASH_SCHEMA,
        'parameters' => qk_parameter_provenance_projection($parameters),
    ]));
}

/**
 * Hash of the complete parameter artifact. This is an audit identity, not the seed input.
 *
 * @param array<string,mixed> $parameters
 */
function qk_parameter_artifact_hash(array $parameters): string
{
    return hash('sha256', qk_canonical_json($parameters));
}

/**
 * Explicitly provenance-only paths. Dot segments are object keys, not wildcard syntax.
 *
 * Numeric fields inside otherwise methodological sections are intentionally retained unless the
 * whole section is audit disclosure rather than runtime input. In particular,
 * scenarioAccounting.dependenceModel.sharedShockProbability remains in the calculation projection
 * so a future dependence implementation cannot silently reuse the same seed contract.
 *
 * @return array<string,true>
 */
function qk_parameter_identity_provenance_paths(): array
{
    return [
        'parametersSchemaVersion' => true,
        'modelId' => true,
        'calibrationVersion' => true,
        'classificationLegend' => true,
        'frequencyIdentification' => true,
        'plausibilityReview' => true,
        'unknownAnswerDisclosure' => true,
        'impactMultiplier.decomposition' => true,
        'scenarioAccounting.countingUnit' => true,
        'scenarioAccounting.attributionRule' => true,
        'scenarioAccounting.attributionPrecedence' => true,
        'posteriorInference.schemaVersion' => true,
        'posteriorInference.packageVersion' => true,
        'posteriorInference.evidencePackageVersion' => true,
        'posteriorInference.referenceClassSupplies' => true,
        'posteriorInference.lossMagnitudeSource' => true,
        'posteriorInference.confidenceLanguage' => true,
        'incidentCostComponents.responseRecoveryCost.meaning' => true,
        'incidentCostComponents.responseRecoveryCost.unknownPolicy' => true,
        'incidentCostComponents.secondaryConsequenceCost.meaning' => true,
        'incidentCostComponents.secondaryConsequenceCost.unknownPolicy' => true,
        'susceptibility.basis' => true,
    ];
}

/** Keys whose values are annotations wherever they occur in the parameter tree. */
function qk_parameter_identity_is_annotation_key(string $key): bool
{
    static $annotationKeys = [
        'answerInterpretation' => true,
        'classification' => true,
        'evidence' => true,
        'formula' => true,
        'limitation' => true,
        'limitations' => true,
        'measuredOn' => true,
        'meaning' => true,
        'note' => true,
        'notes' => true,
        'previousBehaviour' => true,
        'scope' => true,
        'source' => true,
        'units' => true,
        'whyNotLower' => true,
    ];

    return isset($annotationKeys[$key])
        || str_ends_with($key, 'Note')
        || str_ends_with($key, 'Rationale');
}

/**
 * Recursively split one associative or list array.
 *
 * @param array<mixed> $node
 * @return array{0:array<mixed>,1:array<mixed>}
 */
function qk_parameter_identity_split_node(array $node, string $path): array
{
    $provenancePaths = qk_parameter_identity_provenance_paths();
    $calculation = [];
    $provenance = [];

    foreach ($node as $key => $value) {
        $keyString = (string) $key;
        $childPath = $path === '' ? $keyString : $path . '.' . $keyString;

        if (isset($provenancePaths[$childPath]) || qk_parameter_identity_is_annotation_key($keyString)) {
            $provenance[$key] = $value;
            continue;
        }

        if (is_array($value)) {
            [$childCalculation, $childProvenance] = qk_parameter_identity_split_node($value, $childPath);
            if ($childCalculation !== [] || $childProvenance === []) {
                $calculation[$key] = $childCalculation;
            }
            if ($childProvenance !== []) {
                $provenance[$key] = $childProvenance;
            }
            continue;
        }

        $calculation[$key] = $value;
    }

    return [$calculation, $provenance];
}
