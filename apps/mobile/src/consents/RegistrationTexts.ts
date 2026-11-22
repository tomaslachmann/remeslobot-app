import type { components } from '@remeslobot/contracts';

type SignInRequest = components['schemas']['SignInRequest'];

/** Přijetí souhlasu: jméno, verze a otisk znění, které uživatel viděl (kontrakt, #177). */
export type ConsentAcceptance = NonNullable<SignInRequest['consents']>[number];
/**
 * Výčet je zkompilovaný do vydané aplikace, server ale může přidat souhlas dřív, než se aplikace
 * aktualizuje (#336). Jméno se jen přeposílá zpět; žádný vyčerpávající `switch` ani `Record<ConsentName, …>`.
 */
export type ConsentName = ConsentAcceptance['name'];

/** Verze a otisk textů obrazovky registrace (`registration_texts`). */
export type TextsVersion = NonNullable<SignInRequest['registration_texts']>;

/** Dokument k přečtení nabídnutý nebo otevřený: jméno, verze a otisk znění, které aplikace ukázala (#178). */
export type DocumentView = NonNullable<SignInRequest['documents']>[number];

/** Dokument k přečtení (informace o zpracování údajů): text odkazu z API a znění v Markdownu. */
export type ReadableDocument = DocumentView & { title: string; content: string };

/** Rod, ve kterém se o novém uživateli mluví („pan“, „paní“); v registraci povinný (#1062). */
export type RegistrationGender = NonNullable<SignInRequest['gender']>;

/**
 * Co registrace posílá navíc k údajům přihlášení: rod, souhlasy, texty obrazovky, dokumenty
 * nabídnuté odkazem (`documents`) a zvlášť otevřené (`opened_documents`, #178).
 */
export type Registration = {
  gender: RegistrationGender;
  consents: ConsentAcceptance[];
  registration_texts: TextsVersion;
  documents: DocumentView[];
  opened_documents: DocumentView[];
};

/** Políčko souhlasu na obrazovce registrace se zněním, ke kterému se váže. */
export type ConsentField = ConsentAcceptance & { label: string };

/**
 * Texty obrazovky registrace (Právní dokument v `CONTEXT.md`): nadpis, vysvětlení, políčka,
 * informace pod políčky (A5) a tlačítko, s verzí a otiskem. Všechno prostý text, ne Markdown.
 * K nim dokumenty k přečtení, které obrazovka nabídne odkazem pod informací (#178).
 */
export type RegistrationTexts = {
  title: string;
  explanation: string;
  consents: ConsentField[];
  note: string;
  submit: string;
  version: TextsVersion;
  documents: ReadableDocument[];
};

/** Odkud obrazovka registrace texty bere. Tvar odpovědi API zná jen implementace. */
export interface RegistrationTextsSource {
  load(): Promise<RegistrationTexts>;
}

/**
 * Registrace s vybraným rodem a odškrtnutými souhlasy; `null`, dokud rod chybí (#1062) nebo
 * nejsou zaškrtnuté všechny povinné souhlasy.
 * Každý souhlas odejde s verzí a otiskem znění, které obrazovka ukázala. K nim dokumenty, které
 * obrazovka nabídla odkazem, a zvlášť ty, které si uživatel otevřel, ve znění, které viděl
 * (i když se mezitím načetlo nové). Otevřený dokument, který v aktuálních textech už není,
 * neodejde: server by neznámé jméno odmítl a zobrazení registraci blokovat nesmí.
 */
export function registrationOf(
  texts: RegistrationTexts,
  gender: RegistrationGender | null,
  accepted: ReadonlySet<ConsentName>,
  opened: readonly DocumentView[],
): Registration | null {
  if (gender === null || texts.consents.length === 0 || !texts.consents.every((field) => accepted.has(field.name))) return null;
  const offered = texts.documents.map(({ name, version, hash }) => ({ name, version, hash }));

  return {
    gender,
    consents: texts.consents.map(({ name, version, hash }) => ({ name, version, hash })),
    registration_texts: texts.version,
    documents: offered,
    opened_documents: opened.filter((view) => offered.some((document) => document.name === view.name)),
  };
}
