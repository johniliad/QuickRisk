# Changelog

All notable changes to QuickRisk are recorded here. Versions follow the release
identity in `fairquickmodel/manifest.json`. The model, schema, calibration, methodology and
disclaimer versions move with a model release; the application version is tracked separately.
A published version's meaning is never edited in place.

## [Unreleased] — Rank 1–10 scientific corrections

### Model — CAL-3.3 / PINF-QK-3.3.0 / QKE-2.4.0 (schema 2.4.0)

Baseline `tests/expected/baseline-2.4.0.json` is `437922.61` expected annual loss at seed `20261029`,
5,000 iterations. The exact headline mean, exact scenario sum and uncertainty conditional mean agree;
the raw Monte Carlo mean remains disclosed separately for joint-path and Decision Lab reconciliation.
Historical baselines are unchanged.

- **Frequency identification (Rank 1).** Material-event frequency is constructed on the organisation-level
  probability scale before conversion to an annual Poisson intensity, and scenario attribution follows the
  documented one-incident-one-scenario policy.
- **Determinism and exact means (Rank 2).** The ordinary assessment seed is derived deterministically from
  the canonical payload, package digest, parameters hash, algorithm version and iteration count. Headline
  means use exact weighted particle integration; Monte Carlo remains the basis for percentiles, exceedance
  probabilities and joint paths. Exact primary/secondary component means and mean material frequency are
  integrated on the same basis, so the displayed frequency × magnitude and primary + secondary identities
  reconcile instead of mixing exact and sampled estimators.
- **Loss elicitation (Rank 3).** `qp8Elasticity` is now `1.0`, so the daily disruption-cost anchor enters
  linearly, and the scenario impact answer is labelled primary operational impact rather than total impact.
- **Exact sensitivity under the latency budget (Rank 4).** `sensitivity.maxParticles` is `0`: every
  post-evidence particle is integrated with its exact weight. Request-local pure memoisation and reuse of the
  current-answer baseline reduced the reference assessment from 42.41s to **19.19s** on this machine (production-default benchmark, measured while the verification suite was also running).
- **Trace and provenance (Rank 5).** The analyst view exposes the numeric calculation chain and distinguishes
  externally evidenced, transported, elicited and fixed-assumption components.
- **Decision Lab component levers (Rank 6).** Decision Lab methodology `2.1` supports `frequency`,
  `primaryMagnitude`, `secondaryProbability` and `secondaryMagnitude`. Legacy `magnitude` maps once to primary
  magnitude. Secondary counterfactuals reuse recorded Bernoulli uniforms and latent secondary magnitudes.
- **Evidence window (Rank 7).** The incident-count evidence schema carries `observationWindowYears` and the
  updater uses the declared window instead of a silent one-year assumption.
- **QuickRisk Live framing (Rank 8).** Live methodology `1.1` presents the overlay as short-horizon incident
  pressure rather than a recomputed annual EAL and reduces telemetry saturation. The API, persistence metadata,
  smoke test and deployment runbook are aligned with `1.1`; migration `007_live_methodology_1_1.sql` is required
  before Live saves are enabled.
- **Calibration labels (Rank 9).** The package reports `reference-fit-checks-passed` and states explicitly
  that organisation-level predictive validity and the production magnitude chain are not validated.
- **Release identity (Rank 10).** Model/schema `2.4.0`, calibration `CAL-3.3`, package `PINF-QK-3.3.0` and
  algorithm `QKE-2.4.0` are aligned; the regenerated baseline is recorded above.

## [Unreleased] — Part A corrections

### Model — CAL-3.2 / PINF-QK-3.2.0 (schema 2.3.0)

Baseline moves from `369572.05` to `379696.44` expected annual loss at seed `20261029`, 5,000
iterations (`tests/expected/baseline-2.3.0.json`). The move comes from the per-scenario streams: they
are now derived from `SHA-256(seed|scenario|code|algorithmVersion)` instead of `seed ^ crc32(...)`, so
every scenario draws from a documented stream. `baseline-2.0.0.json`, `2.1.0.json` and `2.2.0.json` are
untouched.

- **Variance is reported as its declared parts (M-2).** `portfolio.uncertainty` now carries
  `aleatoryVariancePerYear`, `epistemicVariance`, `totalVariancePerYear`, `varianceIdentityError`,
  `varianceMethod` and `weightsBasis`. The law of total variance is asserted on every request and the
  request fails closed if the parts do not reconcile. A new
  `QkDistributions::clampedLognormalSecondMoment()` supplies the second moment the split needs.
- **The exact posterior weights survive resampling (M-3).** `QkBayesianUpdater::update()` returns
  `weights`, `ancestorIndexes`, `logEvidence`, `supportParticles`, `supportCollapsed` and
  `observationWindowBasis`. The conditional mean and epistemic spread are computed from the weighted
  particles, so duplicated ancestors can no longer inflate them, and `distinctParameterDraws` reports
  the particle set rather than the iteration count.
- **Monte Carlo error names its estimator (M-3).** `QkPercentile::monteCarloError()` takes
  `(?float $standardError, int $iterations, float $threshold, string $basis)`, reports `iterations`
  (not `effectiveDraws`), an `interpretation`, and never marks a duplicated-ancestor sample
  informative.
- **The sensitivity no longer depends on request history (M-4).** The process-scoped reference-class
  cache is gone, the baseline and every option share one weighted integration over a disclosed
  `particlesUsed` subsample, a same-answer alternative reproduces the baseline exactly, and the factor
  order has a total tiebreak. `mode` is `fixed-posterior-intervention`.
- **The lognormal map is monotone (M-8).** Every exponent at or above `log(1.0e307)` returns exactly
  `1.0e307`, the moments describe the bounded variable instead of returning `INF`, and the sampler,
  quantile and moments share one contract.
- **Treatments are evaluated on the latent component (M-9).** Decision Lab applies the factor to the
  pre-clamp severity the simulation recorded, so the counterfactual is `clip(f·X)`; when only the
  capped value exists the response says so (`latentBasis`). Each `(treatment, lever)` owns a
  `SHA-256`-derived stream.
- **Replay identity covers the whole package (M-10).** `packageDigest` hashes every manifest file and
  is verified at load; `parametersHash`, `algorithmVersion`, `rngStreams` and `digestScope` travel with
  the response; `replayDigestExact` is an unrounded SHA-256 of the deterministic subset.

Not in this release: the M-1 identification redesign, the M-6 scenario-attribution model, the M-7
elicitation redesign and M-5 production predictive validation. They remain open in
`requirements/MODELIMPROVEMENTS5.md`.

### Model — CAL-3.1 / PINF-QK-3.1.0 (schema 2.2.0)

This release closes the defects recorded in `requirements/MODELIMPROVEMENTS5.md` (D-1…D-18). It
moves the assessment numbers, so it carries its own baseline: `369572.05` expected annual loss at
seed `20261029`, 5,000 iterations (`tests/expected/baseline-2.2.0.json`), against `363760.88` for
CAL-3.0. The exported particles are unchanged — the first medium-class particle still has
`attackRate 0.7709577782799434` — because the retired fields are still consumed in their original
order.

- **The secondary-loss probability is centred correctly (D-1).** `SLEF = logistic(c + w·ε)` where `c`
  solves `E[logistic(c + w·ε)] = q_base` on a deterministic normal-probability grid. The previous
  `−σ²/2` term is the *lognormal* correction; inside a logistic transform it shifts the level and does
  not centre the transformed variable.
- **An Unknown answer now widens dispersion instead of moving the level (D-2).** The widening factor
  multiplies `w`, not the clamped base probability. Measured before: Unknown mean `0.41977`/sd
  `0.08487` against known mean `0.43797`/sd `0.08573` — the level moved and the spread did not.
- **The packaged reference severity and primary share are retired (D-12).** No runtime path priced
  `severityMu`, `severitySigma` or `primaryShare`, so the package no longer carries them. The draws
  are still consumed so every rate, weight and offset is byte-identical.
- **The severity check is currency-consistent and scores observations (D-9/D-10).** The reported micro
  error was `0.15456`, exactly `ln(1/0.85679)`; the fit error is `0.05215`. Supplied observations are
  scored instead of being accepted and ignored.
- **Monte Carlo error is its own block (D-16).** `statistics.monteCarlo` and `portfolio.monteCarlo`
  report `relativeError`, `threshold`, `basis` and `informative`, so precision is not confused with
  the epistemic spread.
- **Numerical and decision corrections.** Zero-dispersion lognormal draws return `exp(mu)` and share
  one saturation contract (`1.0e307`) with the quantile function (D-8); resampling never emits a
  zero-weight ancestor (D-6); a zero predicted material rate with a positive count fails closed (D-7);
  the sensitivity ordering key ignores unpriced fields (D-11); reference-class alternatives are
  reconditioned on the same evidence and cached by particle content (D-13/D-14); a wrong-length loss
  series raises (D-17); a zero secondary probability no longer charges the clamp floor in the legacy
  analytic path (D-3); a zero-effect treatment cannot degrade its overlap group (D-4); and a clamp
  reached by a treatment reaches the aggregate warning (D-5).
