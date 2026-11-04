import { Bubble } from '../../../../ui/conversation/bubble/Bubble';
import { roomTexts } from '../../../roomTexts';
import type { RoomAuthor } from '../roomAuthor';

/**
 * Zákazník (i kontaktní osoba, která píše za něj) svým jménem a ve své barvě. Zpráva ze
 * skrytého čísla člověka nemá: podepíše se „Bez jména“ a barvu dostane podle místnosti.
 * TODO(#458): krátké jméno místo celého a člověk bez jména jeho identifikátorem.
 */
export const customerAuthor: RoomAuthor = (message, { stamp, roomId }) => (
  <Bubble kind="customer" name={message.author_name ?? roomTexts.unnamed} personId={message.author_person_id ?? roomId} {...stamp} text={message.body} />
);
