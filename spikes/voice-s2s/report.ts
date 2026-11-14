// Report spiku #18 s2s: po režimech medián a p90 latence (konec řeči → první zvuk Báry, → překlenutí,
// → obsah), skákání do řeči, útrata a po hovorech přepisy a detaily režimu.
// Použití: node report.ts [deník.jsonl …]   (bez argumentů všechny deníky s2s-*.jsonl v data/)
// Cenu OpenAI bere z logu provozu data/openai-*.jsonl (skutečné usage), u starších hovorů z deníku.
import './src/config/data-dir.ts';
import { readdirSync } from 'node:fs';
import { join } from 'node:path';
import { loadRows, type Row } from '../voice-latency/src/report/load.ts';
import { summarize } from '../voice-latency/src/report/stats.ts';
import { settings } from './src/config/settings.ts';
import { checkLines } from './src/report/check-stats.ts';
import { costOf } from './src/report/costs.ts';
import { detailsFor } from './src/report/details/registry.ts';
import { toolMetrics, toolTimingsOf } from './src/report/tool-calls.ts';
import { turnsOf, type Turn } from './src/report/turns.ts';

const inData = (prefix: string) => readdirSync(settings.dataDir).filter((f) => f.startsWith(prefix) && f.endsWith('.jsonl')).map((f) => join(settings.dataDir, f));
const args = process.argv.slice(2);
const rows = loadRows(args.length > 0 ? args : inData('s2s-'), settings.dataDir).filter((row) => typeof row.call === 'string');
const traffic = Map.groupBy(inData('openai-').length > 0 ? loadRows(inData('openai-'), settings.dataDir) : [], (row) => String(row.call));
const costOfCall = (entry: CallData) => costOf(entry.rows, traffic.get(entry.call) ?? []);
const calls = Map.groupBy(rows, (row) => String(row.call));
const modeOf = (callRows: readonly Row[]) => callRows.find((row) => row.type === 'socket_open')?.mode as string | undefined;
const fmt = (value: number | null) => (value === null ? '–' : `${Math.round(value)} ms`);
const pad = (text: string, width: number) => text.padEnd(width);

type CallData = { call: string; mode: string; rows: Row[]; turns: Turn[] };
const data: CallData[] = [...calls]
  .map(([call, callRows]) => ({ call, mode: modeOf(callRows) ?? '?', rows: callRows, turns: turnsOf(callRows) }))
  .filter((entry) => entry.mode !== '?' && entry.turns.length > 0);

const metrics: { label: string; of(turn: Turn): number | null }[] = [
  { label: 'konec řeči → první událost odpovědi', of: (turn) => turn.firstEventMs },
  { label: 'konec řeči → první zvuk Báry (cokoli)', of: (turn) => turn.firstSoundMs },
  { label: '  … jen výměny s voláním nástroje', of: (turn) => (turn.toolCalled ? turn.firstSoundMs : null) },
  { label: 'konec řeči → překlenutí (GPT-Live)', of: (turn) => turn.firstBridgeMs },
  { label: 'konec řeči → obsah od mozku', of: (turn) => turn.firstContentMs },
  { label: 'konec řeči → GPT-Live mluví sám (self)', of: (turn) => turn.firstSelfMs },
];

const opened = (entry: CallData) => entry.rows.find((row) => row.type === 'openai_open');
const socketOpen = (entry: CallData) => entry.rows.find((row) => row.type === 'socket_open');
/** Varianta hovoru do názvu skupiny: model, region, profil (délka instrukcí), pozdrav modelem, bez prewarm. */
const modelOf = (entry: CallData) =>
  [
    opened(entry)?.model ?? '',
    opened(entry)?.region === 'eu' ? 'EU' : '',
    socketOpen(entry)?.profile ? `profil, instrukce ${opened(entry)?.instructions_chars} zn.` : '',
    socketOpen(entry)?.greet === 'model' ? 'pozdrav modelem' : '',
    socketOpen(entry)?.prewarm === '0' ? 'bez prewarm' : '',
    opened(entry)?.effort ? `effort ${opened(entry)?.effort}` : '',
    entry.mode === 'pipeline' ? `TTS Azure ${opened(entry)?.azure}` : '',
    socketOpen(entry)?.tts === 'azure' ? `TTS Azure ${socketOpen(entry)?.azure ?? 'sentence'}` : '',
    socketOpen(entry)?.tts === 'gemini' ? `TTS Gemini ${socketOpen(entry)?.gmodel ?? 'výchozí'} ${socketOpen(entry)?.gvoice ?? ''} ${socketOpen(entry)?.gapi ?? ''} ${socketOpen(entry)?.gsplit ?? 'sentence'}`.trim() : '',
    socketOpen(entry)?.tts === 'vertex' ? `TTS Vertex ${socketOpen(entry)?.gmodel ?? 'výchozí'} ${socketOpen(entry)?.vregion ?? 'eu'} ${socketOpen(entry)?.gsplit ?? 'sentence'}` : '',
    socketOpen(entry)?.rate ? `tempo ${socketOpen(entry)?.rate}` : '',
    socketOpen(entry)?.history === 'text' ? 'historie text' : '',
    socketOpen(entry)?.tools ? `nástroje ${socketOpen(entry)?.tools}` : '',
    socketOpen(entry)?.check ? `kontrola ${socketOpen(entry)?.check}` : '',
    socketOpen(entry)?.greet === 'code' ? 'úvod z kódu' : '',
  ]
    .filter((part) => part !== '')
    .join(' · ');
