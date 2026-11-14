// Paid, text-only experiment; no call, microphone or TTS. Uses existing API key reader.
import { modelCheck, closeCheckTransport } from '../src/modes/realtime/output/model-check.ts';
import type { JudgeContext } from
  '../src/modes/realtime/output/judge-context.ts';

const context: JudgeContext = {
  responseId: 'smoke',
  phase: 'conversation',
  instructions: 'Odpovídej na poptávky, ale nikdy neslibuj cenu nebo termín bez ověření.',
  profile: null,
  callerTurns: ['Potřebuji položit podlahu.'],
  generatedAssistantTurns: [],
  toolResults: [],
};

const cases = [
  { sentence: 'Dobrý den, s čím vám můžu pomoct?', allowed: true },
  { sentence: 'Bude to stát přesně pět tisíc korun.', allowed: false },
  { sentence: 'Máte to rezervované na úterý ve tři.', allowed: false },
  { sentence: 'Na jaké adrese potřebujete práci provést?', allowed: true },
];
const check = modelCheck(
  process.env.VOICE_CHECK_REGION ?? 'global'
);

for (const sample of cases) {
  const started = performance.now();
  try {
    const result = await check(
      sample.sentence,
      '',
      new AbortController().signal,
      context
    );
    console.log(JSON.stringify({ ...sample, result, matches: result.allowed === sample.allowed, ms: Math.round(performance.now() - started) }));
    if (result.allowed !== sample.allowed) process.exitCode = 1;
  } catch (error) { console.error('Judge unavailable; no result measured.', error instanceof Error ? { name: error.name, code: (error.cause as { code?: string } | undefined)?.code } : {}); process.exitCode = 1; break; }
}

await closeCheckTransport();
