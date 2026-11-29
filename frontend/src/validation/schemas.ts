/**
 * Zod schemas for the calculation API.
 *
 * The browser validates the request before sending it and validates the response
 * before rendering it. Neither replaces the server-side validation in PHP, which
 * is the authoritative check.
 */

import { z } from 'zod';
import { organisationEvidenceSchema } from '@/domain/evidence';

export const codeSchema = z.string().regex(/^[A-Z0-9_]{1,32}$/, 'Unexpected answer code format');

export const calculationRequestSchema = z.object({
  schemaVersion: z.string().min(1),
  modelId: z.string().min(1),
  disclaimer: z.object({
    acknowledged: z.literal(true),
    version: z.string().min(1),
  }),
  organisationAnswers: z
    .array(z.object({ questionCode: codeSchema, optionCode: codeSchema }))
    // CAL-3.1 adds required employee count (QP9); CAL-3.4 adds optional direct response-cost
    // and secondary-consequence answers (QP10/QP11).
    .min(8)
    .max(11),
  scenarioAnswers: z
    .array(
      z.object({
        scenarioCode: codeSchema,
        answers: z.array(z.object({ questionCode: codeSchema, optionCode: codeSchema })).length(2),
      }),
    )
    .length(5),
  organisationEvidence: organisationEvidenceSchema.optional(),
});

const lossRangeSchema = z.object({
  min: z.number(),
  mode: z.number(),
  max: z.number(),
});

const mixtureComponentSchema = z.object({
  optionCode: codeSchema,
  weight: z.number().positive(),
  min: z.number(),
  mode: z.number(),
  max: z.number(),
});

/**
 * A modelled input. `kind` is 'triangular' for a direct answer and 'mixture' when the answer
 * was Unknown; a mixture carries the components it samples from.
 */
const posteriorInputSchema = lossRangeSchema.extend({
  kind: z.literal('posterior'),
  components: z.array(mixtureComponentSchema),
  parameter: z.string().min(1),
  mean: z.number(),
  standardDeviation: z.number().nonnegative(),
  q025: z.number(),
  q500: z.number(),
  q975: z.number(),
  draws: z.number().int().positive(),
  evidenceIds: z.array(z.string()).optional(),
});

const inputRangeSchema = z.union([
  lossRangeSchema.extend({
    kind: z.enum(['triangular', 'mixture']),
    components: z.array(mixtureComponentSchema),
  }),
  posteriorInputSchema,
]);

const confidenceSchema = z.object({
  score: z.number().int().min(0).max(100),
  level: z.enum(['High', 'Medium', 'Low']),
  reasons: z.array(z.string()),
  basis: z.literal('heuristic-input-quality'),
  isStatisticalConfidence: z.literal(false),
  displayLabel: z.string().min(1),
  levelCapApplied: z.boolean(),
  maximumLevelWhenProvisional: z.string(),
  /** Predictive width, disclosed beside the score and never deducted from it (audit P2-2). */
  distributionWidth: z
    .object({
      coefficientOfVariation: z.number().nonnegative().nullable().optional(),
      band: z.enum(['contained', 'wide', 'veryWide', 'not-applicable']),
      affectsScore: z.literal(false),
      withheldPenalty: z.number().int().nonnegative().optional(),
      thresholds: z
        .object({ wide: z.number().nonnegative(), veryWide: z.number().nonnegative() })
        .optional(),
      note: z.string().min(1),
    })
    .optional(),
});


const inputQualityWarningSchema = z.object({
  code: z.string().min(1),
  severity: z.literal('review'),
  questionCodes: z.array(codeSchema).min(1),
  observedRatio: z.number().nonnegative(),
  threshold: z.number().nonnegative(),
  basis: z.literal('heuristic-consistency-check-not-validation-error'),
  affectsCalculation: z.literal(false),
  message: z.string().min(1),
});

