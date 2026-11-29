import { describe, expect, it } from 'vitest';
import {
  DISRUPTION_ANCHOR_DAILY_REVENUE_SHARE,
  dailyRevenueMidpoint,
  disruptionAnchorConflictsWithSize,
} from '@/domain/answers';
import { DISRUPTION_ANCHOR_HINT_TITLE, disruptionAnchorHint } from '@/content/plainLanguage';

describe('disruptionAnchorConflictsWithSize', () => {
  it('flags a bottom-band daily cost for a 10-50M organisation', () => {
    // 30M / 365 is about EUR82k of revenue per day; a band topping out at EUR25k is implausible.
    expect(disruptionAnchorConflictsWithSize('10_50M', 'LT25K')).toBe(true);
  });

  it('accepts a band that reaches at least half a day of midpoint revenue', () => {
    expect(disruptionAnchorConflictsWithSize('10_50M', '25_100K')).toBe(false);
    expect(disruptionAnchorConflictsWithSize('50_250M', '100_500K')).toBe(false);
  });

  it('flags small organisations that report a daily cost below half a day of revenue', () => {
    expect(disruptionAnchorConflictsWithSize('250M_1B', '100_500K')).toBe(true);
    expect(disruptionAnchorConflictsWithSize('GT1B', 'LT25K')).toBe(true);
  });

  it('never flags Unknown answers or the open-ended top band', () => {
    expect(disruptionAnchorConflictsWithSize('10_50M', 'UNKNOWN')).toBe(false);
    expect(disruptionAnchorConflictsWithSize('UNKNOWN', 'LT25K')).toBe(false);
    expect(disruptionAnchorConflictsWithSize('GT1B', 'GT10M')).toBe(false);
    expect(disruptionAnchorConflictsWithSize(undefined, 'LT25K')).toBe(false);
  });

  it('exposes the documented share as a single tunable constant', () => {
    expect(DISRUPTION_ANCHOR_DAILY_REVENUE_SHARE).toBe(0.5);
    // Raising the share cannot turn a flagged answer into an unflagged one.
    expect(disruptionAnchorConflictsWithSize('10_50M', '25_100K', 2.0)).toBe(true);
  });
});

describe('dailyRevenueMidpoint', () => {
  it('returns the midpoint of each size band per day', () => {
    const value = dailyRevenueMidpoint('10_50M');
    expect(value).not.toBeNull();
    expect(value ?? 0).toBeCloseTo(30_000_000 / 365, 6);
  });

  it('returns null for an unknown or unanswered size band', () => {
    expect(dailyRevenueMidpoint('UNKNOWN')).toBeNull();
    expect(dailyRevenueMidpoint(undefined)).toBeNull();
  });
});

describe('disruptionAnchorHint', () => {
  it('names the implied daily revenue and explains the model consequence', () => {
    const message = disruptionAnchorHint(30_000_000 / 365, '€');
    expect(message).toContain('€82k');
    expect(message).toContain('scaled from this daily disruption-cost answer');
    expect(DISRUPTION_ANCHOR_HINT_TITLE).toBe('Check this against your revenue band');
  });
});