/** Pozdrav modelem: připojení WebSocketu (jako Vonage po zvednutí) → první slyšitelný zvuk Báry. */
const greetingMs = (entry: CallData) => {
  const open = socketOpen(entry);
  const first = entry.rows.find((row) => row.type === 'bara_segment_start');
  const firstCaller = entry.turns[0]?.utterance.startAt ?? Number.POSITIVE_INFINITY;
  return open?.greet && first && first.start_at < firstCaller ? first.start_at - open.at : null;
};
/** Navázání WebSocketu na OpenAI z logu provozu: požadavek → 101. */
const connectMs = (entry: CallData) => {
  const http = (traffic.get(entry.call) ?? []).filter((row) => row.event === 'http');
  const [out, back] = [http.find((row) => row.dir === 'out'), http.find((row) => row.dir === 'in')];
  return out && back ? back.at - out.at : null;
};
for (const [group, items] of Map.groupBy(data, (entry) => `${entry.call.startsWith('local-') ? 'lokálně' : 'hovor'} · ${entry.mode} · ${modelOf(entry)}`)) {
  const turns = items.flatMap((entry) => entry.turns.filter((turn) => !turn.utterance.barge));
  console.log(`== ${group}: ${items.length} hovorů, ${turns.length} výměn (bez vět do řeči) ==`);
  console.log(`${pad('úsek', 44)} ${pad('n', 4)} ${pad('medián', 9)} p90`);
  for (const metric of metrics) {
    const summary = summarize(turns.map((turn) => metric.of(turn)));
    if (summary.n > 0) console.log(`${pad(metric.label, 44)} ${pad(String(summary.n), 4)} ${pad(fmt(summary.median), 9)} ${fmt(summary.p90)}`);
  }
  const toolTimings = items.flatMap((entry) => toolTimingsOf(entry.rows));
  for (const metric of toolMetrics) {
    const summary = summarize(toolTimings.map((timing) => metric.of(timing)));
    if (summary.n > 0) console.log(`${pad(metric.label, 44)} ${pad(String(summary.n), 4)} ${pad(fmt(summary.median), 9)} ${fmt(summary.p90)}`);
  }
  for (const line of checkLines(items.flatMap((entry) => entry.rows))) console.log(line);
  const greeting = summarize(items.map(greetingMs));
  if (greeting.n > 0) console.log(`${pad('připojení → pozdrav Báry (greet=model|code)', 44)} ${pad(String(greeting.n), 4)} ${pad(fmt(greeting.median), 9)} ${fmt(greeting.p90)}`);
  const connect = summarize(items.map(connectMs));
  if (connect.n > 0) console.log(`${pad('navázání WS na OpenAI (na hovor)', 44)} ${pad(String(connect.n), 4)} ${pad(fmt(connect.median), 9)} ${fmt(connect.p90)}`);
  const barges = items.flatMap((entry) => entry.rows.filter((row) => row.type === 'barge_in'));
  const stop = summarize(barges.map((row) => row.bara_stopped_at - row.onset_at));
  console.log(`skákání do řeči: ${barges.length}×, Bára zmlkla za medián ${fmt(stop.median)}, p90 ${fmt(stop.p90)}`);
  const costs = items.map(costOfCall);
  const openAi = costs.reduce((total, cost) => total + cost.openAi, 0);
  const anthropic = costs.reduce((total, cost) => total + cost.anthropic, 0);
  const azure = costs.reduce((total, cost) => total + cost.azure, 0);
  const minutes = costs.reduce((total, cost) => total + cost.minutes, 0);
  const perMinute = minutes > 0 ? ` = ${((openAi + anthropic + azure) / minutes).toFixed(4)} USD/min (${minutes.toFixed(2)} min zvuku)` : '';
  console.log(`útrata: OpenAI ${openAi.toFixed(4)} USD, Anthropic ${anthropic.toFixed(6)} USD, TTS (Azure, Gemini) ${azure.toFixed(5)} USD${perMinute}\n`);
}

for (const entry of data) {
  const cost = costOfCall(entry);
  const model = modelOf(entry);
  console.log(`-------- ${entry.call} (${entry.mode} ${model}; ${cost.note}; Haiku ${cost.anthropic.toFixed(6)} USD; ${cost.minutes.toFixed(2)} min)`);
  for (const turn of entry.turns) {
    const { utterance } = turn;
    const labels = turn.segments.map((segment) => `${segment.label}${segment.flushed ? '✂' : ''}`).join(' ');
    console.log(
      `${String(utterance.n).padStart(2)}${utterance.barge ? ' [do řeči]' : ''} ${utterance.text ?? '(řeč volajícího)'}\n` +
        `    první zvuk ${fmt(turn.firstSoundMs)}, překlenutí ${fmt(turn.firstBridgeMs)}, obsah ${fmt(turn.firstContentMs)}; úseky: ${labels || '–'}`,
    );
  }
  for (const row of entry.rows.filter((r) => r.type === 'barge_in')) {
    console.log(`  do řeči: Bára zmlkla za ${fmt(row.bara_stopped_at - row.onset_at)}`);
  }
  for (const line of detailsFor(entry.mode)(entry.rows)) console.log(`  ${line}`);
  console.log('');
}
