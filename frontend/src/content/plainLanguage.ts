/**
 * Plain-language vocabulary and the business ↔ model mapping.
 *
 * Every business phrase shown to an executive resolves to exactly one model quantity.
 * The UI renders the business phrase; the `*_DISCLOSURE` lists below drive the in-app
 * "How these numbers are produced" panel and a test that forbids drift.
 *
 * The calculation engines (`fair_engine.php`, `socRiskEngine.ts`, the Decision Lab
 * backend) are never imported here: this file only *describes* what they produce.
 */

import type { CalculationResponse, ConfidenceLevel } from '@/domain/results';
import { formatMoney } from '@/lib/format';

// ---------------------------------------------------------------------------
// Percentiles, in business words. Scenario percentiles come from scenario annual
// totals; portfolio percentiles come from jointly simulated annual totals and
// depend on the documented shared-posterior dependence model.
// ---------------------------------------------------------------------------
export type PercentileKey = 'p10' | 'p50' | 'p90';

export const PERCENTILE_LABELS: Readonly<Record<PercentileKey, string>> = {
  p10: 'best case (1 in 10)',
  p50: 'typical year',
  p90: 'bad year (1 in 10)',
};

export const PERCENTILE_TECHNICAL: Readonly<Record<PercentileKey, string>> = {
  p10: 'P10 · 10th percentile',
  p50: 'P50 · 50th percentile (median)',
  p90: 'P90 · 90th percentile',
};

// ---------------------------------------------------------------------------
// Questionnaire plausibility hint. The daily disruption-cost answer scales every
// modelled event cost, so an answer below a fraction of one day's revenue is
// surfaced before the estimate is produced. The model is never overridden.
// ---------------------------------------------------------------------------
export const DISRUPTION_ANCHOR_HINT_TITLE = 'Check this against your revenue band';

export function disruptionAnchorHint(dailyRevenueMidpointValue: number, symbol: string): string {
  const dailyRevenue = formatMoney(dailyRevenueMidpointValue, symbol);

  return `Your revenue band implies roughly ${dailyRevenue} of revenue per day. The operational downtime component of every modelled event is scaled from this daily disruption-cost answer; response/recovery and secondary consequence costs are estimated separately. If a day of major disruption would cost more than the band you selected, choose the higher band.`;
}

// ---------------------------------------------------------------------------
// "Confidence" is heuristic input quality, not statistical confidence. The level
// words are renamed for the executive; the /100 score is intentionally unchanged.
// ---------------------------------------------------------------------------
export type PrecisionLevel = 'Good' | 'Moderate' | 'Rough';

export const PRECISION_LABELS: Readonly<Record<ConfidenceLevel, PrecisionLevel>> = {
  High: 'Good',
  Medium: 'Moderate',
  Low: 'Rough',
};

export function precisionFor(level: ConfidenceLevel): PrecisionLevel {
  return PRECISION_LABELS[level];
}

// ---------------------------------------------------------------------------
// The lead sentence. It reads only fields that exist on the response, and it is
// deliberately phrased so it never invents a portfolio-level percentile.
// ---------------------------------------------------------------------------
export interface PlainSummary {
  readonly expectedAnnualLoss: string;
  readonly worstScenarioLabel: string | null;
  readonly worstScenarioBadYear: string | null;
  readonly precision: PrecisionLevel;
}

export function buildPlainSummary(response: CalculationResponse, symbol: string): PlainSummary {
  const { portfolio } = response;

  return {
    expectedAnnualLoss: formatMoney(portfolio.expectedAnnualLoss, symbol),
    worstScenarioLabel: portfolio.highestP90 === null ? null : portfolio.highestP90.shortLabel,
    worstScenarioBadYear: portfolio.highestP90 === null ? null : formatMoney(portfolio.highestP90.p90, symbol),
    precision: precisionFor(portfolio.confidence.level),
  };
}

// ---------------------------------------------------------------------------
// The mapping rendered by the "How these numbers are produced" panel.
// ---------------------------------------------------------------------------
export interface DisclosureRow {
  readonly business: string;
  readonly model: string;
  readonly formula: string;
  readonly source: string;
}