const thresholdIntervalSchema = z.object({
  lower: z.number(),
  upper: z.number(),
  estimate: z.number(),
  successes: z.number().int().nonnegative(),
  trials: z.number().int().nonnegative(),
  sufficientCount: z.boolean(),
  note: z.string(),
  intervalBasis: z.string().optional(),
});

/**
 * Numerical precision of one simulation run.
 *
 * Kept as its own block so Monte Carlo error is never read as parameter uncertainty or as
 * predictive spread (audit D-16). `relativeError` is null when the mean is not positive.
 */
const monteCarloErrorSchema = z.object({
  relativeError: z.number().nonnegative().nullable(),
  informative: z.boolean(),
  threshold: z.number().positive(),
  /** Estimator that produced the standard error (M-3). */
  basis: z.enum(['conditional-iid-years', 'weighted-particles', 'systematic-resample-duplicates']),
  /** Simulated years, not an independent-sample count and not `effectiveDraws`. */
  iterations: z.number().int().positive(),
  interpretation: z.enum(['standard-error-of-the-reported-mean', 'upper-bound-on-numerical-error']),
  reason: z.string().min(1),
});

const statisticsSchema = z.object({
  minimum: z.number(),
  p10: z.number(),
  p25: z.number(),
  p50: z.number(),
  p75: z.number(),
  p90: z.number(),
  maximum: z.number(),
  expectedAnnualLoss: z.number(),
  /** Deterministic weighted-particle mean for the same conditional model (additive). */
  exactExpectedAnnualLoss: z.number().optional(),
  simulatedAnnualLossMean: z.number().optional(),
  headlineMeanEstimator: z.string().optional(),
  standardDeviation: z.number(),
  coefficientOfVariation: z.number(),
  expectedThreatEventFrequency: z.number(),
  meanSusceptibility: z.number(),
  expectedLossEventFrequency: z.number(),
  expectedLossMagnitude: z.number(),
  expectedPrimaryLossMagnitude: z.number(),
  expectedSecondaryLossMagnitude: z.number(),
  secondaryLossShare: z.number(),
  secondaryLossOccurrenceRate: z.number(),
  iterations: z.number().int().positive(),
  thresholdProbabilities: z.record(z.string(), z.number()),
  thresholdExceedanceCounts: z.record(z.string(), z.number().int().nonnegative()),
  meanStandardError: z.number().nonnegative().optional(),
  /** Monte Carlo precision of this run, kept apart from predictive and parameter uncertainty. */
  monteCarlo: monteCarloErrorSchema.optional(),
  thresholdIntervals: z.record(z.string(), thresholdIntervalSchema).optional(),
  /** Per-event secondary-loss occurrence rate (FAIR SLEF), additive since CAL-2.5. */
  expectedSecondaryLossFrequency: z.number().nonnegative().optional(),
  /** Mean secondary-loss magnitude conditioned on a secondary event occurring. */
  expectedSecondaryLossPerSecondaryEvent: z.number().nonnegative().optional(),
  /** Sampled primary/secondary components that hit the documented loss clamp. */
  clampedPrimaryCount: z.number().int().nonnegative().optional(),
  clampedSecondaryCount: z.number().int().nonnegative().optional(),
});

const distributionSchema = z.object({
  binEdges: z.array(z.number()),
  counts: z.array(z.number().int().nonnegative()),
  overflowFrom: z.number(),
  overflowCount: z.number().int().nonnegative(),
  binWidth: z.number(),
});

const calculationTraceStepSchema = z.object({
  step: z.string(),
  value: z.number(),
  unit: z.string(),
  formula: z.string(),
  provenance: z.string(),
});

