import { Bubble } from '@/ui/conversation/bubble/Bubble';
import type { RoomAuthor } from '@/room/messages/authors/roomAuthor';

/** Ty osobně: zpráva, kterou jsi zákazníkovi napsal sám, se stavem odchozí zprávy. */
export const tradesmanAuthor: RoomAuthor = (message, { stamp, badge }) => <Bubble kind="tradesman" {...stamp} badge={badge?.kind} badgeText={badge?.text} text={message.body} />;