- **The legacy analytic path (D-3)** now multiplies the secondary expectation by its occurrence
  probability *after* the component clamp, so `q = 0` contributes exactly zero.

### Decision Lab and diagnostics — audit P2-1, P1-15, P1-6, P2-2, P2-4

The loss distribution is unchanged by the items below on their own; the number move in this release
comes from CAL-3.1 above.

- **Overlap credit no longer depends on a treatment's name (P2-1).** Within a mechanism group the
  treatment with the largest *realised* effect in each simulated year now takes full credit, and every
  further overlapping treatment adds only `sameGroupIndependentCoverage` of its own effect. The
  previous rule gave full credit to whichever identifier sorted first, so renaming a treatment could
  change a published recommendation. `tests/decision_custom.test.php` pins the invariance directly.
- **A magnitude treatment re-applies the component clamp (P1-15).** Each declared loss component is
  scaled and then clipped to `sampling.clamps.lossMagnitude`, so a treated draw cannot leave the range
  the untreated draw was confined to; a component that reaches a bound sets `clampBound`. Each scenario
  now states `magnitudeAppliesTo` and `kappaBasis` (`simulated-mean` on the posterior path,
  `analytic-expected-value` on the legacy path), so the two paths cannot be read as the same estimate.
- **Sensitivity is stratified, and a class change is a reassessment (P1-6/P1-7).** The 48-point
  subsample is ordered by each draw's summed log-space offsets instead of being index-spaced, so it
  spans the particle distribution. Alternatives to the employee-count question (`QP9`) are evaluated on
  each class's own particles rather than by re-weighting the current class — measured previously as an
  identical `406923.39` for `LT10M` and `GT1B`. The block declares `mode` and
  `referenceClassAlternatives`.
- **Predictive width is disclosed, not scored (P2-2).** `confidence.distributionWidth` reports the
  coefficient of variation, the band and the configured penalty that is *withheld*; the score no longer
  drops by 8 or 15 for a volatile risk, because volatility is a property of the exposure rather than of
  the answers. Consequence: the overall confidence score for the regression fixture moves `70 → 85`
  (the provisional cap still holds the level at Medium).
- **Overflow is saturated, not censored.** A lognormal draw whose exponent exceeds the float range
  saturates instead of collapsing to its central value, and `poissonQuantile` rejects `p = 1` instead
  of returning its search limit. The Poisson callers already pass uniforms on `[0, 1)`. CAL-3.1 set
  the shared bound to `1.0e307` and made the sampler continuous in `sigma`.
- **Hygiene.** `__pycache__`/`*.pyc` are ignored, the stray byte-code files and five trailing blank
  lines are gone, and `docs/README.md` no longer lists the two removed application-logic documents.

### Model — CAL-3.0 / PINF-QK-3.0.0 (schema 2.1.0)

- **The reference class is selected by employee count, not revenue.** A new required question, `QP9`,
  offers the DSIT employee bands (1–9, 10–49, 50–249, 250–999, 1,000+). The published prevalence and
  cost evidence is reported by employee count, so mapping annual revenue onto a headcount class was an
  unstated crosswalk that selected the wrong published evidence for many organisations (audit P0-1).
  Revenue (`QP1`) is retained as economic scale and as the fallback disruption-cost anchor only.
  `UNKNOWN` selects the `unknown` reference class, which widens the distribution instead of guessing.
- **Schema 2.1.0** adds the required answer; a request without `QP9` is rejected, and an `UNKNOWN`
  answer is accepted because the question allows it.
- **No model number moved.** Because the class boundaries and particles are unchanged, the regression
  baseline is identical to the CAL-2.6 baseline (`363760.88` expected annual loss at seed `20261029`,
  5,000 iterations); the new file is `tests/expected/baseline-2.1.0.json` only because the model version
  in the envelope changed. This is deliberate: identification is changed first, so a later rate change
  can be attributed to the calibration step that caused it.
- The regression fixture now states `QP9` explicitly; without it the fixture would select the unknown
  class and move every baseline number.

### R3 — scenario attribution (stage 1 of 4)

- **The portfolio sum now states why it is a sum.** `content.json` publishes
  `portfolioAttribution` (policy `mutually-exclusive-accounting-scenarios`) and the loader rejects a
  model whose content omits the policy or its statement. The response echoes it as
  `portfolio.attribution`, for the posterior and legacy engines alike, and the executive summary renders
  it beside the joint-percentiles note. The rule: an incident is attributed to exactly one scenario by
  how it was realised, and a cost already recorded under one scenario is not recorded again under
  another. This closes the audit's P0-7 (the five scenarios mix outcome and attack-vector definitions,
  so additivity needs a stated rule, not an implied one). No number changed.
- **Attribution is tested, not assumed:** three new tests pin the policy in the model, in the posterior
  response and in the legacy response (`tests/attribution.test.php`).

R3 continues in three further stages, each with its own version and delta table, because each changes
either the payload schema, every rate, or the validation status: (2) the employee-size question and
reference-class selection, (3) direct loss-event frequency replacing `prevalence × materiality`, with the
materiality prior demoted to provenance, (4) production-matched predictive validation, honest validation
status, and the sensitivity redesign. Stage 2 and 3 change every published rate, so they cannot share a
release with a diagnostics change and still be attributable.

### Model — CAL-2.6 / PINF-QK-2.5.0

- **The secondary-loss probability carries the uncertainty its band declares.** Each particle now
  applies its own logit offset, `q = logistic(logit(q_base) + ε − σ²/2)` with `ε ~ N(0, σ²)` and
  `σ = 0.35` from `reference-classes.json`, so the declared band is no longer collapsed to a mode.
  Measured for S1 over 200 particles: range `0.2136–0.7202`, mean `0.4391`, 193 distinct values.
  The `−σ²/2` term keeps the expected probability at `q_base`.
- **Every configured secondary-loss modifier applies.** The runtime previously applied only the first
  modifier that targeted the probability, so the supplier band was ignored. Measured S4 mean SLEF:
  `0.2149` (QP5 `LOW`), `0.2838` (`MODERATE`), `0.5546` (`EXTREME`) — previously `0.35` for all three.
- **Primary-only answers no longer move consequential loss.** Secondary magnitude is built from the
  anchor before the primary-loss modifiers. Measured: the secondary lognormal `mu` is identical
  (`12.548977`) for QP2 `LOW` and `EXTREME`, while the primary `mu` moves `12.889523 → 13.870352`.
- **The legacy analytic expectation describes the chain the sampler draws.** It rebuilds the
  sigma-floored lognormal product and multiplies by the mean of the relative modifier chain instead of
  integrating triangular products the simulation never draws. Measured gap against the sampler with
  two active modifiers: `145710.82` against `142299.45`, about `2.3%`. The residual
  `E[clamp(X·C)]` approximation is disclosed.
- **One treatment-effect distribution per comparison.** A custom treatment whose effect is not in the
  package now draws Beta-PERT, like a curated treatment, instead of a triangular sample.
- **The posterior particles are unchanged.** The new offsets come from an independent RNG stream
  (`seed ^ 0x5EC0`), so every existing frequency, materiality and severity draw is byte-identical
  (verified by hashing the first 25 particles of all six classes before and after regeneration).
  The package version moves to `PINF-QK-2.5.0` and the calibration to `CAL-2.6`.
- **The regression baseline moved `-5.1%`** (`383294.87` → `363760.88` expected annual loss at seed
  `20261029`, 5,000 iterations) and `tests/expected/baseline-2.0.0.json` was regenerated deliberately
  with the release, as the generator requires.

### Model — CAL-2.5 / PINF-QK-2.4.0 / parameters schema 1.5.0

- **Scenario rates are normalised by the draw's own answer-free denominator.** Each scenario's
  material-event rate is the documented frequency scale, the likelihood factor, the scenario weight,
  the draw's own log-space offset and the profile exposure answer, divided by the same draw's
  answer-free denominator. At the neutral configuration the five rates therefore add up to the
  reference organisation rate on every draw (`Σ λ_s / attackRate = 1.000000000000`); the previous
  arithmetic-mean scaling let the total drift between `0.42x` and `2.06x` of the reference rate
  across draws. The denominator carries no answer, so the *reference allocation* is answer-free and
  QP3/QP5 remain scenario-local (pinned by the behaviour tests), but an arbitrary answer set is
  **not** total-preserving: an answer changes its own numerator and therefore every other
  normalised share. Measured with one Unknown likelihood answer in the medium class, the per-draw
  total factor moves by up to `0.51` while the 2,000-particle aggregate portfolio ratio is
  `0.997381` (`server/includes/posterior_engine.php`).
- **Unknown-likelihood widening is mean-preserving for the scenario multiplier:** `δ' = k·δ −
  (k² − 1)·s²/2` with `k` and `s` from the versioned package. Because the widened numerator is then
  divided by the shared random denominator, the level is preserved only in expectation: the
  measured S1 mean-rate ratio moved from `1.157` to `0.984991` and the aggregate portfolio ratio to
  `0.997381`, not to exactly 1 on every draw.
