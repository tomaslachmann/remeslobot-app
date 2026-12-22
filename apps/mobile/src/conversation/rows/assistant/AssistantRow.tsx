import { StyleSheet, View } from 'react-native';
import { QuickReplies } from '@/conversation/quickReplies/QuickReplies';
import { AssistantSentence } from '@/ui/conversation/assistantSentence/AssistantSentence';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { spacing } from '@/ui/theme';

type Props = {
  text: string;
  complete: boolean;
  speaking: boolean;
  onDone: () => void;
  /** Rychlé odpovědi pod větou (#1817); `undefined`, když je věta nemá. */
  quickReplies: { readonly replies: readonly string[]; readonly busy: boolean; readonly onReply: (text: string) => void } | undefined;
};

/** Věta parťáka pod jeho jménem (#457); pod ní, až ji dořekne, rychlé odpovědi se stejným odstupem jako u karty otázky (`Widget`). */
export function AssistantRow({ text, complete, speaking, onDone, quickReplies }: Props) {
  return (
    <View style={styles.row}>
      <AssistantSentence assistantName={useAssistant().name} text={text} spoken={speaking ? { complete, onDone } : undefined} />
      {quickReplies && !speaking ? <QuickReplies replies={quickReplies.replies} busy={quickReplies.busy} onReply={quickReplies.onReply} /> : null}
    </View>
  );
}

const styles = StyleSheet.create({ row: { gap: spacing.sm } });
