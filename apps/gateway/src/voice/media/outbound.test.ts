import { afterEach, expect, it, vi } from 'vitest';
import { Outbound } from './outbound.ts';

function setup() {
  vi.useFakeTimers();
  const send = vi.fn();
  const audio = new Outbound(send);
  const write = audio.writer();
  const frame = (segmentId = 1) => write({ kind: 'audio', responseId: 'a', segmentId, pcm: Buffer.alloc(640, segmentId) });
  const end = (segmentId = 1) => write({ kind: 'segment_end', responseId: 'a', segmentId });
  return { send, audio, frame, end };
}

afterEach(() => { vi.useRealTimers(); });

it('oprava počká i na pozdní konec věty a další větu už neodešle', async () => {
  const { audio, send, frame, end } = setup();
  frame();
  vi.advanceTimersByTime(5);
  const stop = audio.stopAtSegmentEnd('a');
  expect(audio.stopAtSegmentEnd('a')).toBe(stop);
  frame();
  end();
  frame(2);
  frame(2);
  end(2);
  vi.advanceTimersByTime(34);
  expect(audio.played('a', 1)).toBeUndefined();
  vi.advanceTimersByTime(1);
  expect(await stop).toEqual({ boundary: 'segment_end', audioStarted: true, droppedMs: 40 });
  expect(audio.played('a', 1)).toBe('response');
  frame(3);
  vi.runAllTimers();
  expect(audio.played('a', 2)).toBeUndefined();
  expect(send.mock.calls.map(([pcm]) => pcm[0])).toEqual([1, 1]);
});

it('před začátkem se zahodí jen daná odpověď, fráze jiného ID zůstane', async () => {
  const { audio, send, frame, end } = setup();
  frame();
  end();
  const phrase = audio.writer('phrase');
  phrase({ kind: 'audio', responseId: 'b', segmentId: 1, pcm: Buffer.alloc(640) });
  phrase({ kind: 'segment_end', responseId: 'b', segmentId: 1 });
  expect(await audio.stopAtSegmentEnd('a')).toEqual({ boundary: 'not_started', audioStarted: false, droppedMs: 20 });
  vi.runAllTimers();
  expect(audio.played('b', 1)).toBe('phrase');
  expect(await audio.stopAtSegmentEnd('b')).toEqual({ boundary: 'already_sent', audioStarted: true, droppedMs: 0 });
  expect(send).toHaveBeenCalledTimes(1);
});

it.each(['clear', 'close', 'failed'] as const)('při %s se čekání ukončí bez falešné značky dohrání', async (action) => {
  const { audio, send, frame, end } = setup();
  frame();
  frame();
  vi.advanceTimersByTime(1);
  const stop = audio.stopAtSegmentEnd('a');
  audio[action]('a');
  frame();
  end();
  vi.advanceTimersByTime(100);
  expect(await stop).toEqual({ boundary: 'interrupted', audioStarted: true, droppedMs: 20 });
  expect(audio.played('a', 1)).toBeUndefined();
  expect(send.mock.calls.slice(1)).toEqual(action === 'clear' ? [['{"action":"clear"}']] : []);
});
