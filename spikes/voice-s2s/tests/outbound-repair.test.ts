import { test } from 'node:test';
import assert from 'node:assert/strict';
import { setTimeout as delay } from 'node:timers/promises';
import { OutboundAudio } from '../src/audio/outbound.ts';

class FakeSocket {
  readyState = 1;
  readonly messages: (Buffer | string)[] = [];
  send(value: Buffer | string): void { this.messages.push(value); }
}

const pcm = (frames: number) => Buffer.alloc(frames * 640, 64);

test('repair waits until current complete PCM segment and never sends clear', async () => {
  const events: Record<string, unknown>[] = [];
  const audio = new OutboundAudio({ write: (value: Record<string, unknown>) => events.push(value) } as any, 'test');
  const socket = new FakeSocket();
  audio.attach(socket as any);
  try {
    audio.enqueue(pcm(15), 'model', 'response-A', 1);
    await delay(25);
    // The current segment is already playing. A later segment must not leak.
    const stop = audio.stopAtSegmentEnd('response-A', true);
    audio.segmentEnd('response-A', 1, 'model');
    audio.enqueue(pcm(15), 'model', 'response-A', 2);
    audio.segmentEnd('response-A', 2, 'model');
    const result = await Promise.race([
      stop,
      delay(2_000).then(() => { throw new Error('natural segment stop timed out'); }),
    ]);
    assert.equal(result.boundary, 'segment_end');
    assert.equal(result.audioStarted, true);
    assert.ok(result.droppedMs > 0);
    assert.ok(socket.messages.every((value) => typeof value !== 'string' || !value.includes('"action":"clear"')));
    assert.ok(events.some((value) => value.type === 'repair_audio_boundary'));
  } finally {
    audio.stop();
  }
});

test('caller barge-in still clears immediately', () => {
  const audio = new OutboundAudio({ write() {} } as any, 'test');
  const socket = new FakeSocket();
  audio.attach(socket as any);
  try {
    audio.enqueue(pcm(10), 'model', 'response-A', 1);
    audio.flush('speech_started');
    assert.ok(socket.messages.some((value) => typeof value === 'string' && value.includes('"action":"clear"')));
  } finally {
    audio.stop();
  }
});
