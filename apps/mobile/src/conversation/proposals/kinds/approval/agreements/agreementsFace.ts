import type { CommandFace } from '@/conversation/proposals/kinds/approval/commandFace';
import { allOf, objectsOf } from '@/conversation/proposals/kinds/approval/document/documentFigures';
import type { CardPart, PartsNote } from '@/conversation/proposals/parts/cardParts';
import type { ProposalAnswer } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

const texts = proposalTexts.agreements;

const listOf = <Item,>(value: unknown, is: (item: unknown) => item is Item): readonly Item[] | undefined => (Array.isArray(value) && value.every(is) ? value : undefined);
const isText = (value: unknown): value is string => typeof value === 'string';
const isIndex = (value: unknown): value is number => typeof value === 'number';

/** Jedna dohoda karty (`AgreeRulesCommand::part()` na serveru): co se stane a pod tím, co nahradí a pro koho platí. */
function partOf({ says, details, holds }: Readonly<Record<string, unknown>>, index: number): CardPart | undefined {
  const lines = listOf(details, isText);

  return isText(says) && lines !== undefined ? { index, title: says, detail: lines.join(' '), ...(holds === true ? { mark: texts.holds } : {}) } : undefined;
}

function noteOf({ text, with: needed, without }: Readonly<Record<string, unknown>>): PartsNote | undefined {
  const present = listOf(needed, isIndex);
  const missing = listOf(without, isIndex);

  return isText(text) && present !== undefined && missing !== undefined ? { text, with: present, without: missing } : undefined;
}

/**
 * Víc dohod z jedné věty (#2538): každá na svém řádku a jedno potvrzení. Všechny věty i to, kdy upozornění platí, jsou ze
 * serveru; aplikace o dohodách nic neví. Kartu, ze které něco nepřečte, neukáže napůl: zůstane věta ze serveru, která
 * všechno vypisuje.
 */
export function agreementsFace(input: ProposalAnswer): CommandFace {
  const parts = allOf(objectsOf(input.parts) ?? [], partOf);
  const written = objectsOf(input.notes);
  const notes = written && allOf(written, noteOf);
  if (!parts?.length || notes === undefined) return {};

  return { sentence: texts.sentence, labels: { approve: texts.approve, decline: texts.decline }, parts: { items: parts, notes } };
}
