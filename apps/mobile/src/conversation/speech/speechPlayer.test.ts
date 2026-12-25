import { expect, it, vi } from 'vitest';
import { speechPlayer, type Playback } from './speechPlayer';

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

it('nativní přehrávač dostane URL s hlavičkou, přehraje i v tichém režimu a při zastavení uvolní zdroj', async () => {
  const remove = vi.fn();
  const play = vi.fn();
  const unsubscribe = vi.fn();
  const createAudioPlayer = vi.fn(() => ({ play, remove, addListener: () => ({ remove: unsubscribe }) }));
  const setAudioModeAsync = vi.fn();
  vi.doMock('expo-audio', () => ({ createAudioPlayer, setAudioModeAsync }));
  try {
    const { nativeSpeech } = await import('./speechPlayer');
    const player = speechPlayer(nativeSpeech.prepare, vi.fn());
    await player.play(source);
    expect(setAudioModeAsync).toHaveBeenCalledWith(expect.objectContaining({ playsInSilentMode: true, shouldPlayInBackground: false }));
    expect(createAudioPlayer).toHaveBeenCalledWith(source);
    expect(play).toHaveBeenCalledOnce();
    player.stop();
    expect(remove).toHaveBeenCalledOnce();
    expect(unsubscribe).toHaveBeenCalledOnce();
  } finally {
    vi.doUnmock('expo-audio');
  }
});
