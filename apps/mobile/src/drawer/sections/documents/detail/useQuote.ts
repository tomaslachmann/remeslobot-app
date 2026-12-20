import type { components } from '@remeslobot/contracts';
import { useRecordDetail } from '../../../records/detail/useRecordDetail';
import type { DrawerRead } from '../../../source/useDrawerRead';

export type Quote = components['schemas']['DrawerQuoteResource'];

/** Co detail nabídky ukazuje: `data` je celá nabídka (verze a příběh), zbytek stav jejího čtení. */
export type QuoteState = DrawerRead<Quote>;

/** Celá nabídka `quoteId` firmy `companyId` z API (#1535); čte ji jen vlastník firmy. */
export const useQuote = (companyId: string, quoteId: string): QuoteState =>
  useRecordDetail(companyId, ['quote', quoteId], (api) => api.GET('/companies/{company}/drawer/records/quotes/{quote}', { params: { path: { company: companyId, quote: quoteId } } }));
