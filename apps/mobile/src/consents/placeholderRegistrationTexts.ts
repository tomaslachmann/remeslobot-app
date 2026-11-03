import type { ConsentName, RegistrationTextsSource } from './RegistrationTexts';

/** Povinné souhlasy podle dnešního kontraktu (`SignInRequest.consents`). */
const REQUIRED = ['terms', 'ai_assistant'] as const satisfies readonly ConsentName[];

// Kontrola při typecheck: seznam pokrývá všechny souhlasy z kontraktu.
const coversContract: Exclude<ConsentName, (typeof REQUIRED)[number]> extends never ? true : never = true;
void coversContract;

/**
 * ŠEV (#179, #177): znění, verze a otisky souhlasů i krátké texty obrazovky registrace dodá
 * endpoint z #179, který zatím neexistuje. Do té doby obrazovka ukazuje jen jména souhlasů
 * z kontraktu a neutrální nadpis a tlačítko; žádné znění se tu neodhaduje. Až endpoint bude,
 * nahradí tenhle zdroj implementace `RegistrationTextsSource` nad generovaným klientem
 * a registrace pošle i verzi a otisk podle #177.
 */
export const placeholderRegistrationTexts: RegistrationTextsSource = {
  load: async () => ({
    title: 'Souhlasy',
    consents: REQUIRED.map((name) => ({ name, label: name })),
    submit: 'Pokračovat',
  }),
};
