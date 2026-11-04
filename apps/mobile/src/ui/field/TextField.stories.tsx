import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, View } from 'react-native';
import { spacing } from '../theme';
import { TextField } from './TextField';

const meta = { title: 'Ovládání/Pole', component: TextField, args: { label: 'Telefonní číslo' } } satisfies Meta<typeof TextField>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Prázdné s nápovědou a vyplněné; aktivní okraj ukáže ťuknutí do pole. */
export const Stavy: Story = {
  render: (args) => (
    <View style={styles.column}>
      <TextField {...args} placeholder="777 123 456" keyboardType="phone-pad" />
      <TextField {...args} defaultValue="777 123 456" keyboardType="phone-pad" />
    </View>
  ),
};

const styles = StyleSheet.create({ column: { gap: spacing.xl } });
