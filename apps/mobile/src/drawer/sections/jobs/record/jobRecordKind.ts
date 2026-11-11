import type { RecordKindModule } from '../../../records/kinds/recordKind';
import { recordId } from '../../../records/recordSource';
import { JobCard } from '../row/JobCard';

/**
 * Záznam zakázky: vede na detail zakázky (#914) a je kartou podle návrhu 11c (`JobCard`, #950),
 * v přihrádce Zakázky i ve výsledku hledání (#986).
 */
export const jobRecordKind: RecordKindModule = {
  kind: 'jobs',
  detailHref: (companyId, { address }) => ({ pathname: '/(app)/companies/[company]/drawer/jobs/[job]', params: { company: companyId, job: recordId(address) } }),
  card: JobCard,
};
