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
 * a moct to vrátit. Zpráva, kterou historie už má (opakování se stejným klíčem, odpověď čtení), se
 * nezdvojí a zůstane na svém místě.
 */
export function withWritten(data: RoomPages, written: RoomMessage): RoomPages {
  const known = data.pages.some(({ messages }) => messages.some(({ id }) => id === written.id));

  return changed(data, (messages, newest) => (known ? messages.map((each) => (each.id === written.id ? written : each)) : newest ? [...messages, written] : messages));
}

/**
 * Historie po „Vrátit“. Vrácená zpráva (`undone`) z ní zmizí, API ji v historii nemá. Zpráva, která
 * po vrácení nového pokusu zůstává (`unknown`, #1055), se nahradí tou z odpovědi.
 */
export const withUndone = (data: RoomPages, messageId: string, returned: RoomMessage): RoomPages =>
  undoResultOf(returned.status).retracted
    ? changed(data, (messages) => messages.filter(({ id }) => id !== messageId))
    : changed(data, (messages) => messages.map((each) => (each.id === messageId ? returned : each)));
