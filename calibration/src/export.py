"""Deterministic export of Bayesian posterior packages for the PHP runtime."""

from __future__ import annotations

import hashlib
import json
import math
import random
from pathlib import Path


def canonical_json(value: object) -> bytes:
    return json.dumps(value, sort_keys=True, separators=(",", ":"), ensure_ascii=True).encode("utf-8")


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def _write_json(path: Path, value: object, compact: bool = False) -> None:
    """Writes deterministic UTF-8/LF JSON.

    `allow_nan=False` is a correctness gate, not a style choice: Python serialises `NaN`/`Infinity`
    as bare tokens that are not valid JSON, so a non-finite estimate would produce a package the PHP
    runtime cannot parse (and whose hash changes with no visible cause). `newline="\\n"` keeps the
    bytes identical on a Windows checkout, so the published hashes describe the content rather than
    the client's line-ending policy (M-10).
    """
    if compact:
        text = json.dumps(value, separators=(",", ":"), ensure_ascii=True, allow_nan=False)
    else:
        text = json.dumps(value, indent=2, ensure_ascii=False, allow_nan=False)
    path.write_text(text + "\n", encoding="utf-8", newline="\n")


def stream_seed(seed: int, *parts: str) -> int:
    """Derives an independent 31-bit stream seed from a base seed and a purpose key.

    One shared generator means appending a treatment — or reordering the library — rewrites every
    later treatment's draws, so a review cannot tell an added control from a changed one. Deriving
    each `(treatment, lever)` stream from its own key makes the package insertion-invariant (M-10).
    """
    material = "|".join([str(seed), *parts]).encode("utf-8")
    return int.from_bytes(hashlib.sha256(material).digest()[:4], "big") % 2147483646 + 1


def _treatment_posterior(treatment: dict, seed: int, count: int) -> dict:
    """Beta-PERT draws on the declared support.

    The previous implementation re-centred a Beta on the unit interval and clipped the result at
    0.99, so draws fell outside the stated three-point range (privileged MFA spanned
    0.1506-0.6296 against a declared 0.20-0.50). Scaling the Beta to [min, max] keeps every draw
    inside the range the analyst stated. Each lever draws from its own SHA-256-derived stream.
    """
    output = {}
    treatment_id = str(treatment.get("id", ""))
    version = str(treatment.get("version", "1.0"))
    for lever in ("frequency", "magnitude"):
        estimate = treatment.get(lever)
        if not estimate:
            output[lever] = None
            continue
        rng = random.Random(stream_seed(seed, treatment_id, version, lever))
        minimum = float(estimate["min"])
        mode = float(estimate["mostLikely"])
        maximum = float(estimate["max"])
        if maximum < minimum:
            minimum, maximum = maximum, minimum
        mode = min(max(mode, minimum), maximum)

        if maximum - minimum <= 1.0e-12:
            draws = [min(max(minimum, 0.0), 0.99)] * count
            output[lever] = {
                "alpha": None,
                "beta": None,
                "min": minimum,
                "mode": mode,
                "max": maximum,
                "mean": draws[0],
                "q025": draws[0],
                "q975": draws[0],
                "draws": draws,
            }
            continue

        lam = 4.0
        alpha = 1.0 + lam * ((mode - minimum) / (maximum - minimum))
        beta = 1.0 + lam * ((maximum - mode) / (maximum - minimum))
        draws = [
            minimum + (maximum - minimum) * rng.betavariate(alpha, beta)
            for _ in range(count)
        ]
        ordered = sorted(draws)
        output[lever] = {
            "alpha": alpha,
            "beta": beta,
            "min": minimum,
            "mode": mode,
            "max": maximum,
            "mean": sum(draws) / count,
            "q025": ordered[int(0.025 * (count - 1))],
            "q975": ordered[int(0.975 * (count - 1))],
            "draws": draws,
        }
    return output


