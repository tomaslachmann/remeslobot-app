import type { RecordRow } from '../../../../records/recordSource';
import type { WorkBalance } from './WorkBalanceTile';

/** Zbývá na práci z `work_balance`, jak ho dává server (haléře CZK); `extra` přepíše, co příběh nebo test mění. */
export const balanceOf = (extra: Partial<WorkBalance> = {}): WorkBalance => ({
  basis: 'with_vat',
  currency: 'CZK',
  invoiced_hellers: 8_500_000,
  costs_hellers: 2_345_000,
  remaining_hellers: 6_155_000,
  nothing_invoiced: false,
  complete: true,
  gaps: [],
  other_currencies: [],
  ...extra,
});

/** Řádek nákladu z výpisu `costs`: název, věta ze serveru a stav (`complete`, `missing_receipt`, `needs_clarification`). */
export const costRow = (id: number, title: string, hellers: number | null, status: string, unclear: string[] = [], counted: number | null | undefined = hellers): RecordRow => ({
  address: `costs/${id}`,
  kind: 'costs',
  title,
  subtitle: null,
  date: '2026-11-05T00:00:00+01:00',
  status,
  initial: null,
  origin: null,
  job: null,
  cost: { cost_id: `cost-${id}`, total_hellers: hellers, work_balance_hellers: counted, currency: hellers === null ? null : 'CZK', receipt: status === 'complete', receipt_file_id: status === 'complete' ? `file-${id}` : null, unclear, job: 'jobs/1' },
});
