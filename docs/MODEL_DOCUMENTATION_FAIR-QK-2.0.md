# QuickRisk model documentation — FAIR-QK-2.0

Status: provisional release. Application 1.4.0. Model FAIR-QK-2.0 / 2.5.0, methodology METH-2.1,
calibration CAL-3.4, disclaimer DISC-2.0.

## 1. What changed in 2.0

Version 2.0 replaces the active heuristic answer-band calibration with a Bayesian reference-class posterior and a posterior-predictive annual-loss simulation. It keeps the five-scenario questionnaire, the FAIR vocabulary, zero-retention behaviour and the legacy engine as an explicit fallback when no validated posterior package is available.

The material modelling changes are:

1. Frequency and materiality are informed by documented public evidence rather than only expert bands. Since CAL-3.4, loss is decomposed into downtime loss (daily disruption-cost anchor × full-disruption-equivalent duration), separately elicited response/recovery cost (QP10), and separately elicited secondary consequences (QP11), so costs scale with the organisation without using one impact answer for every cost component.
2. Each simulated year draws a Poisson count of material-loss events and sums a lognormal per-event loss magnitude for each event. A zero-event year is a zero-loss year.
3. Scenario dependence is represented by shared posterior parameter draws, not by summing independent scenario percentiles.
4. Optional organisation-specific evidence can update the shared posterior: material-loss count, observation window, count basis and detection/reporting maturity. CAL-3.4 uses a reliability-weighted power likelihood rather than treating noisy counts as exact measurements.
5. Treatment effects are drawn across simulation iterations rather than once per analysis.
6. The actual in-memory simulation seed is disclosed so Decision Lab can replay the assessment; the questionnaire never persists it, while an explicitly saved Decision Lab analysis records it as provenance. When no seed is supplied it is derived deterministically from the canonical input, package digest, versions, iteration count and the calculation-relevant parameter hash. Provenance and explanatory metadata are hashed separately and do not reseed an otherwise identical calculation. Calculation progress can be streamed as stateless NDJSON without creating a job or stored progress.
7. Loss components are expressed as mean-preserving heavy-tailed lognormal components: the anchor × duration downtime component plus the response/recovery component for primary loss, and the QP11 consequence component scaled by scenario for secondary loss. Both engines implement the same CAL-3.4 decomposition; they differ in the surrounding simulation semantics.
8. The active posterior engine applies organisation-profile modifiers at their central modes and discloses that their stored dispersion is not propagated. Only the legacy fallback samples the triangular modifier ranges per simulated year.
9. Legacy-fallback frequency bands and scenario susceptibility bases are anchored to DSIT 2025/2026 prevalence and material-cost probability rather than illustrative mappings.

## 2. Evidence base

### DSIT Cyber Security Breaches Survey 2025/2026

Used for:

- organisation-size annual attack prevalence: 42% micro, 46% small, 65% medium, 69% large, 43% all-business;
- probability of a non-zero material financial cost among organisations reporting an attack, derived from published Table 4.2a and 4.1a bases;
- positive-cost severity quantiles for micro/small and medium/large organisations, retained in the reference package as a severity sensitivity and **not** used as the absolute per-event loss magnitude (CAL-2.1).

The non-zero-cost ratio is measured **per responding organisation**, not per breach. Both engines use it as the probability that a breach becomes a material loss event (Poisson thinning), which is an explicit assumption: the survey does not publish the event counts that would separate organisation-level incidence from event-level susceptibility. It is labelled `internally-derived` transportability rather than an estimated event probability.

The `250M_1B` class uses the medium/large source quantiles with an explicit +0.5 log offset
(about 1.65× the source median) to represent the larger end of that band. That scaling is an
elicitation assumption, not a source estimate; the source-quantile fit is validated before the
offset is applied. The `GT1B` class uses the IBM sensitivity described below. Both describe the
reference package's severity dimension, which sensitivity analysis can use; the engine derives
per-event magnitude from the questionnaire (§3).

The survey measures identified breaches and perceived costs of the most disruptive incident. It is not a measure of all annual material losses. Its data are UK-specific and exclude sole traders and most public-sector organisations.

### IBM Cost of a Data Breach 2025

