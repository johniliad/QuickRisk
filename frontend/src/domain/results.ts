/**
 * Calculation response types.
 *
 * Every numeric value rendered by the dashboard, the charts and the report comes
 * from this server response. The browser never performs an authoritative
 * calculation.
 */

export type ConfidenceLevel = 'High' | 'Medium' | 'Low';

export type DriverUnit = 'events/year' | 'probability' | 'currency';

export interface LossRange {
  readonly min: number;
  readonly mode: number;
  readonly max: number;
}

export type InputKind = 'triangular' | 'mixture' | 'posterior';

/** One component of an Unknown-answer mixture, for example LIKELY at 20%. */
export interface MixtureComponent {
  readonly optionCode: string;
  readonly weight: number;
  readonly min: number;
  readonly mode: number;
  readonly max: number;
}

/**
 * A modelled input. `kind` is 'triangular' for a direct answer and 'mixture' when the
 * answer was Unknown, in which case the model samples one of the available answers and
 * `components` lists them. For a mixture, `mode` is the weighted average of the component
 * modes — a representative central value rather than a true mode.
 */
export interface PosteriorInputMetadata {
  readonly parameter?: string;
  readonly mean?: number;
  readonly standardDeviation?: number;
  readonly q025?: number;
  readonly q500?: number;
  readonly q975?: number;
  readonly draws?: number;
  readonly evidenceIds?: readonly string[];
}

export interface InputRange extends LossRange, PosteriorInputMetadata {
  readonly kind: InputKind;
  readonly components: readonly MixtureComponent[];
}

export interface ThresholdInterval {
  readonly lower: number;
  readonly upper: number;
  readonly estimate: number;
  readonly successes: number;
  readonly trials: number;
  readonly sufficientCount: boolean;
  readonly note: string;
  readonly intervalBasis?: string;
}

export interface InferenceProvenance {
  readonly mode: 'posterior-reference-class' | 'legacy-heuristic';
  readonly active: boolean;
  /** 'error' means an invalid package fails closed instead of silently using the legacy engine. */
  readonly fallbackPolicy?: 'error' | 'legacy';
  /** Stable code for why an enabled package was unusable, or '' when it was usable. */
  readonly loadError?: string;
  readonly packageVersion: string;
  readonly evidencePackageVersion: string;
  readonly status: string;
  readonly drawCount: number;
  readonly referencePackageHash: string;
  readonly validationScope: readonly string[];
  readonly knownValidationGap: string;
  readonly evidenceSources: readonly {
    readonly id: string;
    readonly role: string;
    readonly classification: string;
  }[];
  readonly evidenceUpdate?: {
    readonly evidenceUsed: boolean;
    readonly materialLossEventCount: number | null;
    readonly observationWindowYears?: number;
    readonly evidenceStatus?: 'reference-posterior' | 'evidence-updated' | 'evidence-incompatible';
    readonly effectiveSampleSize: number;
    readonly lowEffectiveSampleSize?: boolean;
    readonly incidentCountBasis?: 'confirmed-material-loss' | 'suspected-or-incomplete';
    readonly detectionMaturity?: 'limited' | 'moderate' | 'mature' | 'unknown';
    readonly evidenceReliabilityWeight?: number;
    readonly likelihoodWeightingMethod?: string;
  };
}

export interface InputQualityWarning {
  readonly code: string;
  readonly severity: 'review';
  readonly questionCodes: readonly string[];
  readonly observedRatio: number;
  readonly threshold: number;
  readonly basis: 'heuristic-consistency-check-not-validation-error';
  readonly affectsCalculation: false;
  readonly message: string;
}

export interface ConfidenceResult {
  readonly score: number;
  readonly level: ConfidenceLevel;
  readonly reasons: readonly string[];
  /** Always 'heuristic-input-quality'. Input confidence is not statistical confidence. */
  readonly basis: string;
  readonly isStatisticalConfidence: boolean;
  readonly displayLabel: string;
  readonly levelCapApplied: boolean;
  readonly maximumLevelWhenProvisional: string;
}