- **Poisson inverse-CDF quantile fixed for large rates.** The recurrence started at `exp(-λ)`,
  which underflows above `λ ≈ 745`, and the loop then returned its own search limit as if it were
  a count (`1109` for `λ = 750`, `1410` for `λ = 1000`). It is now centred on the mode and
  normalised, and returns the exact quantile (`750`, `1000`) or raises
  (`server/includes/distributions.php`, `tests/distributions.test.php`).
- **Both loss components are clipped at both documented bounds** in the posterior engine, matching
  the legacy engine, and `clampedPrimaryCount` / `clampedSecondaryCount` are reported. The private
  posterior lognormal sampler was deleted in favour of the shared one.
- **The evidence update now uses the rate it predicts with.** The Poisson likelihood is evaluated
  on the allocated material-event rate instead of `attackRate × materiality`, and the metadata
  reports `effectiveSampleSize`, `uniqueParticles`, `degenerate`, `likelihoodRateBasis` and
  `observationWindowYears` (`server/includes/bayesian_updater.php`).
- **Sensitivity is evaluated on the post-evidence particles** with the documented clamps, on a
  48-point index-spaced subsample reported as `drawsUsed`. The baseline therefore approximates the
  simulated mean rather than integrating the whole particle set: it is not exact, and the gap
  depends on the configuration (measured at 2,000 iterations with the test profile,
  `395729.07` against a simulated mean of `371441.12`, about `6.5%`). Previously evidence counts `0`
  and `1000` produced an identical baseline.
- **Legacy modifier chain fixed.** `modifierRelative['primaryLoss']` merged the loss-magnitude
  modifiers a second time, so every QP2/QP6 modifier was sampled twice and its effect squared
  (measured chain length `4` for two modifiers); secondary loss no longer reuses the primary
  factor, and sampled susceptibility is clamped to its documented range.
- **Response contract additions (all optional):** `meta.replayDigest`, `meta.volatileFields`,
  `meta.distinctParameterDraws`, `meta.dependenceModel`, `meta.rng`,
  `scenario.severitySummaryTruncated`, `statistics.expectedSecondaryLossFrequency`,
  `statistics.expectedSecondaryLossPerSecondaryEvent`, `statistics.clampedPrimaryCount`,
  `statistics.clampedSecondaryCount`, `sensitivity.drawsUsed`,
  `sensitivity.includesSecondaryLoss`, `sensitivity.ignoresEvidence`. The frontend schema and
  types mirror them, and the scenario panel discloses a truncated severity summary.
- **Calibration provenance:** the likelihood factors are now the measured band ratios
  (`0.099979 / 0.299938 / 1 / 2.499688 / 5.999584`); the previous `6.01` was a transcription
  error. Treatment effects are Beta-PERT draws on the declared support (privileged MFA previously
  spanned `0.1506–0.6296` against a declared `0.20–0.50`). `CRPS` uses the sorted closed form.
- **Load-time validation** now enforces the dispersion multiplier, the sigma floor, clamp
  ordering, engine-limit ordering and the Monte Carlo error threshold, and
  `tools/validate-model.php` asserts that `parameters.json` names the package and draw count that
  are actually active.

### R1 — diagnostics, identity and fail-closed switching

No model number changes; the response says more, and silently substituting a different estimator is
no longer possible.

- **An invalid inference package fails closed.** With the new `inferenceFallback` setting (`'error'`
  by default) an enabled-but-invalid package raises `QkModelException`, which the handler maps to
  `503 MODEL_UNAVAILABLE`. The legacy engine answers a different question (annualised exposure, not
  realised annual totals), so it is now reachable only when a deployment sets
  `inferenceFallback = 'legacy'` or `inferenceEnabled = false`
  (`server/includes/risk_engine.php`, `server/includes/inference_repository.php`,
  `server/includes/config.php`).
- **The response states which engine produced it.** `meta.engine` is
  `posterior-reference-class` or `legacy-heuristic`; `meta.evidenceStatus` is
  `reference-posterior`, `evidence-updated`, `evidence-incompatible` or `not-applicable`; and
  `meta.inference` now carries `fallbackPolicy` and a stable `loadError` code (`''` when usable, so
  no exception text or filesystem path is published). The executive summary renders a warning for
  the legacy engine and a danger alert when the supplied evidence collapsed the posterior.
- **A supplied zero material rate is authoritative.** The likelihood no longer falls back to
  `attackRate × materiality` when the supplied rate is exactly zero, and a supplied rate array must
  contain one finite, non-negative value per draw; anything else is rejected
  (`server/includes/bayesian_updater.php`).
- **Degeneracy is scale-free.** An absolute `ESS < 30` rule mislabels a single-particle call as
  degenerate (ESS is always 1 for one particle), so the disclosure now compares the effective sample
  with the number of particles supplied: `effectiveSampleSizeShare < 0.05` sets `degenerate`,
  `lowEffectiveSampleSize` and `evidenceStatus = evidence-incompatible` together. The share is
  reported as `effectiveSampleSizeShare`.
- **The replay digest now covers the input and the numbers.** It hashes the validated profile and
  scenario answers, the evidence count, the seed, the iteration count, the engine and evidence
  status, the versions and package hash, the distinct-particle count, and the rounded portfolio and
  per-scenario statistics including threshold probabilities and the uncertainty decomposition
  (`server/includes/posterior_engine.php`, new `server/includes/canonical_json.php`). It is still a
  replay tripwire, not a whole-response checksum: histogram bins, confidence reasons, driver
  narratives and the sensitivity factor list are excluded and documented as such.
- **Uncertainty is reported as four separate quantities** (`portfolio.uncertainty`): the conditional
  mean `E[L | D]` over weighted **distinct** particles, the epistemic standard deviation and P10/P90
  of that conditional mean, the posterior-predictive mean, and the Monte Carlo standard error of the
  reported mean. `meta.distinctParameterDraws` is now the number of genuinely distinct particles
  (computed by hashing each selected draw), not the iteration count.
- **Frontend mirrors the contract:** `engine`, `evidenceStatus`, `fallbackPolicy`, `loadError` and
  `uncertainty` are typed and validated (`frontend/src/domain/results.ts`,
  `frontend/src/validation/schemas.ts`).

### Changed

- The likelihood question now asks **how likely** it is that the scenario would be attempted or
  contacted in a typical 12 months, which matches the five qualitative answers it offers (very
  unlikely … very likely) instead of reading as a request for a count. Its help text states that
  each word maps to a range of attempts per year that the model adjusts for the organisation
  profile. The threat-event-frequency interpretation, the "before considering controls"
  instruction and every model value are unchanged (`fairquickmodel/scenarios.json`,
  `fairquickmodel/questions.json`, `frontend/public/methodology.html`).
- The user-facing label for the model's expected loss is now **"indicative annual exposure"**.
  The JSON field `expectedAnnualLoss` and the technical "posterior-predictive annual total" label
  are unchanged; this is a labelling clarification, not a different quantity.
- Decision Lab appetite copy and server messages use "exposure limit" and "indicative-exposure
  criterion" instead of "annual loss limit" / "expected annual-loss criterion".

### Added

- Legacy fallback samples primary and secondary loss magnitude from moment-matched **lognormal**
  distributions (heavy right tails); distribution helpers and tests added
  (`server/includes/distributions.php`, `tests/distributions.test.php`).
- Organisation-profile modifiers are triangular uncertainty ranges sampled per Monte Carlo
  iteration, so calibration uncertainty propagates into the output
  (`server/includes/modifiers.php`, `server/includes/fair_engine.php`, `fairquickmodel/parameters.json`).
- Legacy frequency bands and scenario susceptibility bases are evidence-anchored to DSIT 2025/2026
  and IBM/Ponemon differentials, reproducible with `tools/calibrate-frequency-bands.php`.
- A deploy-time guard refuses a frontend bundle that does not embed the active model
  (`tools/prepare-upload.php`, `tools/deploy.sh`), preventing a VERSION_MISMATCH after a model bump.
- The Live and Decision Lab chunks are preloaded once a result exists, so entering those views no
  longer stalls behind the slow-chunk notice (`frontend/src/app/App.tsx`).
- `tools/render-apache-policy.php` refuses any `--out` path that git tracks (checked with
  `git ls-files`, fail-closed when git cannot answer), so rendering can never write the
  Cloudflare origin secret into a versioned file; `.gitignore` covers the local upload tree and
  `tests/apache_policy.test.php` pins both the refusal and the untracked trees that still render.

### Fixed

