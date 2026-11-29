<?php

declare(strict_types=1);

return [
    'sensitivity factorisation: frequency and magnitude cache keys are restricted to their causal inputs' => function (): void {
        $source = (string) file_get_contents(dirname(__DIR__) . '/server/includes/posterior_engine.php');

        assertTrue(
            str_contains($source, "self::profileCacheKey(\$profile, ['QP3', 'QP5'])"),
            'Frequency allocation reuse must be keyed only by the frequency-relevant profile answers'
        );
        assertTrue(
            str_contains($source, "self::profileCacheKey(\$profile, ['QP1', 'QP8', 'QP10'])"),
            'Primary loss-component reuse must not be invalidated by frequency-only answers'
        );
        assertTrue(
            str_contains($source, "self::profileCacheKey(\$profile, ['QP1', 'QP11'])"),
            'Secondary magnitude reuse must not be invalidated by frequency-only answers'
        );
        assertTrue(
            str_contains($source, "self::profileCacheKey(\$profile, ['QP4', 'QP5'])"),
            'Secondary-probability modifier reuse must be restricted to its actual modifier inputs'
        );
        assertTrue(
            str_contains($source, '$particleSetKey') && str_contains($source, '$drawIndex'),
            'Particle-level reuse must be bound to the exact request-local particle set and draw'
        );
    },

    'sensitivity factorisation: exact integration remains the declared estimator' => function (): void {
        $source = (string) file_get_contents(dirname(__DIR__) . '/server/includes/posterior_engine.php');

        assertTrue(str_contains($source, 'exact-weighted-all-particles'), 'Exact all-particle integration must remain declared');
        assertTrue(str_contains($source, 'Exact weighted expectation over a particle set'), 'The exact integration path must remain present');
        assertFalse(str_contains($source, 'approximate-frequency-reuse'), 'Factorisation must not become a hidden approximation mode');
    },
];
