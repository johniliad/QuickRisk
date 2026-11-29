import { LoaderCircle } from 'lucide-react';
import { useEffect, useState } from 'react';
import { PrivacyNotice } from '@/components/layout/DisclaimerBlock';
import { PageShell, SectionHeading } from '@/components/layout/SectionHeading';
import { Card, CardContent } from '@/components/ui/card';
import { publicModel } from '@/model';
import { useAssessmentStore } from '@/state/assessmentStore';

const SIMULATION_BARS = [42, 68, 35, 82, 55, 74, 48, 91, 39, 64, 78, 52, 87, 45, 70, 58, 96, 37, 62, 80, 49, 73, 43, 85];
const TYPICAL_SERVER_TIME_MS = 20_000;
const PROGRESS_TICK_MS = 100;
const RING_RADIUS = 44;
const RING_CIRCUMFERENCE = 2 * Math.PI * RING_RADIUS;

/**
 * Elapsed-time estimate used only for the waiting graphic.
 *
 * The server calculation is one stateless request. Deployments that cannot stream NDJSON progress
 * still use this elapsed-time fallback until the response arrives.
 * The estimate rises linearly to 90% over the first four fifths of the measured typical runtime and
 * then approaches 97%; it never claims completion before the response arrives.
 */
export function estimatedCalculationProgress(elapsedMs: number): number {
  const linearPhaseMs = TYPICAL_SERVER_TIME_MS * 0.8;
  if (elapsedMs <= 0) {
    return 0;
  }
  if (elapsedMs <= linearPhaseMs) {
    return Math.min(90, (elapsedMs / linearPhaseMs) * 90);
  }

  const remainingMs = TYPICAL_SERVER_TIME_MS - linearPhaseMs;
  return Math.min(97, 90 + ((elapsedMs - linearPhaseMs) / remainingMs) * 7);
}

/**
 * Calculation-in-progress view.
 *
 * The simulation runs server-side. The browser sends the complete assessment with the calculation request and
 * waits for the transient JSON response; no assessment content is stored at either end.
 */
export function CalculatingView() {
  const iterations = publicModel.version.defaultIterations;
  const scenarioCount = publicModel.scenarios.length;
  const serverProgress = useAssessmentStore((state) => state.calculationProgress);
  const exactProgress = useAssessmentStore((state) => state.calculationProgressExact);
  const calculationStage = useAssessmentStore((state) => state.calculationStage);
  const [elapsedProgress, setElapsedProgress] = useState(0);

  useEffect(() => {
    const startedAt = performance.now();
    const update = () => setElapsedProgress(estimatedCalculationProgress(performance.now() - startedAt));
    update();
    const timer = window.setInterval(update, PROGRESS_TICK_MS);

    return () => window.clearInterval(timer);
  }, []);

  const progress = exactProgress ? Math.max(serverProgress, 0) : elapsedProgress;
  const progressBasis = exactProgress ? 'Measured server progress' : 'Elapsed-time estimate';
  const progressDescription = exactProgress
    ? 'Measured server-side calculation progress. The server streams deterministic weighted work units as validation, posterior preparation, Monte Carlo simulation, exact integration and sensitivity analysis complete.'
    : 'Elapsed-time estimate shown only until streamed server progress arrives; the response replaces this screen when calculation finishes.';
  const shownProgress = Math.floor(progress);
  const ringOffset = RING_CIRCUMFERENCE * (1 - progress / 100);

  return (
    <PageShell>
      <SectionHeading
        as="h1"
        eyebrow="Simulation"
        title="Calculating indicative exposure"
        lede={
          <p className="m-0">
            {iterations.toLocaleString('en-GB')} joint simulated years are being generated on the server,
            evaluating all {scenarioCount} scenarios in each year. Exact posterior integration can make this take up to about half a minute.
          </p>
        }
      />

      <div className="mt-8 grid gap-6">
        <Card>
          <CardContent className="grid gap-5">
            <div className="flex items-center gap-4">
              <LoaderCircle aria-hidden="true" className="size-6 animate-spin text-accent-strong motion-reduce:animate-none" />
              <div>
                <p className="m-0 font-semibold text-heading" role="status" aria-live="polite">
                  Running the Monte Carlo simulation…
                </p>
                <p className="m-0 text-small text-muted">
                  Please wait while simulated loss years are generated and integrated. The calculation is
                  stateless: if it fails you can retry without losing your answers.
                </p>
              </div>
            </div>
            <div className="grid gap-4 sm:grid-cols-[8rem_1fr] sm:items-center">
              <div className="relative mx-auto size-32">
                <svg
                  aria-hidden="true"
                  className="size-32 -rotate-90"
                  viewBox="0 0 104 104"
                >
                  <circle
                    cx="52"
                    cy="52"
                    r={RING_RADIUS}
                    fill="none"
                    stroke="var(--color-line-subtle)"
                    strokeWidth="8"
                  />
                  <circle
                    cx="52"
                    cy="52"
                    r={RING_RADIUS}
                    fill="none"
                    stroke="var(--color-accent-strong)"
                    strokeLinecap="round"
                    strokeWidth="8"
                    strokeDasharray={RING_CIRCUMFERENCE}
                    strokeDashoffset={ringOffset}
                    style={{ transition: 'stroke-dashoffset 120ms linear' }}
                  />
                </svg>
                <div className="absolute inset-0 grid place-items-center">
                  <output
                    aria-label={`${progressBasis}: ${shownProgress}%`}
                    className="text-xl font-semibold tabular-nums text-heading"
                  >
                    {shownProgress}%
                  </output>
                </div>
              </div>
              <div className="grid gap-2">
                <div className="flex items-center justify-between gap-3">
                  <p className="m-0 text-small font-semibold text-heading">{progressBasis}</p>
                  <p className="m-0 text-small tabular-nums text-muted">{shownProgress}%</p>
                </div>
                <div
                  aria-valuemax={100}
                  aria-valuemin={0}
                  aria-valuenow={shownProgress}
                  aria-valuetext={`${progressBasis}: ${shownProgress}%`}
                  className="h-3 overflow-hidden rounded-full border border-line-subtle bg-paper"
                  role="progressbar"
                >
                  <div
                    className="h-full rounded-full bg-accent-strong transition-[width] duration-100 ease-linear"
                    style={{ width: `${progress}%` }}
                  />
                </div>
                <p className="m-0 text-caption text-muted">
                  {progressDescription}
                  {exactProgress && calculationStage !== null ? ` Current stage: ${calculationStage.replaceAll('-', ' ')}.` : ''}
                </p>
              </div>
            </div>
            <div
              aria-hidden="true"
              className="flex h-14 items-end gap-1.5 overflow-hidden rounded-control border border-line-subtle bg-accent-soft/55 px-4 py-2"
            >
              {SIMULATION_BARS.map((height, index) => (
                <span
                  key={index}
                  className="qk-mc-bar"
                  style={{
                    height: `${height}%`,
                    animationDelay: `${(index % 12) * 0.09}s`,
                  }}
                />
              ))}
            </div>
            <p className="m-0 text-caption text-muted">
              The animated bars are decorative. The percentage uses exact streamed server progress when the
              connection delivers progress events; before the first event it remains a clearly labelled elapsed-time estimate.
            </p>
          </CardContent>
        </Card>

        <PrivacyNotice />
      </div>
    </PageShell>
  );
}
