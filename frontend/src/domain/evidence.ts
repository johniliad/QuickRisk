import { z } from 'zod';

/** The only optional organisation-specific observation in QuickRisk 2.0. */
export const organisationEvidenceSchema = z
  .object({
    materialLossEventCount: z.number().int().min(0).max(1000).nullable().optional(),
    observationWindowYears: z.number().min(0.25).max(5).optional(),
    incidentCountBasis: z.enum(['confirmed-material-loss', 'suspected-or-incomplete']).optional(),
    detectionMaturity: z.enum(['limited', 'moderate', 'mature', 'unknown']).optional(),
  })
  .strict();

export type OrganisationEvidence = z.infer<typeof organisationEvidenceSchema>;

export const EMPTY_ORGANISATION_EVIDENCE: OrganisationEvidence = {
  materialLossEventCount: null,
  observationWindowYears: 1,
  incidentCountBasis: 'confirmed-material-loss',
  detectionMaturity: 'unknown',
};
