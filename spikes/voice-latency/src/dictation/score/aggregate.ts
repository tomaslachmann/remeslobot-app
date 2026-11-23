// Sloučení výsledků více nahrávek do metrik jedné skupiny (kandidát × prostředí × keyterms).
import { summarize, type Summary } from '../../report/stats.ts';
import type { Run } from './run-metrics.ts';
import type { EntityKind, RecordingScore } from './reference.ts';

export type Scored = { run: Run; score: RecordingScore };
export type Ratio = { hit: number; total: number };

export type Metrics = {
  recordings: number;
  refWords: number;
  /** Chyby WER / slov reference; null bez dat. */
  wer: number | null;
  entities: Record<'all' | EntityKind, Ratio>;
  outOfList: Ratio;
  m3: Summary;
  /** Podíl segmentů, které nedostaly žádný partial před finálem. */
  noPartialShare: number | null;
  m4: Summary;
  settledPer100: number | null;
  lastWordPer100: number | null;
  segments: number;
  longestSegmentMs: number;
  fillers: Ratio;
  finalsWithoutTimes: number;
  /** Podíl segmentů s partial, kde první partial přišel až po konci řeči segmentu. */
  latePartialShare: number | null;
  skippedEntities: number;
};

export const ratio = (r: Ratio): number | null => (r.total === 0 ? null : r.hit / r.total);

export function metricsOf(items: readonly Scored[]): Metrics {
  const entities: Metrics['entities'] = { all: { hit: 0, total: 0 }, number: { hit: 0, total: 0 }, name: { hit: 0, total: 0 }, correction: { hit: 0, total: 0 } };
  const outOfList = { hit: 0, total: 0 };
  const fillers = { hit: 0, total: 0 };
  let refWords = 0;
  let errors = 0;
  let finalWords = 0;
  let settled = 0;
  let last = 0;
  let segments = 0;
  let longest = 0;
  let finalsWithoutTimes = 0;
  let late = 0;
  let skipped = 0;
  const m3: (number | null)[] = [];
  const m4: number[] = [];
  for (const { run, score } of items) {
    refWords += score.refWords;
    errors += score.errors;
    for (const result of score.entities) {
      for (const key of ['all', result.kind] as const) {
        entities[key].total++;
        if (result.hit) entities[key].hit++;
      }
    }
    outOfList.hit += score.outOfList.found;
    outOfList.total += score.outOfList.total;
    fillers.hit += score.fillers.hypothesis;
    fillers.total += score.fillers.reference;
    finalWords += run.stability.finalWords;
    settled += run.stability.settledChanges;
    last += run.stability.lastWordChanges;
    segments += score.segments;
    longest = Math.max(longest, score.longestSegmentMs);
    finalsWithoutTimes += run.finals.filter((segment) => !Number.isFinite(segment.startMs) || !Number.isFinite(segment.endMs)).length;
    late += run.latePartialSegments;
    skipped += score.skipped.entities;
    m3.push(...run.m3);
    m4.push(...run.m4);
  }
  return {
    recordings: items.length,
    refWords,
    wer: refWords === 0 ? null : errors / refWords,
    entities,
    outOfList,
    m3: summarize(m3),
    noPartialShare: m3.length === 0 ? null : m3.filter((value) => value === null).length / m3.length,
    m4: summarize(m4),
    settledPer100: finalWords === 0 ? null : (settled / finalWords) * 100,
    lastWordPer100: finalWords === 0 ? null : (last / finalWords) * 100,
    segments,
    longestSegmentMs: longest,
    fillers,
    finalsWithoutTimes,
    latePartialShare: m3.filter((value) => value !== null).length === 0 ? null : late / m3.filter((value) => value !== null).length,
    skippedEntities: skipped,
  };
}
