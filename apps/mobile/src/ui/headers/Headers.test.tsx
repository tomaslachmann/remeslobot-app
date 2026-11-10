import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, readableOf, renderNative, tap, textsOf, touchableOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { ConversationHeader } from './conversation/ConversationHeader';
import { DetailHeader } from './detail/DetailHeader';
import { PageHeader } from './page/PageHeader';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const headersOf = (container: Awaited<ReturnType<typeof renderNative>>) =>
  visibleToReaderOf(container)
    .filter((node) => node.props.accessibilityRole === 'header')
    .flatMap((node) => node.children);
const buttonsOf = (container: Awaited<ReturnType<typeof renderNative>>) => touchableOf(container).filter((node) => node.props.accessibilityRole === 'button');

it('hlavička rozhovoru ukáže Báru se slovem stavu a pilulka Šuplík ho otevře', async () => {
  const openDrawer = vi.fn();
  const header = await renderNative(<ConversationHeader baraState="speaking" action={{ kind: 'drawer', label: 'Šuplík', onPress: openDrawer }} />);
  await tap(buttonNamed(header, 'Šuplík'));

  expect(readableOf(header).map((node) => node.props.accessibilityLabel)).toEqual(['Bára, mluví']);
  expect(byType(header, 'Icon').map((icon) => icon.props.name)).toEqual(['archive']);
  expect(openDrawer).toHaveBeenCalledTimes(1);
});

it('hlavička rozhovoru může místo Šuplíku mít pilulku Zpět, která vrátí zpět', async () => {
  const goBack = vi.fn();
  const header = await renderNative(<ConversationHeader baraState="silent" action={{ kind: 'back', label: 'Zpět k Báře', onPress: goBack }} />);
  await tap(buttonNamed(header, 'Zpět k Báře'));

  expect(byType(header, 'Icon').map((icon) => icon.props.name)).toEqual(['back']);
  expect(goBack).toHaveBeenCalledTimes(1);
});

it('hlavička stránky: pilulka Zpět nese název, kam se vracíš, a vrátí tam; čtečka ohlásí nadpis', async () => {
  const goBack = vi.fn();
  const header = await renderNative(<PageHeader title="Doklady" lead="62 faktur a nabídek od března." back={{ label: 'Zpět k Báře', onPress: goBack }} />);
  await tap(buttonNamed(header, 'Zpět k Báře'));

  expect(textsOf(header)).toEqual(['Zpět k Báře', 'Doklady', '62 faktur a nabídek od března.']);
  expect(headersOf(header)).toEqual(['Doklady']);
  expect(goBack).toHaveBeenCalledTimes(1);
});

it('hlavička stránky bez věty ukáže jen pilulku a nadpis; pilulka může nést kratší text, než čte čtečka', async () => {
  const goBack = vi.fn();
  const header = await renderNative(<PageHeader title="Lidé" back={{ label: 'Zpět do šuplíku', title: 'Šuplík', onPress: goBack }} />);
  await tap(buttonNamed(header, 'Zpět do šuplíku'));

  expect(textsOf(header)).toEqual(['Šuplík', 'Lidé']);
  expect(headersOf(header)).toEqual(['Lidé']);
  expect(goBack).toHaveBeenCalledTimes(1);
});

it('hlavička detailu ukáže avatar, jméno jako nadpis a kontext; obě akce zavolají každá svou', async () => {
  const [call, room] = [vi.fn(), vi.fn()];
  const header = await renderNative(
    <DetailHeader
      person={{ personId: '0192f0c1-7a3e-7000-8000-000000000003', name: 'Jana Horáková', initials: 'JH' }}
      context="Na Ořechovce 14 · od 2024"
      actions={[
        { label: 'Zavolat', icon: 'phone', onPress: call },
        { label: 'Do místnosti', icon: 'usersThree', onPress: room },
      ]}
    />,
  );
  await tap(buttonNamed(header, 'Zavolat'));
  await tap(buttonNamed(header, 'Do místnosti'));

  expect(headersOf(header)).toEqual(['Jana Horáková']);
  expect(readableOf(header).map((node) => node.props.accessibilityLabel)).toEqual(['Jana Horáková']);
  expect(textsOf(header)).toContain('Na Ořechovce 14 · od 2024');
  expect(call).toHaveBeenCalledTimes(1);
  expect(room).toHaveBeenCalledTimes(1);
});

it('hlavička detailu s jednou akcí má jen to tlačítko; bez akcí a bez kontextu jen avatar se jménem', async () => {
  const person = { personId: '0192f0c1-7a3e-7000-8000-000000000003', name: 'Jana Horáková', initials: 'JH' };
  const room = vi.fn();
  const one = await renderNative(<DetailHeader person={person} context="od 2024" actions={[{ label: 'Do místnosti', icon: 'usersThree', onPress: room }]} />);
  await tap(buttonNamed(one, 'Do místnosti'));

  expect(buttonsOf(one).map((node) => node.props.accessibilityLabel)).toEqual(['Do místnosti']);
  expect(room).toHaveBeenCalledTimes(1);

  const bare = await renderNative(<DetailHeader person={person} actions={[]} />);

  expect(buttonsOf(bare)).toEqual([]);
  expect(textsOf(bare)).toEqual(['JH', 'Jana Horáková']);
  expect(byType(bare, 'Text').filter((node) => node.children.length === 0)).toEqual([]);
});