/**
 * Numerical precision of one simulation run.
 *
 * Reported beside the predictive distribution and the epistemic spread so a reader cannot mistake
 * Monte Carlo error for model uncertainty (audit D-16). `relativeError` is null when the mean is not
 * positive, because a ratio to a non-positive denominator is not a precision statement.
 */
export interface MonteCarloError {
  readonly relativeError: number | null;
  readonly informative: boolean;
  readonly threshold: number;
  readonly basis: MonteCarloBasis;
  readonly iterations: number;
  readonly interpretation: 'standard-error-of-the-reported-mean' | 'upper-bound-on-numerical-error';
  readonly reason: string;
}

/**
 * Estimator behind a reported Monte Carlo error (M-3).
 *
 * `systematic-resample-duplicates` means the sample contains duplicated posterior ancestors, so an
 * independent-years standard error would understate the error and the block is never informative.
 */
export type MonteCarloBasis =
  | 'conditional-iid-years'
  | 'weighted-particles'
  | 'systematic-resample-duplicates';

export interface ScenarioStatistics {
  readonly minimum: number;
  readonly p10: number;
  readonly p25: number;
  readonly p50: number;
  readonly p75: number;
  readonly p90: number;
  readonly maximum: number;
  readonly expectedAnnualLoss: number;
  /** Seed-independent weighted-particle mean, when emitted by the posterior engine. */
  readonly exactExpectedAnnualLoss?: number;
  /** Raw Monte Carlo mean used for reconciliation with joint simulated years. */
  readonly simulatedAnnualLossMean?: number;
  readonly headlineMeanEstimator?: string;
  readonly standardDeviation: number;
  readonly coefficientOfVariation: number;
  readonly expectedThreatEventFrequency: number;
  readonly meanSusceptibility: number;
  readonly expectedLossEventFrequency: number;
  readonly expectedLossMagnitude: number;
  readonly expectedPrimaryLossMagnitude: number;
  readonly expectedSecondaryLossMagnitude: number;
  readonly secondaryLossShare: number;
  readonly secondaryLossOccurrenceRate: number;
  readonly iterations: number;
  readonly thresholdProbabilities: Readonly<Record<string, number>>;
  /** Number of simulated years that exceeded each threshold. */
  readonly thresholdExceedanceCounts: Readonly<Record<string, number>>;
  readonly meanStandardError?: number;
  /** Monte Carlo precision of this run, kept apart from predictive and parameter uncertainty. */
  readonly monteCarlo?: MonteCarloError;
  readonly thresholdIntervals?: Readonly<Record<string, ThresholdInterval>>;
  /** Per-event secondary-loss occurrence rate (FAIR SLEF). */
  readonly expectedSecondaryLossFrequency?: number;
  /** Mean secondary-loss magnitude conditioned on a secondary event occurring. */
  readonly expectedSecondaryLossPerSecondaryEvent?: number;
  /** Sampled loss components that hit the documented clamp. */
  readonly clampedPrimaryCount?: number;
  readonly clampedSecondaryCount?: number;
}

export interface LossDistribution {
  readonly binEdges: readonly number[];
  readonly counts: readonly number[];
  readonly overflowFrom: number;
  readonly overflowCount: number;
  readonly binWidth: number;
}

export interface ScenarioAnswerView {
  readonly questionCode: string;
  readonly questionText: string;
  readonly optionCode: string;
  readonly label: string;
  readonly unknown: boolean;
}

export interface AppliedModifier {
  readonly modifier: string;
  readonly questionCode: string;
  readonly answerCode: string;
  readonly multiplier: number;
  readonly widen: number;
  readonly unknown: boolean;
}

export interface ScenarioDriverValue {
  readonly code: string;
  readonly label: string;
  readonly value: number;
  readonly unit: DriverUnit;
  readonly detail: string;
}

export interface ScenarioInterpretation {
  readonly summary: string;
  readonly rangeStatement: string;
  readonly thresholdStatement: string;
  /** States how percentiles and annual totals should be interpreted. */
  readonly annualisationStatement: string;
  /** Present when an Unknown answer retained the reference posterior or legacy mixture. */
  readonly unknownStatement: string;
  readonly doesNotMean: string;
  readonly investigationPromptNote: string;
}

