import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem, setScreenFocused } from '@/testSupport/nativeMock';
import { buttonNamed, byType, readableOf, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { drawerSection } from '../sections/drawerSections';
import { DrawerSectionScreen, DrawerSectionView } from './DrawerSectionScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

/** Devět přihrádek z kontraktu (`DrawerServiceProvider`). */
const names = ['people', 'jobs', 'documents', 'money', 'days', 'notebook', 'price_list', 'agreements', 'step_log'];
const COMPANY = '0192f0c1-7a3e-7000-8000-0000000000c1';
const BACK = 'Zpět do Šuplíku';
const WHOLE = { pathname: '/(app)/companies/[company]/drawer/all', params: { company: COMPANY } };

const open = (name: string) => renderNative(<DrawerSectionScreen companyId={COMPANY} name={name} />);
type Shown = Awaited<ReturnType<typeof open>>;
const headersOf = (screen: Shown) =>
  visibleToReaderOf(screen)
    .filter((node) => node.props.accessibilityRole === 'header')
    .flatMap((node) => node.children);

it.each(names)('přihrádka %s ukáže svůj název jako nadpis, bez věty pod ním, a prázdný stav z modulu jako jeden celek', async (name) => {
  const section = drawerSection(name);
  if (section === null) throw new Error(`Přihrádka ${name} není v registru.`);
  const screen = await open(name);

  expect(headersOf(screen)).toEqual([section.title]);
  expect(textsOf(screen)).toEqual(['Šuplík', section.title, section.empty.title, section.empty.message]);
  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([`${section.empty.title}. ${section.empty.message}`]);
  expect(nativeSystem.navigations).toEqual([]);
});

it('pilulka zpět řekne čtečce, kam vede, a vrátí do celého šuplíku jen jednou', async () => {
  const screen = await open('people');

  await tap(buttonNamed(screen, BACK));
  await tap(buttonNamed(screen, BACK));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('po návratu do přihrádky jde odejít znovu', async () => {
  const screen = await open('money');

  await tap(buttonNamed(screen, BACK));
  await act(async () => setScreenFocused(false));
  await act(async () => setScreenFocused(true));
  await tap(buttonNamed(screen, BACK));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }, { method: 'back' }]);
});

it('přihrádka, kterou aplikace nezná, se neukáže a vrátí do celého šuplíku, jednou', async () => {
  const screen = await open('warehouse');

  expect(textsOf(screen)).toEqual([]);
  expect(visibleToReaderOf(screen)).toEqual([]);
  expect(byType(screen, 'TextInput')).toEqual([]);
  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: WHOLE }]);
});

it('přepínač pohledu kostra zatím nekreslí, ani když ho modul deklaruje', async () => {
  const section = drawerSection('people');
  if (section === null) throw new Error('Přihrádka people není v registru.');
  const toggle = { label: 'Řazení', options: [{ value: 'name', label: 'A–Z' }, { value: 'recent', label: 'Naposledy' }] };
  const screen = await renderNative(<DrawerSectionView section={{ ...section, toggle }} onBack={() => undefined} />);

  expect(textsOf(screen)).toEqual(['Šuplík', section.title, section.empty.title, section.empty.message]);
});

it('lišta hledání v přihrádce zatím nic nepřijme', async () => {
  const field = byType(await open('notebook'), 'TextInput')[0];

  expect([field?.props.editable, field?.props.accessibilityState]).toEqual([false, { disabled: true }]);
});
