// Report spiku Google: po skupinách (režim · model · detektor · scénář) medián a p90 prvního zvuku a obsahu,
// ticho po skočení do řeči, falešná spuštění, porozumění v argumentech nástrojů a $/min; po hovorech detaily.
// Výměny počítá turnsOf ze s2s. Použití: node tools/report.ts [deník.jsonl …] (bez argumentů data/google-*.jsonl)
import '../src/config/env.ts';
import { readdirSync } from 'node:fs';
import { join } from 'node:path';
import { loadRows, type Row } from '../../voice-latency/src/report/load.ts';
import { summarize } from '../../voice-latency/src/report/stats.ts';
import { settings } from '../../voice-s2s/src/config/settings.ts';
import { turnsOf } from '../../voice-s2s/src/report/turns.ts';
import { bargeOf } from '../src/report/barge.ts';
import { costOf } from '../src/report/cost.ts';
import { understandingOf } from '../src/report/understanding.ts';

const args = process.argv.slice(2);
const files = args.length > 0 ? args : readdirSync(settings.dataDir).filter((f) => f.startsWith('google-') && f.endsWith('.jsonl')).map((f) => join(settings.dataDir, f));
const calls = Map.groupBy(loadRows(files, settings.dataDir).filter((row) => typeof row.call === 'string'), (row) => String(row.call));
const s = (ms: number | null) => (ms === null ? '–' : `${(ms / 1000).toFixed(2)} s`);
const mark = (ok: boolean) => (ok ? '✓' : '✗');

const groupOf = (call: string, rows: Row[]) => {
  const open = rows.find((row) => row.type === 'gemini_open');
  const script = call.split('-').at(-2) ?? '?';
  return `${call.startsWith('local-') ? 'lokálně' : 'hovor'} · ${open?.model ?? '?'} · ${open?.voice ?? ''} · barge=${open?.barge ?? '?'} · ${script}`;
};
const usable = [...calls].filter(([, rows]) => rows.some((row) => row.type === 'gemini_open') && rows.some((row) => row.type === 'socket_close'));

for (const [group, items] of Map.groupBy(usable, ([call, rows]) => groupOf(call, rows))) {
  const turns = items.flatMap(([, rows]) => turnsOf(rows).filter((turn) => !turn.utterance.barge));
  const sound = summarize(turns.map((turn) => turn.firstSoundMs));
  const content = summarize(turns.map((turn) => turn.firstContentMs));
  const tools = summarize(turns.filter((turn) => turn.toolCalled).map((turn) => turn.firstSoundMs));
  const barges = items.map(([, rows]) => bargeOf(rows));
  const stop = summarize(barges.flatMap((barge) => barge.stopMs));
  const costs = items.map(([, rows]) => costOf(rows));
  const usd = costs.reduce((total, cost) => total + cost.gemini + cost.azure, 0);
  const minutes = costs.reduce((total, cost) => total + cost.minutes, 0);
  console.log(`== ${group}: ${items.length} hovorů, ${turns.length} výměn bez skočení ==`);
  console.log(`první zvuk ${s(sound.median)} / p90 ${s(sound.p90)} (n=${sound.n}); obsah ${s(content.median)} / ${s(content.p90)}; s nástrojem ${s(tools.median)} (n=${tools.n})`);
  console.log(`ticho po skočení ${s(stop.median)} / p90 ${s(stop.p90)} (n=${stop.n}); falešná spuštění ${barges.reduce((t, b) => t + b.falseTriggers, 0)} (souhlasů „Mhm.“ ${barges.reduce((t, b) => t + b.backchannels, 0)})`);
  console.log(`útrata ${usd.toFixed(4)} USD za ${minutes.toFixed(2)} min = ${minutes > 0 ? (usd / minutes).toFixed(4) : '–'} USD/min\n`);
}

for (const [call, rows] of usable) {
  const cost = costOf(rows);
  const understanding = understandingOf(rows);
  console.log(`-------- ${call} (Gemini ${cost.gemini.toFixed(4)} USD, Azure ${cost.azure.toFixed(5)} USD, ${cost.minutes.toFixed(2)} min)`);
  console.log(`porozumění: jméno ${mark(understanding.ok.name)} „${understanding.name ?? '–'}“, telefon ${mark(understanding.ok.phone)} „${understanding.phone ?? '–'}“, adresa ${mark(understanding.ok.address)} „${understanding.address ?? '–'}“`);
  for (const turn of turnsOf(rows)) {
    console.log(`${String(turn.utterance.n).padStart(2)}${turn.utterance.barge ? ' [do řeči]' : ''} ${turn.utterance.text ?? ''} → první zvuk ${s(turn.firstSoundMs)}${turn.toolCalled ? ' (nástroj)' : ''}`);
  }
  for (const row of rows.filter((r) => ['tool_call', 'transcript_out', 'barge_flush', 'gemini_error', 'gemini_closed', 'tool_cancelled'].includes(r.type))) {
    const detail = row.type === 'tool_call' ? `${row.name} ${JSON.stringify(row.input)}` : row.type === 'transcript_out' ? `Bára: ${row.text}` : JSON.stringify({ ...row, at: undefined, call: undefined, type: undefined, mode: undefined });
    console.log(`  ${row.type === 'tool_call' ? 'nástroj' : row.type}: ${detail}`);
  }
  console.log('');
}
