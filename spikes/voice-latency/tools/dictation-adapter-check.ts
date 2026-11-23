// Spike #109: zkouška adaptérů Soniox a Speechmatics proti lokálnímu mocku WebSocket serveru (bez sítě a klíčů).
// Mock mluví tak, jak popisuje dokumentace (tokeny s is_final a `<end>`, AddPartialTranscript/AddTranscript/EndOfUtterance),
// a kontroluje, co adaptér pošle (konfigurace, keyterms, EOS). Použití: node --no-warnings tools/dictation-adapter-check.ts
import assert from 'node:assert/strict';
import { WebSocketServer } from 'ws';
import type { TranscriptEvent } from '../src/stt/transcriber.ts';
import { sonioxStt } from '../src/stt/soniox/soniox-stt.ts';
import { speechmaticsStt } from '../src/stt/speechmatics/speechmatics-stt.ts';

process.env.SONIOX_API_KEY = 'test-not-a-key';
process.env.SPEECHMATICS_API_KEY = 'test-not-a-key';
const pause = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));
const frame = Buffer.alloc(640);

async function check(name: string, urlEnv: string, factory: typeof sonioxStt, serve: (server: WebSocketServer, received: unknown[]) => void) {
  const server = new WebSocketServer({ port: 0 });
  const received: unknown[] = [];
  serve(server, received);
  await new Promise((resolve) => server.once('listening', resolve));
  process.env[urlEnv] = `ws://127.0.0.1:${(server.address() as { port: number }).port}`;
  const events: TranscriptEvent[] = [];
  const session = factory(name, 'model').open(
    { transcript: (event) => events.push(event), utteranceEnd: () => {}, note: () => {}, failed: (reason) => assert.fail(reason) },
    { hints: ['Horáková', 'sifon'], endpointingMs: 700 },
  );
  session.send(frame);
  await pause(300);
  session.send(frame);
  await pause(300);
  session.close();
  await pause(600);
  server.close();
  return { events, received };
}

const soniox = await check('soniox', 'SONIOX_URL', sonioxStt, (server, received) => {
  server.on('connection', (socket) => {
    socket.on('message', (data, isBinary) => {
      if (!isBinary && data.toString() !== '') {
        received.push(JSON.parse(data.toString()));
        return;
      }
      if (!isBinary) {
        received.push('eos');
        socket.send(JSON.stringify({ tokens: [], finished: true }));
        return;
      }
      if (received.filter((item) => item === 'audio').length === 0) {
        received.push('audio');
        socket.send(JSON.stringify({ tokens: [{ text: 'Faktura', start_ms: 200, end_ms: 600, is_final: true }, { text: ' pro', start_ms: 700, end_ms: 900, is_final: false }] }));
      } else {
        socket.send(JSON.stringify({ tokens: [{ text: ' pro', start_ms: 700, end_ms: 900, is_final: true }, { text: ' paní', start_ms: 950, end_ms: 1300, is_final: true }, { text: '<end>', is_final: true }] }));
      }
    });
  });
});
const config = soniox.received[0] as { context?: { terms: string[] }; max_endpoint_delay_ms: number; language_hints: string[] };
assert.deepEqual(config.context?.terms, ['Horáková', 'sifon']);
assert.equal(config.max_endpoint_delay_ms, 700);
assert.deepEqual(config.language_hints, ['cs']);
assert.ok(soniox.received.includes('eos'));
assert.deepEqual(soniox.events.map((e) => [e.kind, e.text]), [['interim', 'Faktura pro'], ['final', 'Faktura pro paní']]);
const sonioxFinal = soniox.events.at(-1)!;
assert.equal(sonioxFinal.start, 0.2);
assert.equal(sonioxFinal.end, 1.3);

const word = (content: string, start: number, end: number) => ({ type: 'word', start_time: start, end_time: end, alternatives: [{ content }] });
const speechmatics = await check('speechmatics', 'SPEECHMATICS_URL', speechmaticsStt, (server, received) => {
  server.on('connection', (socket) => {
    let audio = 0;
    socket.on('message', (data, isBinary) => {
      if (isBinary) {
        audio++;
        if (audio === 1) socket.send(JSON.stringify({ message: 'AddPartialTranscript', results: [word('Faktura', 0.2, 0.6)] }));
        if (audio === 2) {
          socket.send(JSON.stringify({ message: 'AddTranscript', results: [word('Faktura', 0.2, 0.6), word('pro', 0.7, 0.9), { type: 'punctuation', start_time: 0.9, end_time: 0.9, attaches_to: 'previous', alternatives: [{ content: '.' }] }] }));
          socket.send(JSON.stringify({ message: 'EndOfUtterance', metadata: { start_time: 0.9, end_time: 0.9 } }));
        }
        return;
      }
      const message = JSON.parse(data.toString());
      received.push(message);
      if (message.message === 'StartRecognition') socket.send(JSON.stringify({ message: 'RecognitionStarted', id: 'x' }));
      if (message.message === 'EndOfStream') socket.send(JSON.stringify({ message: 'EndOfTranscript' }));
    });
  });
});
const start = speechmatics.received[0] as { transcription_config: { additional_vocab: { content: string }[]; conversation_config: { end_of_utterance_silence_trigger: number }; language: string; model: string } };
assert.deepEqual(start.transcription_config.additional_vocab.map((v) => v.content), ['Horáková', 'sifon']);
assert.equal(start.transcription_config.conversation_config.end_of_utterance_silence_trigger, 0.7);
assert.equal(start.transcription_config.language, 'cs');
assert.equal((speechmatics.received[1] as { last_seq_no: number }).last_seq_no, 2);
assert.deepEqual(speechmatics.events.map((e) => [e.kind, e.text]), [['interim', 'Faktura'], ['final', 'Faktura pro.']]);
const smFinal = speechmatics.events.at(-1)!;
assert.equal(smFinal.start, 0.2);
assert.equal(smFinal.end, 0.9);
console.log('Adaptéry soniox a speechmatics: zprávy a události odpovídají dokumentaci (proti lokálnímu mocku).');
process.exit(0);
