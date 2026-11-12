// Dávka souběžných požadavků na jeden model (dynamické limity): kolik projde, kolik 429. Použití: node tools/cloud-tts/burst.ts <model> <počet>
import { CloudTtsError, cloudSynthesize } from '../../src/cloud-tts/synthesize.ts';

const [model = 'gemini-3.1-flash-tts-preview', count = '30'] = process.argv.slice(2);
const runs = await Promise.allSettled(Array.from({ length: Number(count) }, () => cloudSynthesize({ text: 'Hned se podívám.', voice: 'Kore', model })));
const errors = new Map<string, number>();
for (const run of runs) if (run.status === 'rejected') errors.set(run.reason instanceof CloudTtsError ? `${run.reason.status} ${run.reason.message.slice(0, 160)}` : String(run.reason), (errors.get(String(run.reason)) ?? 0) + 1);
const times = runs.flatMap((run) => (run.status === 'fulfilled' ? [run.value.totalMs] : [])).sort((a, b) => a - b);
console.log(`${model}: ${times.length}/${count} prošlo, celek min ${times[0]} ms, medián ${times[Math.floor(times.length / 2)]} ms, max ${times.at(-1)} ms; chyby: ${[...errors].map(([message, n]) => `${n}× ${message}`).join(' | ') || 'žádné'}`);
