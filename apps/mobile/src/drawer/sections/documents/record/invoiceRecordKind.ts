import type { Href } from 'expo-router';
import type { RowTrailing } from '@/ui/drawer/listRow/trailing/trailingKinds';
import type { RecordKindModule } from '../../../records/kinds/recordKind';
import { recordId } from '../../../records/recordSource';
import { documentSubtitle } from '../documentDate';

/** Adresa detailu dokladu `documentId` firmy `companyId` v aplikaci; jen ID dokladu, žádné jméno ani částky. */
export const documentHref = (companyId: string, documentId: string): Href => ({ pathname: '/(app)/companies/[company]/drawer/documents/[document]', params: { company: companyId, document: documentId } });

/** Stav úhrady faktury ze serveru (`BillingState`); stav, který aplikace nezná, slovo vpravo nemá. */
export const billingTrailing = (status: string | null): RowTrailing | undefined => {
  if (status === 'paid') return { kind: 'badge', badge: 'paid' };
  if (status === 'overdue') return { kind: 'badge', badge: 'overdue' };
  if (status === 'payable') return { kind: 'badge', badge: 'waiting' };

  return undefined;
};

/**
 * Záznam faktury (`invoices`): vede na detail dokladu (#292) a vpravo nese stav úhrady slovem. Částku říká
 * `summary` ze serveru a datum k ní slovy skládá aplikace (`documentSubtitle`). V adrese detailu je jen ID dokladu, žádné jméno ani částky (review S1).
 * TODO(#292): `credit_notes` a `payments` jako další moduly druhů, až jim server dá čtení.
 */
export const invoiceRecordKind: RecordKindModule = {
  kind: 'invoices',
  detailHref: (companyId, { address }) => documentHref(companyId, recordId(address)),
  subtitle: documentSubtitle,
  trailing: ({ status }) => billingTrailing(status),
};
