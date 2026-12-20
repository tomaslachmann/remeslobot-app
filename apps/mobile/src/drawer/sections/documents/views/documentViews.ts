import { drawerTexts } from '../../../drawerTexts';
import { recordViews } from '../../../records/views/recordViews';

/** Pohledy přihrádky Doklady (#292, návrh 11d); hodnoty jsou i volby přepínače. */
export const DOCUMENTS_ALL = 'all';
export const DOCUMENTS_INVOICES = 'invoices';
export const DOCUMENTS_QUOTES = 'quotes';

export type DocumentsView = typeof DOCUMENTS_ALL | typeof DOCUMENTS_INVOICES | typeof DOCUMENTS_QUOTES;

const texts = drawerTexts.documents;

/**
 * Pohledy přihrádky Doklady: „Vše“ čte druh `documents` (faktury i nabídky od nejnovějšího), „Faktury“ a „Nabídky“ své druhy.
 * Řádek má vždy adresu faktury nebo nabídky, takže ho kreslí modul toho druhu. Výchozí je „Vše“.
 */
export const documentViews = recordViews<DocumentsView>('documents', [
  { value: DOCUMENTS_ALL, label: texts.all, filters: {} },
  { value: DOCUMENTS_INVOICES, label: texts.invoices, filters: {}, kind: 'invoices' },
  { value: DOCUMENTS_QUOTES, label: texts.quotes, filters: {}, kind: 'quotes' },
]);
