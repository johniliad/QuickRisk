import { useId } from 'react';
import { useAssessmentStore } from '@/state/assessmentStore';

/**
 * Optional organisation-specific observation.
 *
 * Leaving the field blank retains the reference-class posterior. A supplied count is sent
 * with each calculation request, used as a reliability-weighted Poisson power likelihood and not persisted.
 */
export function EvidenceCard() {
  const inputId = useId();
  const evidence = useAssessmentStore((state) => state.organisationEvidence);
  const setOrganisationEvidence = useAssessmentStore((state) => state.setOrganisationEvidence);
  const value = evidence.materialLossEventCount;
  const windowYears = evidence.observationWindowYears ?? 1;

  return (
    <section
      aria-labelledby={`${inputId}-heading`}
      className="rounded-panel border border-line-subtle bg-surface-raised p-5 shadow-panel"
    >
      <p className="m-0 text-eyebrow font-semibold uppercase tracking-[0.16em] text-ink-muted">
        Optional evidence
      </p>
      <h2 id={`${inputId}-heading`} className="mt-1 font-display text-xl text-ink-strong">
        Material loss events in a declared observation window
      </h2>
      <p className="mt-2 max-w-prose text-small text-ink-muted">
        Enter the number of incidents that caused a non-zero financial loss and the period they cover.
        This updates the reference-class posterior through a reliability-weighted Poisson power
        likelihood using the declared exposure window. Leave it blank if you do not know; the published reference evidence is then
        retained without a penalty.
      </p>
      <div className="mt-4 max-w-xs">
        <label htmlFor={inputId} className="text-small font-semibold text-ink-strong">
          Event count (0–1000)
        </label>
        <input
          id={inputId}
          type="number"
          inputMode="numeric"
          min={0}
          max={1000}
          step={1}
          value={value ?? ''}
          placeholder="Unknown"
          className="mt-2 w-full rounded-control border border-line-strong bg-surface-base px-3 py-2 text-ink-strong outline-none focus-visible:ring-2 focus-visible:ring-accent-strong"
          onChange={(event) => {
            const raw = event.target.value.trim();
            if (raw === '') {
              setOrganisationEvidence({ ...evidence, materialLossEventCount: null });
              return;
            }
            const parsed = Number.parseInt(raw, 10);
            if (!Number.isFinite(parsed)) {
              return;
            }
            setOrganisationEvidence({
              ...evidence,
              materialLossEventCount: Math.min(1000, Math.max(0, parsed)),
            });
          }}
        />

        <label htmlFor={`${inputId}-window`} className="mt-4 block text-small font-semibold text-ink-strong">
          Observation window
        </label>
        <select
          id={`${inputId}-window`}
          value={String(windowYears)}
          className="mt-2 w-full rounded-control border border-line-strong bg-surface-base px-3 py-2 text-ink-strong outline-none focus-visible:ring-2 focus-visible:ring-accent-strong"
          onChange={(event) =>
            setOrganisationEvidence({
              ...evidence,
              observationWindowYears: Number.parseFloat(event.target.value),
            })
          }
        >
          <option value="0.25">3 months</option>
          <option value="0.5">6 months</option>
          <option value="1">12 months</option>
          <option value="2">24 months</option>
          <option value="3">36 months</option>
          <option value="5">60 months</option>
        </select>

        <label htmlFor={`${inputId}-basis`} className="mt-4 block text-small font-semibold text-ink-strong">
          What does the count represent?
        </label>
        <select
          id={`${inputId}-basis`}
          value={evidence.incidentCountBasis ?? 'confirmed-material-loss'}
          className="mt-2 w-full rounded-control border border-line-strong bg-surface-base px-3 py-2 text-ink-strong outline-none focus-visible:ring-2 focus-visible:ring-accent-strong"
          onChange={(event) =>
            setOrganisationEvidence({
              ...evidence,
              incidentCountBasis: event.target.value as 'confirmed-material-loss' | 'suspected-or-incomplete',
            })
          }
        >
          <option value="confirmed-material-loss">Confirmed incidents with non-zero financial loss</option>
          <option value="suspected-or-incomplete">Suspected, partially detected or incomplete count</option>
        </select>

        <label htmlFor={`${inputId}-maturity`} className="mt-4 block text-small font-semibold text-ink-strong">
          Detection and reporting maturity
        </label>
        <select
          id={`${inputId}-maturity`}
          value={evidence.detectionMaturity ?? 'unknown'}
          className="mt-2 w-full rounded-control border border-line-strong bg-surface-base px-3 py-2 text-ink-strong outline-none focus-visible:ring-2 focus-visible:ring-accent-strong"
          onChange={(event) =>
            setOrganisationEvidence({
              ...evidence,
              detectionMaturity: event.target.value as 'limited' | 'moderate' | 'mature' | 'unknown',
            })
          }
        >
          <option value="mature">Mature — incidents are consistently detected and recorded</option>
          <option value="moderate">Moderate — most material incidents would probably be recorded</option>
          <option value="limited">Limited — detection or loss recording is incomplete</option>
          <option value="unknown">Unknown</option>
        </select>
      </div>
      <p className="mt-3 text-caption text-ink-muted">
        Suspected or incomplete counts and weaker detection maturity temper the update through a disclosed
        power-likelihood reliability weight; they never become additional incidents. This observation is
        sent with each calculation, processed transiently and not persisted. It is excluded from printable reports and Board Risk Packs.
      </p>
    </section>
  );
}
