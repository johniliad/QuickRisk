import { describe, expect, it } from 'vitest';
import {
  COST_WORKSHEETS,
  costWorksheetTotal,
  parseWorksheetAmount,
  suggestedCostBand,
} from '@/domain/costWorksheet';

describe('cost worksheet arithmetic', () => {
  it('keeps worksheet input in memory as non-negative finite amounts', () => {
    expect(parseWorksheetAmount('1250.5')).toBe(1250.5);
    expect(parseWorksheetAmount('')).toBe(0);
    expect(parseWorksheetAmount('-5')).toBe(0);
    expect(parseWorksheetAmount('not-a-number')).toBe(0);
  });

  it('adds daily disruption components without response or secondary costs', () => {
    const total = costWorksheetTotal('QP8', {
      lostRevenue: '30000',
      extraLabour: '8000',
      serviceCost: '2000',
    });
    expect(total).toBe(40000);
    expect(suggestedCostBand('QP8', total)?.code).toBe('25_100K');
    expect(COST_WORKSHEETS.QP8.exclusion).toContain('response/recovery');
  });

  it('multiplies internal response hours by loaded hourly cost before adding external cost', () => {
    const total = costWorksheetTotal('QP10', {
      internalHours: '120',
      hourlyCost: '85',
      externalResponse: '25000',
      restoration: '10000',
    });
    expect(total).toBe(45200);
    expect(suggestedCostBand('QP10', total)?.code).toBe('10_50K');
  });

  it('separates secondary consequences and declines a zero or empty estimate', () => {
    const total = costWorksheetTotal('QP11', {
      notification: '8000',
      compensation: '15000',
      legalCrisis: '10000',
      otherSecondary: '2000',
    });
    expect(total).toBe(35000);
    expect(suggestedCostBand('QP11', total)?.code).toBe('10_50K');
    expect(suggestedCostBand('QP11', 0)).toBeNull();
    expect(COST_WORKSHEETS.QP11.exclusion).toContain('operational downtime');
  });
});