- **Subresource Integrity injection no longer parses HTML with a regular expression** (CodeQL
  `js/bad-html-filtering-regexp`). The build matched `<script>`/`<link>` start tags with
  `/<(script|link)\b([^>]*)>/g`, which stops at the first `>` anywhere inside the tag: an attribute
  value containing `>` (a data URI or a query string) truncated the match and the `integrity`
  attribute could be spliced into the middle of the document. Both the plugin and the deployment
  verifier now use an explicit single-pass tag scanner that skips comments, doctypes, processing
  instructions and end tags, and honours both quote styles
  (`frontend/shared/htmlTags.ts`, `frontend/vite.config.ts`, `tools/verify-live-headers.mjs`, with
  regression tests in `frontend/tests/html-tags.test.ts`). The same defect existed in the CSP
  renderer, which extracted inline `<style>` blocks with `#<style\b[^>]*>(.*?)</style>#is` and would
  therefore hash the wrong text when a `<style>` attribute contained `>`; it now uses
  `qk_html_style_blocks()` (`tools/render-apache-policy.php`), and the published policy's hashes are
  unchanged. No dependency was added, and the built HTML still carries `integrity="sha384-…"` on
  every same-origin script and stylesheet, which the security-header test recomputes from the served
  files.
- CAL-2.3 restores the FAIR secondary-loss decomposition in the active engine. Every material
  event previously carried a deterministic consequential share (`severity × (1 − primaryShare)`),
  so a secondary loss was certain and the reported "secondary-loss occurrence rate" was really the
  probability of at least one event; the documented `secondaryLossProbability` and
  `secondaryLossMultiplier` existed only in the legacy fallback. Each material event now makes an
  independent Bernoulli secondary-event draw (SLEF, scenario prior × the sensitive-information
  answer) followed by an independent secondary magnitude (SLM, the scenario multiplier applied to
  the damped anchor and moment-matched to a lognormal). The primary loss is the whole sampled
  severity, the expected event magnitude is `E[primary] + SLEF × E[SLM]`, and the drivers report
  SLEF next to the consequential magnitude. For a €10–50M organisation answering Possible /
  Significant with a LT25K daily cost, ransomware exposure moves from €13.8k to €22.3k and the
  portfolio from €49.5k to €77.3k (`posterior_engine.php::simulate()`, `scenarioParameters()`,
  `secondaryLossMagnitude()`, `secondaryLossProbability()`).
- The legacy loss-magnitude product was mode-matched (`mu = mu_A + ln(mode_B)`), which understated
  the mean by mode/mean of the impact factor (about 13–21% depending on the band).
  `QkDistributions::triangularProductToLognormalParameters()` now matches the exact product moments
  (`E[AB] = E[A]E[B]`, `Var(AB) = VarA·VarB + VarA·E[B]² + VarB·E[A]²`), and
  `FairEngine::buildLognormalProduct()` uses it.
- The per-event severity tail was thinner than the evidence supports: the damped anchor and the
  impact band combined to a lognormal sigma near 0.5. `sampling.lossMagnitudeSigmaFloor` (0.75) is
  now declared in `parameters.json` and applied by both engines, so P90 and high-threshold
  exceedance are not structurally understated. The floor is mean-preserving for the **unclipped**
  lognormal, and it lowers the median while raising the upper tail (measured at a €1m mean:
  P50 `882496.90` → `754839.60`, P90 `1674937.38` → `1973707.34`, mean unchanged at `1000000`).
  The engines clamp each component, so the mean is only unchanged while neither clamp binds: with a
  €200m mean against the €500m cap it falls from `197970625.34` to `187866922.85`.
- `QkBayesianUpdater::logFactorial()` duplicated the cached `QkDistributions::logFactorial()`;
  the updater now delegates to the cached implementation.
- CAL-2.2 completes the CAL-2.1 magnitude correction. Three defects combined to keep a
  €10–50M organisation's ransomware exposure in the low thousands even after a Possible answer:
  (1) `qp8Elasticity` (0.25) and `qp8ReferenceDailyCostEUR` (200,000) were exported in every
  inference package but read by no runtime line, so the daily-cost anchor entered the severity
  linearly and one bottom-band answer collapsed the per-event magnitude (LT25K → €28k instead of
  the damped €103k-equivalent anchor); (2) the active posterior engine ignored
  `scenarioScaling.impactScale`, so ransomware had no documented severity advantage over DDoS
  (S1 vs S5 differed only by a random ±25% log offset); (3) an Unknown anchor skipped the
  organisation-size modifier that the legacy engine applies, so *skipping* QP8 priced a 10–50M
  organisation 37× above answering it. `posterior_engine.php::lossMagnitude()` now enters the
  anchor with the published elasticity (`mu = ln(ref) + e·(ln(anchor_mean) − ln(ref))`,
  `sigma = e·sigma_anchor`), `impactMultiplierLognormal()` applies the impact scale, and the
  fallback band is scaled through `QkModifiers::TARGET_ANCHOR_FALLBACK`. The same organisation now
  prices at €13.8k (ransomware, LT25K) and €49.5k portfolio instead of €1.6k / €7.4k, and an
  Unknown anchor stays within 3× the lowest reported band instead of 37× (`tests/`,
  `tests/expected/baseline-2.0.0.json` regenerated).
- The posterior engine reported `expectedEventSeverity` by accumulating *annual* totals and
  dividing by iterations, so the per-event severity input summary showed the expected annual loss
  (€1.5k) under a per-event label instead of the true per-event mean (€28.4k), and Decision Lab
  `inputExpectations.lossMagnitude` inherited the same figure. Severity is now accumulated per
  material event with an event count, and the reported mean equals the annual mean divided by the
  material-event rate (`posterior_engine.php::simulate()`, `posteriorInputSummaries()`).
  (median €127–€450), so a €10–50M organisation answering Possible for ransomware saw roughly
  €250–€1,000 of expected annual loss while the legacy engine, using the documented definition,
  returned €54,000. Loss magnitude now follows `parameters.impactMultiplier`: the daily
  disruption-cost anchor multiplied by the impact-answer band and moment-matched to a lognormal
  (CAL-2.1 / METH-2.1). An Unknown impact answer keeps the middle band's centre and only widens
  the range, preserving the CAL-1.2 correction.
- `QkInferenceRepository::draw()`, `drawCount()` and `referenceClassModel()` re-mapped a
  reference-class name through `referenceClass()`, which only understands QP1 size codes. Every
  organisation therefore silently used `posterior-unknown.json` and the revenue answer had no
  effect on the result. Fixed, with two regression tests that fail on the old behaviour.
- The regression baseline, the Decision Lab appetite fixture (a hard-coded €600 limit) and two
  tolerance assertions were recording the collapsed posteriors; they now derive from the model
  or from the documented sampling error.
- Rebuilt `frontend/dist` so the served bundle embeds FAIR-QK-2.0; the previous stale bundle caused
  "The request does not match the active model version" at calculation time.
- Social and link previews now use a purpose-built 1200×627 (1.91:1) card,
  `frontend/public/images/quickrisk-social-2026-11.jpg`, generated from the landing hero. The
  1920×1280 hero is 3:2, so LinkedIn cropped it to 1.91:1 and lost the logo lockup and the
  "Built by Dr. John ILIADIS" credit line. `og:image`, `og:image:secure_url`,
  `og:image:width`/`og:image:height` and `twitter:image` now describe the social card, the hero
  itself is unchanged for the landing page, and `frontend/tests/public-docs.test.ts` reads the
  JPEG headers so the declared dimensions cannot drift from the bytes served.
- Bumped the offline calibration dependency `pytest` from 9.0.2 to 9.0.3 (PYSEC-2026-1845 /
  CVE-2025-71176, pytest tmpdir handling).
- Restored the fail-closed deny rule in `server/.htaccess`: a rendered-looking 64-character
  token had replaced `RewriteRule ^ - [F,L]`, so the committed gate denied nothing and the
  "origin gate is fail-closed" tests failed. The inert `/server/.htaccess` ignore rules are
  gone (gitignore never applies to a tracked file), and the renderer guard now makes that
  specific accident impossible.

## [FAIR-QK-2.0 / application 1.3.5] — 2026-11-24

### Added

- **A validated Bayesian reference-class posterior now drives the active assessment.** The
  offline package in `fairquickmodel/inference/` is fitted from versioned public evidence and
  contains joint posterior draws, reference-class metadata, assumption-labelled questionnaire
  multipliers, treatment draws and a validation report. `QkInferenceRepository` verifies model,
  calibration, status and SHA-256 integrity, then `QkRiskEngine` selects `QkPosteriorEngine`;
  an unavailable or invalid package falls back explicitly to the legacy engine.
- **Annual totals are simulated rather than approximated by frequency × one severity.** Each
  simulated year draws Poisson material-loss event counts, samples a positive lognormal severity
  for each event and sums event losses. Zero-event years are zero-loss years. Scenario results
  share a posterior draw per year, producing joint portfolio percentiles.
- **One optional organisation evidence field:** `organisationEvidence.materialLossEventCount`
  for the previous 12 months. It is applied as a Poisson likelihood with likelihood-weighted
  joint resampling; effective sample size is returned, and Unknown retains the reference
  posterior. The field is held in memory only and excluded from saved reports.
- **Treatment uncertainty is integrated across simulation iterations.** Decision Lab now draws a
  treatment-effect series and applies frequency effects through common Poisson uniforms and
  severity effects per event. The response carries a paired loss series internally; no effect
  series is sent to the browser or saved.
