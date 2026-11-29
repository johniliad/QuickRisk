<?php

declare(strict_types=1);

/**
 * Portfolio attribution (audit P0-7).
 *
 * The portfolio total is a sum of scenario totals, so it is only meaningful if every incident
 * belongs to exactly one scenario. These tests pin the rule in the model, in the response, and in
 * both engines, so the assumption cannot quietly disappear from the documented output.
 */

return [
    'attribution: the model states how an incident is assigned to one scenario' => function (): void {
        $model = qk_test_model();
        $content = $model->content();
        $attribution = (array) ($content['portfolioAttribution'] ?? []);

        assertSame(
            'mutually-exclusive-accounting-scenarios',
            (string) $attribution['policy'],
            'The attribution policy must be machine-readable'
        );
        assertContains(
            'exactly one scenario',
            strtolower((string) $attribution['statement']),
            'The published rule must forbid double counting in words a reader can act on'
        );
        assertContains(
            'not be counted more than once',
            strtolower((string) $attribution['statement']),
            'The rule must state the consequence of double counting'
        );
    },

    'attribution: the posterior response carries the rule with the portfolio total' => function (): void {
        $response = qk_test_calculate(qk_test_payload(qk_test_profile()), 20261206, 1000);
        $attribution = (array) ($response['portfolio']['attribution'] ?? []);

        assertSame(
            'mutually-exclusive-accounting-scenarios',
            (string) $attribution['policy'],
            'A response with a joint portfolio total must state the attribution policy'
        );
        assertTrue(
            strlen((string) $attribution['statement']) > 40,
            'The statement must be the published rule, not a placeholder'
        );
    },

    'attribution: the legacy response carries the same rule' => function (): void {
        $model = qk_test_model();
        $payload = QkValidation::validatePayload($model, qk_test_payload(qk_test_profile()));
        $response = FairEngine::calculateAssessment($model, $payload, 20261207, 1000);
        $attribution = (array) ($response['portfolio']['attribution'] ?? []);

        assertSame(
            'mutually-exclusive-accounting-scenarios',
            (string) $attribution['policy'],
            'The legacy engine sums scenario exposures too, so it must disclose the same rule'
        );
    },
];
