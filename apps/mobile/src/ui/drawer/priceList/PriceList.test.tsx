import { afterEach, expect, it, vi } from 'vitest';
import { readableOf, renderNative, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { PriceListItemRow } from './item/PriceListItemRow';
import { RuleNote } from './rule/RuleNote';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);

afterEach(unmountAll);

it('položka ceníku ukáže název, jednotku a cenu vpravo, jak je dostala', async () => {
  const item = await renderNative(<PriceListItemRow name="Pokládka vinylu" unit="Kč / m²" price="350" />);

  expect(textsOf(item)).toEqual(['Pokládka vinylu', 'Kč / m²', '350']);
});

it('čtečka přečte položku jako celek: název, cenu a jednotku', async () => {
  const item = await renderNative(<PriceListItemRow name="Lišty" unit="Kč / m" price="120" />);

  expect(readableOf(item).map((node) => node.props.accessibilityLabel)).toEqual(['Lišty, 120 Kč / m']);
});

it('pravidlo ukáže větu v uvozovkách a odkud ho Bára zná; čtečka je přečte spolu', async () => {
  const rule = await renderNative(<RuleNote sentence="Práci počítám do celé hodiny nahoru." origin="naučila se 29. 10. u Svobody" />);

  expect(textsOf(rule)).toEqual(['„Práci počítám do celé hodiny nahoru.“', 'naučila se 29. 10. u Svobody']);
  expect(readableOf(rule).map((node) => node.props.accessibilityLabel)).toEqual(['Práci počítám do celé hodiny nahoru. naučila se 29. 10. u Svobody']);
});
