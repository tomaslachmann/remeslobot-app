// Testovací klient místo Vonage: pošle do /socket stejné zprávy jako Vonage (websocket:connected
// a binární L16 16 kHz po 640 B / 20 ms v reálném čase) a mezi větami ticho, ať Deepgram pozná konec.
// Skutečný konec řeči (poslední hlasitý rámec) zapíše jako `truth` do deníku pro srovnání s Deepgramem.
// Použití: node tools/ws-client.ts ["mode=echo&speech=none&stt=deepgram&compare=azure"] [ticho mezi větami v ms=3000]
// (volby jako v answer_url). Krátké ticho (např. 1500) pustí další větu do řeči Báry a vyzkouší barge-in.
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import WebSocket from 'ws';
import { frameDbfs } from '../src/audio/clock.ts';
import { settings } from '../src/config/settings.ts';
import { openJournal } from '../src/metrics/journal.ts';

const [query = 'mode=echo&speech=none', gapArg = '3000'] = process.argv.slice(2);
const params = new URLSearchParams(query);
const FRAME = 640;
const call = `local-${params.get('mode') ?? 'echo'}-${Date.now()}`;
params.set('call', call);
const journal = openJournal();
const dir = join(settings.dataDir, 'samples');
const samples = readdirSync(dir).filter((file) => file.endsWith('.raw')).sort();

const socket = new WebSocket(`ws://${settings.host}:${settings.port}/socket?${params}`);
let firstReturnedAudio: number | null = null;
socket.on('message', (data, isBinary) => {
  if (isBinary && firstReturnedAudio === null) firstReturnedAudio = Date.now();
  if (!isBinary) journal.write({ type: 'client_text', call, body: data.toString().slice(0, 200) });
});
await new Promise((resolve, reject) => socket.once('open', resolve).once('error', reject));
socket.send(JSON.stringify({ event: 'websocket:connected', 'content-type': 'audio/l16;rate=16000' }));

const start = Date.now();
let sent = 0;
/** Pošle rámec přesně v čase, kdy by ho poslal telefon (20 ms na rámec od začátku). */
async function sendFrame(frame: Buffer): Promise<number> {
  const due = start + sent * 20;
  const wait = due - Date.now();
  if (wait > 0) await new Promise((resolve) => setTimeout(resolve, wait));
  socket.send(frame);
  sent++;
  return Date.now();
}

const silence = (ms: number) => Array.from({ length: Math.ceil(ms / 20) }, () => Buffer.alloc(FRAME));

for (const frame of silence(1000)) await sendFrame(frame);
for (const [index, file] of samples.entries()) {
  const pcm = readFileSync(join(dir, file));
  let lastLoudAt = 0;
  firstReturnedAudio = null;
  for (let offset = 0; offset < pcm.length; offset += FRAME) {
    const frame = Buffer.alloc(FRAME);
    pcm.copy(frame, 0, offset, Math.min(offset + FRAME, pcm.length));
    const at = await sendFrame(frame);
    if (frameDbfs(frame) > -45) lastLoudAt = at;
  }
  journal.write({ type: 'truth', call, n: index + 1, sample: file, speech_end_at: lastLoudAt, text: readFileSync(join(dir, file.replace('.raw', '.txt')), 'utf8').trim() });
  for (const frame of silence(Number(gapArg))) await sendFrame(frame);
  if (firstReturnedAudio !== null) journal.write({ type: 'client_audio', call, n: index + 1, first_audio_received_at: firstReturnedAudio });
  console.log(`${file} odesláno`);
}
for (const frame of silence(1500)) await sendFrame(frame);
socket.close();
console.log(`hotovo, hovor ${call}, deník ${journal.file}`);
