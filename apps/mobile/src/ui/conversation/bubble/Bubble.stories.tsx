import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, View } from 'react-native';
import { spacing } from '@/ui/theme';
import { storyPeople } from '@/ui/identity/stories/people';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { AssistantSentence } from '@/ui/conversation/assistantSentence/AssistantSentence';
import { channelKinds, type ChannelName } from '@/ui/conversation/channel/channelKinds';
import { Bubble } from './Bubble';

const horakova = storyPeople[3];

const meta = {
  title: 'Rozhovor/Bubliny',
  component: Bubble,
  args: { kind: 'toAssistant', text: 'Vystav.' },
} satisfies Meta<typeof Bubble>;

export default meta;

type Story = StoryObj<typeof meta>;

/**
 * Jako v návrhu „Odpovědi a bubliny“: tvoje zpráva textem a hlasem a věta Báry. Bubliny
 * v místnosti jako na obrazovkách místnosti (9a, 17a, 30d): s podpisem, kanálem a časem.
 */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: () => (
    <StoryPage>
      <StorySection title="Odeslaná uživatelem · text / hlasem">
        <Bubble kind="toAssistant" text="Vystav." />
        <Bubble kind="toAssistant" text="Hájek, podlahy, Praha" voice={{}} />
      </StorySection>
      <StorySection title="Věta Báry (hlavní hlas)">
        <AssistantSentence assistantName="Bára" text="Dvořák nabídku bere. Mám mu nabídnout první týden?" />
      </StorySection>
      <StorySection title="Místnost · zákazník / Bára jako AI / ty">
        <Bubble kind="customer" name={horakova.name} personId={horakova.personId} channel="sms" time="11:40" text="Šlo by to i v chodbě?" />
        <Bubble kind="assistant" assistantName="Bára" time="11:41" text="Ano, pan Hájek doměří." />
        <Bubble kind="tradesman" time="11:52" text="V sobotu se stavím." />
      </StorySection>
    </StoryPage>
  ),
};

/** Bubliny pod sebou jako v místnosti (17a): zákazník zleva, Bára za tebe a ty zprava; dlouhá zpráva nejvýš 85 % šířky. */
export const Room: Story = {
  name: 'Místnost pod sebou',
  render: () => (
    <View style={styles.room}>
      <Bubble
        kind="customer"
        name={horakova.name}
        personId={horakova.personId}
        channel="storefront"
        time="út 9:38"
        text="Dobrý den, šlo by to i v chodbě? Je tam stejná podlaha."
      />
      <Bubble kind="assistant" assistantName="Bára" channel="storefront" time="út 9:41" text="Dobrý den, ano, pan Hájek chodbu v sobotu doměří." />
      <Bubble kind="tradesman" channel="sms" time="út 12:10" text="V sobotu se stavím kolem desáté." />
      <Bubble kind="toAssistant" text="Pošli Dvořákovi, že můžu od prvního." voice={{ seconds: 6 }} />
    </View>
  ),
};

export const Channels: Story = {
  name: 'Kanály zpráv',
  render: () => (
    <StoryPage>
      <StorySection title="Zprávy od zákazníka" layout="column">
        {(Object.keys(channelKinds) as ChannelName[]).map((channel) => (
          <Bubble key={channel} kind="customer" name={horakova.name} personId={horakova.personId} channel={channel} time="11:40" text="Platí zítřejší termín?" />
        ))}
      </StorySection>
    </StoryPage>
  ),
};

export const Playground: Story = { name: 'Jedna bublina' };

const styles = StyleSheet.create({ room: { gap: spacing.ml } });
