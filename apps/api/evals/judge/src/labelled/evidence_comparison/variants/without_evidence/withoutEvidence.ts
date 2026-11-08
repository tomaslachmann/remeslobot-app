import type { EvidenceVariant } from '../EvidenceVariant.ts';

export const withoutEvidence: EvidenceVariant = {
  name: 'without_evidence',
  label: 'bez důkazů',
  items: (items) => items.map(({ evidence: _evidence, ...item }) => item),
};
