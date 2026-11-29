-- QuickRisk Live methodology 1.1 — 30-day incident-pressure overlay.
-- Methodology 1.0 records remain readable; only new writes using 1.0 are disabled.

INSERT INTO methodology_versions (version, description, enabled, created_at)
VALUES ('1.1', 'QuickRisk Live deterministic SOC overlay v1.1: annual baseline prorated to 30 days before the SOC multiplier; soft-capped telemetry.', 1, UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE description = VALUES(description), enabled = 1;

UPDATE methodology_versions
SET enabled = 0
WHERE version = '1.0';