- **Diagnostics that state their limits:** actual run seed disclosure for replay (never stored),
  mean standard error, threshold exceedance counts, Wilson score intervals and low-count notes.
- **Offline calibration pipeline** in `calibration/` with versioned evidence files, standard
  library fitting, validation reports and deterministic export. DSIT 2025/2026 informs frequency,
  materiality and ordinary severity; IBM 2025 is a large-enterprise severity sensitivity; DBIR
  2026 is composition context only; ECB 2025 rates provide conversion provenance.

### Changed

- Model identity moved to `FAIR-QK-2.0` / `2.0.0`, calibration `CAL-2.0`, methodology `METH-2.0`
  and disclaimer `DISC-2.0`. Historical 1.x records keep their original identifiers. The 2.0.0
  release was later re-issued as CAL-2.1 / METH-2.1 when the loss-magnitude construction was
  corrected (see Unreleased).
- Scenario-level simulation uses independent random streams, while parameter draws remain shared;
  changing one scenario's answers no longer changes another scenario's simulation noise.
- Sensitivity is recomputed across posterior draws instead of an analytic legacy-band helper.
- The public model, request schema and result schema accept posterior inputs and explicit
  inference provenance.
- Model documentation and the known-answer baseline are named by model `2.0.0`; the frontend
  package metadata and published error-page footers use application version `1.3.5`.

### Security and privacy

- The browser receives the actual in-memory seed so a run can be replayed; it receives no
  persisted seed and no assessment identifier. Zero-retention remains unchanged.

### Known limitations

- No independent organisation-level prospective loss dataset exists; national evidence is not
  organisation-specific validation.
- Scenario weights and questionnaire multipliers remain elicitation assumptions.
- Shared posterior draws are a structural dependence model, not an estimated correlation matrix.

## [Unreleased]

### Added

- **The eight top-level navigation links are now three workspace tabs, and the landing page opens
  with three ways in.** `Risk Calculator`, `Board Brief` and `Saved Packs` replace `Overview`,
  `Live`, `Decision Lab`, `History`, `Methodology`, `Live methodology`, `Analyst view` and the
  disclaimer link (`WORKSPACE_TABS`, `workspaceTabForView` in
  `frontend/src/content/workspaceNav.ts`). Reference material moved into modals that reuse the
  published business-to-model mapping instead of restating it: `MethodologyModal` is tabbed across
  Baseline FAIR-QK, Live SOC and Decision Lab/FAIR-CAM (`frontend/src/components/layout/ReferenceModals.tsx`),
  data handling reuses the existing lifecycle dialog, and the disclaimer opens in a modal. The
  landing hero now states the value proposition and a one-line trust strip whose three claims open
  their own explanation (`TRUST_STRIP_ITEMS` in `frontend/src/content/dataLifecycle.ts`), followed by
  three entry actions — `Load 60-Second Sample`, `Quick 1-Scenario Check`, `Full 5-Scenario
  Assessment` (`LANDING_ENTRY_ACTIONS` in `frontend/src/content/landingJourney.ts`,
  `frontend/src/components/landing/EntryActions.tsx`). The sample is a complete answer set built
  from the middle option of every question (`frontend/src/content/sampleAssessment.ts`), so it is
  calculated by the same server run as a real assessment; the quick check asks the organisation
  profile and one scenario and submits the rest as `Unknown` (`activeStepsFor`,
  `stepsForScope`). No path acknowledges the disclaimer or calculates on the visitor's behalf: the
  sample lands on the gate, which then offers `Calculate these answers`. Board Brief prints the
  result already in the tab (empty state otherwise) and Saved Packs reuses the unified history.
  The footer gains an understated suite strip placing QuickRisk as stage 3 of the six-stage
  ILIADIS Cyber Intelligence Suite (`frontend/src/content/iliadisSuite.ts`,
  `frontend/src/components/layout/IliadisSuiteFooter.tsx`). Pinned by
  `frontend/tests/workspace-nav.test.ts`, `frontend/tests/sample-assessment.test.ts`, the extended
  landing/journey/data-lifecycle suites and `frontend/tests/e2e/workspace-tabs.spec.ts`.

- **The Results → Live / Results → Decision Lab fork is now drawn, not just described, and it reads
  the same from the landing page to the printed report.** `ForkArms` in
  `frontend/src/components/layout/BranchDivider.tsx` draws a stem, a split bar and two drops that
  land on the exact centre of each lane, sharing one grid template (`FORK_GRID`) with the lane
  cards; the divider between the lanes is a "Not connected" pill with no vertical rule on wide
  screens, because a spine there would imply a join. The landing page's third step is now a fork
  (`LANDING_BRANCHES`, `LANDING_FORK_NOTE` in `frontend/src/content/landingJourney.ts`) rather than
  two bullets, and the actionable Results cards are labelled Branch A / Branch B. Artefacts that
  travel without the diagram — the saved-work list, the Live executive report and the Board Risk
  Pack — carry a one-line `BranchNote` naming their branch (`LIVE_BRANCH_NOTE`,
  `DECISION_BRANCH_NOTE`, `HISTORY_BRANCH_NOTE` in `frontend/src/content/dataLifecycle.ts`). Pinned
  by `frontend/tests/landing-content.test.ts`, `frontend/tests/data-lifecycle.test.ts` and the
  landing case in `frontend/tests/e2e/journey.spec.ts`, and verified visually at 390, 768 and
  1440 px.

- **Each surface now states where its expected annual loss comes from, and the journey is drawn
  as a fork.** Results, QuickRisk Live and Decision Lab all show an expected annual loss, and they
  are three different figures: the portfolio sum of five server-calculated scenarios, one scenario
  copied verbatim into Live and multiplied in the browser, and the same portfolio sum replayed in
  Decision Lab with treatments applied on identical simulated years. A `JourneyMap` on all three
  screens draws Assessment → Results → two independent branches, marks the current surface and
  states that Live never feeds Decision Lab and Decision Lab never reads Live. Every figure carries
  a collapsed `DataProvenance` disclosure
  naming its source, its method (iterations, seed or multiplier) and what it is explicitly *not*
  connected to. The Live screen's two "scenario" concepts are renamed: the dropdown is now
  "Quantitative baseline — which scenario's EAL to use", and the preset panel is the "Synthetic SOC
  timeline library". Copy lives in `frontend/src/content/dataLifecycle.ts`
  (`resultsPortfolioEalProvenance`, `resultsScenarioEalProvenance`, `liveBaselineEalProvenance`,
  `liveOverlayEalProvenance`, `decisionBaselineEalProvenance`, `decisionTreatedEalProvenance`,
  `JOURNEY_NODES`, `JOURNEY_FORK_NOTE`), rendered by
  `frontend/src/components/layout/JourneyMap.tsx` and
  `frontend/src/components/layout/DataProvenance.tsx`, and pinned by
  `frontend/tests/data-lifecycle.test.ts` and three new cases in
  `frontend/tests/e2e/journey.spec.ts`.
- **The landing page states the whole product before the first click.** A three-step map sits
  directly under the hero (Assess, Results, Explore) with each step output and its dependency, and
  three role cards name the artefact the board, the CISO and the risk manager each receive. An
  expandable sample of the dashboard shows scenario exposure and threshold probabilities while
  stating three times that it is illustrative. The copy lives in
  `frontend/src/content/landingJourney.ts` and is pinned by `frontend/tests/landing-content.test.ts`;
  the question count is derived from the model (`frontend/src/components/landing/`,
  `frontend/src/app/LandingView.tsx`).
- **The journey is explained inside the flow, not only in the header.** The questionnaire progress
  indicator marks the end of the organisation profile and the last scenario question
  (`questionnaireMilestone` in `frontend/src/domain/assessment.ts`), the results page states that
  both exploration tools are now unlocked and badges each card, and the stepper locked-state
  tooltips name what completing the assessment unlocks
  (`frontend/src/components/layout/JourneyStepper.tsx`).
- **The three surfaces are one stated journey.** The header shows Assess → Results → Explore, marks
  the current step and keeps QuickRisk Live and Decision Lab unavailable until a baseline exists; a
  persistent status line states what the tab is holding. Live and Decision Lab now explain their
  prerequisite with a guided panel instead of a two-sentence dead end, and the results page presents
  both tools as explicit next steps with a note on what each one carries across
  (`frontend/src/lib/journey.ts`, `frontend/src/components/layout/JourneyStepper.tsx`,
  `frontend/src/components/layout/SessionStatusBar.tsx`,
  `frontend/src/components/layout/GuidedOnboarding.tsx`).
- **Data handling is stated where the decision is made.** A "Where your data goes" dialog lists, per
  surface, what is stored, what deletes it and what can be exported. The questionnaire carries a
  banner, the results page a note, and "Start over" now confirms exactly what will be discarded
  (answers, results, the unsaved Live and Decision Lab state) and what survives in the anonymous
  session. The copy lives in `frontend/src/content/dataLifecycle.ts` and is pinned by
  `frontend/tests/data-lifecycle.test.ts`, so the 30-day session retention and the zero-retention
  questionnaire cannot drift from the implementation.
