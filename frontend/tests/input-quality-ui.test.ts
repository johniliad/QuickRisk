import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

const executive = readFileSync(new URL('../src/components/results/ExecutiveSummary.tsx', import.meta.url), 'utf8');
const report = readFileSync(new URL('../src/components/results/ReportView.tsx', import.meta.url), 'utf8');
const methodology = readFileSync(new URL('../src/components/results/MethodologyView.tsx', import.meta.url), 'utf8');

describe('input-quality warning presentation', () => {
  it('displays server warnings as review prompts without presenting them as calculation changes', () => {
    expect(executive).toContain('portfolio.inputQualityWarnings');
    expect(executive).toContain('Review the cost inputs');
    expect(executive).toContain('did not change the calculation');
    expect(report).toContain('response.portfolio.inputQualityWarnings');
    expect(report).toContain('Cost-input review warnings');
    expect(report).toContain('calculation was not changed');
  });

  it('links the interactive methodology to the public evidence atlas', () => {
    expect(methodology).toContain('evidence-atlas.json');
    expect(methodology).toContain('machine-checkable evidence atlas');
  });
});
