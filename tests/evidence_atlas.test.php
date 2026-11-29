<?php

declare(strict_types=1);

return [
    'evidence atlas: the public atlas is complete, machine-checkable and hash-linked' => function (): void {
        $path = qk_test_model()->modelPath() . '/evidence-atlas.json';
        assertTrue(is_file($path), 'The model must publish evidence-atlas.json');
        $atlas = json_decode((string) file_get_contents($path), true);
        assertTrue(is_array($atlas), 'The evidence atlas must be valid JSON');
        assertSame('EA-1.0', (string) ($atlas['schemaVersion'] ?? ''), 'The atlas schema must be versioned');
        assertSame('2.5.0', (string) ($atlas['generatedFrom']['modelVersion'] ?? ''), 'The atlas must be bound to the active model version');
        assertSame('CAL-3.4', (string) ($atlas['generatedFrom']['calibrationVersion'] ?? ''), 'The atlas must be bound to the active calibration');
        assertTrue((bool) ($atlas['machineChecks']['metadataComplete'] ?? false), 'Every source must have complete EM-1.0 metadata');
        assertSame(6, (int) ($atlas['machineChecks']['sourceCount'] ?? 0), 'All six evidence sources must be represented');

        foreach ((array) $atlas['sources'] as $source) {
            $relative = (string) ($source['evidenceFile'] ?? '');
            $evidencePath = dirname(__DIR__) . '/' . $relative;
            assertTrue(is_file($evidencePath), 'Evidence file missing for atlas source ' . (string) ($source['id'] ?? ''));
            assertSame(
                hash_file('sha256', $evidencePath),
                (string) ($source['evidenceFileSha256'] ?? ''),
                'The atlas hash must identify the exact evidence file for ' . (string) ($source['id'] ?? '')
            );
            assertTrue(isset($source['role'], $source['classification'], $source['evidenceMetadata'], $source['permittedUses'], $source['prohibitedUses'], $source['useDeclarationBasis']), 'Every atlas source must expose role, classification, metadata and explicit use declarations');
        }
    },

    'evidence atlas: public and model copies are byte-identical and visibility is declared' => function (): void {
        $modelPath = qk_test_model()->modelPath() . '/evidence-atlas.json';
        $publicPath = dirname(__DIR__) . '/frontend/public/evidence-atlas.json';
        assertTrue(is_file($publicPath), 'The frontend must publish the public evidence atlas copy');
        assertSame(
            hash_file('sha256', $modelPath),
            hash_file('sha256', $publicPath),
            'The public frontend copy must be byte-identical to the authoritative model copy'
        );
        $manifest = qk_test_model()->manifest();
        assertTrue(
            in_array('evidence-atlas.json', (array) ($manifest['visibility']['public'] ?? []), true),
            'The model manifest must declare the atlas public'
        );
    },

    'evidence atlas: the public artifact carries no fitted draws or server-only parameter fields' => function (): void {
        $text = (string) file_get_contents(qk_test_model()->modelPath() . '/evidence-atlas.json');
        foreach (['severityMu', 'scenarioWeights', 'posteriorDraws', 'attackRate', 'drawCount', 'packageSha256'] as $forbidden) {
            assertFalse(str_contains($text, $forbidden), 'The public atlas must not expose server-only fitted parameter field ' . $forbidden);
        }
    },

    'evidence atlas: the calibration runner and standalone exporter are wired' => function (): void {
        $runner = (string) file_get_contents(dirname(__DIR__) . '/calibration/run.py');
        $exporter = dirname(__DIR__) . '/calibration/export_evidence_atlas.py';
        assertTrue(str_contains($runner, 'export_evidence_atlas('), 'Calibration export must regenerate the atlas');
        assertTrue(is_file($exporter), 'A standalone atlas exporter must exist for audit use');
    },
];
