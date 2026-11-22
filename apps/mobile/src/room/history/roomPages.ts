import type { InfiniteData, QueryKey } from '@tanstack/react-query';
import { undoResultOf } from '@/room/messages/undo/undoResults';
import { ROOM_PAGE, type RoomMessage, type RoomSource } from './roomSource';

/**
 * Stránka historie v cache: zprávy od nejstarší po nejnovější a kurzor na starší (`null` = starší
 * nejsou). Plná stránka znamená, že starší ještě můžou být; čte se pak před její první zprávou.
 */
export type RoomPage = { readonly messages: readonly RoomMessage[]; readonly before: string | null };

/** Načtené stránky historie: první je nejnovější, každá další je starší. */
export type RoomPages = InfiniteData<RoomPage, string | null>;

/**
 * Klíč místnosti `roomId` firmy `companyId` v cache. Nese i uživatele: historie je soukromá
 * a telefon může střídat účty. Hlavička a historie každého zúžení mají pod ním vlastní klíč.
 */
export const roomKey = (userId: string | null, companyId: string, roomId: string): QueryKey => ['room', userId, companyId, roomId];

export const headerKey = (room: QueryKey): QueryKey => [...room, 'header'];

/** Historie všech zúžení místnosti; zúžení na zakázku `jobId` (`null` = všechno) je o kousek delší. */
export const messagesKey = (room: QueryKey, jobId?: string | null): QueryKey => (jobId === undefined ? [...room, 'messages'] : [...room, 'messages', jobId]);

/** Přečte stránku zpráv zúžení `jobId` starších než zpráva `before` (`null` = nejnovější). */
export async function readPage(source: RoomSource, jobId: string | null, before: string | null): Promise<RoomPage> {
  const messages = await source.messages(before === null ? { jobId } : { jobId, beforeId: before });

  return { messages, before: messages.length === ROOM_PAGE ? (messages[0]?.id ?? null) : null };
}

/** Zprávy všech načtených stránek od nejstarší po nejnovější. */
export const shownMessages = ({ pages }: RoomPages): readonly RoomMessage[] => [...pages].reverse().flatMap(({ messages }) => messages);

const changed = (data: RoomPages, change: (messages: readonly RoomMessage[], newest: boolean) => readonly RoomMessage[]): RoomPages => ({
  ...data,
  pages: data.pages.map((page, index) => ({ ...page, messages: change(page.messages, index === 0) })),
});

/**
 * Zapsaná zpráva na konci historie, i když je zúžená na zakázku: řemeslník musí vidět, co poslal,
 * a moct to vrátit. Zprávu, kterou historie už má (opakování se stejným klíčem, odpověď čtení),
 * nechá být: odpověď čtení může nést novější stav, než byl v odpovědi na zápis.
 */
export function withWritten(data: RoomPages, written: RoomMessage): RoomPages {
  const known = data.pages.some(({ messages }) => messages.some(({ id }) => id === written.id));

  return known ? data : changed(data, (messages, newest) => (newest ? [...messages, written] : messages));
}

/**
 * Historie po „Vrátit“. Vrácená zpráva (`undone`) z ní zmizí, API ji v historii nemá. Zpráva, která
 * po vrácení nového pokusu zůstává (`unknown`, #1055), se nahradí tou z odpovědi.
 */
export const withUndone = (data: RoomPages, messageId: string, returned: RoomMessage): RoomPages =>
  undoResultOf(returned.status).retracted
    ? changed(data, (messages) => messages.filter(({ id }) => id !== messageId))
    : changed(data, (messages) => messages.map((each) => (each.id === messageId ? returned : each)));

type Change = (data: RoomPages) => RoomPages;

/**
 * Zápisy a vrácení během rozběhlého čtení historie. Odpověď čtení je mít nemusí: server ji mohl
 * poskládat dřív, než změna proběhla, a dočtení starších přidá stránku k tomu, co bylo v cache na
 * jeho začátku. Do odpovědi se proto promítnou znovu (`applyTo`); změny jsou idempotentní, takže
 * nevadí, když už v ní jsou. Nové čtení (nový `signal`) začíná s prázdným seznamem, doběhlé čtení
 * a odchod z místnosti ho vyprázdní (`clear`): dotaz si `applyTo` nechá i bez pozorovatele.
 */
export function changesDuringRead() {
  let read: AbortSignal | null = null;
  let changes: readonly Change[] = [];

  return {
    started: (signal: AbortSignal) => {
      if (signal === read) return;
      read = signal;
      changes = [];
    },
    record: (change: Change) => {
      changes = [...changes, change];
    },
    clear: () => {
      changes = [];
    },
    applyTo: (data: RoomPages): RoomPages => changes.reduce((each, change) => change(each), data),
  };
}
