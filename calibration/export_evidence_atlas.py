from __future__ import annotations

import argparse
from pathlib import Path

from src.evidence_atlas import export_evidence_atlas


def main() -> int:
    parser = argparse.ArgumentParser(description="Export the public QuickRisk evidence atlas")
    parser.add_argument("--evidence", type=Path, required=True)
    parser.add_argument("--report", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--model-version", default="2.5.0")
    parser.add_argument("--calibration-version", default="CAL-3.4")
    parser.add_argument("--package-version", default="PINF-QK-3.4.0")
    parser.add_argument("--algorithm-version", default="QKE-2.5.0")
    options = parser.parse_args()

    atlas = export_evidence_atlas(
        options.evidence,
        options.report,
        options.output,
        {
            "modelId": "FAIR-QK-2.0",
            "modelVersion": options.model_version,
            "calibrationVersion": options.calibration_version,
            "packageVersion": options.package_version,
            "algorithmVersion": options.algorithm_version,
        },
    )
    print(f"Evidence atlas written to {options.output}")
    print(f"Metadata complete: {atlas['machineChecks']['metadataComplete']}")
    return 0 if atlas["machineChecks"]["metadataComplete"] else 1


if __name__ == "__main__":
    raise SystemExit(main())
