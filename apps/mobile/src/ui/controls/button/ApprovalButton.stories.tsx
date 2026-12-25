import type { Meta, StoryObj } from '@storybook/react-native';
import { allowanceLabels } from '@/text/autonomyAreas';
import { ApprovalButton } from './ApprovalButton';

const onPress = () => undefined;
const menu = {
  explanation: 'Volbou níž návrh potvrdíš a povolíš celou oblast „Termíny“ pro vybrané zákazníky. Když to budeš chtít zrušit, řekni to Báře.',
  choices: Object.values(allowanceLabels).map((label) => ({ label, onPress })),
};

const meta = {
  title: 'Ovládání/Potvrdit',
  component: ApprovalButton,
  args: { label: 'Potvrdit', onPress },
} satisfies Meta<typeof ApprovalButton>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Plain: Story = { name: 'Bez povolení' };
export const Customer: Story = { name: 'Příště se neptat', args: { menu } };
export const Everyone: Story = { name: 'Bez zákazníka', args: { menu: { ...menu, choices: [{ label: allowanceLabels.everyone, onPress }] } } };
export const Sending: Story = { name: 'Odesílání', args: { menu, busy: true } };
