"""Machine-checkable evidence atlas export.

The atlas is a public audit artefact: it exposes what each source is allowed to inform, the
sampling and transportability metadata needed to interpret it, and hashes of the exact evidence
files used. It does not expose server-only fitted parameters or posterior draws.
"""

from __future__ import annotations

import json
from pathlib import Path

from src.export import canonical_json, sha256_file

ATLAS_SCHEMA_VERSION = "EA-1.0"
REQUIRED_METADATA_FIELDS = [
    "schemaVersion",
    "samplingUnit",
    "conditioningPopulation",
    "weighting",
    "detectionBasis",
    "employeeBandDefinition",
    "observationWindow",
    "currency",
    "sourceLocators",
    "transportabilityLimitations",
    "effectMeasurementBasis",
]


def load_json(path: Path) -> dict:
    return json.loads(path.read_text(encoding="utf-8"))


def _write_json(path: Path, value: object) -> None:
    text = json.dumps(value, indent=2, ensure_ascii=False, allow_nan=False)
    path.write_text(text + "\n", encoding="utf-8", newline="\n")


def _use_list(value: object) -> list[str]:
    if value is None:
        return []
    if isinstance(value, list):
        return [str(entry) for entry in value]
    return [str(value)]


def build_evidence_atlas(evidence_directory: Path, calibration_report: dict, model_metadata: dict) -> dict:
    manifest = load_json(evidence_directory / "manifest.json")
    sources = []
    missing = []
    for entry in manifest.get("sources", []):
        source_id = str(entry.get("id", ""))
        filename = str(entry.get("file", ""))
        path = evidence_directory / filename
        if source_id == "" or filename == "" or not path.is_file():
            missing.append({"source": source_id or filename, "missing": "evidence-file"})
            continue
        evidence = load_json(path)
        metadata = evidence.get("evidenceMetadata")
        if not isinstance(metadata, dict):
            missing.append({"source": source_id, "missing": "evidenceMetadata"})
            metadata = {}
        for field in REQUIRED_METADATA_FIELDS:
            if field not in metadata:
                missing.append({"source": source_id, "missing": f"evidenceMetadata.{field}"})

        locators = metadata.get("sourceLocators", [])
        permitted = evidence.get("permittedUses", evidence.get("permittedRole"))
        prohibited = evidence.get("prohibitedUses", evidence.get("prohibitedRole"))
        useBasis = "explicit-evidence-file"
        if permitted is None:
            # Some provenance or holdout files do not repeat a use list because the manifest role
            # is itself the complete permitted use. Record that derivation explicitly instead of
            # emitting null and making the atlas look as though use is unrestricted.
            permitted = [entry.get("role")]
            useBasis = "manifest-role-derived"
        if prohibited is None:
            prohibited = []
        sources.append({
            "id": source_id,
            "publisher": evidence.get("publisher"),
            "title": evidence.get("title"),
            "url": evidence.get("url"),
            "evidenceFile": f"calibration/evidence/{filename}",
            "evidenceFileSha256": sha256_file(path),
            "role": entry.get("role"),
            "classification": entry.get("classification"),
            "permittedUses": _use_list(permitted),
            "prohibitedUses": _use_list(prohibited),
            "useDeclarationBasis": useBasis,
            "limitations": evidence.get("limitations", []),
            "evidenceMetadata": metadata,
            "machineReadableLocatorCount": sum(
                1 for locator in locators if isinstance(locator, dict) and locator.get("machineReadable") is True
            ),
            "locatorCount": len(locators) if isinstance(locators, list) else 0,
        })

    transportability = []
    for source in sources:
        for limitation in source["evidenceMetadata"].get("transportabilityLimitations", []):
            transportability.append({"sourceId": source["id"], "limitation": limitation})

    atlas = {
        "schemaVersion": ATLAS_SCHEMA_VERSION,
        "generatedFrom": {
            "evidencePackageVersion": manifest.get("packageVersion"),
            "evidenceGeneratedAt": manifest.get("generatedAt"),
            "modelId": model_metadata.get("modelId"),
            "modelVersion": model_metadata.get("modelVersion"),
            "calibrationVersion": model_metadata.get("calibrationVersion"),
            "inferencePackageVersion": model_metadata.get("packageVersion"),
            "algorithmVersion": model_metadata.get("algorithmVersion"),
            "reviewedAt": calibration_report.get("reviewedAt"),
        },
        "purpose": "Public machine-checkable evidence provenance and transportability atlas. It identifies what each source may and may not inform; it is not validation of organisation-specific predictions.",
        "validation": {
            "status": calibration_report.get("status"),
            "validationClaim": calibration_report.get("validationClaim"),
            "validationScope": calibration_report.get("validationScope", []),
            "organisationPredictiveValidity": calibration_report.get("organisationPredictiveValidity"),
            "productionMagnitudeChainValidated": calibration_report.get("productionMagnitudeChainValidated"),
            "knownValidationGap": calibration_report.get("knownValidationGap"),
        },
        "activationPolicy": manifest.get("activationPolicy", {}),
        "sources": sources,
        "transportabilityRegister": transportability,
        "machineChecks": {
            "metadataSchema": manifest.get("metadataSchema"),
            "requiredMetadataFields": REQUIRED_METADATA_FIELDS,
            "sourceCount": len(sources),
            "sourcesWithCompleteRequiredMetadata": sum(
                1 for source in sources if all(field in source["evidenceMetadata"] for field in REQUIRED_METADATA_FIELDS)
            ),
            "metadataComplete": missing == [],
            "missing": missing,
        },
    }
    # A self-hash cannot contain itself. The integrity value therefore hashes the canonical
    # atlas payload before this `integrity` object is added; auditors can remove `integrity`,
    # canonicalise the remaining object and reproduce the digest exactly.
    atlas["integrity"] = {
        "algorithm": "SHA-256",
        "canonicalisation": "json-sort_keys-compact-separators-ascii",
        "hashBasis": "atlas-payload-excluding-integrity",
        "canonicalPayloadSha256": __import__("hashlib").sha256(canonical_json(atlas)).hexdigest(),
    }
    return atlas


def export_evidence_atlas(evidence_directory: Path, report_path: Path, output_path: Path, model_metadata: dict) -> dict:
    report = load_json(report_path)
    atlas = build_evidence_atlas(evidence_directory, report, model_metadata)
    output_path.parent.mkdir(parents=True, exist_ok=True)
    _write_json(output_path, atlas)
    return atlas
