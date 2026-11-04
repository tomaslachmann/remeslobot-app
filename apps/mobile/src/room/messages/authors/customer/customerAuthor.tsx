import { Bubble } from '../../../../ui/conversation/bubble/Bubble';
import { unnamed } from '../../../header/roomPerson';
import type { RoomAuthor } from '../roomAuthor';

/**
 * Zákazník (i kontaktní osoba, která píše za něj) svým jménem a ve své barvě. Zpráva ze
 * skrytého čísla člověka nemá: podepíše se „Bez jména“ a barvu dostane podle místnosti.
 */
export const customerAuthor: RoomAuthor = (message, { stamp, roomId }) => (
  <Bubble kind="customer" name={message.author_name ?? unnamed} personId={message.author_person_id ?? roomId} {...stamp} text={message.body} />
);
