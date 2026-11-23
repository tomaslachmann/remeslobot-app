// Metriky jednoho běhu z deníku `dictation-run`: latence prvního partial (M3) a finálu (M4), stabilita (M5), text pro WER a entity.
import { changedIndexes } from '../align.ts';
import { words } from '../text.ts';

export type Row = { type: string; at: number; [key: string]: any };

export type Run = {
  candidate: string;
  recording: string;
  environment: string;
  device: string;
  attempt: number;
  keyterms: boolean;
  file: string;
  failed: boolean;
  finals: { text: string; startMs: number; endMs: number }[];
  /** Latence prvního partial segmentu (ms); null = segment neměl žádný partial před finálem. */
  m3: (number | null)[];
  m4: number[];
  /** Změny už zobrazených slov mimo poslední a změny posledního slova (součet přes segmenty). */
  stability: { settledChanges: number; lastWordChanges: number; finalWords: number };
  partialCount: number;
  /** Segmenty, jejichž první partial přišel až po konci řeči segmentu (text až po commitu, ne živě). */
  latePartialSegments: number;
  failureReason: string | null;
};

/** Čas odeslání zvuku z audio pozice: interpolace mezi hodinovými záznamy `sent`, za posledním 1:1. */
export function wallClock(sent: readonly Row[]): (audioMs: number) => number {
  return (audioMs) => {
    let after = sent.findIndex((row) => row.audio_ms >= audioMs);
    if (after < 0) {
      const last = sent[sent.length - 1]!;
      return last.at + (audioMs - last.audio_ms);
    }
    if (after === 0) after = 1;
    const a = sent[after - 1]!;
    const b = sent[after]!;
    return a.at + ((audioMs - a.audio_ms) / Math.max(1, b.audio_ms - a.audio_ms)) * (b.at - a.at);
  };
}

export function stabilityOf(displays: readonly string[]): { settled: number; last: number } {
  let settled = 0;
  let last = 0;
  for (let i = 0; i + 1 < displays.length; i++) {
    const before = words(displays[i]!);
    const changed = changedIndexes(before, words(displays[i + 1]!));
    settled += changed.filter((index) => index < before.length - 1).length;
    if (changed.includes(before.length - 1)) last++;
  }
  return { settled, last };
}

export function buildRun(rows: readonly Row[], file: string): Run | null {
  const start = rows.find((row) => row.type === 'run_start');
  if (start === undefined) return null;
  const sent = rows.filter((row) => row.type === 'sent');
  const wall = sent.length > 0 ? wallClock(sent) : (audioMs: number) => start.at + audioMs;
  const run: Run = {
    candidate: start.candidate,
    recording: start.recording,
    environment: start.environment,
    device: start.device,
    attempt: start.attempt,
    keyterms: start.keyterms === true,
    file,
    failed: rows.some((row) => row.type === 'failed'),
    finals: [],
    m3: [],
    m4: [],
    stability: { settledChanges: 0, lastWordChanges: 0, finalWords: 0 },
    partialCount: 0,
    latePartialSegments: 0,
    failureReason: (rows.find((row) => row.type === 'failed')?.reason as string | undefined) ?? null,
  };
  let displays: string[] = [];
  let firstPartialAt: number | null = null;
  for (const row of rows.filter((candidate) => candidate.type === 'stt')) {
    if (row.kind === 'interim') {
      displays.push(row.text);
      firstPartialAt ??= row.at;
      run.partialCount++;
      continue;
    }
    run.finals.push({ text: row.text, startMs: row.start_ms, endMs: row.end_ms });
    run.m4.push(row.at - wall(row.end_ms));
    run.m3.push(firstPartialAt === null ? null : firstPartialAt - wall(row.start_ms));
    if (firstPartialAt !== null && firstPartialAt > wall(row.end_ms)) run.latePartialSegments++;
    const result = stabilityOf([...displays, row.text]);
    run.stability.settledChanges += result.settled;
    run.stability.lastWordChanges += result.last;
    run.stability.finalWords += words(row.text).length;
    displays = [];
    firstPartialAt = null;
  }
  return run;
}

/** Soubor může obsahovat víc běhů za sebou (dopsání do stejného `--out`): dělí se podle `run_start`. */
export function buildRuns(rows: readonly Row[], file: string): Run[] {
  const starts = rows.flatMap((row, index) => (row.type === 'run_start' ? [index] : []));
  return starts.flatMap((from, i) => {
    const run = buildRun(rows.slice(from, starts[i + 1] ?? rows.length), file);
    return run === null ? [] : [run];
  });
}
