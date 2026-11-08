import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, View } from 'react-native';
import { spacing } from '@/ui/theme';
import { StorySection } from '@/ui/stories/StorySection';
import { identitySizeNames } from '@/ui/identity/identitySize';
import { BaraPresence } from '@/ui/identity/presence/BaraPresence';
import { Orb } from './Orb';
import { orbStateNames, orbStates } from './orbStates';

const meta = {
  title: 'Identita/Koule Báry',
  component: Orb,
  args: { size: 'large', state: 'speaking' },
  argTypes: { size: { control: 'select', options: identitySizeNames }, state: { control: 'select', options: orbStateNames } },
} satisfies Meta<typeof Orb>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu „Identita“: 96 / 48 / 40 / 18. */
export const Sizes: Story = {
  name: 'Velikosti',
  render: () => (
    <StorySection title="Koule Báry">
      {identitySizeNames.map((size) => (
        <Orb key={size} size={size} />
      ))}
    </StorySection>
  ),
};

/** Každý stav se slovem (8c) a koule 96 v tom stavu; hýbe se jen „mluví“. */
export const States: Story = {
  name: 'Stavy',
  render: () => (
    <View style={styles.column}>
      {orbStateNames.map((state) => (
        <View key={state} style={styles.state}>
          <Orb size="large" state={state} />
          <BaraPresence state={state} />
        </View>
      ))}
    </View>
  ),
};

/** Všechny velikosti ve všech stavech. */
export const Matrix: Story = {
  name: 'Velikosti × stavy',
  render: () => (
    <View style={styles.column}>
      {orbStateNames.map((state) => (
        <StorySection key={state} title={orbStates[state].word}>
          {identitySizeNames.map((size) => (
            <Orb key={size} size={size} state={state} />
          ))}
        </StorySection>
      ))}
    </View>
  ),
};

export const Playground: Story = { name: 'Jedna koule' };

const styles = StyleSheet.create({
  column: { gap: spacing.xxl },
  state: { flexDirection: 'row', alignItems: 'center', gap: spacing.xxl },
});
