<?php

declare(strict_types=1);

return [
    'input quality: a coherent direct-cost combination produces no review warning' => function (): void {
        $warnings = QkInputQuality::costCombinationWarnings(
            qk_test_model(),
            qk_test_profile(),
            qk_test_scenario_answers()
        );

        assertSame([], $warnings, 'The standard fixture must not produce a spurious cost-combination warning');
    },

    'input quality: extreme response cost relative to downtime is surfaced without changing the calculation' => function (): void {
        $profile = qk_test_profile([
            'QP8' => 'LT25K',
            'QP10' => '1_5M',
            'QP11' => '50_250K',
        ]);
        $warnings = QkInputQuality::costCombinationWarnings(
            qk_test_model(),
            $profile,
            qk_test_scenario_answers()
        );
        $codes = array_column($warnings, 'code');

        assertTrue(
            in_array('response-cost-much-higher-than-daily-disruption', $codes, true),
            'A response cost more than 100x one disruption day must be surfaced'
        );
        foreach ($warnings as $warning) {
            assertSame('heuristic-consistency-check-not-validation-error', (string) $warning['basis'], 'Warnings must disclose their heuristic basis');
            assertFalse((bool) $warning['affectsCalculation'], 'Warnings must not claim to alter the calculation');
        }
    },

    'input quality: implausibly low response and secondary costs are surfaced' => function (): void {
        $profile = qk_test_profile([
            'QP8' => '2_10M',
            'QP10' => 'LT10K',
            'QP11' => 'LT10K',
        ]);
        $warnings = QkInputQuality::costCombinationWarnings(
            qk_test_model(),
            $profile,
            qk_test_scenario_answers()
        );
        $codes = array_column($warnings, 'code');

        assertTrue(
            in_array('response-cost-much-lower-than-daily-disruption', $codes, true),
            'A response cost below 2% of one disruption day must be surfaced'
        );
        assertTrue(
            in_array('secondary-cost-far-below-primary-cost', $codes, true)
                || in_array('cost-scale-far-below-organisation-size', $codes, true),
            'A negligible secondary-cost combination must produce a review warning'
        );
    },

    'input quality: warnings are included in the response envelope and confidence notes' => function (): void {
        $payload = qk_test_payload(qk_test_profile([
            'QP8' => 'LT25K',
            'QP10' => '1_5M',
            'QP11' => '50_250K',
        ]));
        $response = qk_test_calculate($payload, 20261101, 1000);
        $warnings = (array) ($response['portfolio']['inputQualityWarnings'] ?? []);

        assertTrue($warnings !== [], 'The calculation response must carry machine-readable input-quality warnings');
        assertTrue(isset($warnings[0]['code'], $warnings[0]['message'], $warnings[0]['basis']), 'Warning entries must be machine-readable');
        assertTrue(
            implode('\n', (array) $response['portfolio']['confidence']['reasons']) !== ''
                && str_contains(implode('\n', (array) $response['portfolio']['confidence']['reasons']), 'Cost input review:'),
            'Warning text must also reach the input-confidence notes shown in the results UI'
        );
    },
];
