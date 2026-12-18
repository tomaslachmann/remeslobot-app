import { QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import { Text } from 'react-native';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createQueryClient } from '@/query/createQueryClient';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem, setScreenFocused } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, readableOf, renderNative, rerenderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { BareDrawerSectionScreen, bareDrawerSection } from '@/testSupport/bareDrawerSection';
import { provideServices } from '@/testSupport/servicesMock';
import { idleQuestion } from '../search/ask/idleQuestion';
import type { DrawerSectionContentProps } from '../sections/drawerSection';
import { DrawerSectionScreen, DrawerSectionView } from './DrawerSectionScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

/** Každá přihrádka z kontraktu (`DrawerServiceProvider`) má obsah a zkouší ho její test v `sections/`; kostra se tu zkouší na přihrádce bez obsahu (`bareDrawerSection`). */
const names = ['notebook'];
const COMPANY = '0192f0c1-7a3e-7000-8000-0000000000c1';
const BACK = 'Zpět do šuplíku';
const WHOLE = { method: 'dismissTo', href: { pathname: '/(app)/companies/[company]/drawer/all', params: { company: COMPANY } } };

/** Přihrádka bez obsahu nad službami bez serveru: kostra sama nic nečte, služby potřebuje jen lišta hledání. */
const openBare = (name: string) => {
  provideServices(fakeServices(() => 'network').services);

  return renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <BareDrawerSectionScreen companyId={COMPANY} name={name} />
    </QueryClientProvider>,
  );
};
/** Přihrádka i s obsahem, který se bez serveru nenačte; kostra kolem něj je stejná. */
const open = (name: string) => {
  provideServices(fakeServices(() => 'network').services);

  return renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name={name} />
    </QueryClientProvider>,
  );
};
type Shown = Awaited<ReturnType<typeof open>>;
const headersOf = (screen: Shown) =>
  visibleToReaderOf(screen)
    .filter((node) => node.props.accessibilityRole === 'header')
    .flatMap((node) => node.children);

it.each(names)('přihrádka %s bez obsahu ukáže svůj název jako nadpis, bez věty pod ním, a prázdný stav z modulu jako jeden celek', async (name) => {
  const section = bareDrawerSection(name);
  const screen = await openBare(name);

  expect(headersOf(screen)).toEqual([section.title]);
  expect(textsOf(screen)).toEqual(['Šuplík', section.title, section.empty.title, section.empty.message]);
  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([`${section.empty.title}. ${section.empty.message}`]);
  expect(nativeSystem.navigations).toEqual([]);
});

it('pilulka zpět řekne čtečce, kam vede, a vede do celého šuplíku téže firmy, i když pod přihrádkou není; jen jednou', async () => {
  const screen = await openBare('notebook');

  await tap(buttonNamed(screen, BACK));
  await tap(buttonNamed(screen, BACK));

  expect(nativeSystem.navigations).toEqual([WHOLE]);
});

it('po návratu do přihrádky jde odejít znovu', async () => {
  const screen = await open('money');

  await tap(buttonNamed(screen, BACK));
  await act(async () => setScreenFocused(false));
  await act(async () => setScreenFocused(true));
  await tap(buttonNamed(screen, BACK));

  expect(nativeSystem.navigations).toEqual([WHOLE, WHOLE]);
});

it('přihrádka, kterou aplikace nezná, se neukáže a vrátí do celého šuplíku, jednou', async () => {
  const screen = await open('warehouse');

  expect(textsOf(screen)).toEqual([]);
  expect(visibleToReaderOf(screen)).toEqual([]);
  expect(byType(screen, 'TextInput')).toEqual([]);
  expect(nativeSystem.navigations).toEqual([WHOLE]);
});

it('přepínač pohledu kostra kreslí jen přihrádce, která ho deklaruje: začíná na první volbě a ťuknutí přepne', async () => {
  const section = bareDrawerSection('notebook');
  const toggle = { label: 'Řazení', useOptions: () => [{ value: 'name', label: 'A–Z' }, { value: 'recent', label: 'Naposledy' }] };
  const screen = await renderNative(<DrawerSectionView companyId={COMPANY} section={{ ...section, toggle }} question={idleQuestion} onBack={() => undefined} />);
  const chosen = () => byType(screen, 'Pressable').filter((node) => node.props.accessibilityRole === 'radio').map((node) => [node.props.accessibilityLabel, node.props.accessibilityState.checked]);

  expect(visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'radiogroup').map((node) => node.props.accessibilityLabel)).toEqual(['Řazení']);
  expect(chosen()).toEqual([['A–Z', true], ['Naposledy', false]]);

  await tap(byLabel(screen, 'Naposledy'));

  expect(chosen()).toEqual([['A–Z', false], ['Naposledy', true]]);
  expect(byType(await openBare('notebook'), 'Pressable').filter((node) => node.props.accessibilityRole === 'radio')).toEqual([]);
});

it('obsah z modulu nahradí prázdný stav kostry a dostane firmu a zvolený pohled', async () => {
  const section = bareDrawerSection('notebook');
  const toggle = { label: 'Řazení', useOptions: () => [{ value: 'name', label: 'A–Z' }, { value: 'recent', label: 'Naposledy' }] };
  const Content = ({ companyId, view }: DrawerSectionContentProps) => <Text>{`${companyId} ${view}`}</Text>;
  const screen = await renderNative(<DrawerSectionView companyId={COMPANY} section={{ ...section, toggle, Content }} question={idleQuestion} onBack={() => undefined} />);

  await tap(byLabel(screen, 'Naposledy'));

  expect(textsOf(screen)).toEqual(['Šuplík', section.title, 'A–Z', 'Naposledy', `${COMPANY} recent`]);
});

it('po změně firmy začne přepínač znovu na první volbě a obsah dostane novou firmu', async () => {
  const section = bareDrawerSection('notebook');
  const OTHER = '0192f0c1-7a3e-7000-8000-0000000000c2';
  const toggle = { label: 'Řazení', useOptions: () => [{ value: 'name', label: 'A–Z' }, { value: 'recent', label: 'Naposledy' }] };
  const Content = ({ companyId, view }: DrawerSectionContentProps) => <Text>{`${companyId} ${view}`}</Text>;
  const view = (companyId: string) => <DrawerSectionView companyId={companyId} section={{ ...section, toggle, Content }} question={idleQuestion} onBack={() => undefined} />;
  const screen = await renderNative(view(COMPANY));

  await tap(byLabel(screen, 'Naposledy'));
  await rerenderNative(view(OTHER));

  expect(textsOf(screen)).toEqual(['Šuplík', section.title, 'A–Z', 'Naposledy', `${OTHER} name`]);
});

it('lišta hledání v přihrádce přijme otázku; co se s ní stane, zkouší `search/DrawerSearch.test.tsx`', async () => {
  const field = byType(await openBare('notebook'), 'TextInput')[0];

  expect([field?.props.editable, field?.props.accessibilityState]).toEqual([true, { disabled: false }]);
});