- **One history destination.** Header "History" now lists both saved surfaces in tabs — Live
  assessments and Decision Lab analyses — instead of Live only
  (`frontend/src/history/UnifiedHistoryView.tsx`).
- **Guided-journey browser coverage.** `frontend/tests/e2e/journey.spec.ts` pins the locked stepper,
  the data dialog, the guided onboarding, the results next-step panel and the start-over
  confirmation against the real application.
- **A view that cannot load now says so.** The results, scenario detail, report, Live,
  Decision Lab and history screens are downloaded on demand. A chunk that failed or
  stalled used to leave the Suspense fallback ("Loading the results view…") on screen with
  no way out, because nothing in the application could report the failure. An error
  boundary now replaces that message with a branded explanation and a Reload control, the
  import is retried once before it gives up, and after eight seconds the fallback itself
  states that the download is taking too long and offers a reload
  (`frontend/src/lib/lazyChunk.ts`, `frontend/src/components/ui/error-boundary.tsx`,
  `frontend/src/components/ui/view-loading-fallback.tsx`).
- **The result chunks are fetched while the calculation runs.** Submitting an assessment
  starts the results download immediately, so the visitor waits once for the simulation
  instead of twice, and a slow download no longer strands the results view after the
  response has already arrived. Browser-level regression coverage drives the real
  questionnaire to the dashboard and blocks the chunk to prove the failure is reported
  (`frontend/tests/e2e/results.spec.ts`).
- **Decision Lab custom treatments are usable end to end.** The treatment step now merges curated
  and session-owned treatments, provides a create form for every validated field, supports deletion
  after confirmation, and lets a recommended-portfolio report include custom treatments. Server
  validation messages are shown verbatim and every custom row stays labelled “User-defined
  treatment”.
- **Saved Decision Lab history.** Owners can list, open, share, revoke and archive their saved
  analyses. The history is a read-only replay of the stored comparison and Board Risk Pack; it does
  not store assessment answers and cannot recompute them.
- **Honest saved state in QuickRisk Live.** A canonical fingerprint over the persisted baseline,
  SOC state, timeline, title and methodology now distinguishes “Not saved”, “Saved” and “Unsaved
  changes”. Share is disabled until the current state has been saved or updated; the app never
  auto-saves before sharing.
- **Reliable anonymous-session initialisation.** Live session reads are single-flight, so two
  concurrent callers share one request instead of rotating the CSRF token against each other. A
  Live write retries once after an explicit CSRF failure and never retries other errors.
- **A probability appetite now requires a loss threshold.** PHP rejects a probability criterion
  without an annual loss limit or explicit `exceedanceThreshold`; the Decision Lab disables the
  probability input until a positive annual limit exists and clears it when that limit is removed.
- **Every Decision Lab compute response carries a server input fingerprint.** A SHA-256 over the
  validated answers, treatments and candidates, appetite, constraints, seed, iterations and
  versions is returned in `provenance.inputFingerprint` for baseline, comparison, portfolio and
  sensitivity actions. The client refuses to attach a snapshot without it, and Analyst Mode shows
  it.
- **Browser-level regression coverage (P4.4).** The owner approved Playwright as a development
  dependency. `npm run test:e2e` runs eight browser-level UI tests against the real React app with
  mocked API responses: Decision Lab compare → portfolio → recommended report → save/share →
  invalidation, compare-only reporting, probability-appetite gating, Live save/edit/update/share,
  baseline/timeline clearing, history disclosure, and the public Live share page. This is not a
  full end-to-end deployment test; real-server persistence, presets and print/PDF remain manual.
- **QuickRisk Live per-action rate limits are applied (P4.5).** The settings array is now wrapped
  under the limiter's `rateLimit` key. A configured limit of 1 rejects the second request in the
  new regression test. The limiter's `auto` backend still falls back to process-local memory when
  APCu is unavailable and no Live store path is configured.

### Fixed

- **The header brand now returns to the application, and a view change starts at the top of the new
  screen.** The logo and wordmark open `https://quickrisk.iliadis.net/` instead of the main site;
  the separate `iliadis.net` link in the utility row is unchanged. Every view change scrolls the
  window to the top, so choosing the sample, the quick check or the full assessment no longer leaves
  the disclaimer gate at the landing page's previous scroll offset (`frontend/src/app/App.tsx`,
  `frontend/src/components/layout/Header.tsx`, pinned by `frontend/tests/e2e/workspace-tabs.spec.ts`).
- **The design-system heading sizes now apply, and the landing hero keeps its whole poster.**
  Tailwind v4 interpreted `text-[var(--text-…)]` as a colour utility, leaving the homepage `<h1>`
  and section headings at the 16px preflight default. Headings now use the theme-derived
  `text-display`, `text-title` and `text-section` utilities, restoring the 48/32px responsive hero
  headline and the intended title hierarchy throughout the application. The concise hero headline is
  "Quantify annual cyber-loss exposure". The "What you will receive" summary spans both columns
  below the copy and poster, keeping the shorter hero balanced; the image retains its natural 3:2
  ratio without `object-cover` cropping (`frontend/src/app/LandingView.tsx`, pinned by
  `frontend/tests/e2e/typography.spec.ts`).
- **Saved state reads the same in QuickRisk Live and Decision Lab.** Switching from Live, where a
  snapshot is stored in the anonymous session, to Decision Lab used to replace “Saved to your
  session” with an absolute “Not saved”, which reads as data loss. Both surfaces now use the same
  labels — “Not saved yet”, “Saved to your session” and “Unsaved changes” — defined once in
  `frontend/src/content/dataLifecycle.ts`. Decision Lab's note states that a snapshot saved in Live
  is separate and unaffected, and Live's status strip now reports unsaved changes since the last
  save instead of claiming that nothing is stored
  (`frontend/tests/data-lifecycle.test.ts`, `frontend/tests/e2e/{live,decision-lab}.spec.ts`).
- **A refused request lands on the branded error page again.** The Cloudflare origin gate
  also applied to Apache's internal `ErrorDocument` subrequest, so a mistyped URL or any
  request refused by the gate was answered with Apache's bare "Additionally, a 403 Forbidden
  error was encountered while trying to use an ErrorDocument to handle the request" page.
  The gate now exempts internal error-document subrequests
  (`RewriteCond %{ENV:REDIRECT_STATUS} ^$`, a value Apache sets itself during the internal
  redirect) while every top-level request without `X-Origin-Secret` is still refused. The
  renderer refuses a policy without the exemption, `tools/preflight.php` reports it on the
  host, and the live header verifier now fails when a missing page does not return a
  branded document (`tests/apache_policy.test.php`, `tools/verify-live-headers.mjs`).
- **The committed gate stub is fail-closed again.** The stub in `server/.htaccess` had been
  weakened to a rule that matched one fixed path, which would have left the origin open if
  the renderer ever failed to run, and it committed a 64-character hex token. It is an
  unconditional deny for top-level requests again, and carries no long token
  (`tests/apache_policy.test.php`).
- **Sensitivity analysis now uses the submitted assessment answers.** The analytic path previously
  looked only for semantic `likelihood`/`impact` keys, while the validated payload uses the model's
  question codes (`S1A`, `S1B`, …). The baseline and every one-at-a-time factor had therefore been
  calculated against Unknown scenario answers. A public-path regression test now maps the model
  codes independently.
- **The documented loss-magnitude clamp is applied to sampled losses.** Primary and secondary
  magnitudes are each clamped to the configured €1,000–€500,000,000 component range in simulation,
  analytic sensitivity and the independent reference model. Previously only the displayed input
  ranges were clamped.
- **A first Live save adopts the persisted decimal precision.** The store ingests the saved
  representation before computing its saved fingerprint, so MySQL's two-decimal baseline can no
  longer make a new save immediately appear dirty and disable Share.
- **Live duplication preserves baseline provenance.** A duplicated assessment retains the source
  model identifier and version.
- **Archived Live records are immutable.** Update, timeline and new-share operations return `409`;
  the public share lookup also excludes archived records.
- **Saved Live timelines are checked for structural identity.** Timeline states must use the
  assessment scenario, and every stored result must use its baseline EAL and methodology version.
- **Fractional Decision Lab thresholds remain distinct.** Threshold keys no longer truncate to an
  integer, which previously let a later fractional appetite threshold overwrite an earlier one.
- **Decision Lab validation errors return the correct API envelope.** Base assessment validation
  now maps to `422` and model failures to `503` instead of a generic `500`.
- **Decision Lab timestamps are normalized to UTC ISO form** when hydrating PDO records.
- **Stale assessment responses are ignored.** Starting a new assessment or discarding one
  invalidates an earlier in-flight calculation, and dependent Live simulation state is cleared
  without losing the anonymous session or history.

### Changed

