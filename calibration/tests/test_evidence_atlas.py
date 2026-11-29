from __future__ import annotations

import hashlib
import json
import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "calibration"))

from src.export import canonical_json  # noqa: E402


class EvidenceAtlasTests(unittest.TestCase):
    def test_integrity_digest_reproduces_from_the_payload_excluding_integrity(self) -> None:
        path = ROOT / "fairquickmodel" / "evidence-atlas.json"
        atlas = json.loads(path.read_text(encoding="utf-8"))
        integrity = atlas.pop("integrity")
        self.assertEqual("atlas-payload-excluding-integrity", integrity["hashBasis"])
        self.assertEqual(
            integrity["canonicalPayloadSha256"],
            hashlib.sha256(canonical_json(atlas)).hexdigest(),
        )

    def test_every_source_hash_identifies_the_evidence_file(self) -> None:
        atlas = json.loads((ROOT / "fairquickmodel" / "evidence-atlas.json").read_text(encoding="utf-8"))
        self.assertTrue(atlas["machineChecks"]["metadataComplete"])
        for source in atlas["sources"]:
            self.assertIsInstance(source["permittedUses"], list)
            self.assertIsInstance(source["prohibitedUses"], list)
            self.assertIn(source["useDeclarationBasis"], {"explicit-evidence-file", "manifest-role-derived"})
            evidence_path = ROOT / source["evidenceFile"]
            self.assertEqual(
                hashlib.sha256(evidence_path.read_bytes()).hexdigest(),
                source["evidenceFileSha256"],
                source["id"],
            )


if __name__ == "__main__":
    unittest.main()
