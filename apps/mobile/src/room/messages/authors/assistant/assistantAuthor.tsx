import { Bubble } from '@/ui/conversation/bubble/Bubble';
import type { RoomStamp } from '@/ui/conversation/bubble/forms/room/roomStamp';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import type { BadgeKindName } from '@/ui/status/badge/badgeKinds';
import type { RoomAuthor } from '@/room/messages/authors/roomAuthor';

/** Bublina podepsaná jménem parťáka firmy (#457). */
function AssistantBubble({ stamp, badge, text }: { readonly stamp: RoomStamp; readonly badge?: BadgeKindName | undefined; readonly text: string }) {
  return <Bubble kind="assistant" assistantName={useAssistant().name} {...stamp} badge={badge} text={text} />;
}

/** Parťák, který zákazníkovi píše jako AI za tebe, se stavem odchozí zprávy. */
export const assistantAuthor: RoomAuthor = (message, { stamp, badge }) => <AssistantBubble stamp={stamp} badge={badge} text={message.body} />;
