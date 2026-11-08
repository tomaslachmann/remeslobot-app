import type { ApiClient, components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import type { IdempotencyHeader } from '@/api/idempotency/RequestKey';

export type Room = components['schemas']['RoomResource'];
export type RoomJob = components['schemas']['RoomJobResource'];
export type RoomMessage = components['schemas']['RoomMessageResource'];

/** Které zprávy načíst: kapitola zakázky (`null` = všechno) a starší než zpráva `beforeId`. */
export type MessagesQuery = { readonly jobId: string | null; readonly beforeId?: string };

/** Kolik zpráv přijde najednou; plná stránka znamená, že starší ještě můžou být. */
export const ROOM_PAGE = 50;

/** Co řemeslník zákazníkovi píše sám: text beze změny a kanál z nabídky místnosti. */
export type RoomDraft = { readonly text: string; readonly channel: string };

/** Odkud se místnost čte a kam se do ní píše. Neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export type RoomSource = {
  room: () => Promise<Room>;
  messages: (query: MessagesQuery) => Promise<readonly RoomMessage[]>;
  /** „Píšu sám“ (#180): zařazená zpráva ve tvaru historie. */
  write: (draft: RoomDraft, key: IdempotencyHeader) => Promise<RoomMessage>;
  /** „Vrátit“ (#464): vrácená zpráva i s textem, aby šel opravit. */
  undo: (messageId: string, key: IdempotencyHeader) => Promise<RoomMessage>;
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
    write: (draft, key) => answer(api.POST('/companies/{company}/rooms/{room}/messages', { params: { path, header: key }, body: { text: draft.text, channel: draft.channel } })),
    undo: (messageId, key) => answer(api.POST('/companies/{company}/rooms/{room}/messages/{message}/undo', { params: { path: { ...path, message: messageId }, header: key } })),
  };
}

