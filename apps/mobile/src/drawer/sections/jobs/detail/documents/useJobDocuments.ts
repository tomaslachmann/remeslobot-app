import type { RecordFilters } from '../../../../records/recordSource';
import { useRecords, type RecordsState } from '../../../../records/useRecords';

/** Doklady zakázky: její nabídky a faktury, každé svým výpisem ze šuplíku (od nejnovějšího). */
export type JobDocumentsState = { readonly companyId?: string; readonly quotes: RecordsState; readonly invoices: RecordsState };

/**
 * Nabídky a faktury zakázky `jobId` firmy `companyId` dvěma existujícími výpisy (`quotes`, `invoices`) s filtrem
 * zakázky.
 */
export function useJobDocuments(companyId: string, jobId: string): JobDocumentsState {
  const filters = { 'filters[job_id]': jobId } satisfies RecordFilters;

  return { companyId, quotes: useRecords(companyId, 'quotes', filters), invoices: useRecords(companyId, 'invoices', filters) };
}
