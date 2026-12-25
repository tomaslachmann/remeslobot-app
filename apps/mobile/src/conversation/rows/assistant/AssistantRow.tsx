import { StyleSheet, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { QuickReplies } from '@/conversation/quickReplies/QuickReplies';
import { AssistantSentence } from '@/ui/conversation/assistantSentence/AssistantSentence';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { spacing } from '@/ui/theme';

type Props = {
  read?: (() => void) | undefined;
  text: string;
  complete: boolean;
  speaking: boolean;
  onDone: () => void;
  /** Rychlé odpovědi pod větou (#1817); `undefined`, když je věta nemá. */
  quickReplies: { readonly replies: readonly string[]; readonly busy: boolean; readonly onReply: (text: string) => void } | undefined;
};

/** Věta parťáka pod jeho jménem (#457); pod ní, až ji dořekne, rychlé odpovědi se stejným odstupem jako u karty otázky (`Widget`). */
export function AssistantRow({ read, text, complete, speaking, onDone, quickReplies }: Props) {
  return (
    <View style={styles.row}>
      <AssistantSentence assistantName={useAssistant().name} text={text} spoken={speaking ? { complete, onDone } : undefined} />
      {read && !speaking ? <View style={styles.read}><Button label="Přečíst nahlas" variant="link" icon="waveform" size="S" onPress={read} /></View> : null}
      {quickReplies && !speaking ? <QuickReplies replies={quickReplies.replies} busy={quickReplies.busy} onReply={quickReplies.onReply} /> : null}
    </View>
  );
}

const styles = StyleSheet.create({ read: { alignSelf: 'flex-start' }, row: { gap: spacing.sm } });
