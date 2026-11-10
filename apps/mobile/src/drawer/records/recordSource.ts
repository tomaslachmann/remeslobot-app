import type { ApiClient, components, paths } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import { drawerKey } from '../source/drawerSource';

export type RecordRow = components['schemas']['DrawerRecordRowResource'];
export type RecordPage = components['schemas']['DrawerRecordPageResource'];

type RecordQuery = paths['/companies/{company}/drawer/records']['get']['parameters']['query'];

/** Filtry výpisu, jak je zná kontrakt (`filters[state]` u zakázek); které druh bere, určuje server. */
export type RecordFilters = Readonly<Omit<RecordQuery, 'kind' | 'cursor'>>;

/** ID záznamu z jeho adresy (`druh/id`, třeba `jobs/0192…`), jak ji skládá server; pod ním jde záznam přečíst celý. */
export const recordId = (address: string) => address.slice(address.indexOf('/') + 1);

/** Odkud se čte výpis záznamů jednoho druhu. Neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export type RecordSource = {
  /** Stránka řádků od nejnovějšího; `cursor` je `next_cursor` předchozí stránky, `null` první stránka. */
  readonly page: (cursor: string | null) => Promise<RecordPage>;
};

/**
 * Klíč výpisu v cache. Začíná klíčem šuplíku: co zneplatní šuplík (dlaždice s počtem), zneplatní
 * i výpisy jeho přihrádek.
 */
export const recordsKey = (userId: string | null, companyId: string, kind: string, filters: RecordFilters) => [...drawerKey(userId, companyId), 'records', kind, filters];

/** Výpis záznamů druhu `kind` firmy `companyId` z API (#912). */
export function apiRecordSource(api: ApiClient, companyId: string, kind: string, filters: RecordFilters): RecordSource {
  return {
    page: (cursor) =>
      answer(api.GET('/companies/{company}/drawer/records', { params: { path: { company: companyId }, query: { kind, ...filters, ...(cursor === null ? {} : { cursor }) } } })),
  };
}
