import { readFileSync, statSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

const indexPath = new URL('../index.html', import.meta.url);
const methodologyPath = new URL('../public/methodology.html', import.meta.url);
const socialCardPath = new URL('../public/images/quickrisk-social-2026-11.jpg', import.meta.url);
const heroPath = new URL('../public/images/quickrisk-hero-2026-11.jpg', import.meta.url);
const publicAtlasPath = new URL('../public/evidence-atlas.json', import.meta.url);
const authoritativeAtlasPath = new URL('../../fairquickmodel/evidence-atlas.json', import.meta.url);

/**
 * Reads the pixel size out of a JPEG's start-of-frame segment, so the test can prove that the
 * declared Open Graph dimensions match the bytes actually served instead of trusting a
 * hand-edited meta tag. LinkedIn crops previews to 1.91:1, so a mismatch silently crops the
 * artwork.
 */
function jpegSize(path: URL): { width: number; height: number } {
  const bytes = readFileSync(path);
  let offset = 2; // skip the SOI marker
  while (offset + 9 < bytes.length) {
    if (bytes[offset] !== 0xff) {
      offset += 1;
      continue;
    }
    const marker = bytes[offset + 1];
    const isStartOfFrame = marker >= 0xc0 && marker <= 0xcf && ![0xc4, 0xc8, 0xcc].includes(marker);
    if (isStartOfFrame) {
      return { height: bytes.readUInt16BE(offset + 5), width: bytes.readUInt16BE(offset + 7) };
    }
    offset += 2 + bytes.readUInt16BE(offset + 2);
  }
  throw new Error(`No JPEG start-of-frame segment found in ${path.pathname}`);
}

describe('public documentation pages', () => {
  it('publishes a LinkedIn-sized social card whose declared dimensions match the file', () => {
    const html = readFileSync(indexPath, 'utf8');
    const ogImage = /property="og:image" content="([^"]+)"/.exec(html)?.[1];
    const twitterImage = /name="twitter:image" content="([^"]+)"/.exec(html)?.[1];

    expect(ogImage).toBe('https://quickrisk.iliadis.net/images/quickrisk-social-2026-11.jpg');
    expect(twitterImage).toBe(ogImage);
    expect(html).toContain('property="og:image:secure_url" content="' + ogImage! + '"');
    expect(html).toContain('property="og:image:width" content="1200"');
    expect(html).toContain('property="og:image:height" content="627"');
    expect(html).toContain('property="og:image:alt"');

    // The served card is exactly the 1.91:1 link-preview ratio LinkedIn renders, and stays
    // well inside LinkedIn's 5 MB limit, so the platform has no reason to crop or reject it.
    expect(jpegSize(socialCardPath)).toEqual({ width: 1200, height: 627 });
    expect(statSync(socialCardPath).size).toBeLessThan(5 * 1024 * 1024);

    // The 3:2 landing hero stays untouched for the on-page artwork.
    expect(jpegSize(heroPath)).toEqual({ width: 1920, height: 1280 });
  });

  it('describes the active posterior model on the public methodology page', () => {
    const html = readFileSync(methodologyPath, 'utf8');
    expect(html).toContain('FAIR-QK-2.0');
    expect(html).toContain('CAL-3.4');
    expect(html).toContain('Poisson count of material-loss events');
    expect(html).toContain('shared posterior draws');
    expect(html).toContain('posterior-predictive P10/P50/P90 annual totals');
    expect(html).toContain('machine-checkable evidence atlas');
    expect(html).toContain('cost-input review warnings');
    expect(html).toContain('never change the');
    expect(html).toContain('processed transiently without being persisted');
    expect(html).not.toContain('held in memory only');
  });

  it('keeps the public evidence-atlas copy byte-identical to the authoritative model copy', () => {
    expect(readFileSync(publicAtlasPath)).toEqual(readFileSync(authoritativeAtlasPath));
    const atlas = JSON.parse(readFileSync(publicAtlasPath, 'utf8')) as {
      schemaVersion: string;
      machineChecks: { metadataComplete: boolean; sourceCount: number };
    };
    expect(atlas.schemaVersion).toBe('EA-1.0');
    expect(atlas.machineChecks.metadataComplete).toBe(true);
    expect(atlas.machineChecks.sourceCount).toBe(6);
  });


  it('documents the Live multiplier test vectors consistently', () => {
    const readme = readFileSync(new URL('../../README.md', import.meta.url), 'utf8');
    const liveMethodology = readFileSync(new URL('../src/live/LiveMethodologyView.tsx', import.meta.url), 'utf8');
    for (const text of [readme, liveMethodology]) {
      expect(text).toContain('3.72');
      expect(text).toContain('0.27');
      expect(text).not.toContain('3.73x');
      expect(text).not.toContain('0.45x');
      expect(text).not.toContain('×3.73');
      expect(text).not.toContain('×0.45');
    }
  });

  it('states the questionnaire iteration count without implying per-scenario simulation', () => {
    const readme = readFileSync(new URL('../../README.md', import.meta.url), 'utf8');
    expect(readme).toContain('10,000 in the questionnaire, evaluating all five scenarios in each year');
    expect(readme).not.toContain('Iterations per scenario');
    expect(readme).not.toContain('10,000 years per scenario');
  });

  it('keeps Live and Decision Lab interface methodology wording aligned with the active versions', () => {
    const decisionView = readFileSync(new URL('../src/decision/DecisionLabView.tsx', import.meta.url), 'utf8');
    const liveHistory = readFileSync(new URL('../src/live/LiveHistoryView.tsx', import.meta.url), 'utf8');
    const timeline = readFileSync(new URL('../src/live/components/TimelinePanel.tsx', import.meta.url), 'utf8');

    expect(decisionView).toContain('?? DECISION_METHODOLOGY_VERSION');
    expect(decisionView).not.toContain("?? '2.0'");
    expect(liveHistory).toContain('legacy annual overlay');
    expect(liveHistory).not.toContain('30-day exposure</TableHeaderCell>');
    expect(timeline).toContain('legacy annual overlay');
    expect(timeline).not.toContain('30-day exposure</TableHeaderCell>');
  });

  it('does not publish retired annualised-exposure claims as current behaviour', () => {
    const index = readFileSync(indexPath, 'utf8');
    const methodology = readFileSync(methodologyPath, 'utf8');
    expect(index).toContain('eleven organisation-profile questions');
    expect(index).toContain('10,000 joint years');
    expect(index).not.toContain('nine organisation-profile questions');
    expect(index).not.toContain('10,000 years per scenario');
    for (const html of [index, methodology]) {
      expect(html).not.toContain('annualised exposure approximation');
      expect(html).not.toContain('no joint portfolio percentile');
      expect(html).not.toContain('does not draw a number of events per year');
    }
  });
});
