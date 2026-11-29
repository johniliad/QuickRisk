/**
 * In-memory cost-estimation worksheet for the three concrete loss questions.
 *
 * The worksheet never chooses an answer automatically and is never sent to the server.
 * It gives the user an auditable subtotal so downtime, response work and secondary
 * consequences are less likely to be double-counted.
 */

export interface CostWorksheetField {
  readonly key: string;
  readonly label: string;
  readonly help: string;
}

export interface CostWorksheetDefinition {
  readonly questionCode: 'QP8' | 'QP10' | 'QP11';
  readonly title: string;
  readonly totalLabel: string;
  readonly fields: readonly CostWorksheetField[];
  readonly exclusion: string;
}

export const COST_WORKSHEETS: Readonly<Record<'QP8' | 'QP10' | 'QP11', CostWorksheetDefinition>> = {
  QP8: {
    questionCode: 'QP8',
    title: 'Estimate one full day of disruption',
    totalLabel: 'Estimated cost per full-disruption day',
    fields: [
      {
        key: 'lostRevenue',
        label: 'Lost or delayed revenue for one day',
        help: 'Use revenue genuinely lost or unrecoverably delayed, not total annual revenue divided by 365 if work can be caught up.',
      },
      {
        key: 'extraLabour',
        label: 'Extra operating labour for one day',
        help: 'Overtime, emergency staffing and idle-time cost that would not occur without the disruption.',
      },
      {
        key: 'serviceCost',
        label: 'Other direct service-disruption cost',
        help: 'Service credits, emergency operating cost or measurable interruption cost for that day.',
      },
    ],
    exclusion: 'Do not include response/recovery work here: that is estimated separately in the next question.',
  },
  QP10: {
    questionCode: 'QP10',
    title: 'Estimate response and recovery work',
    totalLabel: 'Estimated response and recovery cost per serious incident',
    fields: [
      {
        key: 'internalHours',
        label: 'Internal response hours',
        help: 'Expected staff hours across investigation, containment, restoration and recovery testing.',
      },
      {
        key: 'hourlyCost',
        label: 'Loaded internal cost per hour',
        help: 'Use an approximate fully loaded hourly cost. Leave as zero if you only want to count external cost.',
      },
      {
        key: 'externalResponse',
        label: 'External response and forensics',
        help: 'Incident-response retainer use, forensic investigation and emergency supplier support.',
      },
      {
        key: 'restoration',
        label: 'Restoration and recovery expense',
        help: 'Rebuild, recovery testing, emergency hardware/software and customer-support handling directly caused by the work.',
      },
    ],
    exclusion: 'Do not include downtime loss from the previous question or customer/legal consequences from the next question.',
  },
  QP11: {
    questionCode: 'QP11',
    title: 'Estimate secondary consequences',
    totalLabel: 'Estimated secondary consequence cost if those consequences occur',
    fields: [
      {
        key: 'notification',
        label: 'Notification and communication cost',
        help: 'Customer, partner or regulator communication work and call-centre support caused by the incident.',
      },
      {
        key: 'compensation',
        label: 'Compensation or contractual consequences',
        help: 'Expected customer compensation, credits or contractual consequences beyond ordinary service-downtime cost.',
      },
      {
        key: 'legalCrisis',
        label: 'Legal or crisis-management expense',
        help: 'Legal advice and crisis management you can reasonably estimate. Do not add speculative statutory fines.',
      },
      {
        key: 'otherSecondary',
        label: 'Other stakeholder consequence cost',
        help: 'Other non-operational stakeholder consequences that are not downtime or response/recovery work.',
      },
    ],
    exclusion: 'Do not include operational downtime or response/recovery work: those belong to the two previous questions.',
  },
};

export function parseWorksheetAmount(value: string): number {
  if (value.trim() === '') {
    return 0;
  }
  const parsed = Number(value);
  return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
}

export function worksheetSubtotal(values: Readonly<Record<string, string>>, fields: readonly CostWorksheetField[]): number {
  return fields.reduce((total, field) => total + parseWorksheetAmount(values[field.key] ?? ''), 0);
}

export function responseRecoverySubtotal(values: Readonly<Record<string, string>>): number {
  const hours = parseWorksheetAmount(values.internalHours ?? '');
  const hourlyCost = parseWorksheetAmount(values.hourlyCost ?? '');
  return hours * hourlyCost + parseWorksheetAmount(values.externalResponse ?? '') + parseWorksheetAmount(values.restoration ?? '');
}

export function costWorksheetTotal(questionCode: 'QP8' | 'QP10' | 'QP11', values: Readonly<Record<string, string>>): number {
  const definition = COST_WORKSHEETS[questionCode];
  if (questionCode === 'QP10') {
    return responseRecoverySubtotal(values);
  }
  return worksheetSubtotal(values, definition.fields);
}

export function suggestedCostBand(questionCode: 'QP8' | 'QP10' | 'QP11', total: number): { code: string; label: string } | null {
  if (!Number.isFinite(total) || total <= 0) {
    return null;
  }
  if (questionCode === 'QP8') {
    if (total < 25_000) return { code: 'LT25K', label: 'Less than €25k' };
    if (total < 100_000) return { code: '25_100K', label: '€25–100k' };
    if (total < 500_000) return { code: '100_500K', label: '€100–500k' };
    if (total < 2_000_000) return { code: '500K_2M', label: '€500k–€2m' };
    if (total < 10_000_000) return { code: '2_10M', label: '€2–10m' };
    return { code: 'GT10M', label: 'More than €10m' };
  }
  if (total < 10_000) return { code: 'LT10K', label: 'Less than €10k' };
  if (total < 50_000) return { code: '10_50K', label: '€10–50k' };
  if (total < 250_000) return { code: '50_250K', label: '€50–250k' };
  if (total < 1_000_000) return { code: '250K_1M', label: '€250k–€1m' };
  if (total < 5_000_000) return { code: '1_5M', label: '€1–5m' };
  return { code: 'GT5M', label: 'More than €5m' };
}

export function formatWorksheetAmount(amount: number): string {
  return new Intl.NumberFormat('en-IE', {
    style: 'currency',
    currency: 'EUR',
    maximumFractionDigits: 0,
  }).format(amount);
}
