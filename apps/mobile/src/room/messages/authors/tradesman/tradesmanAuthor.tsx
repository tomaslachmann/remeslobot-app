import { Bubble } from '../../../../ui/conversation/bubble/Bubble';
import type { RoomAuthor } from '../roomAuthor';

/** Ty osobně: zpráva, kterou jsi zákazníkovi napsal sám. */
export const tradesmanAuthor: RoomAuthor = (message, { stamp }) => <Bubble kind="tradesman" {...stamp} text={message.body} />;
