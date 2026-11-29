import { useMemo, useState } from 'react';
import { ClipboardList } from 'lucide-react';
import { Card, CardContent } from '@/components/ui/card';
import {
  COST_WORKSHEETS,
  costWorksheetTotal,
  formatWorksheetAmount,
  suggestedCostBand,
} from '@/domain/costWorksheet';

/**
 * Optional in-memory arithmetic worksheet shown beside QP8/QP10/QP11.
 *
 * It is deliberately not connected to the answer radio control: the user remains
 * responsible for choosing the uncertainty band. Values live only in component state,
 * are never submitted separately and disappear with the rest of the in-memory assessment.
 */
export function CostWorksheet({ questionCode }: { questionCode: 'QP8' | 'QP10' | 'QP11' }) {
  const definition = COST_WORKSHEETS[questionCode];
  const [values, setValues] = useState<Readonly<Record<string, string>>>({});

  const total = useMemo(() => costWorksheetTotal(questionCode, values), [questionCode, values]);
  const band = suggestedCostBand(questionCode, total);

  const setValue = (key: string, value: string): void => {
    setValues((current) => ({ ...current, [key]: value }));
  };

  return (
    <details className="group">
      <summary className="flex cursor-pointer list-none items-center gap-2 text-small font-semibold text-accent-strong underline decoration-dotted underline-offset-4">
        <ClipboardList aria-hidden="true" className="size-4" />
        Optional estimation worksheet
      </summary>
      <Card className="mt-3 border-line-subtle bg-surface-raised">
        <CardContent className="grid gap-4">
          <div className="grid gap-1">
            <h3 className="m-0 text-small font-semibold text-ink-strong">{definition.title}</h3>
            <p className="m-0 text-small text-muted">
              This arithmetic stays in this tab and does not choose or submit an answer. Use it only to sense-check
              the band you select. Leave a field blank when it does not apply.
            </p>
          </div>

          <div className="grid gap-3">
            {definition.fields.map((field) => {
              const inputId = `${questionCode}-${field.key}`;
              const isRate = questionCode === 'QP10' && (field.key === 'internalHours' || field.key === 'hourlyCost');
              return (
                <label key={field.key} htmlFor={inputId} className="grid gap-1 text-small">
                  <span className="font-semibold text-ink-strong">{field.label}</span>
                  <span className="text-muted">{field.help}</span>
                  <span className="flex items-center gap-2">
                    <input
                      id={inputId}
                      type="number"
                      min="0"
                      step="any"
                      inputMode="decimal"
                      value={values[field.key] ?? ''}
                      onChange={(event) => setValue(field.key, event.target.value)}
                      className="w-40 rounded-control border border-line-strong bg-surface-base px-3 py-2 text-body text-ink-strong"
                    />
                    <span className="text-micro text-muted">
                      {field.key === 'internalHours' ? 'hours' : isRate || field.key !== 'internalHours' ? 'EUR' : ''}
                    </span>
                  </span>
                </label>
              );
            })}
          </div>

          <div className="rounded-control border border-line-subtle bg-surface-base p-3">
            <p className="m-0 text-small font-semibold text-ink-strong">
              {definition.totalLabel}: {formatWorksheetAmount(total)}
            </p>
            <p className="m-0 mt-1 text-small text-muted">
              {band === null
                ? 'Enter at least one cost to compare the subtotal with the answer bands.'
                : `Closest band: ${band.label}. Choose a wider band if this estimate is uncertain.`}
            </p>
          </div>

          <p className="m-0 text-small font-medium text-warning">{definition.exclusion}</p>
        </CardContent>
      </Card>
    </details>
  );
}
