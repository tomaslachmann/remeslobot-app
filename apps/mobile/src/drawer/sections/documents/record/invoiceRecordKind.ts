import type { RowTrailing } from '@/ui/drawer/listRow/trailing/trailingKinds';
import { drawerTexts } from '../../../drawerTexts';
import type { RecordKindModule } from '../../../records/kinds/recordKind';
import { recordId, type RecordRow } from '../../../records/recordSource';

/** Stav úhrady faktury ze serveru (`BillingState`); stav, který aplikace nezná, slovo vpravo nemá. */
const billing = (status: string | null): RowTrailing | undefined => {
  if (status === 'paid') return { kind: 'badge', badge: 'paid' };
  if (status === 'overdue') return { kind: 'badge', badge: 'overdue' };
  if (status === 'payable') return { kind: 'value', text: drawerTexts.documents.payable };

  return undefined;
};

/**
 * Záznam faktury (`invoices`): vede na detail dokladu (#292) a vpravo nese stav úhrady slovem.
 * Server nedává řádku částku zvlášť, říká ji podtitul („Jan Novák, 2 375 Kč, zbývá 1 375 Kč, splatnost …“).
 * Detail zatím nemá vlastní čtení dokladu, proto mu řádek dá název a podtitul v adrese obrazovky.
 * TODO(#292): `quotes`, `credit_notes` a `payments` jako další moduly druhů, až jim server dá čtení.
 */
export const invoiceRecordKind: RecordKindModule = {
  kind: 'invoices',
  detailHref: (companyId, { address, title, subtitle }: RecordRow) => ({
    pathname: '/(app)/companies/[company]/drawer/documents/[document]',
    params: { company: companyId, document: recordId(address), title, ...(subtitle === null ? {} : { subtitle }) },
  }),
  trailing: ({ status }) => billing(status),
};
