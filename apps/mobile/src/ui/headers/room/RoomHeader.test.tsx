import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '../../../testSupport/nativeMock';
import { buttonNamed, readableOf, renderNative, tap, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { RoomHeader } from './RoomHeader';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../../../testSupport/nativeMock')).svgMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const horakova = { personId: '0192f0c1-7a3e-7000-8000-000000000003', name: 'Jana Horáková', initial: 'H' };

it('pilulka Báry vrátí zpět a čtečka ji přečte jako tlačítko s tím, kam vede', async () => {
  const back = vi.fn();
  const header = await renderNative(<RoomHeader back={{ label: 'Zpět k Báře', title: 'Bára', onPress: back }} person={horakova} context="Místnost · zúženo na Podlaha 2026" />);

  await tap(buttonNamed(header, 'Zpět k Báře'));

  expect(back).toHaveBeenCalledTimes(1);
});

it('ukáže jméno a řádku o místnosti; čtečka je přečte jako nadpis jednou, kouli a avatar přeskočí', async () => {
  const header = await renderNative(<RoomHeader back={{ label: 'Zpět k Báře', title: 'Bára', onPress: vi.fn() }} person={horakova} context="Místnost · zúženo na Podlaha 2026" />);

  expect(textsOf(header)).toEqual(['Bára', 'H', 'Jana Horáková', 'Místnost · zúženo na Podlaha 2026']);
  expect(readableOf(header).map((node) => [node.props.accessibilityRole, node.props.accessibilityLabel])).toEqual([
    ['header', 'Jana Horáková, Místnost · zúženo na Podlaha 2026'],
  ]);
});
