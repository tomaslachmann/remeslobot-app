import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '@/ui/stories/StorySection';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { PriceListItemRow } from './item/PriceListItemRow';
import { RuleNote } from './rule/RuleNote';

const meta = {
  title: 'Šuplík/Ceník a dohoda',
} satisfies Meta;

export default meta;

type Story = StoryObj;

/**
 * Jako na obrazovce 11f: položky s podtrženou cenou a jednotkou, položka bez ceny v tónu
 * Pozor a pod ceníkem dohoda s původem (návrh „Ceník a pravidlo“).
 */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: () => (
    <StorySection title="Ceník a dohoda" layout="column">
      <RowGroup>
        <PriceListItemRow state="priced" name="Pokládka vinylu" detail="použito 14× · naposledy dnes" price="350" unit="Kč/m²" />
        <PriceListItemRow state="priced" name="Lišty" detail="použito 9×" price="120" unit="Kč/m" />
        <PriceListItemRow state="priced" name="Práce" detail="použito 22×" price="650" unit="Kč/h" />
        <PriceListItemRow state="missing" name="Vyrovnání podkladu" detail="na fotce nečitelné" />
      </RowGroup>
      <RuleNote sentence="Práci počítám do celé hodiny nahoru." origin="naučila se 29. 10. u Svobody" />
    </StorySection>
  ),
};
