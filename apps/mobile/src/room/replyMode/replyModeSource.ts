import type { ApiClient, components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import type { IdempotencyHeader } from '@/api/idempotency/RequestKey';
import type { Room } from '@/room/history/roomSource';

/** Režim člověka místnosti: `silent` je „Mluvím jen já“, `normal` odpovídá parťák sám. */
export type ReplyMode = components['schemas']['RoomReplyModeRequest']['reply_mode'];

/** Přepnutí režimu; odpověď je místnost s novým režimem. Neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export type ReplyModeSource = (mode: ReplyMode, key: IdempotencyHeader) => Promise<Room>;

/** „Mluvím jen já“ místnosti `roomId` firmy `companyId` z API (#182). */
export function apiReplyModeSource(api: ApiClient, companyId: string, roomId: string): ReplyModeSource {
  return (mode, key) => answer(api.PUT('/companies/{company}/rooms/{room}/reply-mode', { params: { path: { company: companyId, room: roomId }, header: key }, body: { reply_mode: mode } }));
}