- **Decision Lab carries the baseline from Results instead of choosing its own modelling basis.**
  The screen now sends the published assessment seed (`20261029`) and the iteration count the results
  response reports (5,000), so the server replays the results page configuration rather than a
  second, differently seeded modelling choice. Because the assessment endpoint seeds each
  calculation randomly, the results figure and the replay are two draws from the same model: they
  agree to within Monte Carlo noise (measured under 0.5% at 5,000 iterations on the reference
  profile). The interface no longer describes the baseline as an independent recalculation. The
  answers are still re-sent, so editing an answer after the results were calculated leaves the
  in-memory Results response stale: the screen compares the returned baseline with that portfolio
  figure, and when the gap exceeds 2% — larger than sampling noise explains — it states that the
  answers changed and asks for the assessment to be recalculated.
  `decisionBaselineEalProvenance` states which of those happened; the Results page Decision Lab
  card, `JOURNEY_NODES` and `JOURNEY_FORK_NOTE` are updated to match
  (`frontend/src/decision/DecisionLabView.tsx`, `frontend/src/content/dataLifecycle.ts`,
  `frontend/src/components/results/ResultsDashboard.tsx`). Pinned by
  `frontend/tests/data-lifecycle.test.ts`, `frontend/tests/e2e/journey.spec.ts` and a new
  invalidation case in `frontend/tests/e2e/decision-lab.spec.ts`.
- **Decision Lab portfolio selection uses expected annual loss only.** The exact treatment
  comparison still evaluates every configured appetite criterion, but portfolio search, labels and
  recommendation use only the annual-loss limit. Joint P90 and exceedance criteria are returned as
  explicitly excluded from portfolio decisions. A portfolio request requires an annual-loss limit.
- **Decision Lab portfolio ranking no longer uses joint P90**: cost, EAL, implementation delay and
  a deterministic portfolio id are the tie-breakers.
- **Decision Lab treatment magnitude factors use the capped expected loss magnitude.** When a
  sampled primary or secondary component can reach the documented cap, `clampWarning` now says that
  applying the treatment as a factor to paired simulated years is an approximation, and the UI and
  Board Pack disclose it.
- **Board Risk Packs include every treatment and every stated assumption.** The portfolio table
  identifies when only the first 12 of a larger evaluated set are shown on screen.
- **Decision Lab responses are runtime-validated**, including the report-basis and
  EAL-only portfolio metadata, rather than only cast to TypeScript types.
- **The Decision Lab input fingerprint includes result-affecting configuration** such as planning
  horizon and same-group overlap coverage.
- **Saved and shared Live/Decision records expose active-share status**, so an existing link can be
  revoked after reopening history even when its raw token cannot be displayed again.
- **Unused Decision Lab configuration was removed** (`portfolioIterations`,
  `highValueReductionShare`). The base assessment now warns before page unload while calculating.

### Security

- **Decision Lab save integrity.** The server now revalidates a saved result before storing it:
  the baseline/residual/delta arithmetic, costs against the server-resolved treatments, appetite
  criteria and pass flags, treatment identities and definitions, portfolio and recommendation
  membership, provenance and versions, and the report basis. A mismatch returns `422` and nothing
  is stored. Archived analyses can no longer be shared, and an old share link stops resolving.
- **Definition-based custom treatment identity.** A custom treatment id is now the SHA-256 of its
  canonical validated definition, with a 16-hex-character `custom-` suffix. Names no longer define
  identity, and two selected treatments that resolve to the same identity return `422` instead of
  being silently merged. Saved analyses keep their stored ids and are replayed, not migrated.
- **QuickRisk Live integrity claim removed.** P2.3 was resolved by the owner with **Option C**:
  saved and shared Live values are explicitly labelled **user-recorded simulation data**, not
  independently verified by the server. The simulator, history, executive report and shared view
  state that a share link is a read-only record, not proof of a server calculation. The client-only
  engine and all Live server calculation behaviour are unchanged; no PHP verifier was added.
- **Decision Lab receipt rejected as unnecessary for the product use.** The owner rejected P2.2 on
  2026-11-22: the application's user is seeking their own decision-support results, so a new
  server-issued receipt secret was judged unnecessary. P2.1 consistency validation remains the
  accepted save control. The residual risk — a self-consistent fabricated result can still be
  saved — is recorded in `docs/SECURITY_AND_PRIVACY.md`; no receipt or integrity claim is active.
- **Live per-action rate limits corrected.** P4.5 passes the configured settings to
  `QkRateLimiter` in the shape it reads. The regression test proves that a limit of 1 rejects the
  second request on the same client and action. The `auto` backend remains process-local when APCu
  is unavailable and no store path is configured; see `requirements/QUICKRISK_LIVE.md` §6.

### Documentation

- **The documentation was audited against the implementation and corrected where it had drifted.**
  `README.md` no longer implies a single entry button or a "History" destination: it names the three
  workspace tabs (Risk Calculator, Board Brief, Saved Packs), the dialog-based reference material and
  the three entry paths (server-calculated sample, one-scenario quick check, full assessment), and its
  repository layout no longer claims that `docs/` holds the proofs and the release checklist. The test
  counts quoted by `docs/DEPLOYMENT_QUICKRISK_LIVE.md` and
  `docs/MODEL_DOCUMENTATION_FAIR-QK-1.3.md` now match the suites (188 PHP tests, 244 frontend unit
  tests), the deployment acceptance step opens Saved Packs rather than "the history view", and
  `SECURITY.md` no longer claims that the on-screen result shows the methodology version (only the
  printable report does). `requirements/DISCLAIMER_INVENTORY.md` records the trust strip, the
  reference dialogs and the fact that the landing headline now comes from
  `frontend/src/content/landingJourney.ts`; `requirements/ILIADIS_INTEGRATION.md` quotes the current
  headline, the real page metadata and the six-stage suite statement the footer renders;
  `requirements/ZERO_RETENTION_PROOF.md` states that the sample and the quick check use the same
  single POST; and `requirements/RELEASE_CHECKLIST.md` records the `WebApplication` JSON-LD that
  exists rather than a `SoftwareApplication` block with a disclaimer property.
- **The operator documents moved from `docs/` to `requirements/`.** The first-time deployment plan,
  the QuickRisk Live and Decision Lab references, the release checklist, the zero-retention proof,
  the 1.1 audit response and the two application-logic review records now live in `requirements/`.
  `docs/` keeps the model documentation, the Live deployment runbook, the security and privacy
  record and its own index. `requirements/` is deliberately outside version control, so those
  documents are held locally and are not part of the published repository; the identity tests read
  them only when the directory is present. Cross-references in `README.md`, this changelog,
  `fairquickmodel/manifest.json`, `tools/deploy.sh`, the documentation index and the PHP tests use
  the new paths.
- `docs/SECURITY_AND_PRIVACY.md`, `requirements/QUICKRISK_DECISION_LAB.md` and `requirements/QUICKRISK_LIVE.md`
  record the save-boundary validation, definition-based custom identity, the read-only history,
  the saved/edited state rules, the Phase 4 session/fingerprint behaviour, the user-recorded Live
  label, the accepted P2.2 receipt risk and the effective per-action rate limits.
- P4.4 browser automation is documented in `requirements/APPLICATION_LOGIC_REMEDIATION_PLAN.md` and
  `requirements/RELEASE_CHECKLIST.md`: it is a UI-level suite with mocked API responses, not a substitute
  for the manual real-server acceptance checks.
- Decision Lab frontend and backend must be deployed together: the save contract requires
  `selection.reportBasis` and `selection.comparison`, so an older client receives `422`.

## [1.3.3] — 2026-11-19

Documentation and Decision Lab hardening release. The application version moves to 1.3.3; the
model, schema, calibration, methodology and disclaimer are unchanged (`FAIR-QK-1.3` / `1.3.0` /
`CAL-1.3` / `METH-1.3` / `DISC-1.2`), and the 1.3.0 version record is left exactly as published.

### Security

Remediation of the passive-scan findings reported against the published site. Each control
lives in the layer that owns it, and each is pinned by a test or by the deployment gate.

- **Cookies**: the only cookie the application sets (the QuickRisk Live/Decision Lab anonymous
  session) is `HttpOnly`, `Secure` and `SameSite=Lax`; `session.cookie_httponly`,
  `session.cookie_secure` and `session.cookie_samesite` are also set in the bootstrap, so a
  session that a future change or the host starts is hardened before its cookie is created.
- **HSTS**: one year with `includeSubDomains` on every response, rendered into the deploy
  policy. `tools/render-apache-policy.php` refuses a beta-gate fragment that restates a
  security header — an appended `Strict-Transport-Security: max-age=0` or
  `X-Frame-Options: SAMEORIGIN` wins over the policy and silently downgrades the site.
- **Content-Security-Policy**: one policy for Apache, for the JSON endpoints
  (`includes/security_headers.php`) and for the development server. `'unsafe-inline'` is
  gone: the inline `<style>` blocks of `methodology.html`, the four branded error pages and
  the holding notice are allowed by their sha256, computed by the renderer from the bytes
  that are being published. `object-src`, `frame-src`, `child-src` and `worker-src` are
  `'none'`; `frame-ancestors`, `form-action` and `base-uri` are stated explicitly.
