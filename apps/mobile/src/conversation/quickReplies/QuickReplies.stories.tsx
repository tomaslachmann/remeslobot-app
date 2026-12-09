import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, View } from 'react-native';
import { AssistantSentence } from '@/ui/conversation/assistantSentence/AssistantSentence';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { spacing } from '@/ui/theme';
import { QuickReplies } from './QuickReplies';

const noop = () => undefined;
const idle = { pending: null, onReply: noop };

const meta = {
  title: 'Rozhovor/Rychlé odpovědi pod zprávou',
  component: QuickReplies,
  args: { rowKey: 'turn-1:0', replies: ['Napiš mu dnes.', 'Až zítra.'], actions: idle },
} satisfies Meta<typeof QuickReplies>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Zpráva Báry s otázkou na konci a možnostmi: dvě, čtyři a nejdelší možnost (40 znaků), která se zalomí. */
export const Under: Story = {
  name: 'Pod zprávou Báry',
  render: () => (
    <StoryPage>
      <StorySection title="Dvě možnosti" layout="column">
        <View style={styles.message}>
          <AssistantSentence assistantName="Bára" text="Dvořák nabídku bere. Mám mu napsat dnes, nebo až zítra?" />
          <QuickReplies rowKey="a" replies={['Napiš mu dnes.', 'Až zítra.']} actions={idle} />
        </View>
      </StorySection>
      <StorySection title="Čtyři možnosti" layout="column">
        <View style={styles.message}>
          <AssistantSentence assistantName="Bára" text="Kdy se u Horákové zastavíš?" />
          <QuickReplies rowKey="b" replies={['Dnes po obědě.', 'Zítra ráno.', 'Ve čtvrtek.', 'Zavolám jí sám.']} actions={idle} />
        </View>
      </StorySection>
      <StorySection title="Dlouhá možnost (40 znaků)" layout="column">
        <View style={styles.message}>
          <AssistantSentence assistantName="Bára" text="Jak mám nabídku poslat?" />
          <QuickReplies rowKey="c" replies={['Pošli to e-mailem i jako SMS, prosím.', 'Jen SMS.']} actions={idle} />
        </View>
      </StorySection>
      <StorySection title="Odpověď odchází (nabídka skrytá)" layout="column">
        <View style={styles.message}>
          <AssistantSentence assistantName="Bára" text="Jak mám nabídku poslat?" />
          <QuickReplies rowKey="d" replies={['Jen SMS.']} actions={{ pending: 'd', onReply: noop }} />
        </View>
      </StorySection>
    </StoryPage>
  ),
};

const styles = StyleSheet.create({ message: { gap: spacing.s } });
