import type { components } from '@remeslobot/contracts';
import type { ProposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import type { CardParts } from '@/conversation/proposals/parts/cardParts';
import type { ProposalAnswer } from '@/conversation/proposals/proposalModule';
import type { SendLabels } from './sendTime/sendTimeTexts';
import type { CardContent } from '@/ui/conversation/widget/kinds/card/cardContent';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';

/** Jméno odloženého příkazu karty schválení, jak ho vypisuje kontrakt z registru na serveru (#1979): překlep neprojde kontrolou typů. */
export type CommandName = components['schemas']['CommandName'];

/**
 * Co o odloženém příkazu ví aplikace sama: věta místo věty návrhu (návrh ji nenese, nebo by opakovala obsah karty) a co přesně odejde (`preview` jako text,
 * nebo vlastní obsah karty `card` s tím, co místo nadpisu řekne čtečka). `unavailable`: proč schválit teď nejde;
 * schválení je pak vypnuté a čtečka ten důvod řekne.
 */
export type CommandFace = {
  readonly sentence?: string;
  /** Věta, když ji návrh nenese; s větou návrhu platí ta. */
  readonly fallback?: string;
  readonly preview?: string;
  readonly card?: Pick<CardContent, 'lead' | 'text' | 'rows' | 'total'> & { readonly spoken?: string };
  readonly unavailable?: string;
  /** Části, ze kterých jde schválit jen některé (#2538); které to jsou, říká odpověď ze serveru. */
  readonly parts?: Omit<CardParts, 'choosable'>;
  /** Popisky voleb, když se karta neptá na obyčejné schválení (jedna zpráva proti dohodě, #2537). */
  readonly labels?: { readonly approve: string; readonly decline: string };
  /** Popisky souhlasu, který říká, kdy zpráva zákazníkovi odejde (#2550); bez nich „Poslat …“. */
  readonly sends?: SendLabels;
  /** Schválení pošle zákazníkovi zprávu řemeslníkovým jménem (#1038): karta pak u zákazníka se zákazem kontaktu upozorní. */
  readonly toCustomer?: boolean;
};

/** Co příkaz ukáže v kartě ze svého vstupu. */
export type FaceOf = (input: ProposalAnswer, person: ProposalPerson | null, assistant: Assistant) => CommandFace;

/**
 * Registr obsahu příkazů: jména jen z výčtu kontraktu, hledá se obecným řetězcem, protože `command.type` je
 * v kontraktu otevřený a novější server může poslat příkaz mimo výčet.
 */
export const commandFacesOf = (faces: readonly (readonly [CommandName, FaceOf])[]): ReadonlyMap<string, FaceOf> => new Map(faces);
