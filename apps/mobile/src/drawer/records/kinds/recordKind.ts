import type { Href } from 'expo-router';
import type { ComponentType, ReactNode } from 'react';
import type { RowTrailing } from '@/ui/drawer/listRow/trailing/trailingKinds';
import type { RecordRow } from '../recordSource';

/** Co dostane karta záznamu: řádek, dnešek firmy (`null`, dokud nepřišel) a ťuknutí, které otevře detail. */
export type RecordCardProps = {
  readonly row: RecordRow;
  readonly today: string | null;
  readonly onOpen: (row: RecordRow) => void;
};

/**
 * Jeden druh záznamu ze šuplíku (`DrawerRecordRowResource.kind`, první část adresy `druh/id`):
 * kam vede ťuknutí na jeho řádek a co řádek nese vlevo a vpravo. Všechny druhy jsou za tímhle rozhraním
 * a řádek se podle druhu nevětví: nový druh je nový modul u své přihrádky a zápis v registru.
 */
export type RecordKindModule = {
  /** Stálé jméno druhu z kontraktu (`jobs`). */
  readonly kind: string;
  /** Adresa detailu záznamu v aplikaci; `undefined`, když ji záznam nemá z čeho složit. Bez funkce řádek není tlačítko, jen se čte. */
  readonly detailHref?: (companyId: string, row: RecordRow) => Href | undefined;
  /** Vede někam tenhle řádek? Jen u druhu, jehož některé řádky detail nemají; bez funkce rozhoduje `detailHref`. */
  readonly opens?: (row: RecordRow) => boolean;
  /** Co řádek nese vlevo (avatar člověka); bez něj text začíná u okraje. */
  readonly leading?: (row: RecordRow) => ReactNode;
  /**
   * Podtitulek řádku složený z údajů řádku (doklad: věta a datum slovy; `year` je rok, ve kterém se den říká bez roku);
   * `undefined`, když druh podtitulek ze serveru nemění.
   */
  readonly subtitle?: (row: RecordRow, year: number) => string | undefined;
  /** Co řádek nese vpravo (slovo stavu); `undefined`, když u tohohle záznamu nic. */
  readonly trailing?: (row: RecordRow) => RowTrailing | undefined;
  /**
   * Samostatná karta místo řádku ve skupině (zakázka, návrh 11c), stejná všude, kde se záznam
   * ukáže; druh s kartou řádek nekreslí. Má být `memo`, ať se při překreslení seznamu nekreslí znovu.
   */
  readonly card?: ComponentType<RecordCardProps>;
};
