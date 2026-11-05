import { shortName } from '../../../../people/names/personNames';
import { Bubble } from '../../../../ui/conversation/bubble/Bubble';
import type { RoomAuthor } from '../roomAuthor';

/**
 * Zákazník (i kontaktní osoba, která píše za něj) krátkým jménem (17a „Horáková“) a ve své barvě.
 * Zpráva ze skrytého čísla člověka nemá: barvu dostane podle místnosti.
 */
export const customerAuthor: RoomAuthor = (message, { stamp, roomId }) => (
  <Bubble
    kind="customer"
    name={shortName({ name: message.author_name, short_name: message.author_short_name, identifier: message.author_identifier })}
    personId={message.author_person_id ?? roomId}
    {...stamp}
    text={message.body}
  />
);
