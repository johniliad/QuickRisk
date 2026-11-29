import { ArrowLeft, Search } from 'lucide-react';
import { LossDistributionChart } from '@/components/charts/LossDistributionChart';
import { RiskDriverList } from '@/components/results/RiskDriverList';
import { ThresholdTable } from '@/components/results/ThresholdTable';
import { Alert } from '@/components/ui/alert';
import { ConfidenceBadge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  DefinitionItem,
  DefinitionList,
  Separator,
} from '@/components/ui/card';
import type { ScenarioResult } from '@/domain/results';
import { thresholdExceedanceCount, thresholdProbability } from '@/domain/results';
import { formatCount, formatMoney, formatPercent } from '@/lib/format';
import { useViewModeStore } from '@/state/viewModeStore';
import { publicModel } from '@/model';

/**
 * Human-readable name for a modelled input key.
 */
function inputLabel(code: string): string {
  switch (code) {
    case 'threatEventFrequency':
      return 'How often an attempt occurs';
    case 'impactMultiplier':
      return 'How big the impact';
    case 'susceptibility':
      return 'How ready your defences are';
    case 'lossMagnitudeAnchor':
      return 'Typical disruption cost';
    case 'secondaryLossProbability':
      return 'Chance of a knock-on loss';
    default:
      return code.replace(/([A-Z])/g, ' $1').replace(/^./, (character) => character.toUpperCase()).trim();
  }
}

/**
 * Scenario detail panel.
 *
 * Structure: what we assessed, what you told us, what the model estimated, how to
 * interpret it, what to investigate next, and what the result does not mean.
 */