Retained in the reference package as the `GT1B` large-enterprise severity sensitivity; the engine does not use it for absolute loss magnitude (CAL-2.1). The published average is USD 4.44 million. The source does not publish a median or variance, so a lognormal sigma of 1.25 is declared as a weak prior. The value is not pooled with DSIT respondent-level quantiles.

### Verizon DBIR 2026

Used only to inform scenario-composition sensitivity and narrative plausibility. It does not provide an organisation-level annual denominator for all five scenarios. No DBIR percentage is activated as a QuickRisk scenario frequency.

### ECB exchange rates

2025 annual averages are used for evidence conversion only:

- GBP: 1 EUR = 0.8567923137255 GBP, therefore EUR per GBP = 1.1671442611062.
- USD: 1 EUR = 1.1299831372549 USD, therefore EUR per USD = 0.8849690277343.

## 3. Joint model

For an organisation in reference class `c` and posterior draw `d`:

- the reference class `c` is selected by the **employee-count** answer (`QP9`), because the DSIT survey reports prevalence and cost by employee count. Revenue (`QP1`) is economic scale and the fallback disruption-cost anchor only; mapping revenue onto a headcount class was an unstated crosswalk (CAL-3.0). `UNKNOWN` selects the `unknown` class, which widens the distribution instead of guessing;
- annual attack rate `lambda_attack(c,d)` is derived from a Beta posterior on attack probability;
- material-loss probability `p_material(c,d)` follows a Beta posterior;
- scenario weights `w_s(d)` follow a weak Dirichlet prior;
- shared scenario offsets represent residual scenario variation in frequency, materiality and severity;
- per-event primary loss is the sum of a downtime component and a direct response/recovery component. The downtime component is the organisation's daily disruption-cost anchor multiplied by the scenario-scaled full-disruption-equivalent duration answer; response/recovery cost is elicited directly in QP10 or uses the disclosed organisation-size fallback when Unknown (CAL-3.4);
- the anchor enters linearly because the package publishes `qp8Elasticity = 1.0` (CAL-3.3). The historical elasticity mechanism remains versioned, but no hidden shrinkage toward `qp8ReferenceDailyCostEUR = 200,000` is applied;
- `scenarioScaling.impactScale` multiplies the scenario downtime-duration band before that downtime component is moment-matched and combined with the separately elicited response/recovery cost (ransomware 1.2, denial-of-service 0.6), so the documented scenario ranking is a model property rather than random variation (CAL-2.2);
- when the anchor is Unknown, the documented fallback band is scaled by the organisation-size (QP1) modifier and widened under `sampling.wideningMeanShiftCap`, matching the legacy engine, so skipping the question cannot price above the organisation's own size band (CAL-2.2);
- reference-class severity quantiles fitted from the DSIT survey are retained for sensitivity only: that survey measures perceived costs of the most disruptive incident, not the magnitude of a material loss event, so they no longer set the absolute loss scale;
- an Unknown duration answer keeps the duration band's central estimate and widens the downtime range across all five bands with the mean preserved;
- secondary (consequential) loss follows the FAIR decomposition independently per material event (CAL-2.3, CAL-2.6, CAL-3.1): a Bernoulli secondary-loss event draw with probability `SLEF = logistic(c + w·ε_s)`, where `q_base = scenarioScaling.secondaryLossProbability[mode] × Π all secondary-loss modifiers` (sensitive information for every scenario, supplier dependency for S4), `w ≥ 1` is the modifier widening factor, `ε_s` is the particle's own logit offset with unit scale, and `c` is solved on a deterministic normal-probability grid so that `E[logistic(c + w·ε_s)] = q_base`. CAL-3.1 replaced the previous `logit(q_base) + ε_s − σ²/2` form: `−σ²/2` is the lognormal correction and does not centre a logistic transform, and the widening factor previously multiplied the clamped base probability, which moved the level while leaving the dispersion unchanged (measured: an Unknown answer gave mean `0.41977`/sd `0.08487` against mean `0.43797`/sd `0.08573` for a known answer); and a secondary magnitude `SLM` from the direct secondary-consequence cost elicited in QP11 (or its disclosed organisation-size fallback), scaled by `scenarioScaling.secondaryLossMultiplier` and moment-matched to a lognormal. The primary loss is the whole sampled severity; it is no longer split deterministically, and QP2/QP6 describe primary consequence only;
- the scenario rate is a **normalised factor of the draw's own answer-free reference denominator** (CAL-2.5). Let `h_s` be the scenario's profile frequency factor (`QP3` for S1/S2/S3/S5, `QP5` for S4) and `h_S1` the reference exposure factor. With `u_s = w_s · g_s · exp(δ_s) · f_likelihood,s · (h_s/h_S1)` and `D = Σ_j w_j · g_j · exp(δ_j) · f_POSSIBLE`, the scenario rate is `λ_s = λ_attack · h_S1 · u_s / D`. Because `D` uses the draw's own offsets and no answers, the neutral portfolio rate equals `λ_attack` on every draw when every factor is at its neutral value, and the pre-CAL-2.5 drift (measured ratio `0.42` to `2.06` between draws) is gone. `D` carries no answer, so the *reference allocation* is answer-free, but a scenario's numerator is not: changing one answer moves its own numerator while the reference denominator remains fixed, so the portfolio total moves without redistributing loss across the other scenarios. The pinned guarantee is therefore the neutral-factor identity and the scenario-local effect of QP3/QP5, not total invariance under arbitrary answers (measured: one Unknown likelihood answer moves the per-draw total factor by up to `0.51` in the medium class while the 2,000-particle aggregate stays within `0.3%` of 1);
- an Unknown likelihood answer widens the dispersion in log space and removes the resulting mean shift: `δ' = k·δ − (k² − 1)·σ²/2` with `k = posteriorInference.unknownLikelihoodDispersionMultiplier` and `σ = scenarioFrequencyLogSigma` from the package. The correction preserves `E[exp(k·δ)]`; after division by the shared random denominator the widened scenario rate is preserved only in expectation over the particle set, not on every draw;
- both primary and secondary loss components are clipped at `sampling.clamps.lossMagnitude` (min and max) in both engines, and the count of clipped components is reported;
- a lognormal draw whose exponent exceeds the float range is **saturated at `1.0e307`** instead of being returned as its central value, so an extreme tail draw stays a tail draw and is then clipped by the documented component clamp rather than silently censored. The sampler is continuous in `sigma` — a zero-dispersion draw returns `exp(mu)` — and the saturation bounds are shared by the sampler, the quantile function and the analytic moments (CAL-3.1). The Poisson quantile accepts probabilities on `[0, 1)` only: `p = 1` is rejected instead of being answered with the search limit, because that limit is a truncation bound, not a quantile;
- the optional incident count is evaluated against the **allocated** material-event rate the simulator predicts with, not the draw's raw `attackRate × materiality`, so the likelihood and the prediction describe the same observable; the response discloses the effective sample size measured before resampling, the number of particles supplied to the update and whether the posterior is degenerate. A zero effective sample size is reported as a flag only: the estimates are still produced from the resampled particles, so a degenerate update must be read as "the evidence is incompatible with the reference package", not as a calibrated organisation-specific posterior;
- the sensitivity analysis is evaluated exactly over the active weighted posterior particles with the documented clamps (`QkDistributions::clampedLognormalMean`). Request-local factorisation keys frequency allocations only by the frequency-relevant profile/likelihood inputs and the exact particle identity, while magnitude moments and loss-component parameters are keyed only by their relevant magnitude inputs. Thus magnitude-only variants reuse frequency allocations and frequency-only variants reuse magnitude moments without approximation; no cache crosses a request or particle set. Impact-answer alternatives use scenario-local exact integration; likelihood alternatives use full-portfolio exact integration because they alter the normalised allocation. The response reports `drawsUsed` and the exact integration method. Alternatives to the reference-class question (QP9) are evaluated on each class's own particles — a different class is a different particle set, not a re-weighting — and the response declares `mode` and `referenceClassAlternatives`;
- the expected per-event magnitude is therefore `E[primary] + E[SLEF] × E[SLM]`, and the drivers report SLEF next to the consequential magnitude so the two FAIR factors stay visible;
- the legacy analytic expectation (`FairEngine::analyticExpectedAnnualLoss`, used for the legacy fallback's sensitivity and Decision Lab factors) rebuilds the same sigma-floored decomposed loss components (downtime plus response/recovery for primary loss, QP11-based consequence cost for secondary loss) and multiplies by the mean of the relative modifier chain the sampler draws, instead of integrating triangular products the simulation never samples. Measured agreement with the sampler is within the declared reconciliation tolerance with two modifiers active; the residual `E[clamp(X·C)] ≈ clamp(E[X]·E[C])` approximation is declared, not hidden;
- per-event severity sigma is bounded below by `sampling.lossMagnitudeSigmaFloor` (0.75), so P90 and high-threshold exceedance are not structurally thinner-tailed than the model declares;
- there is no fixed primary/secondary share: a material event always carries its whole primary magnitude, and consequential loss is added only when the per-event SLEF draw succeeds;
- questionnaire answers apply declared, uncertain elicitation multipliers.

For each simulated year, the model computes the material-event rate for each scenario, draws a Poisson count, combines the downtime and response/recovery components into a moment-matched primary-severity distribution and samples one primary magnitude per event, draws the per-event SLEF Bernoulli and — when it succeeds — an independent QP11-based SLM magnitude, then sums the primary and consequential losses into the scenario total. Scenario totals are summed into a joint portfolio total. All scenarios use the same posterior draw in a year; simulation noise uses scenario-specific random streams so an answer to one scenario cannot change another scenario's random sequence.

## 4. Optional evidence update

When `materialLossEventCount = y` is supplied, the likelihood for a posterior draw is:

`P(y | lambda_material) = exp(-lambda_material) * lambda_material^y / y!`

`lambda_material` is the **allocated** total material-event rate the simulator predicts with for that draw — the sum of the five scenario material rates after the questionnaire factors, the scenario shares and the profile exposure answer. It is not the draw's raw `attackRate × materiality`, so the likelihood and the prediction describe the same observable. The observation window is explicit (`observationWindowYears`, default 1.0). Count basis distinguishes confirmed-only from suspected/incomplete counts, and detection/reporting maturity selects a versioned reliability weight. The updater uses a power likelihood rather than treating every count as an exact measurement.

Likelihood weights are normalised, and the model resamples the joint draws. The response reports the count, the effective sample size measured before resampling, that effective sample as a share of the particles supplied (`effectiveSampleSizeShare`), the number of particles supplied to the update (not a count of distinct values and not an independent-sample size), the likelihood-rate basis and `meta.evidenceStatus`. A share below `0.05` sets `degenerate`, `lowEffectiveSampleSize` and `evidenceStatus = evidence-incompatible` together: the weights collapsed, so the returned figures are resampled duplicates rather than a calibrated organisation-specific posterior, and the executive summary says so. A supplied rate array must contain one finite, non-negative value per draw; a supplied zero is authoritative and is never replaced by another observable. When the count is Unknown, no likelihood update is applied and the reference particles are reused in a fixed cycle.

The update assumes that the stated observation window is exchangeable with the modelled future year and that a power-weighted Poisson count model is an adequate conservative approximation. Count incompleteness and detection maturity are represented only coarsely. These assumptions are not validated for an individual organisation.

## 5. Questionnaire multipliers

Frequency and impact option multipliers, profile factors and the daily-cost elasticity are elicitation assumptions. They are versioned in `reference-classes.json` and labelled `elicitation-assumption`. They are not estimated causal effects. Scenario weights are a weak Dirichlet prior because no public source supplies all five annual rates.

Organisation-profile modifiers are stored as triangular uncertainty ranges (min, mode, max). The central estimate uses the mode and the deviation is sampled per simulated year in the legacy fallback, so the output distribution reflects calibration uncertainty as well as input uncertainty. The active posterior engine applies the mode of the frequency multiplier, the maturity odds factor and the QP2/QP6 severity factors from the validated inference package — it does not sample that modifier dispersion, which is a declared limitation rather than an estimate — and takes loss magnitude from the parameter bands described in §3, where the daily-cost anchor enters with the published elasticity (CAL-2.2). The legacy frequency bands are derived by `tools/calibrate-frequency-bands.php` from DSIT prevalence and material-cost probability, and the scenario susceptibility bases are anchored to the same evidence.

## 6. Annual totals and dependence

The response declares `posterior-predictive-compound-poisson-annual-total` and `realisedAnnualTotalsModelled: true`. Percentiles are posterior-predictive intervals for annual total losses under the model. They are not confidence intervals, guarantees, audited accounts or forecasts.

**Attribution.** The portfolio total is a sum of scenario totals, which is only meaningful if each incident belongs to exactly one scenario. The model publishes that rule in `content.portfolioAttribution` (policy `mutually-exclusive-accounting-scenarios`) and the response echoes it as `portfolio.attribution`: an incident is attributed to the scenario that describes how it was realised, and a cost already recorded under one scenario must not be recorded again under another. The five scenarios mix outcome definitions (S1 ransomware, S5 denial of service) with attack-vector definitions (S2 identity, S3 exploitation, S4 supplier), so one real incident can match several descriptions; the rule, not the wording of the statements, is what stops the total double counting. The model loader rejects a model whose content omits the policy.

Because material-event counts are often zero and the per-event magnitude distribution is right-skewed, P50 can be zero and the mean can exceed P90. This is a property of the declared distribution, not an arithmetic inconsistency; the response states it explicitly.

**Terminology.** The user-facing label for this posterior-predictive mean is *indicative annual exposure*; the JSON field remains `expectedAnnualLoss` for API compatibility. This is a labelling clarification — the quantity, its computation and its caveats are unchanged.

Joint percentiles are available only while the posterior engine is active. The legacy fallback declares the annualised-exposure method, `realisedAnnualTotalsModelled: false` and no joint percentile.

## Evidence atlas

`fairquickmodel/evidence-atlas.json` is the machine-checkable public evidence atlas (`EA-1.0`). It binds the active model/calibration/package identity to every evidence source, its role and classification, permitted and prohibited uses, complete EM-1.0 metadata, source locators, transportability limitations and the SHA-256 hash of the exact evidence JSON file. It also carries the calibration validation scope and the known organisation-level validation gap. `frontend/public/evidence-atlas.json` is a byte-identical public copy for users; the model copy is authoritative for auditors. The atlas contains provenance metadata only — no server-only fitted parameters or posterior draws.

## 7. Calibration and validation

The independently generated package contains:

- `reference-classes.json` — fitted reference classes and elicitation assumptions;
- `posterior-<class>.json` — joint posterior draws per size class;
- `treatment-posteriors.json` — assumption-only treatment draws;
- `calibration-report.json` — validation gates, predictive checks and known gaps;
- `manifest.json` — versions, activation state and SHA-256 hashes.

Activation requires a package whose model and calibration versions match the runtime, whose status is `reference-fit-checks-passed`, whose synthetic flag is false and whose hashes validate. An invalid package **fails closed**: with the default `inferenceFallback = 'error'` the calculation returns `503 MODEL_UNAVAILABLE` instead of a legacy number, because the legacy engine answers a different question. Reaching the legacy engine requires an explicit deployment setting (`inferenceFallback = 'legacy'` or `inferenceEnabled = false`), and `meta.engine` always states which estimator produced the figures.

Validation includes positive-severity quantile calibration, temporal prevalence holdout, source-role checks and joint-draw structural checks. The severity check compares the fitted lognormal with the published quantiles **in one currency**: `severity.mu` already includes the source-currency conversion, so the quantiles are converted with the same `fxToEur` factor before comparison (CAL-3.1). Before that correction the reported error for the micro class was `0.15456`, which is exactly `ln(1/0.85679)` — the GBP/EUR rate rather than the fit (`0.05215`). Supplied severity observations are scored (`observations.status`, `crpsMean`, interval coverage); with no observations the fit is still checked but the block reports `not-assessed`. The gate validates the reference package's severity prior; since CAL-2.1 the engine's per-event magnitude is the CAL-3.4 decomposed downtime plus response/recovery and secondary-consequence structure, so the severity-prior check does not validate the final magnitude outputs. **Known gap:** no independent organisation-level prospective loss dataset is available. National aggregate evidence cannot validate individual organisations, and scenario composition remains an elicitation prior.

## 8. Confidence and diagnostics

Input confidence remains a heuristic about answer completeness and calibration status; predictive distribution width is disclosed alongside it but does not reduce the score. It is not statistical confidence. Separately, `portfolio.inputQualityWarnings` reports heuristic cost-combination review prompts for implausibly inconsistent QP8/QP10/QP11 combinations and extreme cost-scale mismatches. These warnings never reject input, never alter the calculation and are not validation errors. The provisional release caps it below High. Threshold exceedance is reported as a count and a Wilson score interval, with a warning when fewer than ten simulated years exceed the threshold. The Wilson interval is a binomial approximation: the simulation cycles a small set of posterior particles, so the exceeded-years count is neither independent nor drawn from one fixed parameter value, and the interval describes simulation resampling only — not parameter or model uncertainty. Mean standard error is likewise a simulation-resampling statistic.

**Uncertainty is reported as four separate quantities** (`portfolio.uncertainty`), and they are never merged:

| Field | Meaning |
|---|---|
| `conditionalMeanAnnualLoss` | `E[L \| D]` over the weighted **distinct** particles |
| `epistemicStandardDeviation`, `epistemicP10`, `epistemicP90` | Spread of that conditional mean across particles: parameter uncertainty in the package |
| `predictiveMeanAnnualLoss`, and the scenario/portfolio percentiles | Event randomness, including years with no material event |
| `simulationStandardError` | Monte Carlo error of the reported mean only |
| `monteCarlo` (scenario and portfolio) | The same precision with `relativeError`, the configured `threshold`, the `basis` (`conditional-iid-years` or `systematic-resample-duplicates`) and an `informative` flag, so numerical precision cannot be read as parameter uncertainty |

`meta.distinctParameterDraws` is the number of genuinely distinct particles the run used, computed by hashing each selected draw, so an iteration count is never mistaken for independent parameter uncertainty. A wider predictive interval is not evidence of a less certain organisation, and none of these quantities is a confidence interval.

## 9. Decision Lab

Decision Lab consumes posterior annual-loss vectors. Treatments declare separate causal levers for frequency, primary magnitude, secondary probability and secondary magnitude. Within a mechanism group the largest realised effect in a simulated year receives full credit and additional overlapping effects receive only their documented independent coverage; different groups are treated as independent in that year. Component effects use common uniforms and latent pre-clamp values where available. Effects and uncertainty are integrated across iterations, and the public factor output discloses the interaction assumptions.

All treatment effects remain curated, assumption-only estimates. The Board Risk Pack must state that treatment savings are model outputs, not measured savings.

## 10. Provenance and retention

The browser receives the actual simulation seed in `meta.simulationSeed` so the analysis can be replayed. It receives no assessment identifier, and the questionnaire stores neither the seed nor the answers. In the questionnaire path both exist only in process memory and the transient response. Decision Lab is the explicit opt-in exception: a saved analysis records the seed as provenance but still does not store the questionnaire answers.

Parameter identity is partitioned in `server/includes/parameter_identity.php`. `meta.parametersCalculationHash` covers the numeric and structural projection used by deterministic seeding; `meta.parametersProvenanceHash` covers declared sources, evidence labels, classifications, rationales and explanatory annotations; and `meta.parametersHash` remains the complete canonical artifact hash. A provenance correction therefore changes the artifact/provenance identity without reseeding an otherwise identical calculation, while a numeric or structural calculation parameter change selects a different stream. The default seed contract is `quickrisk-deterministic-seed-v2`: a SHA-256 derivation over the canonical validated input, iteration count, algorithm version, model/schema versions, calculation-parameter hash, inference-package digest and schema label.

`meta.replayDigest` is a SHA-256, computed over canonical JSON (`server/includes/canonical_json.php`, keys sorted at every depth), of: the validated input (profile answers, scenario answers, organisation-evidence object), the simulation seed, the iteration count, the engine identity, the evidence status, the model/calibration/package versions, the reference package hash, the distinct-particle count, and the rounded portfolio and per-scenario statistics including threshold probabilities and the uncertainty decomposition. It does not cover `calculatedAt` (declared in `meta.volatileFields`), histogram bins, confidence reasons, driver narratives or the sensitivity factor list, which are derived text or presentation rather than the identity of the simulated result: it is a replay tripwire for the inputs and the numbers, not a whole-response checksum, and it does not identify the engine source or the numeric runtime. Two runs with the same package, answers, seed and iteration count reproduce the whole response exactly in the tested runtime (asserted separately from the digest), and a replay can be compared without a wall-clock timestamp.

## 11. Historical compatibility

Calculations performed under FAIR-QK-1.3 and earlier remain historical records under their original methodology and model identifiers. They must not be relabelled or recalculated as 2.0.

