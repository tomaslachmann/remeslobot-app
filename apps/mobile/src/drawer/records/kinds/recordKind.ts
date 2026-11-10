import type { Href } from 'expo-router';
import type { RowTrailing } from '@/ui/drawer/listRow/trailing/trailingKinds';
import type { RecordRow } from '../recordSource';

/**
 * Jeden druh záznamu ze šuplíku (`DrawerRecordRowResource.kind`, první část adresy `druh/id`):
 * kam vede ťuknutí na jeho řádek a co řádek nese vpravo. Všechny druhy jsou za tímhle rozhraním
 * a řádek se podle druhu nevětví: nový druh je nový modul u své přihrádky a zápis v registru.
 */
export type RecordKindModule = {
  /** Stálé jméno druhu z kontraktu (`jobs`). */
  readonly kind: string;
  /** Adresa detailu záznamu v aplikaci. Bez ní řádek není tlačítko, jen se čte. */
  readonly detailHref?: (companyId: string, row: RecordRow) => Href;
  /** Co řádek nese vpravo (slovo stavu); `undefined`, když u tohohle záznamu nic. */
  readonly trailing?: (row: RecordRow) => RowTrailing | undefined;
};
