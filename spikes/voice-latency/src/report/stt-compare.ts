// Srovnání přepisů (Deepgram, Azure, OpenAI): rychlost finálního přepisu po konci řeči a texty vedle sebe.
// Kotvy: skutečné věty z testovacího klienta (lokálně), jinak promluvy hlavního přepisu (hovor).
// Každý přepis se přiřadí první kotvě, která skončila nejpozději 1,5 s po něm.
import type { Row } from './load.ts';
import { summarize } from './stats.ts';

const fmt = (value: number | null) => (value === null ? '–' : `${Math.round(value)} ms`);

export function printSttComparison(rows: readonly Row[]): void {
  const utterances = rows.filter((row) => row.type === 'utterance' && typeof row.speech_end_at === 'number');
  const providers = [...new Set(utterances.map((row) => String(row.provider)))];
  if (providers.length < 2) return;

  console.log('== Srovnání přepisů ==');
  console.log(`${'přepis'.padEnd(12)} ${'promluv'.padEnd(8)} ${'konec řeči → final (medián / p90)'.padEnd(36)} skutečný konec → final (lokálně)`);
  const truths = rows.filter((row) => row.type === 'truth');
  for (const provider of providers) {
    const own = utterances.filter((row) => row.provider === provider);
    const latency = summarize(own.map((row) => row.final_at - row.speech_end_at));
    const truthLatency = summarize(
      own.map((row) => {
        const truth = truths.find((t) => t.call === row.call && Math.abs(t.speech_end_at - row.speech_end_at) < 1_500);
        return truth === undefined ? null : row.final_at - truth.speech_end_at;
      }),
    );
    console.log(
      `${provider.padEnd(12)} ${String(own.length).padEnd(8)} ${`${fmt(latency.median)} / ${fmt(latency.p90)}`.padEnd(36)} ${fmt(truthLatency.median)} / ${fmt(truthLatency.p90)}`,
    );
  }
  console.log('(OpenAI: konec řeči podle našeho VAD, commit po tichu `endpointing`; ostatní podle poskytovatele)\n');

  for (const [call, items] of Map.groupBy(utterances, (row) => String(row.call))) {
    const callTruths = truths.filter((row) => row.call === call);
    const anchors = (callTruths.length > 0 ? callTruths : items.filter((row) => row.primary)).map((row) => ({
      end: row.speech_end_at as number,
      text: callTruths.length > 0 ? String(row.text) : null,
      heard: new Map<string, string[]>(),
    }));
    for (const row of items) {
      const anchor = anchors.find((a) => row.speech_end_at <= a.end + 1_500) ?? anchors.at(-1);
      if (anchor === undefined) continue;
      const list = anchor.heard.get(row.provider) ?? [];
      list.push(row.text);
      anchor.heard.set(row.provider, list);
    }
    console.log(`-- ${call}`);
    for (const anchor of anchors) {
      if (anchor.text !== null) console.log(`   ${'řečeno'.padEnd(12)} ${anchor.text}`);
      for (const provider of providers) console.log(`   ${provider.padEnd(12)} ${(anchor.heard.get(provider) ?? ['–']).join(' | ')}`);
      console.log('');
    }
  }
}
