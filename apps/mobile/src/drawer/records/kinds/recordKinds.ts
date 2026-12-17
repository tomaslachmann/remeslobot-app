import { invoiceRecordKind } from '../../sections/documents/record/invoiceRecordKind';
import { visitRecordKind } from '../../sections/days/record/visitRecordKind';
import { jobRecordKind } from '../../sections/jobs/record/jobRecordKind';
import { personRecordKind } from '../../sections/people/record/personRecordKind';
import { priceListRecordKind } from '../../sections/priceList/record/priceListRecordKind';
import type { RecordKindModule } from './recordKind';

/**
 * Registr druhů záznamů podle stálého jména z kontraktu. Druh, který tu není (detail ještě nemá,
 * nebo ho poslal novější server), má řádek jen s názvem a podtitulem a není tlačítko.
 *
 * TODO(#292): nabídky, dobropisy a platby jako další druhy dokladů; `documents` bez modulu, dokud server nemá druh `documents`.
 */
const modules: readonly RecordKindModule[] = [invoiceRecordKind, jobRecordKind, personRecordKind, priceListRecordKind, visitRecordKind];

const byKind: ReadonlyMap<string, RecordKindModule> = new Map(modules.map((module) => [module.kind, module]));

/** Druh záznamu `kind`; `null` u druhu, který aplikace nezná nebo který ještě nemá svůj modul. */
export const recordKind = (kind: string): RecordKindModule | null => byKind.get(kind) ?? null;
