let current: string | null = null;

/**
 * Časové pásmo firmy, ve které je uživatel přihlášený (`timezone` první firmy z `/me`, #686): v něm se
 * ukazují okamžiky, které server posílá v UTC (čas zprávy, „dnes“). `null` před přihlášením a u
 * uživatele bez firmy: platí pásmo telefonu. Nastavuje ho jen `Session` s každým stavem přihlášení.
 *
 * TODO(#457): sjednotit se vzorem pro data firmy z `/me`, který přináší #457 (kontext Reactu); hodnota
 * modulu sama obrazovku nepřekreslí, což při přepínání firem nebude stačit.
 */
export const companyTimeZone = (): string | null => current;

export function setCompanyTimeZone(timeZone: string | null): void {
  current = timeZone;
}
