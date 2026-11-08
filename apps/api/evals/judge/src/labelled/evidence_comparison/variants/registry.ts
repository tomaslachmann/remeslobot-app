import type { EvidenceVariant } from './EvidenceVariant.ts';
import { withEvidence } from './with_evidence/withEvidence.ts';
import { withoutEvidence } from './without_evidence/withoutEvidence.ts';

/** První je základ srovnání. Běh s důkazy je poslední: `promptfoo export eval latest` pak ukáže jeho prompty. */
export const EVIDENCE_VARIANTS: readonly EvidenceVariant[] = [withoutEvidence, withEvidence];
