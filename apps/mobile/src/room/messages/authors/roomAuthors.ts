import type { RoomMessage } from '@/room/history/roomSource';
import { assistantAuthor } from './assistant/assistantAuthor';
import { customerAuthor } from './customer/customerAuthor';
import type { RoomAuthor } from './roomAuthor';
import { tradesmanAuthor } from './tradesman/tradesmanAuthor';

/**
 * Registr autorů zprávy v místnosti podle `author_kind` (CONTEXT: Zpráva): zákazník, Bára
 * jako AI a ty osobně. Nový autor v kontraktu = nový modul a záznam tady (typ to vynutí).
 */
export const roomAuthors: { readonly [Kind in RoomMessage['author_kind']]: RoomAuthor } = {
  customer: customerAuthor,
  assistant: assistantAuthor,
  tradesman: tradesmanAuthor,
};
