// Testovací klient místo Vonage: posílá do /socket stejné zprávy jako Vonage (websocket:connected, binární
// L16 16 kHz po 640 B / 20 ms v reálném čase, mezi větami ticho) a zvuk Báry „přehrává“ po 20 ms jako
// Vonage (včetně `{"action":"clear"}`). Další větu pustí, až Bára domluví; věta s `barge` jde do řeči.
// Skutečný konec řeči zapíše jako `truth`; hovor uloží jako stereo WAV (L = volající, P = Bára).
// Jako Vonage nejdřív zavolá /answer (číslo volajícího z VOICE_CLIENT_FROM jen v těle POST, ne v URL), pak socket.
// S `greet=model|code` čeká nejdřív na pozdrav Báry.
// Použití: node tools/ws-client.ts <live|live-oai|brain|voice> [ticho po Báře, ms = 3500] [short|long] [model=…&greet=model&prewarm=0…]
// (kratší ticho skočí GPT-Live do řeči, když Haiku po překlenutí přemýšlí přes 2 s)
import '../src/config/data-dir.ts';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import WebSocket from 'ws';
import { frameDbfs } from '../../voice-latency/src/audio/clock.ts';
import { openJournal } from '../../voice-latency/src/metrics/journal.ts';
import { settings } from '../src/config/settings.ts';
import { sampleName, scriptNamed } from './script.ts';
import { stereoWav } from './wav-writer.ts';

const FRAME = 640;
const mode = process.argv[2] ?? 'live';
const waitMs = Number(process.argv[3] ?? 3_500);
const scriptName = process.argv[4] ?? 'short';
const script = scriptNamed(scriptName);
const extra = process.argv[5] ? `&${process.argv[5]}` : '';
const call = `local-${mode}-${scriptName}-${Date.now()}`;
const journal = openJournal(settings.journalName);
const samples = script.map((_, index) => readFileSync(join(settings.dataDir, 'samples', scriptName, sampleName(index))));

const base = `${settings.host}:${settings.port}`;
const answer = await fetch(`http://${base}/answer?mode=${mode}${extra}`, {
  method: 'POST',
  headers: { 'content-type': 'application/json' },
  body: JSON.stringify({ uuid: call, conversation_uuid: call, from: process.env.VOICE_CLIENT_FROM ?? '' }),
});
journal.write({ type: 'client_answer', call, status: answer.status });
// Vonage mezi odpovědí na /answer a připojením WebSocketu zpracuje NCCO; mezeru odhadujeme (u hovoru ji změří deník).
await new Promise((resolve) => setTimeout(resolve, Number(process.env.VOICE_CLIENT_ANSWER_GAP_MS ?? 1_000)));
const socket = new WebSocket(`ws://${base}/socket?call=${call}&mode=${mode}${extra}`);
let playback = Buffer.alloc(0);
let closed = false;
socket.on('message', (data, isBinary) => {
  if (isBinary) playback = Buffer.concat([playback, data as Buffer]);
  else if (JSON.parse(data.toString()).action === 'clear') playback = Buffer.alloc(0);
});
socket.on('close', () => (closed = true));
await new Promise((resolve, reject) => socket.once('open', resolve).once('error', reject));
socket.send(JSON.stringify({ event: 'websocket:connected', 'content-type': 'audio/l16;rate=16000' }));

const callerTrack: Buffer[] = [];
const baraTrack: Buffer[] = [];
type State = { kind: 'silence'; until: number } | { kind: 'speaking'; line: number; offset: number } | { kind: 'waiting'; line: number; since: number };
const greeted = new URLSearchParams(extra.slice(1)).get('greet') !== null;
let state: State = greeted ? { kind: 'waiting', line: -1, since: Date.now() } : { kind: 'silence', until: Date.now() + 2_000 };
let nextLine = 0;
let speech = { startAt: 0, endAt: 0 };
let baraAudibleSince: number | null = null;
let baraLastAudible = 0;

function startLine(now: number): void {
  state = { kind: 'speaking', line: nextLine++, offset: 0 };
  speech = { startAt: 0, endAt: 0 };
  baraAudibleSince = null;
  console.log(`[${new Date(now).toISOString().slice(11, 23)}] volající: ${script[state.line]!.text}`);
}

function advance(now: number, baraAudible: boolean): void {
  if (state.kind === 'silence' && now >= state.until) startLine(now);
  else if (state.kind === 'waiting') {
    const next = script[nextLine];
    const answered = baraLastAudible > state.since;
    if (next?.barge !== undefined && baraAudibleSince !== null && now - baraAudibleSince >= next.barge) startLine(now);
    else if (answered && !baraAudible && now - baraLastAudible >= waitMs) {
      if (next === undefined) finish();
      else state = { kind: 'silence', until: now + 300 };
    } else if (!answered && now - state.since > 12_000) {
      journal.write({ type: 'client_no_reply', call, line: state.line });
      if (next === undefined) finish();
      else startLine(now);
    }
  }
}

function frameOut(now: number): Buffer {
  if (state.kind !== 'speaking') return Buffer.alloc(FRAME);
  const sample = samples[state.line]!;
  const frame = Buffer.alloc(FRAME);
  sample.copy(frame, 0, state.offset, Math.min(state.offset + FRAME, sample.length));
  state.offset += FRAME;
  if (frameDbfs(frame) > -40) {
    speech.startAt ||= now - 20;
    speech.endAt = now;
  }
  if (state.offset >= sample.length) {
    const line = script[state.line]!;
    journal.write({ type: 'truth', call, n: state.line + 1, text: line.text, barge: line.barge ?? false, speech_start_at: speech.startAt, speech_end_at: speech.endAt });
    state = { kind: 'waiting', line: state.line, since: speech.endAt };
    baraAudibleSince = null;
  }
  return frame;
}

let finished = false;
function finish(): void {
  if (finished) return;
  finished = true;
  const dir = join(settings.dataDir, 'local-wav');
  mkdirSync(dir, { recursive: true });
  const file = join(dir, `${call}.wav`);
  writeFileSync(file, stereoWav(Buffer.concat(callerTrack), Buffer.concat(baraTrack), 16_000));
  journal.write({ type: 'client_done', call, wav: file });
  console.log(`hotovo: ${call}, nahrávka ${file}`);
  if (socket.readyState === WebSocket.OPEN) socket.close(1000);
  setTimeout(() => process.exit(0), 300);
}

const startedAt = Date.now();
let tick = 0;
// Pojistka proti nekonečnému hovoru; dlouhý scénář (13 vět) potřebuje víc než 4 minuty.
const hardStop = startedAt + Number(process.env.VOICE_CLIENT_MAX_MS ?? 420_000);
function loop(): void {
  const now = Date.now();
  if (closed || now > hardStop) return finish();
  const heard = Buffer.alloc(FRAME);
  playback.copy(heard, 0, 0, Math.min(FRAME, playback.length));
  const baraAudible = playback.length > 0 && frameDbfs(heard) > -45;
  playback = playback.subarray(Math.min(FRAME, playback.length));
  if (baraAudible) {
    baraAudibleSince ??= now;
    baraLastAudible = now;
  }
  const out = frameOut(now);
  if (socket.readyState === WebSocket.OPEN) socket.send(out);
  callerTrack.push(out);
  baraTrack.push(heard);
  advance(now, baraAudible);
  tick++;
  setTimeout(loop, Math.max(0, startedAt + tick * 20 - Date.now()));
}
loop();