- **Cross-origin**: every `Access-Control-Allow-*` header is unset in the web-server policy
  and removed by `QkHttp`, so an inherited `Access-Control-Allow-Origin: *` cannot reach a
  response.
- **X-Content-Type-Options**, **X-Frame-Options**, **Referrer-Policy**,
  **Cross-Origin-Opener-Policy**, **Cross-Origin-Resource-Policy**,
  **X-Permitted-Cross-Domain-Policies** and **Permissions-Policy** are set on every
  response, including error documents and JSON replies, and are checked by the renderer.
- **Subresource Integrity**: the build now adds `integrity="sha384-…"` to every emitted
  `<script src>` and `<link rel="stylesheet">`, hashing the files on disk in `writeBundle`.
  The HTML is not minified by any proxy, so the digests stay valid.
- **Redirects**: the application issues none — no `Location` header and no `meta refresh`
  anywhere — so the only 3xx a scanner sees is the host's or the CDN's HTTP-to-HTTPS
  redirect.

### Added

- `tools/verify-live-headers.mjs` checks the headers a browser actually receives (HSTS,
  CSP, framing, CORS, cookie flags, Subresource Integrity, the redirect body size) and
  exits non-zero on a failure, so an edge setting such as HSTS `max-age=0` cannot pass a
  release unnoticed.
- `tests/security_headers.test.php` keeps the policy, the renderer, the build and the
  application honest.
- `SECURITY.md` states how to report a vulnerability privately (GitHub private advisories,
  with the `iliadis.net` contact route as the secondary channel), what is in and out of
  scope, the best-effort response targets, coordinated disclosure, safe harbour, and the
  behaviour that is deliberate rather than defective (zero retention, synthetic SOC data,
  same-origin only, strict policy, server-only calibration).
- The README now opens with **About**, **So what?** (the problem in one sentence, a short
  video demonstration, and what it solves for whom) and **Methodology** (the complete,
  test-pinned description of the questionnaire model, its distributions, modifiers,
  percentiles, confidence scoring, the QuickRisk Live overlay and the Decision Lab rules).
- **Decision Lab compute budget**: because Decision Lab has no accounts, one server-side budget
  now applies to every compute request — 10,000 iterations, 30 candidate treatments and 256
  enumerated portfolios. A request above the iteration or candidate limit is rejected with `422`
  and a message naming the budget; a candidate set that implies more portfolios than the budget
  allows is enumerated deterministically (empty portfolio, then every single treatment, then the
  smallest combinations) so no candidate is silently skipped, and the response sets `truncated`
  with an explanation in `notes`. The effective limits are echoed as
  `provenance.computeBudget`. The persistence endpoints are unaffected.

### Documentation

- `docs/README.md` lists only documentation published in the repository. The superseded 1.0 model
  documentation and the internal site-integration note are no longer linked, and the index states
  that historical model documentation is not included in the public repository.
- `docs/SECURITY_AND_PRIVACY.md` names `docs/DEPLOYMENT_QUICKRISK_LIVE.md` as its deployment
  companion and records the Cloudflare HSTS setting actually served
  (`max-age=31536000; includeSubDomains`, verified 2026-11-19).
- The manifest names the audit response that exists
  (`requirements/AUDIT_RESPONSE_FAIR-QK-1.1.md`) and its change summary states the disclaimer version
  `DISC-1.2`.
- `requirements/RELEASE_CHECKLIST.md` records the Cloudflare HSTS verification and the scheduled
  anonymous-session retention cleanup.

### Fixed

- The committed origin-gate stub in `server/.htaccess` had been replaced by a literal token. It is
  restored to the unconditional deny (`RewriteRule ^ - [F,L]`), so a policy that escapes the render
  pipeline locks the origin instead of leaving it open; `tests/apache_policy.test.php` pins it.
- `tools/render-apache-policy.php --secret-file` read the path as if it were the secret and
  therefore always failed; it now reads the file.
- The beta gate is merged by that renderer instead of `cat`, so a gate carrying its own
  header lines stops the deploy rather than weakening the published policy.

## [1.3.1] — 2026-11-14

Compliance release. The application version moves to 1.3.1; the model, schema, calibration,
methodology and disclaimer are unchanged (`FAIR-QK-1.3` / `1.3.0` / `CAL-1.3` / `METH-1.3` /
`DISC-1.2`), and the 1.3.0 version record is left exactly as published.

### Added

- `NOTICE` is now served with the application at `/NOTICE.txt`, and its text is reproduced at
  the head of `/THIRD-PARTY-NOTICES.txt`, so Apache-2.0 section 4(d) is satisfied for the
  compiled bundle as well as for the source form.
- The application footer and the static fallback link to the Notice.

### Changed

- `tools/prepare-upload.php` and `tools/deploy.sh` verify that `LICENSE.txt`, `NOTICE.txt`,
  `THIRD-PARTY-NOTICES.txt` and the branded error pages are published.
- A test keeps the error-page version line in step with the manifest, so a release cannot
  leave four stale pages behind.

## [1.3.0] — 2026-11-14

**Provisional release.** Model `FAIR-QK-1.3` · schema `1.3.0` · calibration `CAL-1.3` ·
methodology `METH-1.3` · disclaimer `DISC-1.2` · application `1.3.0`.

### Added

- **Questionnaire**: eight organisation-profile questions and two questions for each of five
  scenarios, with a server-side Monte Carlo simulation (5,000 iterations per scenario by
  default) reporting expected annualised exposure, P10/P50/P90, threshold-exceedance
  probabilities, a one-at-a-time sensitivity analysis and an input-confidence indicator.
- **QuickRisk Live**: a deterministic SOC overlay driven by synthetic telemetry, with
  anonymous sessions, assessment history, simulation timelines, revocable read-only share
  links, a six-scenario demonstration library and an executive report.
- **Decision Lab and Board Risk Pack**: paired treatment analysis over the same engine,
  deterministic decision rules, budget and deadline constraints, a Pareto frontier and a
  printable, shareable board pack.
- **Cloudflare origin gate**: the deployed web-root policy refuses every request that does
  not carry the Cloudflare `X-Origin-Secret` header. The secret is never versioned; it is
  injected at publish time by `tools/render-apache-policy.php`, which both
  `tools/deploy.sh` and `tools/prepare-upload.php` use. The committed policy is
  fail-closed, so a policy that escapes the pipeline locks the site instead of opening it.
- **Branded error pages**: `403`, `404`, `500` and `503` documents in the site's own design
  system, served through `ErrorDocument`, self-contained and free of diagnostics.
- **`/.well-known/` exemption**: a narrow, read-only rule before the gate keeps ACME
  HTTP-01 validation reachable, so Let's Encrypt and cPanel AutoSSL can renew certificates.
- **Licensing**: `NOTICE`, a generated `THIRD-PARTY-NOTICES.txt` covering all 76 production
  packages (MIT, ISC, BSD-3-Clause, 0BSD, Apache-2.0), a served copy of the Apache licence,
  footer links, and `npm run verify:licenses` in the build.
- **Tooling**: `tools/prepare-upload.php` assembles a cPanel/FTP upload tree with the
  rendered policy; `tools/preflight.php` now checks the gate, the exemption and the error
  pages; `.gitattributes` pins LF for shell scripts and Apache policy files.

### Changed

- `tools/deploy.sh` renders the web-root `.htaccess` instead of copying it, excludes
  `.well-known/` from its `--delete` sweep, and refuses to finish unless the gate, the
  exemption, the error documents and a single Content-Security-Policy are present.
- The web-root policy now declares `ErrorDocument` for 403/404/500/503; the beta gate's own
  403 notice overrides it while the holding page is in use.
- The README documents the rendered policy, the manual upload path and the licence.

### Fixed

- Audit corrections QK-01 to QK-09 from the independent quantitative review: control
  effectiveness counted once, Unknown answers modelled as an equal-weight mixture,
  annualisation declared, input confidence relabelled and capped, sensitivity analysis
  added, compound extremes documented and flagged, zero exceedances reported as trial
  counts, and uncertainty sources stated.
- The README's database commands now use the deployed `iliadis_quickrisk` schema and
  `iliadis_quickrisk_user` account.

### Security

- Content-Security-Policy and HSTS are served from the web-root policy; assessment data
  remains zero-retention for the questionnaire; the calculation endpoint stays same-origin,
  POST-only, size-limited and rate-limited; QuickRisk Live and the Decision Lab store only
  anonymous state the user explicitly saves.
- The origin is reachable only through Cloudflare (see the Cloudflare origin gate above),
  and certificate renewal is verified separately from the application.

### Known limitations

- Calibration values remain documented application assumptions, not externally evidenced
  FAIR constants; the model reports an annualised exposure approximation, not realised
  annual loss totals.
- The compound-extreme plausibility review, the host-side verification items and the legal
  and trademark reviews recorded in the release checklist remain open, which is why this
  release is published as a pre-release.
