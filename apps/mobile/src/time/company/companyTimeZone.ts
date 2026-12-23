let current: string | null = null;

/**
 * Časové pásmo firmy, ve které je uživatel přihlášený (`timezone` první firmy z `/me`, #686): v něm se
 * ukazují okamžiky, které server posílá v UTC (čas zprávy, „dnes“). `null` před přihlášením a u
 * uživatele bez firmy: platí pásmo telefonu. Nastavuje ho jen `Session` s každým stavem přihlášení.
 *
 * Hodnota modulu sama obrazovku nepřekreslí. Stačí to, protože aplikace pracuje jen s první firmou účtu;
 * přepínání firem by potřebovalo kontext Reactu jako `SessionAssistant`.
 */
export const companyTimeZone = (): string | null => current;

export function setCompanyTimeZone(timeZone: string | null): void {
  current = timeZone;
}
