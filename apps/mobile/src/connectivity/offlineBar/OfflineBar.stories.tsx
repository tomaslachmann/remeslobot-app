import type { Meta, StoryObj } from '@storybook/react-native';
import { OfflineNotice } from './OfflineBar';

const meta = {
  title: 'Stavy/Lišta bez signálu',
  component: OfflineNotice,
  parameters: { layout: 'fullscreen' },
} satisfies Meta<typeof OfflineNotice>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Vzhled lišty; skutečný stav připojení příběh nemění. Výpadek se zkouší v režimu letadlo. */
export const Offline: Story = { name: 'Nejsi online' };
