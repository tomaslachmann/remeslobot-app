import type { RecordRow } from '../recordSource';
import type { RecordsState } from '../useRecords';

/** Paměť a její výpis pro příběhy a testy detailu člověka a zakázky, bez serveru. */
type Memory = NonNullable<RecordRow['memory']>;

const noop = () => undefined;

/** Řádek paměti z výpisu `memories`; kdo to Báře řekl a dokdy to platí, jen když je to dané. */
export const memoryRow = (id: number, title: string, origin: RecordRow['origin'], date: string, memory: Partial<Memory> = {}): RecordRow => ({
  address: `memories/${id}`,
  kind: 'memories',
  title,
  subtitle: null,
  date,
  status: null,
  initial: null,
  origin,
  job: null,
  memory: { author: null, valid_until: null, ...memory },
});

/** Načtený výpis paměti s řádky `rows`; `null` = ještě nepřišel. */
export const memoryRecords = (rows: readonly RecordRow[] | null, extra: Partial<RecordsState> = {}): RecordsState => ({
  rows,
  count: rows?.length ?? null,
  loading: false,
  failure: null,
  retry: noop,
  hasMore: false,
  moreFailed: false,
  loadMore: noop,
  ...extra,
});
