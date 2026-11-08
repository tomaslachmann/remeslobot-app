import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { spacing } from '@/ui/theme';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { AssistantSentence } from '@/ui/conversation/assistantSentence/AssistantSentence';
import { Bubble } from '@/ui/conversation/bubble/Bubble';
import { SuggestedReplies, type SuggestedReply } from './SuggestedReplies';

const replies: SuggestedReply[] = [{ label: 'Jo, od 1. prosince.' }, { label: 'Zavolám mu sám.', icon: 'phone' }];

const meta = {
  title: 'Rozhovor/Navrhovaná odpověď',
  component: SuggestedReplies,
  args: { replies, onReply: () => undefined },
} satisfies Meta<typeof SuggestedReplies>;

export default meta;

type Story = StoryObj<typeof meta>;

const noop = () => undefined;

/** Jako v návrhu: odpověď v klidu a s ikonou při stisku, vypnuté a skupina pod větou Báry. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: () => (
    <StoryPage>
      <StorySection title="Navrhovaná odpověď · klid / stisk">
        <Button variant="reply" label="Jo, od 1. prosince." onPress={noop} />
        <Button variant="reply" label="Zavolám mu sám." icon="phone" testOnly_pressed onPress={noop} />
      </StorySection>
      <StorySection title="Vypnutá">
        <Button variant="reply" label="Jo, od 1. prosince." disabled onPress={noop} />
      </StorySection>
      <StorySection title="Pod větou Báry · zarovnané doprava" layout="column">
        <AssistantSentence assistantName="Bára" text="Dvořák nabídku bere. Mám mu nabídnout první týden?" />
        <SuggestedReplies replies={[...replies, { label: 'Ne, až po Novém roce.' }]} onReply={noop} />
      </StorySection>
    </StoryPage>
  ),
};

/** Ťukni na odpověď: změní se na tvoji tmavou bublinu (návrh „Po ťuknutí…“). */
export const Tap: Story = { name: 'Ťukni a odpověz', render: () => <TapToReply /> };

function TapToReply() {
  const [chosen, setChosen] = useState<SuggestedReply | null>(null);

  return (
    <View style={styles.conversation}>
      <AssistantSentence assistantName="Bára" text="Dvořák nabídku bere. Mám mu nabídnout první týden?" />
      {chosen ? <Bubble kind="toAssistant" text={chosen.label} /> : <SuggestedReplies replies={replies} onReply={setChosen} />}
      {chosen ? <Button variant="link" label="Znovu" onPress={() => setChosen(null)} /> : null}
    </View>
  );
}

const styles = StyleSheet.create({ conversation: { gap: spacing.l } });
