// Spike #109: vyhodnocení deníků z `tools/dictation-run.ts` proti skriptům. Výstup je Markdown:
// metriky po kandidátech a prostředích, rozdíl s keyterms a bez nich a vážené skóre podle vah z oddílu 3.2.
// Použití: node --no-warnings report/dictation-score.ts [deník.jsonl | složka …] [--scripts cesta.md]
//          [--reference-dir složka s NN.reference.txt] [--device iphone] [--out vysledky.md]
import { existsSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { parseArgs } from 'node:util';
import { settings } from '../src/config/settings.ts';
import { DEFAULT_SCRIPTS, loadScripts } from '../src/dictation/scripts.ts';
import { metricsOf, ratio, type Metrics, type Scored } from '../src/dictation/score/aggregate.ts';
import { fixed, msText, pair, pct, ratioText, table } from '../src/dictation/score/format.ts';
import { scoreRecording } from '../src/dictation/score/reference.ts';
import { buildRuns, type Row } from '../src/dictation/score/run-metrics.ts';
import { CANDIDATES, CRITERIA, MAX_FINAL_P90_MS, MIN_NUMBERS_IN_QUIET, NOISY, QUIET, normalizeAcross } from '../src/dictation/score/weights.ts';

const { values, positionals } = parseArgs({
  allowPositionals: true,
  options: {
    scripts: { type: 'string', default: DEFAULT_SCRIPTS },
    'reference-dir': { type: 'string' },
    device: { type: 'string', default: 'iphone' },
    out: { type: 'string' },
  },
});

function journalFiles(paths: readonly string[]): string[] {
  const roots = paths.length > 0 ? paths : [join(settings.dataDir, 'dictation')];
  return roots.flatMap((path) => (statSync(path).isDirectory() ? readdirSync(path).filter((f) => f.endsWith('.jsonl')).map((f) => join(path, f)) : [path]));
}

const scripts = loadScripts(values.scripts);
const readRows = (file: string): Row[] =>
  readFileSync(file, 'utf8').split('\n').filter((line) => line.trim() !== '').map((line) => JSON.parse(line) as Row);

const allRuns = journalFiles(positionals).flatMap((file) => buildRuns(readRows(file), file));
// Běh s chybou providera se nepočítá (0 segmentů by dalo falešný WER); vypíše se zvlášť.
const failedRuns = allRuns.filter((run) => run.failureReason !== null);
const runs = allRuns.filter((run) => run.failureReason === null);
// Platí poslední pokus nahrávky (p2 přebije p1).
const latest = new Map<string, number>();
const slot = (r: { candidate: string; keyterms: boolean; recording: string; device: string }) => `${r.candidate}|${r.keyterms}|${r.recording}|${r.device}`;
for (const run of runs) latest.set(slot(run), Math.max(latest.get(slot(run)) ?? 0, run.attempt));
const scored: Scored[] = runs
  .filter((run) => run.attempt === latest.get(slot(run)))
  .flatMap((run) => {
    const script = scripts.get(run.recording);
    if (script === undefined) {
      console.error(`Deník ${run.file}: skript ${run.recording} neexistuje, přeskočeno`);
      return [];
    }
    const overrideFile = values['reference-dir'] === undefined ? '' : join(values['reference-dir'], `${run.recording}.reference.txt`);
    const referenceText = existsSync(overrideFile) ? readFileSync(overrideFile, 'utf8') : script.text;
    return [{ run, score: scoreRecording({ referenceText, entities: script.entities, outOfList: script.outOfList, finals: run.finals, onlyInReference: existsSync(overrideFile) }) }];
  });

if (scored.length === 0) {
  console.error('Žádné úspěšné běhy ke zpracování.');
  for (const run of failedRuns) console.error(`běh selhal: ${run.candidate}, nahrávka ${run.recording}, keyterms ${run.keyterms ? 'ano' : 'ne'}: ${run.failureReason}`);
  process.exit(1);
}

const where = (items: readonly Scored[], environments?: readonly string[], keyterms?: boolean, device?: string) =>
  items.filter(
    ({ run }) => (environments === undefined || environments.includes(run.environment)) && (keyterms === undefined || run.keyterms === keyterms) && (device === undefined || run.device === device),
  );
const candidates = [...new Set(scored.map(({ run }) => run.candidate))].sort();
const environments = ['ticho', 'ozvena', 'hluk', 'auto'].filter((env) => scored.some(({ run }) => run.environment === env));
const out: string[] = [];
if (failedRuns.length > 0) {
  out.push('## Běhy, které selhaly (nepočítají se)', '', table(['kandidát', 'nahrávka', 'keyterms', 'chyba'], failedRuns.map((run) => [run.candidate, run.recording, run.keyterms ? 'ano' : 'ne', String(run.failureReason).slice(0, 160)])), '');
}
const skippedTotal = scored.reduce((sum, item) => sum + item.score.skipped.entities, 0);
if (skippedTotal > 0) {
  const evaluatedTotal = scored.reduce((sum, item) => sum + item.score.entities.length, 0);
  out.push(`_Reference z \`--reference-dir\`: hodnotí se jen entity a slova mimo seznam, které jsou v referenčním textu. Hodnoceno ${evaluatedTotal} entit (všechny běhy dohromady), vynecháno ${skippedTotal} (nejsou v referenci)._`, '');
}

// 1. Metriky po kandidátech a prostředích.
out.push('## Metriky po kandidátech a prostředích', '');
const rows: string[][] = [];
for (const candidate of candidates) {
  for (const keyterms of [false, true]) {
    for (const env of [...environments, undefined]) {
      for (const device of [...new Set(scored.map(({ run }) => run.device))].sort()) {
        const m = metricsOf(where(scored.filter(({ run }) => run.candidate === candidate), env === undefined ? undefined : [env], keyterms, device));
        if (m.recordings === 0) continue;
        rows.push([
          candidate, env ?? 'vše', device, keyterms ? 'ano' : 'ne', String(m.recordings), pct(m.wer),
          ratioText(m.entities.all), ratioText(m.entities.number), ratioText(m.entities.name), ratioText(m.entities.correction),
          pair(m.m3), `${m.noPartialShare === null ? '–' : pct(m.noPartialShare, 0)} / ${m.latePartialShare === null ? '–' : pct(m.latePartialShare, 0)}`, pair(m.m4),
          `${fixed(m.settledPer100)} (${fixed(m.lastWordPer100)})`, `${m.segments} / ${msText(m.longestSegmentMs)}`, `${m.fillers.hit}/${m.fillers.total}`,
        ]);
      }
    }
  }
}
out.push(
  table(
    ['kandidát', 'prostředí', 'zařízení', 'keyterms', 'nahrávek', 'WER', 'entity celkem', 'čísla', 'jména a značky', 'opravy', 'M3 p50/p90 ms', 'segmentů bez partial / s partial až po konci řeči', 'M4 p50/p90 ms', 'M5 změn/100 sl. (poslední slovo)', 'segmentů / nejdelší ms', 'ehm hyp/ref'],
    rows,
  ),
  '',
  '_Čísla = entity, jejichž zápisy obsahují číslici. Jména a značky = ostatní entity mimo opravy (hrubé třídění podle zápisu ve skriptu, ne podle významu). M3 je čas od začátku segmentu k prvnímu partial; Druhý údaj ve sloupci o partial je podíl segmentů, jejichž první partial přišel až po konci řeči (text vzniká po commitu, ne živě); M3 je tam z principu aspoň délka segmentu a skóre ho za to penalizuje podle oddílu 3.2. M5 počítá změny už zobrazených slov mimo poslední, v závorce změny posledního slova. M7 pauzy a M8 halucinace se jen ukazují jako počet a nejdelší segment, neskórují se._',
  '',
);

// 2. Rozdíl s keyterms a bez nich (jen nahrávky, které existují v obou variantách).
out.push('## Přínos keyterms (s minus bez, jen shodné nahrávky)', '');
const diffRows: string[][] = [];
for (const candidate of candidates) {
  for (const env of [...environments, undefined]) {
    const mine = scored.filter(({ run }) => run.candidate === candidate && (env === undefined || run.environment === env));
    const key = ({ run }: Scored) => `${run.recording}|${run.device}`;
    const withSet = new Set(mine.filter(({ run }) => run.keyterms).map(key));
    const withoutSet = new Set(mine.filter(({ run }) => !run.keyterms).map(key));
    const both = (item: Scored) => withSet.has(key(item)) && withoutSet.has(key(item));
    const withK = metricsOf(mine.filter((item) => item.run.keyterms && both(item)));
    const withoutK = metricsOf(mine.filter((item) => !item.run.keyterms && both(item)));
    if (withK.recordings === 0) continue;
    const delta = (a: number | null, b: number | null) => (a === null || b === null ? '–' : `${a - b >= 0 ? '+' : ''}${((a - b) * 100).toFixed(1)} p. b.`);
    diffRows.push([
      candidate, env ?? 'vše', String(withK.recordings), delta(withK.wer, withoutK.wer),
      delta(ratio(withK.entities.all), ratio(withoutK.entities.all)), delta(ratio(withK.entities.name), ratio(withoutK.entities.name)), delta(ratio(withK.entities.number), ratio(withoutK.entities.number)),
      `${ratioText(withK.outOfList)} → s; ${ratioText(withoutK.outOfList)} → bez`,
    ]);
  }
}
out.push(table(['kandidát', 'prostředí', 'nahrávek', 'Δ WER', 'Δ entity celkem', 'Δ jména a značky (M2c/e)', 'Δ čísla', 'slova schválně mimo seznam, nalezená'], diffRows));
out.push('', '_Záporné Δ WER je zlepšení. Slova mimo seznam se hledají přesně v zápisu ze seznamu (bez skloňování), takže jde o orientační ukazatel, jestli nápověda slova nepřetáhne._', '');

// 3. Vážené skóre.
out.push('## Vážené skóre', '');
type Candidate = { name: string; items: Scored[]; usedKeyterms: boolean; m: Metrics; exclusions: string[]; values: Map<string, number | null> };
const evaluated: Candidate[] = candidates.map((name) => {
  const all = where(scored.filter(({ run }) => run.candidate === name), undefined, undefined, values.device);
  const withKeyterms = all.filter(({ run }) => run.keyterms);
  const items = withKeyterms.length > 0 ? withKeyterms : all;
  const m = metricsOf(items);
  const quiet = metricsOf(where(items, ['ticho']));
  const exclusions: string[] = [];
  const info = CANDIDATES[name];
  if (info === undefined) exclusions.push('neznámý kandidát (chybí cena)');
  if (info?.preview) exclusions.push('preview model (zkušební verze)');
  if (m.finalsWithoutTimes > 0 || m.segments === 0) exclusions.push('final bez časů v ms');
  if (m.m4.p90 !== null && m.m4.p90 > MAX_FINAL_P90_MS) exclusions.push(`M4 p90 ${msText(m.m4.p90)} ms nad ${MAX_FINAL_P90_MS}`);
  const quietNumbers = ratio(quiet.entities.number);
  if (quietNumbers !== null && quietNumbers < MIN_NUMBERS_IN_QUIET) exclusions.push(`čísla v tichu ${pct(quietNumbers, 0)} pod ${MIN_NUMBERS_IN_QUIET * 100} %`);
  const noisy = metricsOf(where(items, NOISY));
  const quietAll = metricsOf(where(items, QUIET));
  const v = new Map<string, number | null>([
    ['entities_noisy', ratio(noisy.entities.all)], ['entities_quiet', ratio(quietAll.entities.all)],
    ['wer_noisy', noisy.wer], ['wer_quiet', quietAll.wer],
    ['m4', m.m4.p90], ['m3', m.m3.median], ['m5', m.settledPer100],
    ['m2f', ratio(m.entities.correction)], ['cost', info?.usdPerMinute ?? null],
  ]);
  return { name, items, usedKeyterms: withKeyterms.length > 0, m, exclusions, values: v };
});
const survivors = evaluated.filter((candidate) => candidate.exclusions.length === 0);
const totals = new Map<string, number>();
const parts = new Map<string, Map<string, number>>();
for (const criterion of CRITERIA) {
  const normalized = normalizeAcross(new Map(survivors.map((c) => [c.name, c.values.get(criterion.key) ?? null])), criterion.higherIsBetter);
  parts.set(criterion.key, normalized);
  for (const [name, value] of normalized) totals.set(name, (totals.get(name) ?? 0) + value * criterion.weight);
}
const rawText = (key: string, value: number | null): string => fixed(value, key === 'cost' ? 4 : key === 'm4' || key === 'm3' ? 0 : 3);
const criterionRow = (criterion: (typeof CRITERIA)[number]): string[] => [
  criterion.label,
  String(criterion.weight),
  ...survivors.map((c) => `${((parts.get(criterion.key)!.get(c.name) ?? 0) * criterion.weight).toFixed(1)} (${rawText(criterion.key, c.values.get(criterion.key) ?? null)})`),
];
if (survivors.length === 0) out.push('Nikdo nepřežil vyřazovací podmínky, skóre se nepočítá.', '');
else {
  out.push(
    table(
      ['kritérium', 'váha', ...survivors.map((c) => c.name)],
      [
        ...CRITERIA.map(criterionRow),
        ['**Skóre (0–100)**', '100', ...survivors.map((c) => `**${(totals.get(c.name) ?? 0).toFixed(1)}**`)],
      ],
    ),
    '',
    '_V závorce je surová hodnota (podíl, ms, změny na 100 slov, USD/min). Rozdíl do 3 bodů je shoda; pak rozhodují M2a v hluku, EU bez smlouvy, keyterms za běhu, cena._',
    '',
  );
}
out.push(
  table(['kandidát', 'skóre z běhů', 'vyřazen'], evaluated.map((c) => [c.name, `${c.items.length} nahrávek, ${c.usedKeyterms ? 's keyterms' : 'bez keyterms (s keyterms žádné)'}, zařízení ${values.device}`, c.exclusions.length === 0 ? 'ne' : c.exclusions.join('; ')])),
  '',
  '_Vyřazovací podmínka „zpracování v EU bez Enterprise smlouvy“ se v kódu nehodnotí, posoudí se ručně._',
);

const text = out.join('\n');
if (values.out !== undefined) writeFileSync(values.out, `${text}\n`);
console.log(text);
