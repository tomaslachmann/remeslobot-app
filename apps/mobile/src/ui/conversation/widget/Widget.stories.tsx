import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { Button } from '../../controls/button/Button';
import { storyPeople } from '../../identity/stories/people';
import { colors, personColor, spacing } from '../../theme';
import { StoryPage, StorySection } from '../../stories/StorySection';
import { StoryRow } from './stories/StoryRow';
import { Widget } from './Widget';

const noop = () => undefined;
const job = personColor(storyPeople[0].personId);
const neutral = { background: colors.fill.surface, foreground: colors.text.ink };

const invoice = {
  header: { icon: 'receipt' as const, title: 'Faktura 2026-042', badge: 'draft' as const },
  rows: [
    <StoryRow key="vinyl" icon="hammer" tone={job} title="Pokládka vinylu" detail="24 m² × 350 Kč" value="8 400" />,
    <StoryRow key="work" icon="clock" tone={neutral} title="Práce" detail="4 h × 650 Kč" value="2 600" />,
  ],
  total: { label: 'Celkem', value: '15 130 Kč' },
};

const email = { text: { title: 'E-mail pro Svobodu', body: 'Dobrý den, posílám fakturu za pokládku…' } };

const meta = {
  title: 'Rozhovor/Widget',
  component: Widget,
  args: { kind: 'card', content: email },
} satisfies Meta<typeof Widget>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu „Widget“: karta faktury, příchod se schválením a odpovědí, tichá varianta a stopa. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: () => (
    <StoryPage>
      <StorySection title="Karta · hlavička, řádky, patička" layout="column">
        <Widget kind="card" content={invoice} />
      </StorySection>
      <StorySection title="Stav · příchod (záře)" layout="column">
        <Arrival />
      </StorySection>
      <StorySection title="Varianta · tichá (oprava, poznámka)" layout="column">
        <Widget kind="quiet" content={{ text: 'Dvořákovi jsem psala o koupelně, správně je podlaha.' }} />
      </StorySection>
      <StorySection title="Stopa · po schválení zůstane v rozhovoru" layout="column">
        <Widget kind="trace" content={{ text: 'Svoboda · faktura vystavena', onUndo: noop }} />
        <Widget kind="trace" content={{ text: 'Svoboda · e-mail doručen' }} />
      </StorySection>
    </StoryPage>
  ),
};

/** Příchod se dá přehrát znovu; s „Omezit pohyb“ karta stojí bez záře. */
function Arrival() {
  const [round, setRound] = useState(0);

  return (
    <View style={styles.arrival}>
      <Widget
        key={round}
        kind="card"
        content={email}
        arriving
        approval={{ label: 'Pošli e-mail', onPress: noop }}
        replies={{ options: [{ label: 'Ještě ne.' }], onReply: noop }}
      />
      <Button variant="link" label="Přehrát příchod" onPress={() => setRound(round + 1)} />
    </View>
  );
}

/** Ťukni na schválení: karta se složí do stopy, „Vrátit“ ji vrátí zpátky. */
export const Approve: Story = { name: 'Schval a vrať', render: () => <ApproveAndUndo /> };

function ApproveAndUndo() {
  const [approved, setApproved] = useState(false);

  return approved ? (
    <Widget kind="trace" content={{ text: 'Svoboda · e-mail odeslán', onUndo: () => setApproved(false) }} />
  ) : (
    <Widget kind="card" content={email} arriving approval={{ label: 'Pošli e-mail', onPress: () => setApproved(true) }} />
  );
}

const styles = StyleSheet.create({ arrival: { gap: spacing.s } });
