import { afterEach, expect, it, vi } from 'vitest';
import { readableOf, renderNative, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { PriceListItemRow } from './item/PriceListItemRow';
import { RuleNote } from './rule/RuleNote';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);

afterEach(unmountAll);

it('položka ceníku ukáže název, kolikrát se použila a cenu s jednotkou, jak je dostala', async () => {
  const item = await renderNative(<PriceListItemRow state="priced" name="Pokládka vinylu" detail="použito 14× · naposledy dnes" price="350" unit="Kč/m²" />);

  expect(textsOf(item)).toEqual(['Pokládka vinylu', 'použito 14× · naposledy dnes', '350 Kč/m²']);
});

it('čtečka přečte položku jako celek, v pořadí jako na obrazovce', async () => {
  const item = await renderNative(<PriceListItemRow state="priced" name="Lišty" detail="použito 9×" price="120" unit="Kč/m" />);

  expect(readableOf(item).map((node) => node.props.accessibilityLabel)).toEqual(['Lišty, použito 9×, 120 Kč/m']);
});

it('položka bez ceny místo ceny řekne „řekni Báře“ a čtečka to přečte s důvodem', async () => {
  const item = await renderNative(<PriceListItemRow state="missing" name="Vyrovnání podkladu" detail="na fotce nečitelné" />);

  expect(textsOf(item)).toEqual(['Vyrovnání podkladu', 'na fotce nečitelné', 'řekni Báře']);
  expect(readableOf(item).map((node) => node.props.accessibilityLabel)).toEqual(['Vyrovnání podkladu, na fotce nečitelné, řekni Báře']);
});

it('dohoda ukáže větu v uvozovkách a odkud ji Bára zná; čtečka je přečte spolu', async () => {
  const rule = await renderNative(<RuleNote sentence="Práci počítám do celé hodiny nahoru." origin="naučila se 29. 10. u Svobody" />);

  expect(textsOf(rule)).toEqual(['„Práci počítám do celé hodiny nahoru.“', 'naučila se 29. 10. u Svobody']);
  expect(readableOf(rule).map((node) => node.props.accessibilityLabel)).toEqual(['Práci počítám do celé hodiny nahoru. naučila se 29. 10. u Svobody']);
});