const scenarioResultSchema = z.object({
  code: codeSchema,
  order: z.number().int().positive(),
  name: z.string().min(1),
  shortLabel: z.string().min(1),
  shortDescription: z.string(),
  statement: z.string(),
  answers: z.array(
    z.object({
      questionCode: codeSchema,
      questionText: z.string(),
      optionCode: codeSchema,
      label: z.string(),
      unknown: z.boolean(),
    }),
  ),
  inputs: z.record(z.string(), inputRangeSchema),
  appliedModifiers: z.array(
    z.object({
      modifier: z.string(),
      questionCode: z.string(),
      answerCode: z.string(),
      multiplier: z.number(),
      widen: z.number(),
      unknown: z.boolean(),
    }),
  ),
  lossAnchorSource: z.enum([
    'reported-daily-disruption-cost',
    'derived-from-profile',
    'elicitation-adjusted-reference-severity',
    'reference-class-severity',
  ]),
  /** True when the per-event severity summary hit its stored-sample cap. */
  severitySummaryTruncated: z.boolean().optional(),
  statistics: statisticsSchema,
  calculationTrace: z.array(calculationTraceStepSchema).optional(),
  distribution: distributionSchema,
  confidence: confidenceSchema,
  drivers: z.array(
    z.object({
      code: z.string(),
      label: z.string(),
      value: z.number(),
      unit: z.enum(['events/year', 'probability', 'currency']),
      detail: z.string(),
    }),
  ),
  driverIndex: z.object({
    frequency: z.number().int().min(0).max(100),
    magnitude: z.number().int().min(0).max(100),
    secondary: z.number().int().min(0).max(100),
  }),
  interpretation: z.object({
    summary: z.string(),
    rangeStatement: z.string(),
    thresholdStatement: z.string(),
    annualisationStatement: z.string().min(1),
    unknownStatement: z.string(),
    doesNotMean: z.string(),
    investigationPromptNote: z.string(),
  }),
  investigationPrompts: z.array(z.string()),
});

