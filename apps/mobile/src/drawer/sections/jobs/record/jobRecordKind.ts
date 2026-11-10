import type { RecordKindModule } from '../../../records/kinds/recordKind';
import { recordId } from '../../../records/recordSource';
import { jobStatusWord } from '../status/jobStatusWord';

/**
 * Záznam zakázky: řádek vede na detail zakázky (#914) a vpravo nese slovo stavu (rozhodnutí
 * zakladatele 10. 11. 2026: „Teď slovo stavu“), v přihrádce Zakázky i ve výsledku hledání. Stav,
 * který aplikace nezná, slovo nemá.
 */
export const jobRecordKind: RecordKindModule = {
  kind: 'jobs',
  detailHref: (companyId, { address }) => ({ pathname: '/(app)/companies/[company]/drawer/jobs/[job]', params: { company: companyId, job: recordId(address) } }),
  trailing: ({ status }) => {
    const word = status === null ? undefined : jobStatusWord(status);

    return word === undefined ? undefined : { kind: 'value', text: word };
  },
};
