// Report spiku #18 s2s: po režimech medián a p90 latence (konec řeči → první zvuk Báry, → překlenutí,
// → obsah), skákání do řeči, útrata a po hovorech přepisy a detaily režimu.
// Použití: node report.ts [deník.jsonl …]   (bez argumentů všechny deníky v data/)
import './src/config/data-dir.ts';
import { loadRows, type Row } from '../voice-latency/src/report/load.ts';
import { summarize } from '../voice-latency/src/report/stats.ts';
import { settings } from './src/config/settings.ts';
import { costOf } from './src/report/costs.ts';
import { detailsFor } from './src/report/details/registry.ts';
import { turnsOf, type Turn } from './src/report/turns.ts';

const rows = loadRows(process.argv.slice(2), settings.dataDir).filter((row) => typeof row.call === 'string');
const calls = Map.groupBy(rows, (row) => String(row.call));
const modeOf = (callRows: readonly Row[]) => callRows.find((row) => row.type === 'socket_open')?.mode as string | undefined;
const fmt = (value: number | null) => (value === null ? '–' : `${Math.round(value)} ms`);
const pad = (text: string, width: number) => text.padEnd(width);

type CallData = { call: string; mode: string; rows: Row[]; turns: Turn[] };
const data: CallData[] = [...calls]
  .map(([call, callRows]) => ({ call, mode: modeOf(callRows) ?? '?', rows: callRows, turns: turnsOf(callRows) }))
  .filter((entry) => entry.mode !== '?' && entry.turns.length > 0);

const metrics: { label: string; of(turn: Turn): number | null }[] = [
  { label: 'konec řeči → první zvuk Báry (cokoli)', of: (turn) => turn.firstSoundMs },
  { label: 'konec řeči → překlenutí (GPT-Live)', of: (turn) => turn.firstBridgeMs },
  { label: 'konec řeči → obsah od mozku', of: (turn) => turn.firstContentMs },
  { label: 'konec řeči → GPT-Live mluví sám (self)', of: (turn) => turn.firstSelfMs },
];

for (const [group, items] of Map.groupBy(data, (entry) => `${entry.call.startsWith('local-') ? 'lokálně' : 'hovor'} · ${entry.mode}`)) {
  const turns = items.flatMap((entry) => entry.turns.filter((turn) => !turn.utterance.barge));
  console.log(`== ${group}: ${items.length} hovorů, ${turns.length} výměn (bez vět do řeči) ==`);
  console.log(`${pad('úsek', 44)} ${pad('n', 4)} ${pad('medián', 9)} p90`);
  for (const metric of metrics) {
    const summary = summarize(turns.map((turn) => metric.of(turn)));
    if (summary.n > 0) console.log(`${pad(metric.label, 44)} ${pad(String(summary.n), 4)} ${pad(fmt(summary.median), 9)} ${fmt(summary.p90)}`);
  }
  const barges = items.flatMap((entry) => entry.rows.filter((row) => row.type === 'barge_in'));
  const stop = summarize(barges.map((row) => row.bara_stopped_at - row.onset_at));
  console.log(`skákání do řeči: ${barges.length}×, Bára zmlkla za medián ${fmt(stop.median)}, p90 ${fmt(stop.p90)}`);
  const costs = items.map((entry) => costOf(entry.rows));
  const openAi = costs.reduce((total, cost) => total + cost.openAi, 0);
  const anthropic = costs.reduce((total, cost) => total + cost.anthropic, 0);
  console.log(`útrata: OpenAI ${openAi.toFixed(4)} USD, Anthropic ${anthropic.toFixed(6)} USD\n`);
}

for (const entry of data) {
  const cost = costOf(entry.rows);
  console.log(`-------- ${entry.call} (${entry.mode}; ${cost.note}; Haiku ${cost.anthropic.toFixed(6)} USD)`);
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
