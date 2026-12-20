import type { Href } from 'expo-router';
import type { RecordKindModule } from '../../../records/kinds/recordKind';
import { recordId } from '../../../records/recordSource';
import { documentSubtitle } from '../documentDate';
import { quoteBadge } from './quoteBadge';

/** Adresa detailu nabídky `quoteId` firmy `companyId` v aplikaci; jen ID nabídky, žádné jméno ani částky. */
export const quoteHref = (companyId: string, quoteId: string): Href => ({ pathname: '/(app)/companies/[company]/drawer/documents/quotes/[quote]', params: { company: companyId, quote: quoteId } });

/**
 * Záznam nabídky (`quotes`) v přihrádce Doklady: vede na detail nabídky (#292), podtitulek je věta ze serveru a data „platí do“ /
 * „platnost skončila“ slovy (`documentSubtitle`), vpravo je stav nabídky slovem; propadlou nabídku pozná podle data `lapsed`.
 */
export const quoteRecordKind: RecordKindModule = {
  kind: 'quotes',
  detailHref: (companyId, { address }) => quoteHref(companyId, recordId(address)),
  subtitle: documentSubtitle,
  trailing: ({ status, document }) => {
    const badge = quoteBadge(status, document?.date?.kind === 'lapsed');

    return badge === undefined ? undefined : { kind: 'badge', badge };
  },
};
