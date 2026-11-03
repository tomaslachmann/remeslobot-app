import type { components } from '@remeslobot/contracts';

export type ConsentName = NonNullable<components['schemas']['SignInRequest']['consents']>[number];

/** Políčko souhlasu na obrazovce registrace. */
export type ConsentField = { name: ConsentName; label: string };

/** Texty obrazovky registrace (Právní dokument v `CONTEXT.md`): nadpis, políčka, tlačítko. */
export type RegistrationTexts = { title: string; consents: ConsentField[]; submit: string };

/** Odkud obrazovka registrace texty bere. Tvar odpovědi API zná jen implementace. */
export interface RegistrationTextsSource {
  load(): Promise<RegistrationTexts>;
}

/** Registrace odejde, jen když jsou zaškrtnuté všechny povinné souhlasy. */
export function allAccepted(fields: readonly ConsentField[], accepted: ReadonlySet<ConsentName>): boolean {
  return fields.length > 0 && fields.every((field) => accepted.has(field.name));
}
