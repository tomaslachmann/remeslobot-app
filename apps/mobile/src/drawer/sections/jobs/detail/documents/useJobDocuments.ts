import type { RecordFilters } from '../../../../records/recordSource';
import { useRecords, type RecordsState } from '../../../../records/useRecords';

/** Doklady zakázky: její nabídky a faktury, každé svým výpisem ze šuplíku (od nejnovějšího). */
export type JobDocumentsState = { readonly quotes: RecordsState; readonly invoices: RecordsState };

/**
 * Nabídky a faktury zakázky `jobId` firmy `companyId` dvěma existujícími výpisy (`quotes`, `invoices`) s filtrem
 * zakázky; server se kvůli tomu nemění. Čte je jen vlastník.
 */
export function useJobDocuments(companyId: string, jobId: string): JobDocumentsState {
  const filters = { 'filters[job_id]': jobId } satisfies RecordFilters;

  return { quotes: useRecords(companyId, 'quotes', filters), invoices: useRecords(companyId, 'invoices', filters) };
}
