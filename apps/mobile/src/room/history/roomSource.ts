import type { ApiClient, components } from '@remeslobot/contracts';
import { networkFailure, rejectionOf } from '../../api/rejection';

export type Room = components['schemas']['RoomResource'];
export type RoomJob = components['schemas']['RoomJobResource'];
export type RoomMessage = components['schemas']['RoomMessageResource'];

/** Které zprávy načíst: kapitola zakázky (`null` = všechno) a starší než zpráva `beforeId`. */
export type MessagesQuery = { readonly jobId: string | null; readonly beforeId?: string };

/** Kolik zpráv přijde najednou; plná stránka znamená, že starší ještě můžou být. */
export const ROOM_PAGE = 50;

/** Odkud se místnost čte. Neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export type RoomSource = {
  room: () => Promise<Room>;
  messages: (query: MessagesQuery) => Promise<readonly RoomMessage[]>;
};

/** Místnost `roomId` firmy `companyId` z API (#183). */
export function apiRoomSource(api: ApiClient, companyId: string, roomId: string): RoomSource {
  const path = { company: companyId, room: roomId };

  return {
    room: () => answer(api.GET('/companies/{company}/rooms/{room}', { params: { path } })),
    messages: async ({ jobId, beforeId }) => {
      const query = { limit: ROOM_PAGE, ...(jobId === null ? {} : { job_id: jobId }), ...(beforeId === undefined ? {} : { before_id: beforeId }) };

      return (await answer(api.GET('/companies/{company}/rooms/{room}/messages', { params: { path, query } }))).messages;
    },
  };
}

/** Data odpovědi, nebo vyhozené odmítnutí; výpadek sítě uprostřed požadavku je `networkFailure`. */
async function answer<Data>(request: Promise<{ data?: Data; error?: unknown }>): Promise<Data> {
  let response: { data?: Data; error?: unknown };
  try {
    response = await request;
  } catch {
    throw networkFailure;
  }
  if (response.data === undefined) throw rejectionOf(response.error);

  return response.data;
}
