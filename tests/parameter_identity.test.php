<?php

declare(strict_types=1);

/**
 * Parameter identity partitioning tests.
 *
 * These contracts prevent provenance corrections from reseeding an otherwise identical calculation
 * while ensuring that numeric and structural runtime parameters still select a different stream.
 */

return [
    'parameter identity: calculation and provenance projections are separate and complete' => function (): void {
        $parameters = qk_test_model()->parameters();
        $calculation = qk_parameter_calculation_projection($parameters);
        $provenance = qk_parameter_provenance_projection($parameters);

        foreach ([
            qk_parameter_artifact_hash($parameters),
            qk_parameter_calculation_hash($parameters),
            qk_parameter_provenance_hash($parameters),
        ] as $hash) {
            assertSame(1, preg_match('/^[0-9a-f]{64}$/', $hash), 'Every parameter identity hash must be a SHA-256 hex string');
        }

        assertTrue(
            !isset($calculation['posteriorInference']['evidencePackageVersion']),
            'The evidence-package label is provenance and must not enter the calculation projection'
        );
        assertSame(
            'EVID-QK-2.1.0',
            (string) ($provenance['posteriorInference']['evidencePackageVersion'] ?? ''),
            'The evidence-package label must remain visible in the provenance projection'
        );
        assertTrue(
            isset($calculation['posteriorInference']['drawCount']),
            'The posterior draw count is calculation-relevant and must remain in the calculation projection'
        );
        assertTrue(
            isset($calculation['scenarioAccounting']['dependenceModel']['sharedShockProbability']),
            'A numeric dependence parameter must remain calculation-relevant even when the current engine does not yet use it'
        );
        assertTrue(
            isset($calculation['frequency']['unknownPolicy']['weights']),
            'Unknown-answer frequency weights are calculation-relevant'
        );
        assertTrue(
            !isset($calculation['frequency']['source']),
            'A source citation must not enter the calculation projection'
        );
        assertTrue(
            isset($provenance['frequency']['source']),
            'A source citation must remain visible in the provenance projection'
        );
        assertTrue(
            isset($provenance['plausibilityReview']['status']),
            'Calibration review status is audit/provenance metadata'
        );

        $metadataOnly = $parameters;
        $metadataOnly['posteriorInference']['evidencePackageVersion'] = 'EVID-QK-TEST-ONLY';
        assertSame(
            qk_parameter_calculation_hash($parameters),
            qk_parameter_calculation_hash($metadataOnly),
            'Correcting a provenance label must not change the calculation hash'
        );
        assertNotSame(
            qk_parameter_provenance_hash($parameters),
            qk_parameter_provenance_hash($metadataOnly),
            'Correcting a provenance label must change the provenance hash'
        );
        assertNotSame(
            qk_parameter_artifact_hash($parameters),
            qk_parameter_artifact_hash($metadataOnly),
            'Correcting a provenance label must still change the complete artifact hash'
        );

        $numeric = $parameters;
        $numeric['sampling']['lossMagnitudeSigmaFloor'] = (float) $numeric['sampling']['lossMagnitudeSigmaFloor'] + 0.01;
        assertNotSame(
            qk_parameter_calculation_hash($parameters),
            qk_parameter_calculation_hash($numeric),
            'A numeric severity parameter must change the calculation hash'
        );
    },

    'parameter identity: deterministic seeds ignore provenance but not numeric parameters' => function (): void {
        $model = qk_test_model();
        $inference = qk_load_inference(qk_config(), $model);
        $validated = QkValidation::validatePayload($model, qk_test_payload(qk_test_profile()));
        $baselineSeed = qk_deterministic_seed($validated, $model, $inference, qk_config(), 1000);

        $property = new ReflectionProperty(QkModel::class, 'parameters');

        $metadataModel = clone $model;
        $metadataParameters = $metadataModel->parameters();
        $metadataParameters['posteriorInference']['evidencePackageVersion'] = 'EVID-QK-TEST-ONLY';
        $metadataParameters['frequency']['source'] = 'Corrected provenance text that must not reseed the calculation';
        $property->setValue($metadataModel, $metadataParameters);
        $metadataSeed = qk_deterministic_seed($validated, $metadataModel, $inference, qk_config(), 1000);
        assertSame(
            $baselineSeed,
            $metadataSeed,
            'A provenance-only parameter correction must not change the deterministic seed'
        );

        $numericModel = clone $model;
        $numericParameters = $numericModel->parameters();
        $numericParameters['sampling']['lossMagnitudeSigmaFloor'] = (float) $numericParameters['sampling']['lossMagnitudeSigmaFloor'] + 0.01;
        $property->setValue($numericModel, $numericParameters);
        $numericSeed = qk_deterministic_seed($validated, $numericModel, $inference, qk_config(), 1000);
        assertNotSame(
            $baselineSeed,
            $numericSeed,
            'A numeric calculation parameter change must change the deterministic seed'
        );
    },
];
