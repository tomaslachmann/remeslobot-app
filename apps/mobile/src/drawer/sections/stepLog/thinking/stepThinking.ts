import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';
import type { DrawerStep } from '../useSteps';
import { thinkingTexts as texts } from './thinkingTexts';

const isCueKind = (kind: string): kind is keyof typeof texts.cues => Object.hasOwn(texts.cues, kind);

/**
 * Proč se parťák ozval (#197), u kroku z myšlení (`thinking` z API): co ho k zamyšlení přivedlo (každý druh podnětu
 * jednou, v pořadí ze serveru) a podle které dohody jednal. `null` u kroku z rozhovoru a u kroku, o kterém aplikace
 * nic říct neumí (jen podněty, které nezná).
 */
export function stepWhy({ thinking }: DrawerStep, assistant: Assistant): string | null {
  if (thinking === undefined) return null;
  const kinds = [...new Set(thinking.cues.map(({ kind }) => kind))].filter(isCueKind);
  const parts = [...kinds.map((kind) => texts.cues[kind](assistant)), ...(thinking.agreement === null ? [] : [texts.agreement(thinking.agreement.sentence)])];

  return parts.length === 0 ? null : parts.join(', ');
}
