import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Outbound } from './outbound.ts';

beforeEach(() => { vi.useFakeTimers(); });
afterEach(() => {
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

function speaker(audio: Outbound, id: string, source?: 'phrase') {
  const writer = audio.writer(id, source);
  const frames = (segmentId: number, count = 1) => {
    for (let i = 0; i < count; i++) writer.write({ kind: 'audio', responseId: id, segmentId, pcm: Buffer.alloc(640, segmentId) });
  };
  const end = (segmentId: number) => writer.write({ kind: 'segment_end', responseId: id, segmentId });
  return { ...writer, frames, end };
}

function setup() {
  const send = vi.fn<(data: Buffer | string) => void>();
  const audio = new Outbound(send);
  return { send, audio, ...speaker(audio, 'a') };
}

it('drží pevnou osu s předstihem, i když se každý časovač opozdí', () => {
  const late = globalThis.setTimeout;
  vi.stubGlobal('setTimeout', (run: () => void, ms: number) => late(run, ms + 3));
  const sentAt: number[] = [];
  const audio = new Outbound(() => sentAt.push(performance.now()));
  const { frames, end } = speaker(audio, 'a');
  frames(1, 250);
  end(1);
  vi.advanceTimersByTime(4_999);
  expect(audio.played('a', 1)).toBeUndefined();
  vi.advanceTimersByTime(10);

  expect(audio.played('a', 1)).toBe('response');
  expect(sentAt).toHaveLength(250);
  sentAt.forEach((at, n) => {
    const playsAt = sentAt[0]! + n * 20;
    expect(at).toBeLessThanOrEqual(playsAt);
    expect(at).toBeGreaterThanOrEqual(playsAt - 100);
  });
});

it('po vyschnutí proudu začne osa znovu a zpožděný zvuk se nedohání', () => {
  const { audio, send, frames, end } = setup();
  frames(1);
  vi.advanceTimersByTime(500);
  frames(1, 10);
  end(1);
  vi.advanceTimersByTime(0);
  expect(send).toHaveBeenCalledTimes(6);
  vi.advanceTimersByTime(199);
  expect(audio.played('a', 1)).toBeUndefined();
  vi.advanceTimersByTime(1);
  expect(audio.played('a', 1)).toBe('response');
});

it('oprava počká i na pozdní konec věty a další větu už neodešle', async () => {
  const { audio, send, signal, frames, end } = setup();
  frames(1);
  vi.advanceTimersByTime(5);
  const stop = audio.stopAtSegmentEnd('a');
  expect(audio.stopAtSegmentEnd('a')).toBe(stop);
  frames(1);
  expect(signal.aborted).toBe(false);
  end(1);
  expect(signal.aborted).toBe(true);
  frames(2, 2);
  end(2);
  vi.advanceTimersByTime(34);
  expect(audio.played('a', 1)).toBeUndefined();
  vi.advanceTimersByTime(1);
  expect(await stop).toEqual({ boundary: 'segment_end', audioStarted: true, droppedMs: 0 });
  expect(audio.played('a', 1)).toBe('response');
  vi.runAllTimers();
  expect(audio.played('a', 2)).toBeUndefined();
  expect(send.mock.calls.map(([pcm]) => pcm[0])).toEqual([1, 1]);
});

it('předstih nepřekročí hranici věty: další, už hotová věta se při opravě zahodí celá', async () => {
  const { audio, send, signal, frames, end } = setup();
  frames(1, 2);
  end(1);
  frames(2, 3);
  vi.advanceTimersByTime(39);
  expect(send).toHaveBeenCalledTimes(2);
  const stop = audio.stopAtSegmentEnd('a');
  // Hraná věta je celá, rozběhnutá syntéza další se ukončí hned.
  expect(signal.aborted).toBe(true);
  vi.runAllTimers();
  expect(await stop).toEqual({ boundary: 'segment_end', audioStarted: true, droppedMs: 60 });
  expect(send).toHaveBeenCalledTimes(2);
});

it('v mezeře mezi větami není nic doposlané, dokud odpověď neskončí', async () => {
  const { audio, signal, frames, end } = setup();
  frames(1);
  end(1);
  vi.runAllTimers();
  expect(await audio.stopAtSegmentEnd('a')).toEqual({ boundary: 'segment_end', audioStarted: true, droppedMs: 0 });
  expect(signal.aborted).toBe(true);

  const whole = speaker(audio, 'b');
  whole.frames(1);
  whole.end(1);
  whole.finish();
  vi.runAllTimers();
  expect(await audio.stopAtSegmentEnd('b')).toEqual({ boundary: 'already_sent', audioStarted: true, droppedMs: 0 });
});

it('hotová věta, kterou předběhla fráze, se při zastavení nevydává za doposlanou', async () => {
  const { audio, frames, end, finish } = setup();
  frames(1);
  end(1);
  const phrase = speaker(audio, 'b', 'phrase');
  phrase.frames(1);
  phrase.end(1);
  frames(2);
  end(2);
  finish();
  vi.advanceTimersByTime(25);
  expect(await audio.stopAtSegmentEnd('a')).toEqual({ boundary: 'segment_end', audioStarted: true, droppedMs: 20 });
});

it('před začátkem se zahodí jen daná odpověď, fráze jiného ID zůstane', async () => {
  const { audio, send, signal, frames, end } = setup();
  frames(1);
  end(1);
  const phrase = speaker(audio, 'b', 'phrase');
  phrase.frames(1);
  phrase.end(1);
  expect(await audio.stopAtSegmentEnd('a')).toEqual({ boundary: 'not_started', audioStarted: false, droppedMs: 20 });
  expect(signal.aborted).toBe(true);
  expect(phrase.signal.aborted).toBe(false);
  vi.runAllTimers();
  expect(audio.played('b', 1)).toBe('phrase');
  expect(send).toHaveBeenCalledTimes(1);
});

it('odpověď zastavená nebo hovor zavřený ještě před první větou už nic nepřijme', async () => {
  const { audio, send } = setup();
  expect(await audio.stopAtSegmentEnd('b')).toMatchObject({ boundary: 'not_started' });
  speaker(audio, 'b').frames(1);
  audio.close();
  const late = speaker(audio, 'c');
  expect(late.signal.aborted).toBe(true);
  late.frames(1);
  vi.runAllTimers();
  expect(send).not.toHaveBeenCalled();
});

it.each(['clear', 'close', 'fail'] as const)('při %s se čekání ukončí bez falešné značky dohrání', async (action) => {
  const { audio, send, signal, frames, end, fail, finish } = setup();
  frames(1, 7);
  vi.advanceTimersByTime(1);
  const stop = audio.stopAtSegmentEnd('a');
  if (action === 'fail') fail();
  else audio[action]();
  expect(signal.aborted).toBe(true);
  expect(vi.getTimerCount()).toBe(action === 'fail' ? 1 : 0);
  frames(1);
  end(1);
  finish();
  vi.advanceTimersByTime(300);
  expect(await stop).toEqual({ boundary: 'interrupted', audioStarted: true, droppedMs: 40 });
  expect(audio.played('a', 1)).toBeUndefined();
  expect(send.mock.calls.slice(5)).toEqual(action === 'clear' ? [['{"action":"clear"}']] : []);
  // Přerušená odpověď se ani později nevydává za doposlanou.
  expect(await audio.stopAtSegmentEnd('a')).toMatchObject({ boundary: 'segment_end' });
});

it('selhání další věty nechá dohrát tu celou a zahodí jen nedopsanou', () => {
  const { audio, send, frames, end, fail } = setup();
  frames(1, 10);
  end(1);
  frames(2);
  vi.advanceTimersByTime(1);
  fail();
  vi.runAllTimers();
  expect(send).toHaveBeenCalledTimes(10);
  expect(audio.played('a', 1)).toBe('response');
  expect(audio.played('a', 2)).toBeUndefined();
});

it('po clear začne nová odpověď hned a jde běžným tempem', () => {
  const { audio, send, frames } = setup();
  frames(1, 50);
  vi.advanceTimersByTime(1);
  audio.clear();
  expect(vi.getTimerCount()).toBe(0);
  send.mockClear();
  const next = speaker(audio, 'b');
  next.frames(2, 50);
  vi.advanceTimersByTime(0);
  expect(vi.getTimerCount()).toBe(1);
  expect(send).toHaveBeenCalledTimes(5);
  vi.advanceTimersByTime(200);
  expect(send).toHaveBeenCalledTimes(15);
  expect(send.mock.calls.every(([pcm]) => pcm[0] === 2)).toBe(true);
});

it('dokud data leží v procesu, věta nezazněla a další neodejde', () => {
  let stalled = true;
  const send = vi.fn();
  const audio = new Outbound(send, () => stalled);
  const { frames, end } = speaker(audio, 'a');
  frames(1);
  end(1);
  frames(2);
  vi.advanceTimersByTime(400);
  expect(audio.played('a', 1)).toBeUndefined();
  expect(send).toHaveBeenCalledTimes(1);
  stalled = false;
  vi.advanceTimersByTime(20);
  expect(audio.played('a', 1)).toBe('response');
  expect(send).toHaveBeenCalledTimes(2);
});

it('rámec s neplatnou délkou odmítne', () => {
  const { write } = setup();
  expect(() => write({ kind: 'audio', responseId: 'a', segmentId: 1, pcm: Buffer.alloc(639) })).toThrow(RangeError);
});
