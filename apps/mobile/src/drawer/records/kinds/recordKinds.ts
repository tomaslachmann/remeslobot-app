import { invoiceRecordKind } from '../../sections/documents/record/invoiceRecordKind';
import { quoteRecordKind } from '../../sections/documents/record/quoteRecordKind';
import { visitRecordKind } from '../../sections/days/record/visitRecordKind';
import { jobRecordKind } from '../../sections/jobs/record/jobRecordKind';
import { personRecordKind } from '../../sections/people/record/personRecordKind';
import { priceListRecordKind } from '../../sections/priceList/record/priceListRecordKind';
import { paperRecordKind } from '../papers/paperRecordKind';
import type { RecordKindModule } from './recordKind';

/**
 * Registr druhů záznamů podle stálého jména z kontraktu. Druh, který tu není (detail ještě nemá,
 * nebo ho poslal novější server), má řádek jen s názvem a podtitulem a není tlačítko.
 *
 * Druh `documents` (pohled „Vše“) modul nemá: jeho řádky nesou adresu faktury nebo nabídky a kreslí je modul toho druhu.
 * TODO(#292): dobropisy a platby jako další druhy dokladů.
 */
const modules: readonly RecordKindModule[] = [invoiceRecordKind, jobRecordKind, paperRecordKind, personRecordKind, priceListRecordKind, quoteRecordKind, visitRecordKind];

const byKind: ReadonlyMap<string, RecordKindModule> = new Map(modules.map((module) => [module.kind, module]));

/** Druh záznamu `kind`; `null` u druhu, který aplikace nezná nebo který ještě nemá svůj modul. */
export const recordKind = (kind: string): RecordKindModule | null => byKind.get(kind) ?? null;
