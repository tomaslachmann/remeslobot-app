import type { RowTrailing } from '@/ui/drawer/listRow/trailing/trailingKinds';
import { drawerTexts } from '../../../drawerTexts';
import type { RecordKindModule } from '../../../records/kinds/recordKind';
import { recordId } from '../../../records/recordSource';

/** Stav úhrady faktury ze serveru (`BillingState`); stav, který aplikace nezná, slovo vpravo nemá. */
export const billingTrailing = (status: string | null): RowTrailing | undefined => {
  if (status === 'paid') return { kind: 'badge', badge: 'paid' };
  if (status === 'overdue') return { kind: 'badge', badge: 'overdue' };
  if (status === 'payable') return { kind: 'value', text: drawerTexts.documents.payable };

  return undefined;
};

/**
 * Záznam faktury (`invoices`): vede na detail dokladu (#292) a vpravo nese stav úhrady slovem. Server nedává
 * řádku částku zvlášť, říká ji podtitul. V adrese detailu je jen ID dokladu, žádné jméno ani částky (review S1).
 * TODO(#292): `quotes`, `credit_notes` a `payments` jako další moduly druhů, až jim server dá čtení.
 */
export const invoiceRecordKind: RecordKindModule = {
  kind: 'invoices',
  detailHref: (companyId, { address }) => ({ pathname: '/(app)/companies/[company]/drawer/documents/[document]', params: { company: companyId, document: recordId(address) } }),
  trailing: ({ status }) => billingTrailing(status),
};
