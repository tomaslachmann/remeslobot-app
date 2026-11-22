import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { CategoryTile } from '@/ui/drawer/category/CategoryTile';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { spacing } from '@/ui/theme';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { Widget } from './Widget';

const noop = () => undefined;

const invoice = {
  header: { icon: 'receipt' as const, title: 'Faktura 2026-042', badge: 'draft' as const },
  rows: [
    <ListRow key="vinyl" leading={<CategoryTile category="job" />} title="Pokládka vinylu" subtitle="24 m² × 350 Kč" trailing={{ kind: 'price', price: '8 400' }} />,
    <ListRow key="work" leading={<CategoryTile category="system" icon="clock" />} title="Práce" subtitle="4 h × 650 Kč" trailing={{ kind: 'price', price: '2 600' }} />,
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

/** Ťukni na kartu: připne se k odpovědi a orámuje, druhé ťuknutí ji pustí (7j, „ťukni a řekni“). */
export const Attach: Story = { name: 'Karta k odpovědi', render: () => <AttachAndRelease /> };

function AttachAndRelease() {
  const [attached, setAttached] = useState(false);
  const attachment = (state: boolean, onPress: () => void) => ({ attached: state, onPress, hint: 'Připne kartu k tvé odpovědi.' });

  return (
    <StoryPage>
      <StorySection title="Nevybraná" layout="column">
        <Widget kind="card" content={invoice} attachment={attachment(false, noop)} approval={{ label: 'Pošli e-mail', onPress: noop }} />
      </StorySection>
      <StorySection title="Vybraná k odpovědi" layout="column">
        <Widget kind="card" content={invoice} attachment={attachment(true, noop)} approval={{ label: 'Pošli e-mail', onPress: noop }} />
      </StorySection>
      <StorySection title="Vyzkoušej" layout="column">
        <Widget kind="card" content={email} attachment={attachment(attached, () => setAttached(!attached))} />
      </StorySection>
    </StoryPage>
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
