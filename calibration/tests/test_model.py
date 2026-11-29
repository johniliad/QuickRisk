from __future__ import annotations

import hashlib
import json
import math
import random
import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "calibration"))

from src.model import (  # noqa: E402
    CLASSES,
    SCENARIOS,
    build_joint_parameter_model,
    build_reference_classes,
    fit_lognormal_quantiles,
    load_evidence,
    sample_joint_posterior,
)
from src.validate import interval_coverage, posterior_predictive_check  # noqa: E402


class ModelTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.evidence = load_evidence(ROOT / "calibration" / "evidence")
        cls.model = build_joint_parameter_model(build_reference_classes(cls.evidence))

    def test_lognormal_fit_recovers_known_parameters(self) -> None:
        quantiles = [
            {"probability": 0.25, "value": math.exp(0.5 + (-0.6744897501960817 * 0.8))},
            {"probability": 0.5, "value": math.exp(0.5)},
            {"probability": 0.9, "value": math.exp(0.5 + (1.2815515655446004 * 0.8))},
            {"probability": 0.95, "value": math.exp(0.5 + (1.6448536269514722 * 0.8))},
        ]
        fitted = fit_lognormal_quantiles(quantiles)
        self.assertAlmostEqual(0.5, fitted["mu"], places=5)
        self.assertAlmostEqual(0.8, fitted["sigma"], places=5)

    def test_reference_classes_are_complete_and_sourced(self) -> None:
        self.assertEqual(set(CLASSES), set(self.model["classes"]))
        for name, reference in self.model["classes"].items():
            self.assertEqual("dsit-csbs-2025-2026", reference["prevalence"]["sourceId"], name)
            self.assertEqual("dsit-csbs-2025-2026", reference["materiality"]["sourceId"], name)
            self.assertGreater(reference["severity"]["mean"], 0.0)
            self.assertGreater(reference["severity"]["sigma"], 0.0)

    def test_packaged_draws_carry_no_pricing_fields_the_runtime_ignores(self) -> None:
        """The payload must not imply a role for fields no runtime path prices (audit D-12)."""
        draws = sample_joint_posterior(self.model, 100, random.Random(99))
        for name in CLASSES:
            for draw in draws["classes"][name]:
                for retired in ("severityMu", "severitySigma", "primaryShare"):
                    self.assertNotIn(retired, draw)
                self.assertIn("scenarioSecondaryLogitOffsets", draw)

    def test_severity_fit_is_compared_in_one_currency(self) -> None:
        """The reported fit error must not be the GBP/EUR conversion factor (audit D-10)."""
        report = posterior_predictive_check(self.model, None, random.Random(7))
        micro = report["classes"]["micro"]
        self.assertEqual("EUR", report["comparisonCurrency"])
        # ln(1 / 0.8567923137255) = 0.15456 was being reported as fit error; the fit itself is 0.05215.
        self.assertLess(micro["meanAbsoluteLogQuantileError"], 0.10)
        self.assertAlmostEqual(0.05215103785442471, micro["meanAbsoluteLogQuantileError"], places=6)

    def test_supplied_observations_change_the_predictive_check(self) -> None:
        """Observations must be scored, not accepted and ignored (audit D-9)."""
        without = posterior_predictive_check(self.model, None, random.Random(11))
        scored = posterior_predictive_check(self.model, {"severity": [5000.0, 250000.0]}, random.Random(11))

        self.assertEqual("not-assessed", without["observations"]["status"])
        self.assertEqual("scored", scored["observations"]["status"])
        self.assertEqual(2, scored["observations"]["count"])
        self.assertEqual("EUR", scored["observations"]["currency"])
        self.assertNotEqual(without["observations"], scored["observations"])
        self.assertEqual("passed", scored["status"])

    def test_joint_draws_share_scenario_weights(self) -> None:
        draws = sample_joint_posterior(self.model, 100, random.Random(1234))
        self.assertEqual(100, draws["drawCount"])
        for name in CLASSES:
            for draw in draws["classes"][name]:
                self.assertAlmostEqual(1.0, sum(draw["scenarioWeights"]), places=12)
                self.assertEqual(len(SCENARIOS), len(draw["scenarioWeights"]))
                self.assertEqual(len(SCENARIOS), len(draw["scenarioFrequencyLogOffsets"]))
                self.assertGreater(draw["attackRate"], 0.0)
                self.assertTrue(0.0 < draw["materialProbability"] <= 1.0)

    def test_interval_coverage_contains_observation(self) -> None:
        coverage = interval_coverage([1.0, 2.0, 3.0, 4.0], [2.5], [0.8, 0.95])
        self.assertEqual(1, coverage["0.8"]["covered"])
        self.assertEqual(1, coverage["0.95"]["covered"])

    def test_exported_package_is_active_hashed_and_non_synthetic(self) -> None:
        package = ROOT / "fairquickmodel" / "inference"
        manifest = json.loads((package / "manifest.json").read_text(encoding="utf-8"))
        self.assertTrue(manifest["active"])
        self.assertFalse(manifest["synthetic"])
        self.assertEqual("reference-fit-checks-passed", manifest["status"])
        for filename, expected in manifest["hashes"].items():
            digest = hashlib.sha256((package / filename).read_bytes()).hexdigest()
            self.assertEqual(expected, digest, filename)

    def test_evidence_roles_include_the_required_sources(self) -> None:
        ids = {source["id"] for source in self.evidence["manifest"]["sources"]}
        self.assertIn("dsit-csbs-2025-2026", ids)
        self.assertIn("ibm-cost-of-a-data-breach-2025", ids)
        self.assertIn("verizon-dbir-2026", ids)
        self.assertIn("ecb-annual-reference-rates-2025", ids)

    def test_crps_matches_the_brute_force_pair_sum(self) -> None:
        from src.validate import crps

        samples = [1.0, 2.5, 4.0, 8.0, 16.0]
        observations = [3.0, 7.5]
        closed = crps(samples, observations)
        brute = []
        for target in observations:
            first = sum(abs(value - target) for value in samples) / len(samples)
            second = sum(
                abs(samples[left] - samples[right])
                for left in range(len(samples))
                for right in range(len(samples))
            ) / (2.0 * len(samples) ** 2)
            brute.append(first - second)
        for expected, actual in zip(brute, closed):
            self.assertAlmostEqual(expected, actual, places=12)

    def test_treatment_draws_stay_inside_the_declared_support(self) -> None:
        import random

        from src.export import _treatment_posterior

        treatment = {
            "frequency": {"min": 0.20, "mostLikely": 0.30, "max": 0.50},
            "magnitude": {"min": 0.10, "mostLikely": 0.25, "max": 0.40},
        }
        draws = _treatment_posterior(treatment, random.Random(7), 500)
        for lever, estimate in treatment.items():
            entry = draws[lever]
            self.assertGreaterEqual(min(entry["draws"]), estimate["min"] - 1.0e-12, lever)
            self.assertLessEqual(max(entry["draws"]), estimate["max"] + 1.0e-12, lever)
            self.assertEqual(estimate["min"], entry["min"], lever)
            self.assertEqual(estimate["max"], entry["max"], lever)

    def test_frequency_factors_match_the_band_ratios(self) -> None:
        model_ratios = self.model["questionnaireModel"]["frequencyFactors"]
        self.assertAlmostEqual(1.0, model_ratios["POSSIBLE"], places=12)
        self.assertAlmostEqual(0.099979, model_ratios["VERY_UNLIKELY"], places=6)
        self.assertAlmostEqual(0.299938, model_ratios["UNLIKELY"], places=6)
        self.assertAlmostEqual(2.499688, model_ratios["LIKELY"], places=6)
        self.assertAlmostEqual(5.999584, model_ratios["VERY_LIKELY"], places=6)


if __name__ == "__main__":
    unittest.main()
