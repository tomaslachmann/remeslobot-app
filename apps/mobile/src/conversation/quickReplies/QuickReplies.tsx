import { SuggestedReplies } from '@/ui/conversation/suggestedReply/SuggestedReplies';

/** Co obrazovka dává nabídce: která odpověď odchází (nabídka se skryje) a co udělá ťuknutí. */
export type QuickReplyActions = {
  readonly pending: string | null;
  readonly onReply: (rowKey: string, text: string) => void;
};

type Props = { rowKey: string; replies: readonly string[]; actions: QuickReplyActions };

/**
 * Rychlé odpovědi pod zprávou Báry (#1817): tytéž bubliny jako navrhované odpovědi v kartě otázky
 * (`SuggestedReplies`). Dokud některá odchází, nabídka zmizí, takže druhé ťuknutí není kam.
 */
export function QuickReplies({ rowKey, replies, actions }: Props) {
  if (actions.pending !== null) return null;

  return <SuggestedReplies replies={replies.map((label) => ({ label }))} onReply={({ label }) => actions.onReply(rowKey, label)} />;
}
