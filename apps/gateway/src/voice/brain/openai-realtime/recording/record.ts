import { writeFileSync } from 'node:fs';
import { coverage } from './coverage.ts';
import { play } from './scenario.ts';
import { openRecording, type Limits } from './session.ts';

export const limits: Limits = { durationMs: 90_000, responses: 8 };

/** Odehraje scénář a zapíše očištěné události jako JSONL, i když běh skončí dřív. Vrátí, co se nepovedlo. */
export async function record(url: string, apiKey: string, file: string, report: (line: string) => void, caps = limits): Promise<string[]> {
  const session = openRecording(url, apiKey, caps);
  const problems: string[] = [];
  try {
    await play(session);
  } catch (error) {
    problems.push((error as Error).message);
  } finally {
    session.close();
    writeFileSync(file, session.lines.map((line) => `${JSON.stringify(line)}\n`).join(''));
  }
  report(`Událostí: ${session.lines.length}`);
  for (const { name, required, seen } of coverage(session.lines)) {
    report(`${seen ? 'ano' : 'NE '}  ${name}${required ? '' : ' (nepovinné)'}`);
    if (required && !seen) problems.push(`Chybí: ${name}`);
  }

  return problems;
}
