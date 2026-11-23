// WER s více referencemi a přesnost kritických entit (M1, M2). Entita se bere ze skriptu s ručně psanými přijatelnými zápisy;
// žádný parser češtiny: porovnává se jen proti těmto seznamům.
import { wordDistance } from '../align.ts';
import type { Entity } from '../scripts.ts';
import { countFillers, normalize, withoutFillers, words } from '../text.ts';

export type EntityKind = 'number' | 'name' | 'correction';
export type EntityResult = { entity: Entity; kind: EntityKind; hit: boolean };

export type RecordingScore = {
  refWords: number;
  errors: number;
  entities: EntityResult[];
  outOfList: { found: number; total: number };
  fillers: { reference: number; hypothesis: number };
  segments: number;
  longestSegmentMs: number;
};

type Slot = { from: number; to: number; variants: string[][] };

export const kindOf = (entity: Entity): EntityKind =>
  entity.correction ? 'correction' : entity.variants.some((variant) => /\d/.test(variant)) ? 'number' : 'name';

/** Najde výskyty zápisu entit v referenci (delší entity první, bez překryvů). */
function findSlots(reference: readonly string[], entities: readonly Entity[]): Slot[] {
  const taken = new Array<boolean>(reference.length).fill(false);
  const slots: Slot[] = [];
  const ordered = entities
    .map((entity) => ({ entity, canonical: words(entity.variants[0]!) }))
    .filter(({ canonical }) => canonical.length > 0)
    .sort((a, b) => b.canonical.length - a.canonical.length);
  for (const { entity, canonical } of ordered) {
    for (let i = 0; i + canonical.length <= reference.length; i++) {
      const matches = canonical.every((token, k) => reference[i + k] === token && !taken[i + k]);
      if (!matches) continue;
      for (let k = 0; k < canonical.length; k++) taken[i + k] = true;
      slots.push({ from: i, to: i + canonical.length, variants: entity.variants.map((variant) => withoutFillers(words(variant))) });
    }
  }
  return slots.sort((a, b) => a.from - b.from);
}

/** Reference, kde každá entita má variantu zápisu nejbližší hypotéze (hladově, slot po slotu). */
export function bestReference(reference: readonly string[], entities: readonly Entity[], hypothesis: readonly string[]): string[] {
  const slots = findSlots(reference, entities);
  const choice = slots.map(() => 0);
  const build = (): string[] => {
    const out: string[] = [];
    let at = 0;
    slots.forEach((slot, i) => {
      out.push(...reference.slice(at, slot.from), ...slot.variants[choice[i]!]!);
      at = slot.to;
    });
    out.push(...reference.slice(at));
    return out;
  };
  slots.forEach((slot, i) => {
    if (slot.variants.length < 2) return;
    let bestVariant = 0;
    let bestDistance = Number.POSITIVE_INFINITY;
    for (let v = 0; v < slot.variants.length; v++) {
      choice[i] = v;
      const distance = wordDistance(build(), hypothesis);
      if (distance < bestDistance) {
        bestDistance = distance;
        bestVariant = v;
      }
    }
    choice[i] = bestVariant;
  });
  return build();
}

export function scoreRecording(input: {
  referenceText: string;
  entities: readonly Entity[];
  outOfList: readonly string[];
  finals: readonly { text: string; startMs: number; endMs: number }[];
}): RecordingScore {
  const hypothesisText = input.finals.map((segment) => segment.text).join(' ');
  const hypothesisAll = words(hypothesisText);
  const hypothesis = withoutFillers(hypothesisAll);
  const referenceAll = words(input.referenceText);
  const reference = withoutFillers(referenceAll);
  const padded = ` ${normalize(hypothesisText)} `;
  const contains = (variant: string) => padded.includes(` ${normalize(variant)} `);
  const tolerant = bestReference(reference, input.entities, hypothesis);
  return {
    refWords: reference.length,
    errors: wordDistance(tolerant, hypothesis),
    entities: input.entities.map((entity) => ({ entity, kind: kindOf(entity), hit: entity.variants.some(contains) })),
    outOfList: { found: input.outOfList.filter(contains).length, total: input.outOfList.length },
    fillers: { reference: countFillers(referenceAll), hypothesis: countFillers(hypothesisAll) },
    segments: input.finals.length,
    longestSegmentMs: Math.max(0, ...input.finals.map((segment) => segment.endMs - segment.startMs)),
  };
}