export interface ScenarioDriverIndex {
  readonly frequency: number;
  readonly magnitude: number;
  readonly secondary: number;
}

export type LossAnchorSource =
  | 'reported-daily-disruption-cost'
  | 'derived-from-profile'
  | 'elicitation-adjusted-reference-severity'
  | 'reference-class-severity';

export interface CalculationTraceStep {
  readonly step: string;
  readonly value: number;
  readonly unit: string;
  readonly formula: string;
  readonly provenance: string;
}

export interface ScenarioResult {
  readonly code: string;
  readonly order: number;
  readonly name: string;
  readonly shortLabel: string;
  readonly shortDescription: string;
  readonly statement: string;
  readonly answers: readonly ScenarioAnswerView[];
  readonly inputs: Readonly<Record<string, InputRange>>;
  readonly appliedModifiers: readonly AppliedModifier[];
  readonly lossAnchorSource: LossAnchorSource;
  /** True when the stored per-event severity sample hit its cap. */
  readonly severitySummaryTruncated?: boolean;
  readonly statistics: ScenarioStatistics;
  readonly calculationTrace?: readonly CalculationTraceStep[];
  readonly distribution: LossDistribution;
  readonly confidence: ConfidenceResult;
  readonly drivers: readonly ScenarioDriverValue[];
  readonly driverIndex: ScenarioDriverIndex;
  readonly interpretation: ScenarioInterpretation;
  readonly investigationPrompts: readonly string[];
}

export interface ResponseMeta {
  readonly applicationVersion: string;
  readonly modelId: string;
  readonly modelVersion: string;
  readonly schemaVersion: string;
  readonly calibrationVersion: string;
  readonly methodologyVersion: string;
  readonly disclaimerVersion: string;
  readonly privacyNoticeVersion: string;
  readonly releaseStatus: string;
  readonly retentionMode: string;
  readonly currency: string;
  readonly currencySymbol: string;
  readonly iterations: number;
  /** Which estimator produced the numbers. The legacy engine answers a different question. */
  readonly engine?: 'posterior-reference-class' | 'legacy-heuristic';
  /** Whether organisation evidence updated the posterior, collapsed it, or was not supplied. */
  readonly evidenceStatus?: 'reference-posterior' | 'evidence-updated' | 'evidence-incompatible' | 'not-applicable';
  readonly scenarioCount: number;
  readonly calculatedAt: string;
  readonly seedPersisted: boolean;
  readonly seedDisclosed: boolean;
  readonly simulationSeed?: number;
  readonly jointPercentilesAvailable: boolean;
  readonly annualisationMethod:
    | 'frequency-times-severity-annualised-exposure'
    | 'posterior-predictive-compound-poisson-annual-total';
  readonly realisedAnnualTotalsModelled: boolean;
  readonly annualisationLimitation: string;
  readonly calibrationStatus: string;
  /** Stable digest over the deterministic response fields; excludes `calculatedAt`. */
  readonly replayDigest?: string;
  /** Fields excluded from `replayDigest` because they change on every request. */
  readonly volatileFields?: readonly string[];
  /** Distinct posterior parameter values used (particles, not iterations). */
  readonly distinctParameterDraws?: number;
  readonly dependenceModel?: string;
  readonly rng?: string;
  /** SHA-256 of the complete runtime-parameter artifact. */
  readonly parametersHash?: string;
  /** SHA-256 of the calculation-relevant parameter projection used by deterministic seeding. */
  readonly parametersCalculationHash?: string;
  /** SHA-256 of provenance and explanatory metadata excluded from deterministic seeding. */
  readonly parametersProvenanceHash?: string;
  readonly parameterHashBasis?: {
    readonly parametersHash: string;
    readonly parametersCalculationHash: string;
    readonly parametersProvenanceHash: string;
    readonly deterministicSeedUses: string;
  };
  readonly inference?: InferenceProvenance;
}

