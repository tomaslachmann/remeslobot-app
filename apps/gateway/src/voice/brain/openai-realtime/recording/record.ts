import { writeFileSync } from 'node:fs';
import { coverage } from './coverage.ts';
import { looksLikeKey } from './redact.ts';
import { play } from './scenario.ts';
import { openRecording, RecordingError, type Limits } from './session.ts';

export const limits: Limits = { durationMs: 90_000, responses: 8 };

/**
 * Odehraje scénář a zapíše očištěné události jako JSONL, i když běh skončí dřív. Vrátí, co se nepovedlo.
 * Log běhu je veřejný: do hlášení nesmí obsah zprávy ani text cizí chyby.
 */
export async function record(url: string, apiKey: string, file: string, report: (line: string) => void, caps = limits): Promise<string[]> {
  const session = openRecording(url, apiKey, caps);
  const problems: string[] = [];
  try {
    await play(session);
  } catch (error) {
    problems.push(error instanceof RecordingError ? error.message : 'Událost má nečekaný tvar');
  } finally {
    session.close();
  }
  const recording = session.lines.map((line) => `${JSON.stringify(line)}\n`);
  const suspicious = session.lines.flatMap(({ step }, index) => looksLikeKey(recording[index]!, apiKey) ? [`krok ${step}, řádek ${index + 1}`] : []);
  if (suspicious.length > 0) {
    return [...problems, `V nahrávce zůstalo něco podobného klíči, soubor se nezapsal (${suspicious.join('; ')})`];
  }
  writeFileSync(file, recording.join(''));
  report(`Událostí: ${session.lines.length}`);
  for (const { name, required, seen } of coverage(session.lines)) {
    report(`${seen ? 'ano' : 'NE '}  ${name}${required ? '' : ' (nepovinné)'}`);
    if (required && !seen) problems.push(`Chybí: ${name}`);
  }

  return problems;
}
