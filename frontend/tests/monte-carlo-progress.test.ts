import { describe, expect, it } from 'vitest';
import { estimatedCalculationProgress } from '@/components/assessment/CalculatingView';

/**
 * When the streamed server percentage is unavailable, the waiting percentage is an elapsed-time
 * estimate rather than measured server progress. These boundaries keep that fallback honest: it starts at zero, rises
 * steadily through the expected runtime, and never displays completion before the response arrives.
 */
describe('Monte Carlo waiting progress estimate', () => {
  it('starts at zero and rises monotonically through the typical runtime', () => {
    const samples = [0, 4_000, 8_000, 12_000, 16_000].map(estimatedCalculationProgress);

    expect(samples[0]).toBe(0);
    for (let index = 1; index < samples.length; index += 1) {
      expect(samples[index]).toBeGreaterThan(samples[index - 1] as number);
    }
  });

  it('reaches ninety percent by the end of the linear phase', () => {
    expect(estimatedCalculationProgress(16_000)).toBe(90);
  });

  it('never claims completion before the server response replaces the screen', () => {
    expect(estimatedCalculationProgress(19_999)).toBeLessThan(100);
    expect(estimatedCalculationProgress(20_000)).toBeLessThanOrEqual(97);
    expect(estimatedCalculationProgress(120_000)).toBeLessThanOrEqual(97);
  });

  it('handles negative or sub-tick elapsed times without a negative display', () => {
    expect(estimatedCalculationProgress(-1)).toBe(0);
    expect(estimatedCalculationProgress(1)).toBeGreaterThanOrEqual(0);
  });
});