export interface RankedScenario {
  readonly rank: number;
  readonly code: string;
  readonly name: string;
  readonly shortLabel: string;
  readonly expectedAnnualLoss: number;
  readonly confidence: ConfidenceLevel;
}

export interface HighestP90 {
  readonly code: string;
  readonly name: string;
  readonly shortLabel: string;
  readonly p90: number;
}

export interface HighestThresholdProbability {
  readonly code: string;
  readonly name: string;
  readonly shortLabel: string;
  readonly threshold: number;
  readonly probability: number;
}

export type SensitivityFactorKind = 'profile' | 'scenario';

/**
 * One factor in the one-at-a-time sensitivity analysis of posterior indicative annual exposure.
 * The model is re-evaluated for every answer option of the factor with all other answers
 * held fixed; `spreadRatio` is the ratio of the highest to the lowest resulting exposure.
 */
export interface SensitivityFactor {
  readonly kind: SensitivityFactorKind;
  readonly questionCode: string;
  readonly scenarioCode: string | null;
  readonly label: string;
  readonly lowOption: string;
  readonly lowExpectedAnnualLoss: number;
  readonly highOption: string;
  readonly highExpectedAnnualLoss: number;
  readonly spreadRatio: number;
  readonly baselineExpectedAnnualLoss: number;
}

export interface SensitivityAnalysis {
  readonly factors: readonly SensitivityFactor[];
  /** Total number of factors assessed, which may exceed the number returned. */
  readonly factorCount: number;
  readonly baselineExpectedAnnualLoss: number;
  readonly baselineMethod: string;
  readonly method: string;
  readonly note: string;
  readonly truncated: boolean;
  /** Posterior draws used by the stratified sensitivity quadrature. */
  readonly drawsUsed?: number;
  readonly includesSecondaryLoss?: boolean;
  readonly ignoresEvidence?: boolean;
  readonly particlesUsed?: number;
  readonly integrationMethod?: string;
  readonly iterationCount?: number;
  readonly exactBaselineExpectedAnnualLoss?: number;
  readonly approximationAbsoluteError?: number;
  readonly approximationRelativeError?: number | null;
  readonly approximationErrorBasis?: string;
}

/**
 * Four separately named uncertainty quantities.
 *
 * `epistemic*` describes parameter uncertainty in the package, the predictive percentiles describe
 * event randomness, and `simulationStandardError` describes Monte Carlo error only. None is a
 * confidence interval.
 */
export interface UncertaintyDecomposition {
  readonly conditionalMeanAnnualLoss: number;
  readonly epistemicStandardDeviation: number;
  readonly epistemicP10: number;
  readonly epistemicP90: number;
  readonly predictiveMeanAnnualLoss: number;
  readonly simulationStandardError: number;
  /** Aleatory variance of one simulated year at fixed parameters (M-2). */
  readonly aleatoryVariancePerYear?: number;
  /** Spread of the conditional mean across posterior particles (M-2). */
  readonly epistemicVariance?: number;
  /** `aleatoryVariancePerYear + epistemicVariance`. */
  readonly totalVariancePerYear?: number;
  readonly varianceIdentityError?: number;
  readonly varianceMethod?: string;
  readonly weightsBasis?: string;
  readonly distinctParticles: number;
  readonly iterationsSimulated: number;
  readonly particlesEvaluated?: number;
  readonly method: string;
  readonly note: string;
}

/**
 * The rule that makes the portfolio total meaningful: one incident belongs to exactly one scenario.
 */
export interface PortfolioAttribution {
  readonly policy: string;
  readonly statement: string;
}

