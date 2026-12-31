import type { components } from '@remeslobot/contracts';
import type { ProposalAnswer } from '@/conversation/proposals/proposalModule';
import type { SendLabels } from '@/conversation/proposals/kinds/approval/sendTime/sendTimeTexts';
import { objectsOf } from '@/conversation/proposals/kinds/approval/document/documentFigures';

/** Čas z kroku řetězu, jak ho píše server: začátek a konec v ISO 8601 s posunem pásma firmy. */
export type StepTime = { readonly starts_at: string; readonly ends_at: string };

/** Co karta termínu ví z jednoho kroku řetězu; kroky se skládají do jedné karty. */
export type AppointmentPieces = {
  /** Druh termínu (`survey`, `work`), jen u kroku, který ho nese. */
  readonly kind?: string;
  /** Čas, který karta ukáže, a jak ho nazve (`role` dostane druh termínu). */
  readonly time?: { readonly parts: readonly StepTime[]; readonly role: (kind: string | undefined) => string };
  /** Čas, kterého se krok týká a který se mění nebo ruší (původní čas přesunu, rušený termín), a jak ho karta nazve; ukáže se nad časem `time`. */
  readonly previous?: { readonly parts: readonly StepTime[]; readonly role: (kind: string | undefined) => string };
  /** Popisky souhlasu, když je určuje úkon kroku (zrušení, přesun termínu, #2550). */
  readonly sends?: SendLabels;
  /** Znění zprávy zákazníkovi, jak odejde. */
  readonly message?: string;
};

/** Čte vstup jednoho kroku; krok, jehož vstup nejde přečíst, nic nepřispěje. */
export type StepReader = (input: ProposalAnswer) => AppointmentPieces;

/** Jméno kroku řetězu, jak ho vypisuje kontrakt z registru příkazů na serveru (#1979): překlep neprojde kontrolou typů. */
export type ChainStepName = components['schemas']['ChainStepName'];

/**
 * Registr kroků řetězu: jména jen z výčtu kontraktu, hledá se obecným řetězcem, protože vstup příkazu je volný JSON
 * a novější server může poslat krok mimo výčet.
 */
export const stepReadersOf = (readers: readonly (readonly [ChainStepName, StepReader])[]): ReadonlyMap<string, StepReader> => new Map(readers);

/** Časy z pole `parts`; pole, které nejde přečíst celé, neukáže nic (poloviční čas by mátl). */
export function timesOf(value: unknown): readonly StepTime[] | undefined {
  const parts = objectsOf(value)?.map(({ starts_at: start, ends_at: end }) => (typeof start === 'string' && typeof end === 'string' ? { starts_at: start, ends_at: end } : undefined));

  return parts && parts.length > 0 && parts.every((part) => part !== undefined) ? (parts as StepTime[]) : undefined;
}

/** Čas termínu, kterého se krok týká (`previous_parts`, #1978), pod popiskem `role`; chybí nebo nejde přečíst = nic. */
export function previousTime(input: ProposalAnswer, role: string): Pick<AppointmentPieces, 'previous'> {
  const parts = timesOf(input.previous_parts);

  return parts === undefined ? {} : { previous: { parts, role: () => role } };
}

export const textIn = (input: ProposalAnswer, field: string): string | undefined => {
  const value = input[field];

  return typeof value === 'string' && value.trim() !== '' ? value : undefined;
};
