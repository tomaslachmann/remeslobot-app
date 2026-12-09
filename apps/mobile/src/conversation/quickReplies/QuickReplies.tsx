import { SuggestedReplies } from '@/ui/conversation/suggestedReply/SuggestedReplies';

/** Co obrazovka dává nabídce: `busy` = nabídka je skrytá (odpověď odchází, nebo je připojená karta). */
export type QuickReplyActions = {
  readonly busy: boolean;
  readonly onReply: (text: string) => void;
};

type Props = { replies: readonly string[]; busy: boolean; onReply: (text: string) => void };

/**
 * Rychlé odpovědi pod zprávou Báry (#1817): tytéž bubliny jako navrhované odpovědi v kartě otázky
 * (`SuggestedReplies`). Dokud je `busy`, nabídka není vidět, takže druhé ťuknutí není kam.
 */
export function QuickReplies({ replies, busy, onReply }: Props) {
  if (busy) return null;

  return <SuggestedReplies replies={replies.map((label) => ({ label }))} onReply={({ label }) => onReply(label)} />;
}
