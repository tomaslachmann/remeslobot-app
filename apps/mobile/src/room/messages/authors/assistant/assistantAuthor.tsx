import { Bubble } from '../../../../ui/conversation/bubble/Bubble';
import type { RoomAuthor } from '../roomAuthor';

/**
 * Bára, která zákazníkovi píše jako AI za tebe. Jméno je „Bára“ jako v hlavičce a v kouli
 * (`BaraPresence`); vlastní jméno asistentky aplikace z API zatím nedostává.
 */
export const assistantAuthor: RoomAuthor = (message, { stamp }) => <Bubble kind="assistant" assistantName="Bára" {...stamp} text={message.body} />;
