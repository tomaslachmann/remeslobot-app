import type { RegistrationTextsSource } from './RegistrationTexts';

/** Texty obrazovky registrace zatím nejsou kde vzít. */
export class RegistrationTextsUnavailable extends Error {}

/**
 * TODO(#179): znění, verze a otisky souhlasů i krátké texty obrazovky registrace (nadpis,
 * políčka, řádek o zpracování údajů, tlačítko) dodá endpoint z #179, který zatím neexistuje.
 * Bez verze a otisku server registraci odmítne (#177), proto tenhle zdroj texty nevydá a
 * obrazovka souhlasů řekne, že registrace teď nejde. Žádné znění se tu neodhaduje. Až endpoint
 * bude, nahradí tenhle zdroj implementace `RegistrationTextsSource` nad generovaným klientem.
 */
export const placeholderRegistrationTexts: RegistrationTextsSource = {
  load: async () => {
    throw new RegistrationTextsUnavailable('Texty registrace dodá endpoint z #179.');
  },
};