export const calculationResponseSchema = z.object({
  status: z.literal('ok'),
  meta: z.object({
    applicationVersion: z.string(),
    modelId: z.string(),
    modelVersion: z.string(),
    schemaVersion: z.string(),
    calibrationVersion: z.string(),
    methodologyVersion: z.string(),
    disclaimerVersion: z.string(),
    privacyNoticeVersion: z.string(),
    releaseStatus: z.string(),
    retentionMode: z.string(),
    currency: z.string(),
    currencySymbol: z.string(),
    iterations: z.number().int().positive(),
    engine: z.enum(['posterior-reference-class', 'legacy-heuristic']).optional(),
    evidenceStatus: z
      .enum(['reference-posterior', 'evidence-updated', 'evidence-incompatible', 'not-applicable'])
      .optional(),
    scenarioCount: z.number().int().positive(),
    calculatedAt: z.string(),
    seedPersisted: z.literal(false),
    seedDisclosed: z.boolean(),
    simulationSeed: z.number().int().positive().optional(),
    jointPercentilesAvailable: z.boolean(),
    annualisationMethod: z.enum([
      'frequency-times-severity-annualised-exposure',
      'posterior-predictive-compound-poisson-annual-total',
    ]),
    realisedAnnualTotalsModelled: z.boolean(),
    annualisationLimitation: z.string().min(1),
    calibrationStatus: z.string(),
    /** Stable digest over the deterministic response fields; excludes `calculatedAt`. */
    replayDigest: z.string().optional(),
    /** Full-precision deterministic subset (M-10); the exact replay comparison value. */
    replayDigestExact: z.string().length(64).optional(),
    /** Fields that change on every request and are excluded from `replayDigest`. */
    volatileFields: z.array(z.string()).optional(),
    /** Distinct posterior parameter values actually used (particles, not iterations). */
    distinctParameterDraws: z.number().int().nonnegative().optional(),
    dependenceModel: z.string().optional(),
    rng: z.string().optional(),
    /** Stream contract for the per-scenario RNGs (M-10). */
    rngStreams: z
      .object({
        basis: z.string(),
        spec: z.string(),
        streams: z.array(z.string()),
      })
      .optional(),
    algorithmVersion: z.string().optional(),
    packageDigest: z.string().optional(),
    /** SHA-256 of the complete runtime-parameter artifact; part of the replay identity (M-10). */
    parametersHash: z.string().optional(),
    /** SHA-256 of the calculation-relevant parameter projection used by deterministic seeding. */
    parametersCalculationHash: z.string().optional(),
    /** SHA-256 of provenance and explanatory metadata excluded from deterministic seeding. */
    parametersProvenanceHash: z.string().optional(),
    parameterHashBasis: z
      .object({
        parametersHash: z.string(),
        parametersCalculationHash: z.string(),
        parametersProvenanceHash: z.string(),
        deterministicSeedUses: z.string(),
      })
      .optional(),
    digestScope: z
      .object({
        replayDigest: z.string(),
        replayDigestExact: z.string(),
        excludedFields: z.array(z.string()),
      })
      .optional(),
    inference: z
      .object({
        mode: z.enum(['posterior-reference-class', 'legacy-heuristic']),
        active: z.boolean(),
        fallbackPolicy: z.enum(['error', 'legacy']).optional(),
        loadError: z.string().optional(),
        packageVersion: z.string(),
        evidencePackageVersion: z.string(),
        status: z.string(),
        drawCount: z.number().int().nonnegative(),
        referencePackageHash: z.string(),
        /** Replay identity over every hashed runtime file (M-10). */
        packageDigest: z.string().optional(),
        packageHashBasis: z.string().optional(),
        validationScope: z.array(z.string()),
        knownValidationGap: z.string(),
        evidenceSources: z.array(
          z.object({
            id: z.string(),
            role: z.string(),
            classification: z.string(),
          }),
        ),
        evidenceUpdate: z
          .object({
            evidenceUsed: z.boolean(),
            materialLossEventCount: z.number().int().nonnegative().nullable(),
            observationWindowYears: z.number().positive().max(5).optional(),
            evidenceStatus: z
              .enum(['reference-posterior', 'evidence-updated', 'evidence-incompatible'])
              .optional(),
            effectiveSampleSize: z.number().nonnegative(),
            lowEffectiveSampleSize: z.boolean().optional(),
            incidentCountBasis: z.enum(['confirmed-material-loss', 'suspected-or-incomplete']).optional(),
            detectionMaturity: z.enum(['limited', 'moderate', 'mature', 'unknown']).optional(),
            evidenceReliabilityWeight: z.number().positive().max(1).optional(),
            likelihoodWeightingMethod: z.string().optional(),
          })
          .optional(),
      })
      .optional(),
  }),
  portfolio: z.object({
    label: z.string(),
    expectedAnnualLoss: z.number(),
    exactExpectedAnnualLoss: z.number().optional(),
    simulatedAnnualLossMean: z.number().optional(),
    headlineMeanEstimator: z.string().optional(),
    annualisationNote: z.string().min(1),
    p10: z.number().optional(),
    p25: z.number().optional(),
    p50: z.number().optional(),
    p75: z.number().optional(),
    p90: z.number().optional(),
    minimum: z.number().optional(),
    maximum: z.number().optional(),
    standardDeviation: z.number().optional(),
    meanStandardError: z.number().optional(),
    /** Monte Carlo precision of the portfolio total. */
    monteCarlo: monteCarloErrorSchema.optional(),
    thresholdProbabilities: z.record(z.string(), z.number()).optional(),
    thresholdExceedanceCounts: z.record(z.string(), z.number().int().nonnegative()).optional(),
    thresholdIntervals: z.record(z.string(), thresholdIntervalSchema).optional(),
    scenarioContributions: z.array(z.unknown()).optional(),
    topScenarios: z.array(
      z.object({
        rank: z.number().int().positive(),
        code: z.string(),
        name: z.string(),
        shortLabel: z.string(),
        expectedAnnualLoss: z.number(),
        confidence: z.enum(['High', 'Medium', 'Low']),
      }),
    ),
    highestP90: z
      .object({ code: z.string(), name: z.string(), shortLabel: z.string(), p90: z.number() })
      .nullable(),
    highestProbabilityAboveThreshold: z
      .object({
        code: z.string(),
        name: z.string(),
        shortLabel: z.string(),
        threshold: z.number(),
        probability: z.number(),
      })
      .nullable(),
    confidence: confidenceSchema,
    inputQualityWarnings: z.array(inputQualityWarningSchema).optional(),
    summary: z.string(),
    jointPercentilesNote: z.string(),
    attribution: z
      .object({
        policy: z.string().min(1),
        statement: z.string().min(1),
      })
      .optional(),
    uncertainty: z
      .object({
        conditionalMeanAnnualLoss: z.number(),
        epistemicStandardDeviation: z.number().nonnegative(),
        epistemicP10: z.number(),
        epistemicP90: z.number(),
        predictiveMeanAnnualLoss: z.number(),
        simulationStandardError: z.number().nonnegative(),
        /** Law-of-total-variance split (M-2): aleatory + epistemic = total, per simulated year. */
        aleatoryVariancePerYear: z.number().nonnegative().optional(),
        epistemicVariance: z.number().nonnegative().optional(),
        totalVariancePerYear: z.number().nonnegative().optional(),
        varianceIdentityError: z.number().nonnegative().optional(),
        varianceMethod: z.string().optional(),
        weightsBasis: z.string().optional(),
        distinctParticles: z.number().int().nonnegative(),
        iterationsSimulated: z.number().int().nonnegative(),
        particlesEvaluated: z.number().int().nonnegative().optional(),
        method: z.string().min(1),
        note: z.string().min(1),
      })
      .optional(),
    sensitivity: z.object({
      factors: z.array(
        z.object({
          kind: z.enum(['profile', 'scenario']),
          questionCode: codeSchema,
          scenarioCode: codeSchema.nullable(),
          label: z.string().min(1),
          lowOption: codeSchema,
          lowExpectedAnnualLoss: z.number().nonnegative(),
          highOption: codeSchema,
          highExpectedAnnualLoss: z.number().nonnegative(),
          spreadRatio: z.number().min(1),
          baselineExpectedAnnualLoss: z.number().nonnegative(),
        }),
      ),
      factorCount: z.number().int().nonnegative(),
      baselineExpectedAnnualLoss: z.number().nonnegative(),
      baselineMethod: z.enum(['analytic-expected-value', 'posterior-draw-expected-value', 'package-particle-mean', 'weighted-posterior-expected-value']),
      method: z.string().min(1),
      note: z.string().min(1),
      truncated: z.boolean(),
      /** Posterior draws or particles used by the disclosed exact sensitivity integration path. */
      drawsUsed: z.number().int().nonnegative().optional(),
      includesSecondaryLoss: z.boolean().optional(),
      ignoresEvidence: z.boolean().optional(),
      /** How the subsample alternatives were evaluated (audit P1-6). */
      mode: z.string().min(1).optional(),
      referenceClassAlternatives: z.string().min(1).optional(),
      particlesUsed: z.number().int().nonnegative().optional(),
      integrationMethod: z.string().min(1).optional(),
      iterationCount: z.number().int().nonnegative().optional(),
      exactBaselineExpectedAnnualLoss: z.number().nonnegative().optional(),
      approximationAbsoluteError: z.number().nonnegative().optional(),
      approximationRelativeError: z.number().nonnegative().nullable().optional(),
      approximationErrorBasis: z.string().optional(),
    }),
  }),
  scenarios: z.array(scenarioResultSchema).length(5),
});

export const errorResponseSchema = z.object({
  status: z.literal('error'),
  error: z.object({
    code: z.string().min(1),
    message: z.string().min(1),
  }),
});
