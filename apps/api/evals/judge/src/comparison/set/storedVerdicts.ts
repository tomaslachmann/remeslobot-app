import { createHash } from 'node:crypto';
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { readLabelledSet, type LabelledItem } from '../../labelled/labelledSet.ts';
import { record } from '../../record.ts';
import type { Verdict } from '../../verdicts.ts';
import { canonical } from '../compare.ts';
import { parsedJson } from '../oldJudges/OldJudge.ts';
import { oldJudgeOf, oldJudgeOfSchema } from '../oldJudges/registry.ts';
import { callsOf, schemaOf } from '../spend.ts';

/**
 * Verdikty starého soudce nad položkami sady z uložených artefaktů (#568), zadarmo a bez volání modelu.
 * Páruje se jen přesná shoda: druh, tvrzení, text i data pro soudce z požadavku, který soudce opravdu
 * dostal. U každého verdiktu se pamatuje model a jestli se instrukce rovnají dnešním: stará volání běžela
 * na starších instrukcích a je to třeba říct. Položka sady má jedno tvrzení; jiná se nepáruje.
 */

export type StoredVerdict = {
  run: string;
  model: string;
  instructions_sha: string;
  instructions_current: boolean;
  verdict: Verdict;
  reason: string;
  naturalness: number | null;
  cost_microusd: number | null;
};

/** Verdikty k položce od nejstaršího běhu. Položka bez záznamu je „starý soudce ji neposoudil“. */
export type StoredFile = { format_version: 1; description: string; items: Record<string, StoredVerdict[]> };

const sha = (text: string) => createHash('sha256').update(text).digest('hex').slice(0, 12);

const pairKey = (kind: string, claim: string, text: string[], context: unknown) => JSON.stringify([kind, claim, text, canonical(context)]);

function itemKey(item: LabelledItem): string {
  return pairKey(item.kind, item.claims[0]!, oldJudgeOf(item.kind)?.answer(item) ?? item.text, item.context);
}

/** Text odpovědi soudce; před ním může být neprůhledný blok úvah. */
function answerOf(call: Record<string, unknown>): unknown {
  const content: unknown = record(call.response).content;
  const part = (Array.isArray(content) ? content : []).map(record).find((entry) => entry.kind === 'text');

  return typeof part?.text === 'string' ? parsedJson(part.text) : null;
}

export function storedVerdicts(runs: { run: string; modelCalls: unknown }[], items: LabelledItem[], description: string): StoredFile {
  const wanted = new Map(items.filter((item) => item.claims.length === 1).map((item) => [itemKey(item), item.id]));
  const found: Record<string, StoredVerdict[]> = {};
  for (const { run, modelCalls } of [...runs].sort((a, b) => Number(a.run) - Number(b.run))) {
    for (const call of callsOf(modelCalls)) {
      const judge = oldJudgeOfSchema(schemaOf(call));
      const asked = judge?.request(record(call.request)) ?? null;
      const read = asked === null ? null : judge!.kind.read(asked.claims, answerOf(call));
      for (const verdict of read?.verdicts ?? []) {
        const id = wanted.get(pairKey(judge!.kind.name, verdict.claim, asked!.text, asked!.context));
        if (id !== undefined) {
          (found[id] ??= []).push({
            run,
            model: String(call.model),
            instructions_sha: sha(asked!.instructions),
            instructions_current: asked!.instructions === judge!.kind.instructions(),
            verdict: verdict.verdict,
            reason: verdict.reason,
            naturalness: read!.naturalness,
            cost_microusd: typeof call.cost_microusd === 'number' ? call.cost_microusd : null,
          });
        }
      }
    }
  }

  return { format_version: 1, description, items: found };
}

/** Běhy ze složky `<složka>/<id běhu>/eval-report/*.model-calls.json`. */
export function readStoredRuns(directory: string): { run: string; modelCalls: unknown }[] {
  return readdirSync(directory, { withFileTypes: true })
    .filter((entry) => entry.isDirectory())
    .flatMap((entry) => {
      const reports = join(directory, entry.name, 'eval-report');
      let files: string[] = [];
      try {
        files = readdirSync(reports).filter((file) => file.endsWith('.model-calls.json'));
      } catch {
        return [];
      }

      return files.map((file) => ({ run: entry.name, modelCalls: JSON.parse(readFileSync(join(reports, file), 'utf8')) as unknown }));
    });
}

export function readStoredFile(path: string): StoredFile {
  const file = JSON.parse(readFileSync(path, 'utf8')) as StoredFile;
  if (file.format_version !== 1 || typeof file.items !== 'object' || file.items === null) {
    throw new Error('uložené verdikty nemají format_version 1 a `items`');
  }

  return file;
}

/** Artefakty vyprší do 14. 11. 2026, proto se verdikty uloží do repa. Vrací kód ukončení. */
export function freezeMain(argv: string[]): number {
  const [artifacts, set, output] = argv;
  if (!artifacts || !set || !output) {
    process.stderr.write('Chybí složka artefaktů, sada nebo výstup.\n');

    return 1;
  }
  const description =
    'Verdikty starého soudce nad položkami labelled-v1 z uložených artefaktů eval-report (#568), přesná shoda tvrzení, textu a dat pro soudce. Běžely na instrukcích a modelech své doby, viz instructions_current a model. Položky dávek 1 a 2 se vybíraly i podle těchto verdiktů (PR #600).';
  writeFileSync(output, `${JSON.stringify(storedVerdicts(readStoredRuns(artifacts), readLabelledSet(set), description), null, 2)}\n`);

  return 0;
}
