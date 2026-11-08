import type { LabelledItem } from '../../labelledSet.ts';

/** Varianta srovnání (#601): jen úprava položek, jádro běží pro všechny stejně. Nová varianta = nový modul a registrace. */
export type EvidenceVariant = { name: string; label: string; items: (items: LabelledItem[]) => LabelledItem[] };
