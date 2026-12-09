import { messageTime } from '@/room/messages/time/messageTime';
import { assignmentTexts } from './assignmentTexts';
import type { RoomAssignment } from './assignmentSource';

/** Hotové přiřazení: komu (jméno, jak se ukazuje) a co vrátil server. */
export type AssignedRoom = { readonly name: string; readonly result: RoomAssignment };

/** Věta po přiřazení a zprávy bez odpovědi od nejstarší, jak je poslal server. */
export type AssignmentReport = { readonly summary: string; readonly unanswered: readonly { readonly id: string; readonly line: string }[] };

const texts = assignmentTexts.report;

/**
 * Co Bára řekne hned po přiřazení (#477): komu místnost patří, kolik zpráv přibylo (`moved_count`)
 * a které příchozí zůstaly bez odpovědi (`unanswered_messages`), s časem v pásmu telefonu jako
 * v místnosti. Bez přesunutých zpráv se o odpovědích nemluví.
 */
export function assignmentReport({ name, result }: AssignedRoom, now: Date): AssignmentReport {
  const { moved_count: moved, unanswered_messages: unanswered } = result;
  const sentences = [texts.assigned(name), texts.moved(moved), ...(moved === 0 ? [] : [texts.unanswered(unanswered.length)])];

  return {
    summary: sentences.join(' '),
    unanswered: unanswered.map(({ id, created_at, body }) => ({ id, line: texts.message(messageTime(new Date(created_at), now), body) })),
  };
}
