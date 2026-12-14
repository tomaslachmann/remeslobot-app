import type { ProposalAnswer } from '@/conversation/proposals/proposalModule';
import { objectsOf } from '@/conversation/proposals/kinds/approval/document/documentFigures';

/** Čas z kroku řetězu, jak ho píše server: začátek a konec v ISO 8601 s posunem pásma firmy. */
export type StepTime = { readonly starts_at: string; readonly ends_at: string };

/** Co karta termínu ví z jednoho kroku řetězu; kroky se skládají do jedné karty. */
export type AppointmentPieces = {
  /** Druh termínu (`survey`, `work`), jen u kroku, který ho nese. */
  readonly kind?: string;
  /** Čas, který karta ukáže, a jak ho nazve (`role` dostane druh termínu). */
  readonly time?: { readonly parts: readonly StepTime[]; readonly role: (kind: string | undefined) => string };
  /** Znění zprávy zákazníkovi, jak odejde. */
  readonly message?: string;
};

/** Čte vstup jednoho kroku; krok, jehož vstup nejde přečíst, nic nepřispěje. */
export type StepReader = (input: ProposalAnswer) => AppointmentPieces;

/** Časy z pole `parts`; pole, které nejde přečíst celé, neukáže nic (poloviční čas by mátl). */
export function timesOf(value: unknown): readonly StepTime[] | undefined {
  const parts = objectsOf(value)?.map(({ starts_at: start, ends_at: end }) => (typeof start === 'string' && typeof end === 'string' ? { starts_at: start, ends_at: end } : undefined));

  return parts && parts.length > 0 && parts.every((part) => part !== undefined) ? (parts as StepTime[]) : undefined;
}

export const textIn = (input: ProposalAnswer, field: string): string | undefined => {
  const value = input[field];

  return typeof value === 'string' && value.trim() !== '' ? value : undefined;
};
