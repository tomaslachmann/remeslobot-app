import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, View } from 'react-native';
import { spacing } from '@/ui/theme';
import { StorySection } from '@/ui/stories/StorySection';
import { DrawerTile } from './DrawerTile';

const noop = () => undefined;

const meta = {
  title: 'Šuplík/Dlaždice části',
  component: DrawerTile,
  args: { icon: 'coinsLine', title: 'Peníze', count: 'dluží 2 375', attention: true, onPress: noop },
} satisfies Meta<typeof DrawerTile>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Části Šuplíku z návrhu „Dlaždice kategorie“; tečku mají jen Peníze (dluh). */
const parts = [
  { icon: 'usersLine', title: 'Lidé', count: '24 lidí' },
  { icon: 'hammerLine', title: 'Zakázky', count: '3 rozdělané' },
  { icon: 'receiptLine', title: 'Doklady', count: '62 dokladů' },
  { icon: 'coinsLine', title: 'Peníze', count: 'dluží 2 375', attention: true },
  { icon: 'calendarCheckLine', title: 'Dny', count: 'od března' },
  { icon: 'notepadLine', title: 'Zápisník', count: '4 otevřené' },
  { icon: 'tagLine', title: 'Ceník', count: '14 položek' },
  { icon: 'handshakeLine', title: 'Dohody', count: '1 čeká na ano' },
  { icon: 'notebookLine', title: 'Co udělala Bára', count: 'deník kroků' },
] as const;

/** Jako v návrhu: mřížka tří sloupců, tečka jen tam, kde se něco děje. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: () => (
    <StorySection title="Dlaždice kategorie" layout="column">
      <View style={styles.grid}>
        {parts.map((part) => (
          <View key={part.title} style={styles.cell}>
            <DrawerTile {...part} onPress={noop} />
          </View>
        ))}
      </View>
    </StorySection>
  ),
};

export const Playground: Story = { name: 'Jedna dlaždice' };

/** Dlaždice, která zatím nemá kam vést: jen se čte. */
export const Readable: Story = { name: 'Jen ke čtení', args: { onPress: undefined } };

const styles = StyleSheet.create({
  grid: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.s },
  cell: { flexBasis: '30%', flexGrow: 1 },
});
