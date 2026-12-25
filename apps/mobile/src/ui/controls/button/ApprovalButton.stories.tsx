import type { Meta, StoryObj } from '@storybook/react-native';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { allowanceLabels, autonomyAreas } from '@/text/autonomyAreas';
import { ApprovalButton } from './ApprovalButton';

const onPress = () => undefined;
const menu = {
  explanation: proposalTexts.allowance(autonomyAreas['appointments'] ?? ''),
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
export const Closed: Story = { name: 'Zavřené', args: { menu } };
export const Expanded: Story = { name: 'Rozbalené', args: { menu, testOnly_expanded: true } };
export const Everyone: Story = { name: 'Rozbalené bez zákazníka', args: { menu: { ...menu, choices: [{ label: allowanceLabels.everyone, onPress }] }, testOnly_expanded: true } };
export const Sending: Story = { name: 'Odesílání', args: { menu, busy: true, testOnly_expanded: true } };
