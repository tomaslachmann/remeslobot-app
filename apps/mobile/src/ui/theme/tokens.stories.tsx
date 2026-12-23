import type { Meta, StoryObj } from '@storybook/react-native';
import { Contrast } from './stories/Contrast';
import { Palette } from './stories/Palette';
import { Sizes } from './stories/Sizes';
import { TypeScale } from './stories/TypeScale';

/** Tokeny návrhu: paleta po rolích, typografická škála, velikosti a kontrast. */
const meta = { title: 'Tokeny', component: Palette } satisfies Meta<typeof Palette>;

export default meta;

type Story = StoryObj<typeof meta>;

export const ColorPalette: Story = { name: 'Paleta' };

export const Typography: Story = { name: 'Písmo', render: () => <TypeScale /> };

export const SizeScale: Story = { name: 'Velikosti', render: () => <Sizes /> };

export const ContrastCheck: Story = { name: 'Kontrast', render: () => <Contrast /> };