export interface PortfolioSummary {
  readonly label: string;
  readonly expectedAnnualLoss: number;
  readonly exactExpectedAnnualLoss?: number;
  readonly simulatedAnnualLossMean?: number;
  readonly headlineMeanEstimator?: string;
  /** States whether percentiles are annual totals or a legacy annualised approximation. */
  readonly annualisationNote: string;
  readonly p10?: number;
  readonly p25?: number;
  readonly p50?: number;
  readonly p75?: number;
  readonly p90?: number;
  readonly minimum?: number;
  readonly maximum?: number;
  readonly standardDeviation?: number;
  readonly meanStandardError?: number;
  /** Monte Carlo precision of the portfolio total, separate from the uncertainty decomposition. */
  readonly monteCarlo?: MonteCarloError;
  readonly thresholdProbabilities?: Readonly<Record<string, number>>;
  readonly thresholdExceedanceCounts?: Readonly<Record<string, number>>;
  readonly thresholdIntervals?: Readonly<Record<string, ThresholdInterval>>;
  readonly inference?: InferenceProvenance;
  readonly topScenarios: readonly RankedScenario[];
  readonly highestP90: HighestP90 | null;
  readonly highestProbabilityAboveThreshold: HighestThresholdProbability | null;
  readonly confidence: ConfidenceResult;
  /** Heuristic cost-combination review warnings; these never alter the calculation. */
  readonly inputQualityWarnings?: readonly InputQualityWarning[];
  readonly summary: string;
  readonly jointPercentilesNote: string;
  /** How an incident is attributed to exactly one scenario, so the sum is not double counting. */
  readonly attribution?: PortfolioAttribution;
  /** Epistemic and predictive quantities reported separately, never merged. */
  readonly uncertainty?: UncertaintyDecomposition;
  readonly sensitivity: SensitivityAnalysis;
}

export interface CalculationResponse {
  readonly status: 'ok';
  readonly meta: ResponseMeta;
  readonly portfolio: PortfolioSummary;
  readonly scenarios: readonly ScenarioResult[];
}

export function thresholdProbability(
  scenario: ScenarioResult,
  threshold: number,
): number {
  return scenario.statistics.thresholdProbabilities[String(Math.trunc(threshold))] ?? 0;
}

/**
 * Number of simulated years that exceeded a threshold.
 *
 * Reported alongside the probability so that a zero reads as "no simulated trial exceeded
 * this level in this run" rather than as an impossibility.
 */
export function thresholdExceedanceCount(
  scenario: ScenarioResult,
  threshold: number,
): number {
  const key = String(Math.trunc(threshold));
  const reported = scenario.statistics.thresholdExceedanceCounts[key];
  if (typeof reported === 'number' && Number.isFinite(reported)) {
    return reported;
  }

  return Math.round(thresholdProbability(scenario, threshold) * scenario.statistics.iterations);
}

/** True when no simulated trial exceeded the threshold in this run. */
export function hasZeroExceedance(scenario: ScenarioResult, threshold: number): boolean {
  return thresholdExceedanceCount(scenario, threshold) === 0;
}

/** Finds the modelled input for a driver code, if the server returned one. */
export function inputFor(scenario: ScenarioResult, code: string): InputRange | undefined {
  return scenario.inputs[code];
}

/** True when an Unknown answer was modelled as a mixture for this scenario. */
export function usesUnknownMixture(scenario: ScenarioResult): boolean {
  return (
    (scenario.answers?.some((answer) => answer.unknown) ?? false) ||
    Object.values(scenario.inputs).some((input) => input.kind === 'mixture')
  );
}

/**
 * Monte Carlo standard error as a share of the mean.
 *
 * The posterior engine reports the standard error of the simulated mean. A share above the
 * published threshold means the headline figure is still settling and more iterations are
 * needed for a stable reading. Returns null when the server did not report an error or the
 * mean is not positive.
 */
export const MONTE_CARLO_ERROR_SHARE_LIMIT = 0.05;

export function monteCarloErrorShare(
  mean: number,
  standardError: number | undefined,
): number | null {
  if (
    typeof standardError !== 'number' ||
    !Number.isFinite(standardError) ||
    standardError < 0 ||
    !Number.isFinite(mean) ||
    mean <= 0
  ) {
    return null;
  }

  return standardError / mean;
}

/** True when the headline mean carries more than the published Monte Carlo error share. */
export function hasWideMonteCarloError(mean: number, standardError: number | undefined): boolean {
  const share = monteCarloErrorShare(mean, standardError);

  return share !== null && share > MONTE_CARLO_ERROR_SHARE_LIMIT;
}
