import { jobRecordKind } from '../../sections/jobs/record/jobRecordKind';
import { personRecordKind } from '../../sections/people/record/personRecordKind';
import type { RecordKindModule } from '../kinds/recordKind';

/** Druhy, v jejichž detailu je oddíl „Dokumenty“ (`Papers`). */
const homes: readonly RecordKindModule[] = [jobRecordKind, personRecordKind];

/**
 * Záznam dokumentu (#2286): vlastní detail nemá (zakladatel 24. 12.: seznam jen v detailu zakázky a člověka), řádek
 * vede na detail toho, kde dokument je (`home`), a tam jde otevřít. Řádek bez `home` (odpověď hledání uložená dřív) nevede nikam.
 */
export const paperRecordKind: RecordKindModule = {
  kind: 'papers',
  detailHref: (companyId, row) => {
    const { home } = row;
    if (home === undefined) return undefined;

    return homes.find(({ kind }) => home.startsWith(`${kind}/`))?.detailHref?.(companyId, { ...row, address: home });
  },
};
