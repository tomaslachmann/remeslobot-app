// Report spiku #18: medián a p90 po úsecích a celkem, skutečná mezera z nahrávek a seznam přepisů.
// Použití: node report.ts [deník.jsonl …]   (bez argumentů vezme všechny deníky v data/)
import { existsSync } from 'node:fs';
import { settings } from './src/config/settings.ts';
import { loadRows, type Row } from './src/report/load.ts';
import { recordingGaps } from './src/report/recording-gaps.ts';
import { segments, type ExchangeExtra } from './src/report/segments.ts';
import { share, summarize } from './src/report/stats.ts';
import { printSttComparison } from './src/report/stt-compare.ts';

const rows = loadRows(process.argv.slice(2), settings.dataDir);
const exchanges = rows.filter((row) => row.type === 'exchange');
const fmt = (value: number | null) => (value === null ? '–' : `${Math.round(value)} ms`);
const pad = (text: string, width: number) => text.padEnd(width);

/** Skutečný konec řeči z testovacího klienta: `truth` nejblíž konci řeči podle Deepgramu (do 3 s). */
function truthOf(exchange: Row): Row | undefined {
  const distance = (row: Row) => Math.abs(row.speech_end_at - exchange.speech_end_at);
  return rows
    .filter((row) => row.type === 'truth' && row.call === exchange.call && distance(row) < 3_000)
    .sort((a, b) => distance(a) - distance(b))[0];
}

function extra(exchange: Row): ExchangeExtra {
  const truth = truthOf(exchange);
  const onset = rows.find((row) => row.type === 'ws_onset' && row.call === exchange.call && row.n === exchange.n);
  return { truthEndAt: truth?.speech_end_at ?? null, wsOnsetAt: onset?.onset_at ?? null };
}

const where = (e: Row) => (String(e.call).startsWith('local-') ? 'lokálně' : 'hovor');
const groups = Map.groupBy(exchanges, (e) => `${where(e)} · ${e.mode} · ${e.speech}${e.voice ? ` · ${e.voice}` : ''}`);
console.log(`Výměn: ${exchanges.length}, hovorů: ${new Set(exchanges.map((e) => e.call)).size}\n`);

for (const [group, items] of groups) {
  console.log(`== ${group} (${items.length} výměn) ==`);
  console.log(`${pad('úsek', 52)} ${pad('n', 4)} ${pad('medián', 9)} p90`);
  for (const segment of segments) {
    const summary = summarize(items.map((e) => segment.of(e, extra(e))));
    if (summary.n === 0) continue;
    console.log(`${pad(segment.label, 52)} ${pad(String(summary.n), 4)} ${pad(fmt(summary.median), 9)} ${fmt(summary.p90)}`);
  }
  const totals = items.map((e) => segments.find((s) => s.key === 'server_total')!.of(e, extra(e))).filter((v): v is number => v !== null);
  console.log(`podíl výměn s „konec řeči → talk přijat“ nad 0,5 s: ${share(totals, (v) => v > 500)}, nad 1,5 s: ${share(totals, (v) => v > 1500)}\n`);
}

const interims = rows.filter((row) => row.type === 'stt' && row.primary !== false && row.kind === 'interim' && typeof row.audio_end_wall === 'number');
const interimLag = summarize(interims.map((row) => row.at - row.audio_end_wall));
console.log("* první hlasitý rámec po odeslání odpovědi: Bára, pokud ji WebSocket slyší, jinak volající nebo šum.\n");
console.log(`Interim: ${interimLag.n} výsledků, zpoždění za zvukem medián ${fmt(interimLag.median)}, p90 ${fmt(interimLag.p90)}`);
const firstInterim = summarize(exchanges.map((e) => (e.first_interim_at && e.speech_start_at ? e.first_interim_at - e.speech_start_at : null)));
console.log(`Začátek řeči → první interim: medián ${fmt(firstInterim.median)}, p90 ${fmt(firstInterim.p90)}\n`);

const recordings = rows.filter((row) => row.type === 'recording' && typeof row.file === 'string' && existsSync(row.file));
if (recordings.length > 0) {
  console.log('== Nahrávky: konec řeči volajícího → začátek Báry (skutečná latence) ==');
  const all: number[] = [];
  for (const recording of recordings) {
    const result = recordingGaps(recording.file);
    all.push(...result.gapsMs);
    console.log(`${recording.conversation}: ${result.note}; mezery ${result.gapsMs.join(', ') || '–'} ms`);
  }
  const summary = summarize(all);
  console.log(`CELKEM z nahrávek: n ${summary.n}, medián ${fmt(summary.median)}, p90 ${fmt(summary.p90)}`);
  console.log(`cíl medián ≤ 1500 ms: ${summary.median !== null && summary.median <= 1500 ? 'splněno' : 'nesplněno'}`);
  console.log(`přemosťovací fráze (cíl 0,5 s) by byla potřeba u ${share(all, (v) => v > 500)} výměn\n`);
} else {
  console.log('Nahrávky: žádná stažená (po hovoru přijde webhook /recording).\n');
}

printSttComparison(rows);

console.log('== Výměny ==');
for (const [call, items] of Map.groupBy(exchanges, (e) => String(e.call))) {
  console.log(`-- ${call}`);
  for (const e of items) {
    const truth = truthOf(e);
    if (truth) console.log(`   řečeno:   ${truth.text}`);
    const flags = [e.trigger, `interim ${e.interim_count}`, ...(e.overlap ? ['během řeči Báry'] : [])].join(', ');
    console.log(`${String(e.n).padStart(2)} slyšela:  ${e.heard}  [${flags}]`);
    if (e.mode !== 'echo') console.log(`   Bára:     ${e.reply_text ?? `(chyba: ${e.error})`}`);
  }
  for (const ignored of rows.filter((r) => r.type === 'ignored_overlap' && r.call === call)) {
    console.log(`   (zahozeno starou verzí, mluvila Bára): ${ignored.heard}`);
  }
  for (const barge of rows.filter((r) => r.type === 'barge_in' && r.call === call)) {
    console.log(`   (barge-in ve výměně ${barge.n}, Bára zmlkla po ${barge.at - barge.speaking_from} ms): ${barge.heard}`);
  }
}
