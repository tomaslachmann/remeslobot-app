import type { RoomMessage } from '@/room/history/roomSource';
import type { AssignablePerson, AssignmentSource, RoomAssignment } from '../assignmentSource';

/**
 * Data příběhů přiřazení (#477) a místnosti bez člověka: lidé firmy, zprávy bez odpovědi a zdroj
 * v paměti, který přiřadí komukoli a založí kohokoli.
 */
export const people: readonly AssignablePerson[] = [
  { id: 'p-horakova', name: 'Jana Horáková', identifier: '+420 777 123 456' },
  { id: 'p-dvorak', name: 'Petr Dvořák', identifier: 'petr.dvorak@example.cz' },
  { id: 'p-nameless', name: null, identifier: '+420 603 118 427' },
];

/** Okamžik `minutesAgo` minut před teď: zpráva z dneška. */
const ago = (minutesAgo: number) => new Date(Date.now() - minutesAgo * 60_000).toISOString();

/** Příchozí zpráva bez odpovědi, jak ji vrátí přiřazení. */
export const unansweredMessage = (id: string, body: string, minutesAgo: number): RoomMessage => ({
  id,
  author_kind: 'customer',
  author_person_id: null,
  author_name: null,
  author_short_name: null,
  author_identifier: '+420 603 118 427',
  channel: 'sms',
  body,
  job_id: null,
  status: null,
  undo_until: null,
  created_at: ago(minutesAgo),
});

/** Výsledek přiřazení: `moved` přesunutých zpráv a ty bez odpovědi. */
export const assignmentOf = (moved: number, unanswered: readonly RoomMessage[] = []): RoomAssignment => ({ room_id: 'room-target', person_id: 'p-horakova', moved_count: moved, unanswered_messages: [...unanswered] });

/** Zdroj v paměti: lidé na jedné stránce, přiřazení vrátí `result`. */
export const memoryAssignment = (result: RoomAssignment = assignmentOf(3, [unansweredMessage('u1', 'Kape mi baterie v koupelně, kdy byste mohl?', 40)])): AssignmentSource => ({
  people: async () => ({ people, next_after: null }),
  createPerson: async (name) => `p-${name}`,
  assign: async (personId) => ({ ...result, person_id: personId }),
});
