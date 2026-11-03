import type { components } from '@remeslobot/contracts';

type SignInRequest = components['schemas']['SignInRequest'];

/** Přijetí souhlasu: jméno, verze a otisk znění, které uživatel viděl (kontrakt, #177). */
export type ConsentAcceptance = NonNullable<SignInRequest['consents']>[number];
export type ConsentName = ConsentAcceptance['name'];

/** Verze a otisk textů obrazovky registrace (`registration_texts`). */
export type TextsVersion = NonNullable<SignInRequest['registration_texts']>;

/** Co registrace posílá navíc k údajům přihlášení. */
export type Registration = { consents: ConsentAcceptance[]; registration_texts: TextsVersion };

/** Políčko souhlasu na obrazovce registrace se zněním, ke kterému se váže. */
export type ConsentField = ConsentAcceptance & { label: string };

/**
 * Texty obrazovky registrace (Právní dokument v `CONTEXT.md`): nadpis, vysvětlení, políčka,
 * informace pod políčky (A5) a tlačítko, s verzí a otiskem. Všechno prostý text, ne Markdown.
 */
export type RegistrationTexts = {
  title: string;
  explanation: string;
  consents: ConsentField[];
  note: string;
  submit: string;
  version: TextsVersion;
};

/** Odkud obrazovka registrace texty bere. Tvar odpovědi API zná jen implementace. */
export interface RegistrationTextsSource {
  load(): Promise<RegistrationTexts>;
}

/**
 * Registrace s odškrtnutými souhlasy; `null`, dokud nejsou zaškrtnuté všechny povinné.
 * Každý souhlas odejde s verzí a otiskem znění, které obrazovka ukázala.
 */
export function registrationOf(texts: RegistrationTexts, accepted: ReadonlySet<ConsentName>): Registration | null {
  if (texts.consents.length === 0 || !texts.consents.every((field) => accepted.has(field.name))) return null;

  return {
    consents: texts.consents.map(({ name, version, hash }) => ({ name, version, hash })),
    registration_texts: texts.version,
  };
}
