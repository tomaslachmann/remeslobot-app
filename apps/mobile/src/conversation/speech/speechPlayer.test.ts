import { afterEach, expect, it, vi } from 'vitest';
import { speechPlayer, type Playback } from './speechPlayer';

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.doUnmock('expo-audio');
});

const source = { uri: 'https://voice.test/speech.wav', headers: { Authorization: 'Bearer test' } };

it('přerušení při přípravě zabrání pozdnímu startu', async () => {
  const start = vi.fn(() => () => {});
  const show = vi.fn();
  const player = speechPlayer(async () => start, show);
  const pending = player.play(source);
  player.stop();
  await pending;
  expect(start).not.toHaveBeenCalled();
  expect(show).toHaveBeenLastCalledWith('idle');
});

it('nová věta předchozí uvolní a ignoruje pozdní události', async () => {
  const stop = vi.fn();
  const show = vi.fn();
  const start = vi.fn((_source: unknown, _status: (state: Playback) => void) => stop);
  const player = speechPlayer(async () => start, show);
  await player.play(source);
  start.mock.calls[0]![1]('playing');
  await player.play(source);
  expect(stop).toHaveBeenCalledTimes(1);
  start.mock.calls[0]![1]('idle');
  expect(show).toHaveBeenLastCalledWith('loading');
  start.mock.calls[1]![1]('idle');
  expect(stop).toHaveBeenCalledTimes(2);
  expect(show).toHaveBeenLastCalledWith('idle');
});

it('selhání zvuku je stav přehrávače, další pokus zůstává dostupný', async () => {
  const show = vi.fn();
  const player = speechPlayer(async () => { throw new Error(); }, show);
  await player.play(source);
  expect(show).toHaveBeenLastCalledWith('failed');
  player.stop();
  expect(show).toHaveBeenLastCalledWith('idle');
});

it('čtení, které se neozve ani neskončí, po čase selže a uvolní zvuk', async () => {
  vi.useFakeTimers();
  const stop = vi.fn();
  const show = vi.fn();
  await speechPlayer(async () => () => stop, show).play(source);
  vi.advanceTimersByTime(139_999);
  expect(show).toHaveBeenLastCalledWith('loading');
  vi.advanceTimersByTime(1);
  expect(show).toHaveBeenLastCalledWith('failed');
  expect(stop).toHaveBeenCalledOnce();
});

type NativeStatus = { error: string | null; didJustFinish: boolean; playing: boolean };

async function playNative() {
  const remove = vi.fn();
  const play = vi.fn();
  const unsubscribe = vi.fn();
  const listeners: ((status: NativeStatus) => void)[] = [];
  const createAudioPlayer = vi.fn(() => ({
    play,
    remove,
    addListener: (_event: string, listener: (status: NativeStatus) => void) => {
      listeners.push(listener);

      return { remove: unsubscribe };
    },
  }));
  const setAudioModeAsync = vi.fn();
  vi.doMock('expo-audio', () => ({ createAudioPlayer, setAudioModeAsync }));
  const { nativeSpeech } = await import('./speechPlayer');
  const show = vi.fn();
  const player = speechPlayer(nativeSpeech.prepare, show);
  await player.play(source);
  const report = (status: Partial<NativeStatus>) => listeners[0]?.({ error: null, didJustFinish: false, playing: false, ...status });

  return { player, show, report, remove, play, unsubscribe, createAudioPlayer, setAudioModeAsync };
}

it('nativní přehrávač dostane URL s hlavičkou, přehraje i v tichém režimu a při zastavení uvolní zdroj', async () => {
  const { player, remove, play, unsubscribe, createAudioPlayer, setAudioModeAsync } = await playNative();

  expect(setAudioModeAsync).toHaveBeenCalledWith(expect.objectContaining({ playsInSilentMode: true, shouldPlayInBackground: false }));
  expect(createAudioPlayer).toHaveBeenCalledWith(source);
  expect(play).toHaveBeenCalledOnce();
  player.stop();
  expect(remove).toHaveBeenCalledOnce();
  expect(unsubscribe).toHaveBeenCalledOnce();
});

it.each<[string, Partial<NativeStatus>, Playback]>([
  ['konec věty', { didJustFinish: true }, 'idle'],
  ['chyba zvuku', { error: 'zdroj nejde přečíst' }, 'failed'],
])('%s v telefonu přehrávání ukončí a uvolní', async (_what, status, shown) => {
  const { show, report, remove } = await playNative();

  report({ playing: true });
  expect(show).toHaveBeenLastCalledWith('playing');
  report(status);

  expect(show).toHaveBeenLastCalledWith(shown);
  expect(remove).toHaveBeenCalledOnce();
});

it.each<[string, boolean, string, string | null]>([
  ['HTTPS', false, 'https://hlas.test/', 'https://hlas.test'],
  ['HTTP simulátoru při vývoji', true, 'http://localhost:8084', 'http://localhost:8084'],
  ['HTTP simulátoru ve vydané aplikaci', false, 'http://localhost:8084', null],
  ['HTTP na cizí adresu', true, 'http://hlas.test', null],
  ['adresa, která simulátorem jen začíná', true, 'http://localhost.hlas.test', null],
  ['žádná adresa', true, '', null],
])('token aplikace nejde po nešifrované síti: %s', async (_what, development, address, url) => {
  vi.stubGlobal('__DEV__', development);
  vi.stubEnv('EXPO_PUBLIC_VOICE_URL', address);
  vi.resetModules();

  expect((await import('./speechPlayer')).nativeSpeech.url).toBe(url);
});
