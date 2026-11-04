import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { barProps, renderBar, rerenderBar } from '../../../testSupport/askBar';
import { nativeSystem, resetNativeSystem, setReduceMotion } from '../../../testSupport/nativeMock';
import { byLabel, byType, textsOf, unmountAll, visibleToReaderOf } from '../../../testSupport/renderNative';
import type { VoiceStateName } from './voiceStates';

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
  byLabel(bar, 'Odeslat')?.props.onPress();

  expect(textsOf(bar)).toEqual(['pošli Dvořákovi že můžu od', ' ', 'prvního']);
  expect(props.onSend).toHaveBeenCalledTimes(1);
});

it('Hlasitost ukáže čas nahrávání a křížek nahrávání zruší', async () => {
  const props = barProps({ voice: 'level', ...recording, elapsedSeconds: 65 });
  const bar = await renderBar(props);
  byLabel(bar, 'Zrušit nahrávání')?.props.onPress();

  expect(textsOf(bar)).toEqual(['1:05']);
  expect(props.onCancelRecording).toHaveBeenCalledTimes(1);
});

it('Drž a mluv má viditelná tlačítka Zrušit a Zamknout, která zavolají své akce', async () => {
  const props = barProps({ voice: 'holdToTalk', ...recording });
  const bar = await renderBar(props);
  byLabel(bar, 'Zrušit nahrávání')?.props.onPress();
  byLabel(bar, 'Zamknout nahrávání')?.props.onPress();

  expect(textsOf(bar)).toEqual(['přetáhni a zruš']);
  expect(props.onCancelRecording).toHaveBeenCalledTimes(1);
  expect(props.onLockRecording).toHaveBeenCalledTimes(1);
});

it('vypnuté Drž a mluv zrušení ani zamknutí nepustí', async () => {
  const bar = await renderBar(barProps({ voice: 'holdToTalk', disabled: true }));

  for (const label of ['Zrušit nahrávání', 'Zamknout nahrávání']) {
    expect(byLabel(bar, label)?.props).toMatchObject({ disabled: true, accessibilityState: { disabled: true } });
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

it('čtečka ohlásí „Poslouchám“, když nahrávání začne, jednou za celé nahrávání, a „Rozumím“ po odeslání', async () => {
  const props = barProps();
  await renderBar(props);
  for (const voice of ['listening', 'level', 'holdToTalk', 'understood', 'idle', 'listening'] as const) {
    await rerenderBar({ ...props, voice, ...recording });
  }

  expect(nativeSystem.announcements).toEqual(['Poslouchám', 'Rozumím', 'Poslouchám']);
});

it('při nahrávání čtečka nečte kouli ani vlnku zvlášť, jen přepis a tlačítka', async () => {
  const bar = await renderBar(barProps({ voice: 'listening', ...recording }));
  const labels = visibleToReaderOf(bar).flatMap((node) => node.props.accessibilityLabel ?? []);

  expect(labels).toEqual(['Odeslat']);
});

it.each<VoiceStateName>(['listening', 'level', 'holdToTalk'])('%s: bez „Omezit pohyb“ se rámeček, kruh nebo koule hýbou', async (voice) => {
  await renderBar(barProps({ voice, ...recording }));

  expect(nativeSystem.loops.size).toBeGreaterThan(0);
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