export const CORE_DISCLOSURE: readonly DisclosureRow[] = [
  {
    business: 'Indicative annual exposure — €X / year',
    model: 'Posterior-predictive mean annual total loss',
    formula:
      'Annual total loss is integrated exactly over every evidence-weighted posterior particle using the probability-weighted Poisson event-count distribution. The raw simulated mean is disclosed as a numerical check, and the portfolio mean is the sum of scenario expectations.',
    source: 'portfolio.expectedAnnualLoss — QkPosteriorEngine / server/includes/posterior_engine.php',
  },
  {
    business: 'Typical year — €X',
    model: 'Median annual total for one scenario (P50)',
    formula: 'The middle simulated year: 50% of that scenario’s simulated annual totals are below it, 50% above.',
    source: 'scenario.statistics.p50 — 50th percentile of simulated annual totals',
  },
  {
    business: 'Bad year (1 in 10) — €X',
    model: '90th percentile annual total for one scenario (P90)',
    formula: '10% of that scenario’s simulated years are worse than this.',
    source: 'scenario.statistics.p90 — 90th percentile of simulated annual totals',
  },
  {
    business: 'Worst scenario’s bad-year figure — €X',
    model: 'Largest single-scenario P90',
    formula: 'The highest of the five per-scenario P90 values.',
    source: 'portfolio.highestP90.p90 — largest scenario P90; portfolio.p90 is the separate joint P90',
  },
  {
    business: 'Portfolio bad year (1 in 10) — €X',
    model: 'Joint portfolio P90',
    formula: '10% of jointly simulated portfolio annual totals are worse than this under the documented dependence model.',
    source: 'portfolio.p90 — joint annual totals from shared posterior draws',
  },
  {
    business: 'Chance a single year exceeds €1M',
    model: 'Threshold exceedance probability',
    formula: 'Number of simulated years above the threshold ÷ number of simulated years, with Wilson uncertainty diagnostics.',
    source: 'scenario.statistics.thresholdProbabilities[threshold] / thresholdExceedanceCounts',
  },
  {
    business: 'Estimate precision — Good / Moderate / Rough',
    model: 'Heuristic input quality (renamed from High / Medium / Low)',
    formula:
      'Reflects how many answers were left “Unknown” and the provisional calibration status. Predictive width is disclosed separately and does not reduce the score. Not statistical confidence.',
    source: 'portfolio.confidence.level / score / reasons',
  },
  {
    business: 'How likely · How ready · How costly',
    model: 'Posterior scenario rate × materiality × per-event loss magnitude',
    formula:
      'Shared posterior draws supply attack frequency and material-loss probability. Annual material-event counts are Poisson. Each event combines downtime cost (daily disruption-cost anchor × effective downtime duration), separately estimated response/recovery cost, and separately estimated secondary consequences when they occur. Reference-class severity quantiles are used for sensitivity only.',
    source: 'QkPosteriorEngine: material-event rates and per-event downtime + response + secondary components',
  },
];

export const LIVE_DISCLOSURE: readonly DisclosureRow[] = [
  {
    business: 'Risk now — Low / Medium / High / Critical',
    model: 'Risk band of the Real-Time Risk Index',
    formula:
      'Band of min(100, round(telemetry × mitigation)); bands 0–19 Low, 20–44 Medium, 45–74 High, 75–100 Critical.',
    source: 'result.riskBand — socRiskEngine.ts',
  },
  {
    business: 'Annual baseline €X → 30-day overlay €Y with current SOC inputs',
    model: 'Annual baseline vs illustrative 30-day exposure overlay',
    formula:
      '30-day overlay = annual baseline × 30/365 × SOC multiplier. The 30/365 step is time proration, not a control effect.',
    source: 'result.baselineEal / result.baselineShortHorizonExposure / result.realTimeEal',
  },
  {
    business: '(analyst) SOC multiplier',
    model: 'Threat multiplier applied after the 30-day baseline proration',
    formula: 'clamp(1 + telemetry/100 × (4 × mitigation − 1), 0.20, 4.00).',
    source: 'result.socMultiplier',
  },
  {
    business: '(analyst) Telemetry score',
    model: 'Synthetic signal strength',
    formula: 'raw = IOC count × 12 × IOC confidence + stage score + (alert velocity − 1) × 10; telemetry = 100 × (1 − exp(−raw / 120)).',
    source: 'result.telemetryScore',
  },
  {
    business: '(analyst) Mitigation factor',
    model: 'Control effectiveness',
    formula: '(1 − EDR)(1 − network)(1 − identity), with EDR 0.75, network 0.5, identity 0.6.',
    source: 'result.mitigationFactor',
  },
];

export const DECISION_DISCLOSURE: readonly DisclosureRow[] = [
  {
    business: 'For consideration / highest value',
    model: 'Portfolio selection',
    formula:
      'The lowest-cost evaluated combination that meets the indicative-exposure criterion and stated constraints. High-end-loss and exceedance criteria are evaluated separately but do not rank portfolios.',
    source: 'Decision Lab portfolio rule — server/decision engine',
  },
  {
    business: 'Reduces how often an attempt succeeds by X–Y%',
    model: 'Frequency treatment effect',
    formula:
      'Scales the material-event frequency component and re-evaluates the Poisson event count from the same uniform (common random numbers).',
    source: 'treatment.causalEffects.frequency',
  },
  {
    business: 'Reduces the size of a loss by X–Y%',
    model: 'Magnitude treatment effect',
    formula:
      'Scales the declared primary-magnitude or secondary-magnitude component in the paired annual total; methodology 2.1 discloses frequency, primary magnitude, secondary probability and secondary magnitude separately.',
    source: 'treatment.causalEffects component levers',
  },
  {
    business: 'Within / above appetite',
    model: 'Appetite verdict against the modelled distribution',
    formula:
      'Exposure limit vs indicative annual exposure; high-end limit vs P90; exceedance probability vs the threshold probability.',
    source: 'AppetiteEvaluation.status',
  },
  {
    business: 'Value for money (RRE)',
    model: 'Risk Reduction Efficiency',
    formula:
      '(baseline indicative annual exposure − treated indicative annual exposure) ÷ annualised treatment cost. Not a financial return.',
    source: 'riskReductionEfficiency',
  },
];
