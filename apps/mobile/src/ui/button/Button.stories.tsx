import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, View } from 'react-native';
import { spacing } from '../theme';
import { Button } from './Button';
import { buttonVariants, type ButtonVariantName } from './buttonVariants';

const meta = { title: 'Ovládání/Tlačítko', component: Button, args: { label: 'Pošli za mě', onPress: () => undefined } } satisfies Meta<
  typeof Button
>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Každá varianta z registru v klidu, zaneprázdněná a vypnutá (stisk ukáže ťuknutí). */
export const Varianty: Story = {
  render: (args) => (
    <View style={styles.column}>
      {(Object.keys(buttonVariants) as ButtonVariantName[]).map((variant) => (
        <View key={variant} style={styles.column}>
          <Button {...args} variant={variant} />
          <Button {...args} variant={variant} busy />
          <Button {...args} variant={variant} disabled />
        </View>
      ))}
    </View>
  ),
};

export const Primary: Story = { args: { variant: 'primary' } };

export const Secondary: Story = { args: { variant: 'secondary', label: 'Už mám účet' } };

const styles = StyleSheet.create({ column: { gap: spacing.sm } });
