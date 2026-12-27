import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { Bubble } from '@/ui/conversation/bubble/Bubble';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { AskBar } from './AskBar';
import { askBarKinds, type AskBarKindName } from './kinds/askBarKinds';
import { VoiceCard } from './stories/VoiceCard';
import { voiceStateNames } from './voice/voiceStates';

const noop = () => undefined;

const callbacks = { onChangeText: noop, onSend: noop, onMicrophonePress: noop, onCancelRecording: noop, onLockRecording: noop };

const recording = { transcript: { settled: 'pošli Dvořákovi že můžu od', tentative: 'prvního' }, level: 0.7, elapsedSeconds: 6 };

const meta = {
  title: 'Lišta/Zeptej se Báry',
  component: AskBar,
  args: { kind: 'conversation', voice: 'idle', text: '', ...callbacks, ...recording },
  argTypes: {
    kind: { control: 'select', options: Object.keys(askBarKinds) },
    voice: { control: 'select', options: voiceStateNames },
    level: { control: { type: 'range', min: 0, max: 1, step: 0.05 } },
  },
} satisfies Meta<typeof AskBar>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Lišta, do které jde psát: s textem se z ní stane „Píšeš“ se šipkou. */
function TypingBar({ kind, initial = '', disabled, camera = false, attached }: { kind: AskBarKindName; initial?: string; disabled?: boolean; camera?: boolean; attached?: boolean }) {
  const [text, setText] = useState(initial);

  return <AskBar {...callbacks} kind={kind} text={text} onChangeText={setText} onSend={() => setText('')} disabled={disabled} onCamera={camera ? noop : undefined} attached={attached} />;
}

/** Návrh „Vstup a hlavička“ (Lišta · klid), „Hledání přes Báru“ a 12a „Píšeš“. Do lišt jde psát. */
export const Idle: Story = {
  name: 'Klid',
  render: () => (
    <StoryPage>
      <StorySection title="Lišta · klid (rozhovor)" layout="column">
        <TypingBar kind="conversation" />
      </StorySection>
      <StorySection title="Hledání přes Báru (Šuplík)" layout="column">
        <TypingBar kind="search" />
      </StorySection>
      <StorySection title="Píšeš" layout="column">
        <TypingBar kind="search" initial="kdy jsem byl u Malého" />
        <TypingBar kind="conversation" initial="kdy jsem byl u Malého" />
      </StorySection>
      <StorySection title="S foťákem (29j)" layout="column">
        <TypingBar kind="conversation" camera />
        <TypingBar kind="conversation" camera initial="tohle je Horákové koupelna" />
        <TypingBar kind="conversation" attached />
      </StorySection>
      <StorySection title="Vypnutá" layout="column">
        <TypingBar kind="conversation" disabled />
      </StorySection>
    </StoryPage>
  ),
};

/**
 * Návrh „Hlas · nahrávání“: 1 Poslouchám, 2 Hlasitost, 3 Drž a mluv, 4 Rozumím. U Rozumím
 * je lišta zase v klidu; bublina s přepisem je z #425.
 */
export const Voice: Story = {
  name: 'Hlas',
  render: () => (
    <StoryPage>
      <VoiceCard caption="1 · Poslouchám">
        <AskBar {...callbacks} kind="conversation" text="" voice="listening" {...recording} />
      </VoiceCard>
      <VoiceCard caption="2 · Hlasitost">
        <AskBar {...callbacks} kind="conversation" text="" voice="level" {...recording} />
      </VoiceCard>
      <VoiceCard caption="3 · Drž a mluv">
        <AskBar {...callbacks} kind="conversation" text="" voice="holdToTalk" {...recording} />
      </VoiceCard>
      <VoiceCard caption="4 · Rozumím">
        <Bubble kind="toAssistant" text="Pošli Dvořákovi, že můžu od prvního." voice={{ seconds: 6 }} />
        <AskBar {...callbacks} kind="conversation" text="" voice="understood" {...recording} />
      </VoiceCard>
    </StoryPage>
  ),
};

/** Jedna lišta; stav, druh a hlasitost jdou přepnout v ovládání. */
export const Playground: Story = {
  name: 'Jedna lišta',
  render: (args) => (
    <VoiceCard caption={args.voice ?? 'idle'}>
      <AskBar {...args} />
    </VoiceCard>
  ),
};
