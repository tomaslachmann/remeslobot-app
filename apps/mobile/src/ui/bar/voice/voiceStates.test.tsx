import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { barProps, renderBar, rerenderBar } from '../../../testSupport/askBar';
import { nativeSystem, resetNativeSystem, setReduceMotion } from '../../../testSupport/nativeMock';
import { buttonNamed, byType, renderNative, tap, textsOf, touchableOf, unmountAll, visibleToReaderOf } from '../../../testSupport/renderNative';
import { voiceStateNames, voiceStates, type VoiceStateName } from './voiceStates';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../../../testSupport/nativeMock')).svgMock);
vi.mock('../../icon/Icon', async () => (await import('../../../testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const recording = { transcript: { settled: 'pošli Dvořákovi že můžu od', tentative: 'prvního' }, level: 0.6, elapsedSeconds: 6 };

/** Popisky tlačítek, ke kterým se čtečka dostane. */
const buttonsOf = (bar: Awaited<ReturnType<typeof renderBar>>) =>
  visibleToReaderOf(bar)
    .filter((node) => node.props.accessibilityRole === 'button')
    .map((node) => node.props.accessibilityLabel);

it('Poslouchám ukáže živý přepis i s nejistým posledním slovem a šipka nahrávání odešle', async () => {
  const props = barProps({ voice: 'listening', ...recording });
  const bar = await renderBar(props);
  await tap(buttonNamed(bar, 'Odeslat'));

  expect(textsOf(bar)).toEqual(['pošli Dvořákovi že můžu od', ' ', 'prvního']);
  expect(props.onSend).toHaveBeenCalledTimes(1);
});

it('Hlasitost ukáže čas nahrávání a křížek nahrávání zruší', async () => {
  const props = barProps({ voice: 'level', ...recording, elapsedSeconds: 65 });
  const bar = await renderBar(props);
  await tap(buttonNamed(bar, 'Zrušit nahrávání'));

  expect(textsOf(bar)).toEqual(['1:05']);
  expect(props.onCancelRecording).toHaveBeenCalledTimes(1);
});

it('Drž a mluv má viditelná tlačítka Zrušit a Zamknout, která zavolají své akce', async () => {
  const props = barProps({ voice: 'holdToTalk', ...recording });
  const bar = await renderBar(props);
  await tap(buttonNamed(bar, 'Zrušit nahrávání'));
  await tap(buttonNamed(bar, 'Zamknout nahrávání'));

  expect(textsOf(bar)).toEqual(['přetáhni a zruš']);
  expect(props.onCancelRecording).toHaveBeenCalledTimes(1);
  expect(props.onLockRecording).toHaveBeenCalledTimes(1);
});

it.each(voiceStateNames)('vypnutá lišta ve stavu %s nepustí žádné tlačítko a čtečka řekne, že jsou nedostupná', async (voice) => {
  const bar = await renderBar(barProps({ voice, ...recording, disabled: true }));
  const buttons = visibleToReaderOf(bar).filter((node) => node.props.accessibilityRole === 'button');

  expect(buttons.length).toBeGreaterThan(0);
  for (const button of buttons) {
    expect(button.props).toMatchObject({ disabled: true, accessibilityState: { disabled: true } });
  }
});

it.each<[VoiceStateName, string[]]>([
  ['idle', ['Mluvit']],
  ['listening', ['Odeslat']],
  ['level', ['Zrušit nahrávání', 'Odeslat']],
  ['holdToTalk', ['Zamknout nahrávání', 'Zrušit nahrávání']],
  ['understood', ['Mluvit']],
])('lišta přepne vzhled podle stavu hlasu: %s má tlačítka %j', async (voice, buttons) => {
  const bar = await renderBar(barProps());
  await rerenderBar(barProps({ voice, ...recording }));

  expect(buttonsOf(bar)).toEqual(buttons);
});

it('Rozumím vrátí lištu do klidu: pole „Zeptej se Báry…“ bez přepisu', async () => {
  const bar = await renderBar(barProps({ voice: 'understood', ...recording }));

  expect(byType(bar, 'TextInput')[0].props.placeholder).toBe('Zeptej se Báry…');
  expect(textsOf(bar)).toEqual([]);
});

it('během nahrávání čtečka nic neohlásí (mluvila by do nahrávky), po odeslání ohlásí „Rozumím“', async () => {
  const props = barProps();
  await renderBar(props);
  for (const voice of ['listening', 'level', 'holdToTalk', 'understood', 'idle', 'listening'] as const) {
    await rerenderBar({ ...props, voice, ...recording });
  }

  expect(nativeSystem.announcements).toEqual(['Rozumím']);
});

it.each<[VoiceStateName, string[]]>([
  ['listening', ['Odeslat']],
  ['level', ['Zrušit nahrávání', 'Odeslat']],
  ['holdToTalk', ['Zamknout nahrávání', 'Zrušit nahrávání']],
])('%s: čtečka nečte kouli, kruh ani vlnku zvlášť, jen tlačítka %j', async (voice, buttons) => {
  const bar = await renderBar(barProps({ voice, ...recording }));
  const labels = visibleToReaderOf(bar).flatMap((node) => node.props.accessibilityLabel ?? []);

  expect(labels).toEqual(buttons);
});

it.each(voiceStateNames)('%s: prosvícení spodku nechytá dotyk ani čtečku, dotyk projde k rozhovoru', async (voice) => {
  const { Backdrop } = voiceStates[voice];
  const backdrop = await renderNative(<Backdrop />);

  expect(touchableOf(backdrop)).toEqual([]);
  expect(visibleToReaderOf(backdrop)).toEqual([]);
});

it.each<VoiceStateName>(['listening', 'level', 'holdToTalk'])('%s: bez „Omezit pohyb“ se rámeček, kruh nebo koule hýbou', async (voice) => {
  await renderBar(barProps({ voice, ...recording }));

  expect(nativeSystem.loops.size).toBeGreaterThan(0);
});

it('Hlasitost: bez „Omezit pohyb“ kmitá každý sloupek vlnky sám, ne jen první', async () => {
  const bar = await renderBar(barProps({ voice: 'level', ...recording }));
  const waveBars = byType(bar, 'Animated.View').filter((node) => node.parent?.props.accessibilityElementsHidden);

  expect(waveBars.length).toBeGreaterThan(1);
  expect(nativeSystem.loops.size).toBeGreaterThanOrEqual(waveBars.length);
});

it.each<VoiceStateName>(['listening', 'level', 'holdToTalk'])('%s: s „Omezit pohyb“ se nic nehýbe', async (voice) => {
  nativeSystem.reduceMotion = true;
  await renderBar(barProps({ voice, ...recording }));

  expect(nativeSystem.loops.size).toBe(0);
});

it('zapnutí „Omezit pohyb“ za nahrávání všechno zastaví', async () => {
  await renderBar(barProps({ voice: 'listening', ...recording }));
  await act(async () => setReduceMotion(true));

  expect(nativeSystem.loops.size).toBe(0);
});
