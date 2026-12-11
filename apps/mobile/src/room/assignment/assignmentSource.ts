import type { ApiClient, components, paths } from '@remeslobot/contracts';
import { fullName } from '@/people/names/personNames';
import { answer } from '@/api/answer';
import type { IdempotencyHeader } from '@/api/idempotency/RequestKey';

type PeopleAnswer = paths['/companies/{company}/rooms/{room}/assignment/people']['get']['responses'][200]['content']['application/json'];

/** Člověk firmy, kterému jde místnost přiřadit: jméno, nebo aspoň identifikátor pro čtení. */
export type AssignablePerson = PeopleAnswer['people'][number];

/** Jak se člověk firmy ukáže v seznamu a ve větě po přiřazení: celé jméno, bez něj identifikátor. */
export const assignableName = (person: AssignablePerson): string => fullName({ ...person, short_name: null });

/** Stránka lidí v pořadí ID; `next_after` je kurzor další stránky, nebo `null`. */
export type PeoplePage = { readonly people: readonly AssignablePerson[]; readonly next_after: string | null };

/** Co přiřazení vrátí: kolik zpráv přibylo (`moved_count`) a které příchozí zůstaly bez odpovědi. */
export type RoomAssignment = components['schemas']['RoomAssignmentResource'];

/** Přiřazení místnosti bez člověka. Neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export type AssignmentSource = {
  /** Lidé firmy po stránkách (`after`: poslední ID předchozí stránky). */
  people: (after: string | null) => Promise<PeoplePage>;
  /** Založí zákazníka se jménem `name` (role „Zákazník“ rozhoduje server) a vrátí jeho ID. */
  createPerson: (name: string, key: IdempotencyHeader) => Promise<string>;
  /** Přiřadí místnost člověku `personId`; zprávy se přesunou k němu. */
  assign: (personId: string, key: IdempotencyHeader) => Promise<RoomAssignment>;
};

/** Přiřazení místnosti `roomId` firmy `companyId` z API (#477). */
export function apiAssignmentSource(api: ApiClient, companyId: string, roomId: string): AssignmentSource {
  const path = { company: companyId, room: roomId };

  return {
    people: (after) => answer(api.GET('/companies/{company}/rooms/{room}/assignment/people', { params: { path, query: after === null ? {} : { after } } })),
    createPerson: async (name, key) => (await answer(api.POST('/companies/{company}/rooms/{room}/assignment/people', { params: { path, header: key }, body: { name } }))).person_id,
    assign: (personId, key) => answer(api.POST('/companies/{company}/rooms/{room}/assignment', { params: { path, header: key }, body: { person_id: personId } })),
  };
}
