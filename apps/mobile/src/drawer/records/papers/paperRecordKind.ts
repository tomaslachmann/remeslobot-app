import { jobRecordKind } from '../../sections/jobs/record/jobRecordKind';
import { personRecordKind } from '../../sections/people/record/personRecordKind';
import type { RecordKindModule } from '../kinds/recordKind';
import type { RecordRow } from '../recordSource';

/** Druhy, v jejichž detailu je oddíl „Dokumenty“ (`Papers`). */
const homes: readonly RecordKindModule[] = [jobRecordKind, personRecordKind];

const homeOf = ({ home }: RecordRow) => (home === undefined ? undefined : homes.find(({ kind }) => home.startsWith(`${kind}/`)));

/**
 * Záznam dokumentu (#2286): vlastní detail nemá (zakladatel 24. 12.: seznam jen v detailu zakázky a člověka), řádek
 * vede na detail toho, kde dokument je (`home`), a tam jde otevřít. Řádek bez `home` (odpověď hledání uložená dřív) nevede nikam.
 */
export const paperRecordKind: RecordKindModule = {
  kind: 'papers',
  opens: (row) => homeOf(row) !== undefined,
  detailHref: (companyId, row) => (row.home === undefined ? undefined : homeOf(row)?.detailHref?.(companyId, { ...row, address: row.home })),
};
