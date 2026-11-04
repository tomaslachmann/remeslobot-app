import { Bubble } from '../../../../ui/conversation/bubble/Bubble';
import { roomTexts } from '../../../roomTexts';
import type { RoomAuthor } from '../roomAuthor';

/**
 * Bára, která zákazníkovi píše jako AI za tebe, se stavem odchozí zprávy.
 * TODO(#457): jméno parťáka z API; zatím výchozí „Bára“ jako v hlavičce a v kouli.
 */
export const assistantAuthor: RoomAuthor = (message, { stamp, badge }) => (
  <Bubble kind="assistant" assistantName={roomTexts.assistantName} {...stamp} badge={badge} text={message.body} />
);
