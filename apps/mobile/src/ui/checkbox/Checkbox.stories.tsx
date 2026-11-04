import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { spacing } from '../theme';
import { Checkbox } from './Checkbox';

const meta = {
  title: 'Ovládání/Zaškrtávátko',
  component: Checkbox,
  args: { label: 'Souhlasím s podmínkami služby', checked: false, onToggle: () => undefined },
} satisfies Meta<typeof Checkbox>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Nezaškrtnuté, zaškrtnuté a vypnuté; první jde přepnout ťuknutím. */
export const Stavy: Story = { render: (args) => <States label={args.label} /> };

function States({ label }: { label: string }) {
  const [checked, setChecked] = useState(false);

  return (
    <View style={styles.column}>
      <Checkbox label={label} checked={checked} onToggle={() => setChecked(!checked)} />
      <Checkbox label={label} checked onToggle={() => undefined} />
      <Checkbox label={label} checked={false} disabled onToggle={() => undefined} />
    </View>
  );
}

const styles = StyleSheet.create({ column: { gap: spacing.xs } });
