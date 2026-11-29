import { describe, expect, it } from 'vitest';
import {
  MONTE_CARLO_ERROR_SHARE_LIMIT,
  hasWideMonteCarloError,
  monteCarloErrorShare,
} from '@/domain/results';

describe('monteCarloErrorShare', () => {
  it('returns the standard error as a share of the mean', () => {
    expect(monteCarloErrorShare(100_000, 2_500)).toBeCloseTo(0.025, 6);
  });

  it('returns null when the server did not report a usable error', () => {
    expect(monteCarloErrorShare(100_000, undefined)).toBeNull();
    expect(monteCarloErrorShare(100_000, Number.NaN)).toBeNull();
    expect(monteCarloErrorShare(0, 10)).toBeNull();
    expect(monteCarloErrorShare(100_000, -1)).toBeNull();
  });
});

describe('hasWideMonteCarloError', () => {
  it('flags a mean whose simulation error exceeds the published share', () => {
    expect(hasWideMonteCarloError(100_000, 100_000 * (MONTE_CARLO_ERROR_SHARE_LIMIT + 0.01))).toBe(true);
  });

  it('does not flag a settled mean or a missing error', () => {
    expect(hasWideMonteCarloError(100_000, 1_000)).toBe(false);
    expect(hasWideMonteCarloError(100_000, undefined)).toBe(false);
  });
});