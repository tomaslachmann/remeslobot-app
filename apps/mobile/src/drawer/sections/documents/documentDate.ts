import type { components } from '@remeslobot/contracts';
import { dayOf } from '@/time/calendar/dayOf';
import { drawerTexts } from '../../drawerTexts';
import type { RecordRow } from '../../records/recordSource';

/** Datum dokladu ze serveru: co den znamená (`due`, `valid_until`, `lapsed`) a den `Y-m-d`; slova k němu skládá aplikace. */
export type DocumentDate = { readonly kind: components['schemas']['DocumentDateKind']; readonly day: string };

/**
 * Datum dokladu slovy („splatnost 12. 11.“, „platí do 3. 12.“, „platnost skončila 30. 10.“). Jediná definice pro řádek
 * přihrádky i hlavičku detailu: slovo podle druhu data z textů, den formátuje `dayOf` (rok jen z jiného roku než `year`).
 */
export const documentDateWords = ({ kind, day }: DocumentDate, year: number): string => drawerTexts.documents.date[kind](dayOf(day, year));

/**
 * Podtitulek řádku dokladu: věta ze serveru (odběratel, částka) a za ní datum slovy; bez data jen věta. Řádek bez údaje
 * o dokladu (starší server) podtitulek nemění. Text ze serveru se neparsuje, datum přichází zvlášť.
 */
export function documentSubtitle({ document }: RecordRow, year: number): string | undefined {
  if (document === undefined) return undefined;

  return document.date === null ? document.summary : `${document.summary}, ${documentDateWords(document.date, year)}`;
}
