// Instrukce pro srovnání: `before` = přesně to, co dnes dostává hybrid i pipeline ve voice-s2s
// (realtimeBrainInstructions + textOutputPreamble + profil), `after` = oddíl Language and Pronunciation
// nahrazený oddílem a), `ssml` = after + oddíl b). Skládá se z hotových konstant, text se neparsuje.
import { languageSection } from '../../voice-s2s/src/speech/language.ts';
import { realtimeBrainInstructions, textOutputPreamble } from '../../voice-s2s/src/backend/prompt.ts';
import { profileInstructions } from '../../voice-s2s/src/callers/profile-prompt.ts';
import { spokenOutputSection } from '../prompt/spoken-output.ts';
import { ssmlOutputSection } from '../prompt/ssml-output.ts';
import type { Turn } from './turns/turns.ts';

export type Variant = 'before' | 'after' | 'ssml';
export const variants: readonly Variant[] = ['before', 'after', 'ssml'];

if (!realtimeBrainInstructions.includes(languageSection)) throw new Error('voice-s2s změnil skládání promptu: oddíl jazyka nenalezen');
const spokenBase = realtimeBrainInstructions.replace(languageSection, spokenOutputSection);

const base: Record<Variant, string> = {
  before: `${realtimeBrainInstructions}${textOutputPreamble}`,
  after: spokenBase,
  ssml: `${spokenBase}\n${ssmlOutputSection}`,
};

export const instructionsFor = (variant: Variant, turn: Turn): string => `${base[variant]}${profileInstructions(turn.profile)}`;
