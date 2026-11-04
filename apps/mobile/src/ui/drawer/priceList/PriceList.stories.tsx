import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '../../stories/StorySection';
import { RowGroup } from '../rowGroup/RowGroup';
import { PriceListItemRow } from './item/PriceListItemRow';
import { RuleNote } from './rule/RuleNote';

const meta = {
  title: 'Šuplík/Ceník a pravidlo',
  component: PriceListItemRow,
  args: { name: 'Pokládka vinylu', unit: 'Kč / m²', price: '350' },
} satisfies Meta<typeof PriceListItemRow>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu „Ceník a pravidlo“: dvě položky ceníku a pravidlo s původem. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: (args) => (
    <StorySection title="Ceník a pravidlo" layout="column">
      <RowGroup>
        <PriceListItemRow {...args} />
        <PriceListItemRow name="Lišty" unit="Kč / m" price="120" />
      </RowGroup>
      <RuleNote sentence="Práci počítám do celé hodiny nahoru." origin="naučila se 29. 10. u Svobody" />
    </StorySection>
  ),
};