export function ScenarioDetailPanel({
  scenario,
  thresholds,
  symbol,
  onBack,
}: {
  scenario: ScenarioResult;
  thresholds: readonly number[];
  symbol: string;
  onBack: () => void;
}) {
  const modelScenario = publicModel.scenarios.find((entry) => entry.code === scenario.code);
  const millionThreshold =
    thresholds.find((value) => value === 1_000_000) ?? thresholds[thresholds.length - 1] ?? 1_000_000;
  const isAnalyst = useViewModeStore((state) => state.mode) === 'analyst';

  // Unknown answers are disclosed explicitly. The active posterior engine retains the reference
  // posterior; the legacy fallback uses an equal-weight mixture.
  const mixtureInputs = Object.entries(scenario.inputs).filter(([, input]) => input.kind === 'mixture');
  const usesPosterior = Object.values(scenario.inputs).some((input) => input.kind === 'posterior');
  const posteriorUnknown = scenario.answers.some((answer) => answer.unknown) && usesPosterior;
  const lossAnchorLabel = (() => {
    switch (scenario.lossAnchorSource) {
      case 'reported-daily-disruption-cost':
        return 'your reported daily disruption cost';
      case 'derived-from-profile':
        return 'derived from your organisation profile (daily disruption cost was Unknown)';
      case 'reference-class-severity':
        // Records saved before CAL-2.1 used the reference-class severity as the loss scale.
        return 'reference-class positive severity (record saved before CAL-2.1; daily disruption cost was Unknown)';
      default:
        // 'elicitation-adjusted-reference-severity': records saved before CAL-2.1, which applied the
        // reported daily cost as a weak elasticity to the reference-class severity.
        return 'reference-class positive severity adjusted by your reported daily disruption cost (record saved before CAL-2.1)';
    }
  })();

  return (
    <section className="grid gap-5" aria-labelledby={`detail-${scenario.code}`}>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <p className="m-0 text-micro font-bold uppercase tracking-[0.13em] text-accent-strong">
            Scenario {scenario.order} of {publicModel.scenarios.length}
          </p>
          <h2 id={`detail-${scenario.code}`} className="m-0 text-title font-bold text-heading">
            {scenario.name}
          </h2>
        </div>
        <Button variant="secondary" size="sm" onClick={onBack}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          Back to the dashboard
        </Button>
      </div>

      <Card>
        <CardHeader>
          <CardTitle>What we assessed</CardTitle>
        </CardHeader>
        <CardContent className="grid gap-2">
          <p className="m-0">{scenario.statement}</p>
          {modelScenario === undefined ? null : (
            <p className="m-0 text-small text-muted">{modelScenario.interpretationNote}</p>
          )}
        </CardContent>
      </Card>

      <div className="grid gap-5 lg:grid-cols-2">
        <Card>
          <CardHeader>
            <CardTitle>What you told us</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-3">
            <DefinitionList>
              {scenario.answers.map((answer) => (
                <DefinitionItem key={answer.questionCode} term={answer.questionCode}>
                  {answer.label}
                  {answer.unknown
                    ? posteriorUnknown
                      ? ' (Unknown — reference rate retained, dispersion widened)'
                      : ' (Unknown — modelled as a mixture of the available answers)'
                    : ''}
                </DefinitionItem>
              ))}
            </DefinitionList>
            <Separator />
            <div className="grid gap-2">
              <p className="m-0 text-micro font-bold uppercase tracking-[0.08em] text-muted">
                Organisation-profile factors applied
              </p>
              {scenario.appliedModifiers.length === 0 ? (
                <p className="m-0 text-small text-muted">
                  {usesPosterior
                    ? 'Profile answers are incorporated into the shared posterior parameters; legacy per-factor multipliers are not listed for this result.'
                    : 'No organisation-profile modifier applied to this scenario.'}
                </p>
              ) : (
                <ul className="m-0 grid gap-1 pl-5 text-small text-muted">
                  {scenario.appliedModifiers.map((modifier) => (
                    <li key={`${modifier.modifier}-${modifier.questionCode}`}>
                      {modifier.modifier}: {modifier.answerCode.replaceAll('_', ' ').toLowerCase()} → ×
                      {modifier.multiplier.toFixed(2)}
                      {modifier.widen > 1 ? `, widened ×${modifier.widen.toFixed(2)}` : ''}
                    </li>
                  ))}
                </ul>
              )}
              <p className="m-0 text-micro text-muted">
                Loss anchor: {lossAnchorLabel}.
              </p>
              {posteriorUnknown ? (
                <div className="grid gap-1">
                  <p className="m-0 text-micro font-bold uppercase tracking-[0.08em] text-muted">
                    Unknown answers keep the reference rate and widen the range
                  </p>
                  <p className="m-0 text-small text-muted">
                    No synthetic mixture or extreme value was inserted. An Unknown likelihood retains the reference
                    centre and widens its dispersion, so the range reflects the missing answer without deliberately
                    shifting the expected rate, and the input-confidence rating is lower.
                  </p>
                </div>
              ) : null}
              {scenario.severitySummaryTruncated === true ? (
                <div className="grid gap-1">
                  <p className="m-0 text-micro font-bold uppercase tracking-[0.08em] text-muted">
                    Severity summary truncated
                  </p>
                  <p className="m-0 text-small text-muted">
                    This run produced more per-event severities than the response stores, so the reported severity
                    summary covers a bounded sample. The annual-loss distribution itself uses every simulated event.
                  </p>
                </div>
              ) : null}
              {mixtureInputs.length === 0 ? null : (
                <div className="grid gap-2">
                  <p className="m-0 text-micro font-bold uppercase tracking-[0.08em] text-muted">
                    Legacy fallback: Unknown answers modelled as a mixture
                  </p>
                  {mixtureInputs.map(([code, input]) => (
                    <div key={code} className="grid gap-1">
                      <p className="m-0 text-small text-muted">
                        {inputLabel(code)}: modelled as an equal-weight mixture of the available answers, so the range
                        widens without assuming an adverse extreme. Because the answer bands are multiplicative, this
                        raises the modelled mean above the middle answer while leaving the typical (median) value close
                        to it. Modelled range {input.min.toFixed(2)} to {input.max.toFixed(2)}.
                      </p>
                      <ul className="m-0 grid gap-1 pl-5 text-micro text-muted">
                        {input.components.map((component) => (
                          <li key={component.optionCode}>
                            {component.optionCode.replaceAll('_', ' ').toLowerCase()} —{' '}
                            {(component.weight * 100).toFixed(0)}% weight
                          </li>
                        ))}
                      </ul>
                    </div>
                  ))}
                </div>
              )}
            </div>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>What the model estimated</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-3">
            <DefinitionList>
              <DefinitionItem term="Indicative annual exposure">
                <span className="font-semibold text-accent-strong">
                  {formatMoney(scenario.statistics.expectedAnnualLoss, symbol)}
                </span>
              </DefinitionItem>
              <DefinitionItem term="P10 (low end)">{formatMoney(scenario.statistics.p10, symbol)}</DefinitionItem>
              <DefinitionItem term="P50 (median)">{formatMoney(scenario.statistics.p50, symbol)}</DefinitionItem>
              <DefinitionItem term="P90 (high end)">{formatMoney(scenario.statistics.p90, symbol)}</DefinitionItem>
              <DefinitionItem term={`P(> ${formatMoney(millionThreshold, symbol)})`}>
                {thresholdExceedanceCount(scenario, millionThreshold) === 0 ? (
                  <span className="text-muted">
                    0 of {formatCount(scenario.statistics.iterations)} simulated years
                  </span>
                ) : (
                  <>
                    {formatPercent(thresholdProbability(scenario, millionThreshold))}{' '}
                    <span className="text-muted">
                      ({formatCount(thresholdExceedanceCount(scenario, millionThreshold))} of{' '}
                      {formatCount(scenario.statistics.iterations)} simulated years)
                    </span>
                  </>
                )}
              </DefinitionItem>
              <DefinitionItem term="Input confidence">
                <ConfidenceBadge level={scenario.confidence.level} score={scenario.confidence.score} />
              </DefinitionItem>
            </DefinitionList>
            <div className="grid gap-1">
              <p className="m-0 text-micro font-bold uppercase tracking-[0.08em] text-muted">Input-confidence notes</p>
              <ul className="m-0 grid gap-1 pl-5 text-small text-muted">
                {scenario.confidence.reasons.map((reason) => (
                  <li key={reason.slice(0, 40)}>{reason}</li>
                ))}
              </ul>
            </div>
          </CardContent>
        </Card>
      </div>

      <Card>
        <CardHeader>
          <CardTitle>How to interpret it</CardTitle>
        </CardHeader>
        <CardContent className="grid gap-2">
          <p className="m-0">{scenario.interpretation.summary}</p>
          <p className="m-0">{scenario.interpretation.rangeStatement}</p>
          {scenario.interpretation.thresholdStatement === '' ? null : (
            <p className="m-0">{scenario.interpretation.thresholdStatement}</p>
          )}
          <p className="m-0">{scenario.interpretation.annualisationStatement}</p>
          {scenario.interpretation.unknownStatement === '' ? null : (
            <p className="m-0 text-small text-muted">{scenario.interpretation.unknownStatement}</p>
          )}
          <p className="m-0 text-small text-muted">
            The range is simulated from assumptions, not a forecast. A wide range reflects both modelled event
            variability and uncertainty in the inputs, evidence and assumptions; it is not by itself evidence that
            an answer was poor.
          </p>
        </CardContent>
      </Card>


      {isAnalyst && scenario.calculationTrace !== undefined ? (
        <Card>
          <CardHeader>
            <CardTitle>Numeric calculation trace</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-3">
            <div className="overflow-x-auto">
              <table className="w-full border-collapse text-small">
                <thead>
                  <tr className="border-b border-border text-left text-micro uppercase tracking-[0.08em] text-muted">
                    <th className="py-2 pr-3 font-semibold">Step</th>
                    <th className="py-2 pr-3 font-semibold">Value</th>
                    <th className="py-2 pr-3 font-semibold">Formula</th>
                    <th className="py-2 font-semibold">Provenance</th>
                  </tr>
                </thead>
                <tbody>
                  {scenario.calculationTrace.map((step) => (
                    <tr key={step.step} className="border-b border-border/60 align-top">
                      <td className="py-2 pr-3 font-semibold text-heading">{step.step.replaceAll('-', ' ')}</td>
                      <td className="py-2 pr-3">
                        {step.unit.startsWith('currency')
                          ? formatMoney(step.value, symbol)
                          : step.unit === 'probability'
                            ? formatPercent(step.value)
                            : `${step.value.toFixed(3)} ${step.unit}`}
                      </td>
                      <td className="py-2 pr-3 text-muted">{step.formula}</td>
                      <td className="py-2 text-muted">{step.provenance}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <p className="m-0 text-micro text-muted">
              Frequency and magnitude rows are particle-averaged model quantities; the expected-annual-loss row is the
              deterministic weighted-particle integration. Monte Carlo percentiles remain simulation-based.
            </p>
          </CardContent>
        </Card>
      ) : null}

      {isAnalyst ? (
        <Card>
          <CardHeader>
            <CardTitle>Modelled components</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-3">
            <RiskDriverList scenario={scenario} symbol={symbol} />
            <p className="m-0 text-micro text-muted">
              These are the components of the modelled indicative annual exposure, not a sensitivity analysis. The
              sensitivity of the indicative annual exposure to each input is reported on the dashboard.
            </p>
          </CardContent>
        </Card>
      ) : null}

      <Card>
        <CardHeader>
          <CardTitle>
            <span className="inline-flex items-center gap-2">
              <Search aria-hidden="true" className="size-4 text-accent-strong" />
              What to investigate next
            </span>
          </CardTitle>
        </CardHeader>
        <CardContent className="grid gap-2">
          <ul className="m-0 grid gap-1 pl-5">
            {scenario.investigationPrompts.map((prompt) => (
              <li key={prompt.slice(0, 40)}>{prompt}</li>
            ))}
          </ul>
          <p className="m-0 text-micro text-muted">{scenario.interpretation.investigationPromptNote}</p>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Simulated distribution</CardTitle>
        </CardHeader>
        <CardContent>
          <LossDistributionChart scenario={scenario} symbol={symbol} />
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Threshold exceedance probabilities</CardTitle>
        </CardHeader>
        <CardContent>
          <ThresholdTable scenarios={[scenario]} thresholds={thresholds} symbol={symbol} />
        </CardContent>
      </Card>

      <Alert tone="danger" title="What this result does not mean">
        <p className="m-0">{scenario.interpretation.doesNotMean}</p>
        <ul className="m-0 mt-2 grid gap-1 pl-5">
          {publicModel.content.limitations.items.slice(0, 4).map((item) => (
            <li key={item.slice(0, 40)}>{item}</li>
          ))}
        </ul>
      </Alert>
    </section>
  );
}
