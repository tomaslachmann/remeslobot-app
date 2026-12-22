import type { ApiClient, components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import type { IdempotencyHeader } from '@/api/idempotency/RequestKey';
import type { Room } from '@/room/history/roomSource';

/** Původní místnost bez člověka přiřazená do téhle; `assigned_at` je kdy, u dávných přiřazení `null`. */
export type ReturnableRoom = NonNullable<Room['assigned_rooms']>[number];

/** Co vrácení udělá (náhled), nebo udělalo (výsledek): kolik zpráv se vrací, co odešlo, co možná a co se zastaví. */
export type Unassignment = components['schemas']['RoomUnassignmentResource'];

/** Vrácení přiřazení. Neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export type UnassignSource = {
  /** Co by vrácení teď udělalo; nic nezmění. */
  preview: (roomId: string) => Promise<Unassignment>;
  /** Vrátí přiřazení a řekne, co se opravdu stalo: mezi náhledem a potvrzením mohla zpráva odejít. */
  unassign: (roomId: string, key: IdempotencyHeader) => Promise<Unassignment>;
};

/** Vrácení přiřazení ve firmě `companyId` z API (#479). */
export function apiUnassignSource(api: ApiClient, companyId: string): UnassignSource {
  const path = (room: string) => ({ company: companyId, room });

  return {
    preview: (room) => answer(api.GET('/companies/{company}/rooms/{room}/assignment', { params: { path: path(room) } })),
    unassign: (room, key) => answer(api.DELETE('/companies/{company}/rooms/{room}/assignment', { params: { path: path(room), header: key } })),
  };
}
