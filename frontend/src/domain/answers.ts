/**
 * Answer and request types.
 *
 * Answer state lives in a single in-memory object for the lifetime of the page.
 * Nothing here is written to any storage medium.
 */

import type { OptionCode } from './model';
import type { OrganisationEvidence } from './evidence';

/** questionCode -> optionCode */
export type OrganisationAnswers = Readonly<Record<string, OptionCode>>;

/** scenarioCode -> questionCode -> optionCode */
export type ScenarioAnswers = Readonly<Record<string, Readonly<Record<string, OptionCode>>>>;

export interface OrganisationAnswerEntry {
  readonly questionCode: string;
  readonly optionCode: OptionCode;
}

export interface ScenarioAnswerEntry {
  readonly scenarioCode: string;
  readonly answers: readonly OrganisationAnswerEntry[];
}

export interface DisclaimerAcknowledgement {
  readonly acknowledged: true;
  readonly version: string;
}

export interface CalculationRequest {
  readonly schemaVersion: string;
  readonly modelId: string;
  readonly disclaimer: DisclaimerAcknowledgement;
  readonly organisationAnswers: readonly OrganisationAnswerEntry[];
  readonly scenarioAnswers: readonly ScenarioAnswerEntry[];
  readonly organisationEvidence?: OrganisationEvidence;
}

export function isUnknownAnswer(optionCode: OptionCode | undefined, unknownCode: string): boolean {
  return optionCode === undefined || optionCode === unknownCode;
}

/**
 * Midpoint of each organisation-size revenue band, expressed as revenue per day.
 *
 * The disruption-cost question asks what one day of major disruption costs. For almost every
 * organisation that is at least a meaningful share of one day of revenue, so a daily-cost band
 * whose top lies far below one day's revenue at the midpoint of the reported size band is an
 * internal inconsistency worth surfacing before the estimate is produced. These are display-side
 * plausibility aids only: the server remains the authority and the model is not overridden.
 */
const SIZE_DAILY_REVENUE_MIDPOINT: Readonly<Record<string, number>> = {
  LT10M: 5_000_000 / 365,
  '10_50M': 30_000_000 / 365,
  '50_250M': 150_000_000 / 365,
  '250M_1B': 625_000_000 / 365,
  GT1B: 5_000_000_000 / 365,
};

/** Upper bound of each daily disruption-cost band. GT10M is open-ended and never conflicts. */
const DISRUPTION_ANCHOR_BAND_MAX: Readonly<Record<string, number>> = {
  LT25K: 25_000,
  '25_100K': 100_000,
  '100_500K': 500_000,
  '500K_2M': 2_000_000,
  '2_10M': 10_000_000,
};

/** A flag is raised when the band top is below this share of one day of midpoint revenue. */
export const DISRUPTION_ANCHOR_DAILY_REVENUE_SHARE = 0.5;

/**
 * True when the selected daily disruption-cost band is implausible for the reported size band.
 *
 * Pure and side-effect free so the questionnaire can render a hint without a network request.
 */
export function disruptionAnchorConflictsWithSize(
  sizeCode: OptionCode | undefined,
  anchorCode: OptionCode | undefined,
  share: number = DISRUPTION_ANCHOR_DAILY_REVENUE_SHARE,
): boolean {
  if (sizeCode === undefined || anchorCode === undefined) {
    return false;
  }
  const dailyRevenue = SIZE_DAILY_REVENUE_MIDPOINT[sizeCode];
  const anchorMaximum = DISRUPTION_ANCHOR_BAND_MAX[anchorCode];
  if (dailyRevenue === undefined || anchorMaximum === undefined) {
    return false;
  }

  return anchorMaximum < dailyRevenue * share;
}

/** Midpoint daily revenue for a size band, or null when the band is unknown or open-ended. */
export function dailyRevenueMidpoint(sizeCode: OptionCode | undefined): number | null {
  if (sizeCode === undefined) {
    return null;
  }

  return SIZE_DAILY_REVENUE_MIDPOINT[sizeCode] ?? null;
}

export function countUnknownAnswers(
  organisationAnswers: OrganisationAnswers,
  scenarioAnswers: ScenarioAnswers,
  unknownCode: string,
): number {
  let total = 0;
  for (const optionCode of Object.values(organisationAnswers)) {
    if (optionCode === unknownCode) {
      total += 1;
    }
  }
  for (const perScenario of Object.values(scenarioAnswers)) {
    for (const optionCode of Object.values(perScenario)) {
      if (optionCode === unknownCode) {
        total += 1;
      }
    }
  }
  return total;
}
