import { messageTime } from '@/room/messages/time/messageTime';
import { assignmentTexts } from './assignmentTexts';
import type { RoomAssignment } from './assignmentSource';

/** Hotové přiřazení: komu (jméno, jak se ukazuje) a co vrátil server. */
export type AssignedRoom = { readonly name: string; readonly result: RoomAssignment };

/** Věta po přiřazení a řádky zpráv bez odpovědi od nejstarší, jak je poslal server. */
export type AssignmentReport = { readonly summary: string; readonly lines: readonly string[] };

const texts = assignmentTexts.report;

/**
 * Co Bára řekne hned po přiřazení (#477), větami serveru z `outcomeNote` karty: u koho zprávy jsou
 * (`moved_count`) a kdy přišly ty bez odpovědi (`unanswered_messages`, čas v pásmu telefonu jako
 * v místnosti). Bez přesunutých zpráv se o odpovědích nemluví. Řádky nesou i text zpráv.
 */
export function assignmentReport({ name, result }: AssignedRoom, now: Date): AssignmentReport {
  const { moved_count: moved, unanswered_messages: unanswered } = result;
  const lines = unanswered.map(({ created_at, body }) => texts.message(messageTime(new Date(created_at), now), body));
  const times = unanswered.map(({ created_at }) => messageTime(new Date(created_at), now));
  const summary = moved < 1 ? texts.nothingMoved(name) : `${texts.moved(moved, name)} ${texts.unanswered(times)}`;

  return { summary, lines: moved < 1 ? [] : lines };
}
