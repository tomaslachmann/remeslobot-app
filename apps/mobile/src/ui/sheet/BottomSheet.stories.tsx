import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { AskBar } from '@/ui/bar/AskBar';
import { Button } from '@/ui/controls/button/Button';
import { ConversationHeader } from '@/ui/headers/conversation/ConversationHeader';
import { colors, spacing, typography } from '@/ui/theme';
import { BottomSheet } from './BottomSheet';

const noop = () => undefined;

/** Rozhovor s Bárou a Šuplík ve spodním listu přes něj; Šuplík i list jdou otevřít a zavřít. */
function SheetOverConversation() {
  const [open, setOpen] = useState(true);
  const [text, setText] = useState('');

  return (
    <View style={styles.screen}>
      <ConversationHeader baraState="silent" action={{ kind: 'drawer', label: 'Šuplík', onPress: () => setOpen(true) }} />
      <View style={styles.conversation}>
        <Button variant="secondary" label="Otevřít Šuplík" onPress={() => setOpen(true)} />
      </View>
      <AskBar
        kind="conversation"
        text={text}
        onChangeText={setText}
        onSend={() => setText('')}
        onMicrophonePress={noop}
        onCancelRecording={noop}
        onLockRecording={noop}
      />
      <BottomSheet visible={open} title="Šuplík" onClose={() => setOpen(false)}>
        <Text style={styles.body}>Poslední dny</Text>
      </BottomSheet>
    </View>
  );
}

const meta = { title: 'Hlavičky/Spodní list', component: SheetOverConversation } satisfies Meta<typeof SheetOverConversation>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Návrh „Spodní list · hlavička“: úchyt, nadpis 30 a zavření; rozhovor pod listem ztmavne. */
export const SpodniList: Story = { name: 'Spodní list' };

const styles = StyleSheet.create({
  screen: { flex: 1, gap: spacing.m },
  conversation: { flex: 1, justifyContent: 'center' },
  body: { ...typography.body, color: colors.text.inkSoft },
});