def export_treatment_posteriors(evidence: dict, output_directory: Path, draw_count: int, seed: int) -> dict:
    source = evidence["treatment-priors"]
    treatments = {}
    for treatment in source["treatments"]:
        treatments[treatment["id"]] = {
            "version": treatment["version"],
            "name": treatment["name"],
            "status": "assumption-only",
            "fitMethod": "beta-pert-on-declared-support",
            "streamKey": f"{treatment['id']}|{treatment['version']}",
            "evidenceIds": [source["source"]],
            **{
                lever: value
                for lever, value in _treatment_posterior(treatment, seed, draw_count).items()
            },
        }
    package = {
        "schemaVersion": "1.0.0",
        "drawCount": draw_count,
        "status": "assumption-only",
        "treatments": treatments,
    }
    _write_json(output_directory / "treatment-posteriors.json", package, compact=True)
    return package



def clean_generated_output(output_directory: Path) -> None:
    """Remove only files owned by the exporter, before any package file is written.

    The treatment export and the main export write into the same directory. Cleaning must therefore
    happen once before either writer starts; cleaning inside the main export after the treatment file
    had been written would delete a file whose hash the manifest then tries to publish (P2-11).
    Unknown files are never touched.
    """
    output_directory.mkdir(parents=True, exist_ok=True)
    managed = {
        "reference-classes.json",
        "calibration-report.json",
        "treatment-posteriors.json",
        "manifest.json",
    }
    for path in output_directory.iterdir():
        if path.is_file() and (path.name in managed or (path.name.startswith("posterior-") and path.suffix == ".json")):
            path.unlink()


def export_posterior_package(
    reference_classes: dict,
    draws: dict,
    validation: dict,
    evidence_manifest: dict,
    output_directory: Path,
    model_metadata: dict,
) -> None:
    output_directory.mkdir(parents=True, exist_ok=True)
    _write_json(output_directory / "reference-classes.json", reference_classes)
    class_files = {}
    for class_name, class_draws in draws["classes"].items():
        filename = f"posterior-{class_name}.json"
        _write_json(output_directory / filename, {
            "drawCount": draws["drawCount"],
            "class": class_name,
            "draws": class_draws,
        }, compact=True)
        class_files[class_name] = filename
    _write_json(output_directory / "calibration-report.json", validation)
    files = [
        "reference-classes.json",
        "calibration-report.json",
        "treatment-posteriors.json",
        *class_files.values(),
    ]
    hashes = {name: sha256_file(output_directory / name) for name in files}
    activation_passed = validation.get("status") == "reference-fit-checks-passed"
    manifest = {
        "schemaVersion": "1.0.0",
        "modelId": model_metadata["modelId"],
        "modelVersion": model_metadata["modelVersion"],
        "calibrationVersion": model_metadata["calibrationVersion"],
        "methodologyVersion": model_metadata["methodologyVersion"],
        "packageVersion": model_metadata["packageVersion"],
        "evidencePackageVersion": evidence_manifest["packageVersion"],
        "active": bool(activation_passed),
        "status": validation.get("status", "not-validated"),
        # Real provenance, not a hard-coded claim: a synthetic fixture run must never present itself as
        # an evidence-backed package (M-10).
        "synthetic": bool(model_metadata.get("synthetic", False)),
        "drawCount": draws["drawCount"],
        "seed": model_metadata["seed"],
        # Replay identity needs the algorithm and the stream contract, not only the version labels.
        "algorithmVersion": model_metadata.get("algorithmVersion", ""),
        "streamSpecification": {
            "basis": "sha256",
            "classSpec": "{seed}|class|{className}|{algorithmVersion}",
            "treatmentSpec": "{seed}|treatment|{treatmentId}|{treatmentVersion}|{lever}",
            "manifestStreams": [
                "posterior-draws",
                "secondary-logit-offsets",
                "treatment-frequency",
                "treatment-magnitude",
            ],
        },
        "files": {
            "referenceClasses": "reference-classes.json",
            "calibrationReport": "calibration-report.json",
            "treatmentPosteriors": "treatment-posteriors.json",
            "posteriorDraws": class_files,
        },
        "hashes": hashes,
        "hashesAlgorithm": "sha256",
        "validationReport": "calibration-report.json",
        "generatedAt": model_metadata["generatedAt"],
    }
    _write_json(output_directory / "manifest.json", manifest)
