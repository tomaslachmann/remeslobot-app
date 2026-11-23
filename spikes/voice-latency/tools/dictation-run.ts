// Spike #109: přehraje nahrávku v reálném čase (rámce 20 ms) přímo do přepisu z registru, bez hovorového serveru,
// a zapíše deník JSONL: každý částečný a finální výsledek s časem příjmu, `start_ms` a `end_ms` segmentu.
// Použití: node --no-warnings tools/dictation-run.ts <soubor.wav|.raw> --candidate soniox [--keyterms] [--endpointing 700]
//          [--max-segment 10000] [--scripts cesta.md] [--keyterms-file cesta.json] [--out deník.jsonl]
// Kandidáti: openai, openai-live, mai, soniox, speechmatics (a `fake` bez sítě). Název souboru: NN-prostredi-zarizeni-mluvci-pokus.
import { mkdirSync, appendFileSync } from 'node:fs';
import { basename, dirname, join } from 'node:path';
import { parseArgs } from 'node:util';
import { settings } from '../src/config/settings.ts';
import { loadPcm16k } from '../src/dictation/audio-source.ts';
import { parseRecordingName } from '../src/dictation/recording-name.ts';
import { DEFAULT_SCRIPTS, keytermsFor, loadScripts } from '../src/dictation/scripts.ts';
import { transcriber, transcriberNames } from '../src/stt/registry.ts';

const { values, positionals } = parseArgs({
  allowPositionals: true,
  options: {
    candidate: { type: 'string' },
    keyterms: { type: 'boolean', default: false },
    endpointing: { type: 'string', default: '700' },
    'max-segment': { type: 'string', default: '10000' },
    scripts: { type: 'string', default: DEFAULT_SCRIPTS },
    'keyterms-file': { type: 'string' },
    out: { type: 'string' },
  },
});
const [file] = positionals;
if (file === undefined || values.candidate === undefined) {
  console.error(`Použití: dictation-run.ts <soubor> --candidate <${transcriberNames.join('|')}> [--keyterms] [--endpointing 700] [--max-segment 10000]`);
  process.exit(2);
}

const FRAME = 640;
const recording = parseRecordingName(file);
const scripts = loadScripts(values.scripts);
const keyterms = values.keyterms ? keytermsFor(file, recording.number, scripts, values['keyterms-file']) : [];
const endpointingMs = Number(values.endpointing);
const maxSegmentMs = Number(values['max-segment']);
const pcm = loadPcm16k(file);
if (values.candidate === 'fake') process.env.DICTATION_FAKE_TEXT = scripts.get(recording.number)?.text ?? '';

const runId = `${values.candidate}__${basename(file).replace(/\.[^.]+$/, '')}__${values.keyterms ? 'kw' : 'nokw'}__${new Date().toISOString().replace(/[:.]/g, '-')}`;
const out = values.out ?? join(settings.dataDir, 'dictation', `${runId}.jsonl`);
mkdirSync(dirname(out), { recursive: true });
const write = (entry: Record<string, unknown>) => appendFileSync(out, `${JSON.stringify({ at: Date.now(), ...entry })}\n`);
const ms = (seconds: number) => Math.round(seconds * 1000);

const factory = transcriber(values.candidate);
const audioMs = Math.round((pcm.length / 32_000) * 1000);
write({
  type: 'run_start',
  run_id: runId,
  candidate: values.candidate,
  recording: recording.number,
  environment: recording.environment,
  device: recording.device,
  speaker: recording.speaker,
  attempt: recording.attempt,
  keyterms: values.keyterms,
  keyterm_count: keyterms.length,
  endpointing_ms: endpointingMs,
  max_segment_ms: maxSegmentMs,
  audio_ms: audioMs,
});

let failed = false;
const session = factory.open(
  {
    transcript(event) {
      write({
        type: 'stt',
        kind: event.kind,
        text: event.text,
        start_ms: ms(event.start),
        end_ms: ms(event.end),
        end_of_utterance: event.endOfUtterance,
        ...(event.processedUntil !== undefined ? { processed_until_ms: ms(event.processedUntil) } : {}),
      });
    },
    utteranceEnd: (lastWordEnd) => write({ type: 'utterance_end', last_word_end_ms: ms(lastWordEnd) }),
    note: (type, data) => write({ type: 'note', note: type, ...data }),
    failed(reason) {
      failed = true;
      write({ type: 'failed', reason });
      console.error(`Chyba přepisu: ${reason}`);
    },
  },
  { hints: keyterms, endpointingMs, maxSegmentMs },
);

// Rámce odcházejí v čase, kdy by je poslal mikrofon (20 ms na rámec od startu). Každou sekundu audia se zapíše hodinový záznam
// `sent` (audio_ms ↔ wall clock), podle něj skórovač převádí čas v audiu na čas odeslání.
const start = Date.now();
let sent = 0;
const trailing = Buffer.alloc(Math.ceil(((Math.max(endpointingMs, 700) + 2500) / 1000) * 32_000));
const stream = Buffer.concat([pcm, trailing]);
write({ type: 'sent', audio_ms: 0 });
for (let offset = 0; offset < stream.length && !failed; offset += FRAME) {
  const wait = start + sent * 20 - Date.now();
  if (wait > 0) await new Promise((resolve) => setTimeout(resolve, wait));
  const frame = Buffer.alloc(FRAME);
  stream.copy(frame, 0, offset, Math.min(offset + FRAME, stream.length));
  session.send(frame);
  sent++;
  if (sent % 50 === 0) write({ type: 'sent', audio_ms: sent * 20 });
}
write({ type: 'sent', audio_ms: sent * 20 });
write({ type: 'stream_end', audio_ms: audioMs });
session.close();
await new Promise((resolve) => setTimeout(resolve, 5000));
write({ type: 'run_end', failed });
console.log(`${runId}: ${failed ? 'CHYBA' : 'hotovo'}, deník ${out}`);
process.exit(failed ? 1 : 0);
