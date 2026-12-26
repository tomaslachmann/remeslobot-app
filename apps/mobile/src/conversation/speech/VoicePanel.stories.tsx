import type { Meta, StoryObj } from '@storybook/react-native';
import { VoicePanel } from './VoicePanel';

const meta = {
  title: 'Rozhovor/Hlas odpovědi',
  component: VoicePanel,
  args: { state: 'playing', stop: () => undefined },
} satisfies Meta<typeof VoicePanel>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Speaking: Story = { name: 'Přehrávání' };
export const Preparing: Story = { name: 'Příprava', args: { state: 'loading' } };
export const Unavailable: Story = { name: 'Bez zvuku', args: { state: 'failed' } };
export const Blocked: Story = { name: 'Tvrdý strop útraty', args: { state: 'failed', blocked: 'Útrata za AI dosáhla tvrdého stropu. Začátkem dalšího měsíce se to samo vrátí.' } };
