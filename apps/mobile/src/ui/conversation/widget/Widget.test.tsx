import { act } from 'react';
import { Text } from 'react-native';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem, setReduceMotion } from '@/testSupport/nativeMock';
import { buttonNamed, byType, readableOf, renderNative, tap, textsOf, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { Widget } from './Widget';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

/** Číslo, které by teď vykreslila nativní strana (hodnota animace, nebo obyčejné číslo). */
const now = (value: unknown) => (typeof value === 'object' && value !== null && 'current' in value ? value.current : value);

/** Jak karta a záře právě vypadají: viditelnost, posun, zmenšení a síla záře. */
const arrivalLook = (widget: TestInstance) => {
  const [card, glow] = byType(widget, 'Animated.View').map((node) => Object.assign({}, ...[node.props.style].flat()));
  const [lift, scale] = card.transform;

  return { visible: now(card.opacity), lift: now(lift.translateY), scale: now(scale.scale), glow: now(glow.opacity) };
};

/** Karta stojí na místě, je celá vidět a nezáří. */
const atRest = { visible: 1, lift: 0, scale: 1, glow: 0 };

const email = { text: { title: 'E-mail pro Svobodu', body: 'Dobrý den, posílám fakturu za pokládku…' } };

it('ťuknutí na schválení pod kartou zavolá jeho akci', async () => {
  const onPress = vi.fn();
  const widget = await renderNative(<Widget kind="card" content={email} approval={{ label: 'Pošli e-mail', onPress }} />);

  await tap(buttonNamed(widget, 'Pošli e-mail'));

  expect(onPress).toHaveBeenCalledOnce();
});

it('vypnuté schválení ťuknutí nepustí', async () => {
  const onPress = vi.fn();
  const widget = await renderNative(<Widget kind="card" content={email} approval={{ label: 'Pošli e-mail', onPress, disabled: true }} />);

  await tap(buttonNamed(widget, 'Pošli e-mail'));

  expect(onPress).not.toHaveBeenCalled();
});

it('odpověď pod widgetem pošle obrazovce, kterou si vybral', async () => {
  const onReply = vi.fn();
  const widget = await renderNative(<Widget kind="card" content={email} replies={{ options: [{ label: 'Ještě ne.' }], onReply }} />);

  await tap(buttonNamed(widget, 'Ještě ne.'));

  expect(onReply).toHaveBeenCalledExactlyOnceWith({ label: 'Ještě ne.' });
});

it('„Vrátit“ ve stopě zavolá vrácení', async () => {
  const onUndo = vi.fn();
  const widget = await renderNative(<Widget kind="trace" content={{ text: 'Svoboda · faktura vystavena', onUndo }} />);

  await tap(buttonNamed(widget, 'Vrátit'));

  expect(onUndo).toHaveBeenCalledOnce();
});

it('stopa toho, co už vrátit nejde, „Vrátit“ nemá', async () => {
  const widget = await renderNative(<Widget kind="trace" content={{ text: 'Svoboda · faktura odeslána' }} />);

  expect(buttonNamed(widget, 'Vrátit')).toBeUndefined();
  expect(textsOf(widget)).toEqual(['Svoboda · faktura odeslána']);
});

it('karta ukáže obsah ze vstupu: hlavičku s odznakem, řádky a součet', async () => {
  const rows = [<Text key="vinyl">Pokládka vinylu</Text>, <Text key="work">Práce</Text>];
  const content = { header: { icon: 'receipt' as const, title: 'Faktura 2026-042', badge: 'draft' as const }, rows, total: { label: 'Celkem', value: '15 130 Kč' } };

  const widget = await renderNative(<Widget kind="card" content={content} />);

  expect(textsOf(widget)).toEqual(['Faktura 2026-042', 'Koncept', 'Pokládka vinylu', 'Práce', 'Celkem', '15 130 Kč']);
  expect(readableOf(widget).map((node) => node.props.accessibilityLabel)).toContain('Celkem 15 130 Kč');
});

it('karta s textem ukáže nadpis a ukázku, tichá varianta svou větu', async () => {
  expect(textsOf(await renderNative(<Widget kind="card" content={email} />))).toEqual(['E-mail pro Svobodu', 'Dobrý den, posílám fakturu za pokládku…']);
  expect(textsOf(await renderNative(<Widget kind="quiet" content={{ text: 'Dvořákovi jsem psala o koupelně, správně je podlaha.' }} />))).toEqual([
    'Dvořákovi jsem psala o koupelně, správně je podlaha.',
  ]);
});

it('s „Omezit pohyb“ widget při příchodu rovnou stojí na místě, vidět a bez záře', async () => {
  nativeSystem.reduceMotion = true;
  const widget = await renderNative(<Widget kind="card" content={email} arriving />);

  expect(nativeSystem.timings).toBe(0);
  expect(arrivalLook(widget)).toEqual(atRest);
});

it('bez „Omezit pohyb“ widget při příchodu jednou vyjede a zazáří', async () => {
  const widget = await renderNative(<Widget kind="card" content={email} arriving />);

  expect(nativeSystem.transitions.size).toBe(2);
  expect(arrivalLook(widget).glow).toBeGreaterThan(0);
});

it('widget, který nepřichází (starší v rozhovoru), stojí v klidu', async () => {
  const widget = await renderNative(<Widget kind="card" content={email} />);

  expect(nativeSystem.timings).toBe(0);
  expect(arrivalLook(widget)).toEqual(atRest);
});

it('zapnutí „Omezit pohyb“ uprostřed příchodu animaci zastaví a kartu ukáže v klidu', async () => {
  const widget = await renderNative(<Widget kind="card" content={email} arriving />);
  await act(async () => setReduceMotion(true));

  expect(nativeSystem.transitions.size).toBe(0);
  expect(arrivalLook(widget)).toEqual(atRest);
});

it('vypnutí a zapnutí pohybu za běhu příchod nezopakuje', async () => {
  await renderNative(<Widget kind="card" content={email} arriving />);
  await act(async () => setReduceMotion(true));
  await act(async () => setReduceMotion(false));

  expect(nativeSystem.timings).toBe(2);
});

const HINT = 'Připne kartu k tvé odpovědi.';

/** Rám, který jde ťuknutím připojit k odpovědi: tlačítko s nápovědou. */
const attachFrame = (widget: TestInstance) => touchableOf(widget).find((node) => node.props.accessibilityRole === 'button' && node.props.accessibilityHint === HINT);

it('rám, který jde připojit k odpovědi, je pro čtečku tlačítko s nápovědou a ťuknutí ho připojí', async () => {
  const onPress = vi.fn();
  const widget = await renderNative(<Widget kind="card" content={email} attachment={{ attached: false, onPress, hint: HINT }} approval={{ label: 'Pošli e-mail', onPress: vi.fn() }} />);

  expect(attachFrame(widget)?.props.accessibilityState).toEqual({ selected: false, disabled: false });
  await tap(attachFrame(widget));

  expect(onPress).toHaveBeenCalledOnce();
  expect(buttonNamed(widget, 'Pošli e-mail')).toBeDefined();
});

it('připojený rám to čtečce řekne stavem a vypnutý ťuknutí nepustí', async () => {
  const onPress = vi.fn();
  const widget = await renderNative(<Widget kind="card" content={email} attachment={{ attached: true, onPress, hint: HINT, disabled: true }} />);

  expect(attachFrame(widget)?.props.accessibilityState).toEqual({ selected: true, disabled: true });
  await tap(attachFrame(widget));

  expect(onPress).not.toHaveBeenCalled();
});

it('bez připojení k odpovědi rám tlačítko není', async () => {
  const widget = await renderNative(<Widget kind="card" content={email} />);

  expect(touchableOf(widget).filter((node) => node.props.accessibilityRole === 'button')).toEqual([]);
});
