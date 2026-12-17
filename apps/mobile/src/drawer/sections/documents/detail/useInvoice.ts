import type { components } from '@remeslobot/contracts';
import { useRecordDetail } from '../../../records/detail/useRecordDetail';
import type { DrawerRead } from '../../../source/useDrawerRead';

export type Invoice = components['schemas']['DrawerInvoiceResource'];

/** Co hlavička detailu ukazuje: `data` je celá faktura, zbytek stav jejího čtení. */
export type InvoiceState = DrawerRead<Invoice>;

/** Celá vystavená faktura `invoiceId` firmy `companyId` z API (#2066). */
export const useInvoice = (companyId: string, invoiceId: string): InvoiceState =>
  useRecordDetail(companyId, ['invoice', invoiceId], (api) => api.GET('/companies/{company}/drawer/records/invoices/{invoice}', { params: { path: { company: companyId, invoice: invoiceId } } }));
