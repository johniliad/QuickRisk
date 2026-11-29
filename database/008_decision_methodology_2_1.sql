-- 008 — Decision Lab methodology 2.1 and board-pack version 2.1.
--
-- Methodology 2.1 is the first schema-aware revision of the active posterior treatment-effects
-- model. It exposes the component structure of treatment effects (frequency, primary magnitude,
-- secondary probability and secondary magnitude) in the client contract. The server validation
-- and persistence boundary already requires methodology 2.1; this migration records that version
-- in the methodology registry so a fresh database and an upgraded database agree.
--
-- Existing 2.0 workspaces remain readable. Version 2.0 is disabled only for new writes.

USE `iliadis_quickrisk`;

INSERT INTO decision_methodology_versions (version, is_active, notes) VALUES
  ('2.1', TRUE, 'Current posterior treatment-effects methodology. Exposes component levers for frequency, primary magnitude, secondary probability and secondary magnitude.')
ON DUPLICATE KEY UPDATE
  is_active = TRUE,
  notes = VALUES(notes);

UPDATE decision_methodology_versions
SET is_active = FALSE
WHERE version = '2.0';
