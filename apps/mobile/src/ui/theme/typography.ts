import type { TextStyle } from 'react-native';

/**
 * Typografická škála z návrhu („Komponenty · náš bootstrap“, 14a) v systémovém písmu:
 * SF Pro na iOS, Roboto na Androidu (rozhodnutí zakladatele „Systémové písmo“). Proto tu není
 * `fontFamily` a aplikace jiná písma nemá. Jediná výjimka je Google Sans v tlačítku „Pokračovat
 * přes Google“, které ho má podle pravidel značky (`signIn/providers/google/font`). Velikosti
 * rostou s velkým systémovým písmem; řádkování je kvůli háčkům nad verzálkami o kousek větší
 * než v návrhu (1.05 → 1.08–1.1). Prostrkání návrhu (−0.035 až −0.02 em) je přepočtené na body.
 */
export const typography = {
  /** Uvítání (14a): 36, extra tučně. */
  display: { fontSize: 36, lineHeight: 40, fontWeight: '800', letterSpacing: -1.26 },
  /** Hlavička stránky Šuplíku: 34. */
  pageTitle: { fontSize: 34, lineHeight: 37, fontWeight: '800', letterSpacing: -1 },
  /** Spodní list a kroky registrace (14a): 30. */
  title: { fontSize: 30, lineHeight: 33, fontWeight: '800', letterSpacing: -0.9 },
  /** Hlavička detailu: 24. */
  heading: { fontSize: 24, lineHeight: 27, fontWeight: '800', letterSpacing: -0.48 },
  /** Věta Báry, její hlavní hlas (návrh `700 24px/1.16`, prostrkání −.025em): 24, tučně. */
  sentence: { fontSize: 24, lineHeight: 28, fontWeight: '700', letterSpacing: -0.6 },
  /** Úvodní věta pod nadpisem uvítání: 17. */
  lead: { fontSize: 17, lineHeight: 25, fontWeight: '400' },
  /** Běžný text: 16. */
  body: { fontSize: 16, lineHeight: 23, fontWeight: '400' },
  /** Věta pod nadpisem kroku, popis: 15. */
  callout: { fontSize: 15, lineHeight: 22, fontWeight: '400' },
  /** Popisek tlačítka L (`controlSizes.L.label`) a hodnota v poli: 16, polotučně. */
  control: { fontSize: 16, lineHeight: 20, fontWeight: '600' },
  /** Text volby, odkaz, popisek tlačítka M (`controlSizes.M.label`), navrhovaná odpověď, tvoje bublina a nadpis textu ve widgetu: 15, polotučně. */
  calloutStrong: { fontSize: 15, lineHeight: 20, fontWeight: '600' },
  /** Jméno člověka v hlavičce místnosti (17a): 16, tučně. */
  personName: { fontSize: 16, lineHeight: 20, fontWeight: '700' },
  /** Čip, segment, hlavička widgetu a jméno v pilulce Báry (17a): 14, polotučně. */
  choice: { fontSize: 14, lineHeight: 18, fontWeight: '600' },
  /** Název dlaždice Šuplíku (návrh 14 / 1.2, polotučně) a krok v deníku (11h): 14, řádkování 17. */
  itemTitle: { fontSize: 14, lineHeight: 17, fontWeight: '600' },
  /** Popisek tlačítka S (`controlSizes.S.label`) a „řekni Báře“ u položky ceníku bez ceny: 13, polotučně. */
  controlSmall: { fontSize: 13, lineHeight: 16, fontWeight: '600' },
  /** Číslo dne v dlaždici dne: 20, extra tučně. */
  dayNumber: { fontSize: 20, lineHeight: 22, fontWeight: '800' },
  /** Název kapitoly (zakázky): 18, tučně. */
  cardTitle: { fontSize: 18, lineHeight: 23, fontWeight: '700' },
  /** Cena s jednotkou v ceníku: 18, extra tučně. */
  amount: { fontSize: 18, lineHeight: 23, fontWeight: '800' },
  /** Nadpis prázdného stavu a skupiny poznámek: 17, tučně. */
  sectionTitle: { fontSize: 17, lineHeight: 22, fontWeight: '700' },
  /** Popisek pole, chyba pod polem, podrobnost, text ve widgetu a ve stopě, čas v deníku: 13. */
  footnote: { fontSize: 13, lineHeight: 19, fontWeight: '400' },
  /** Počet na dlaždici Šuplíku: 12, řádkování 15 jako v návrhu. */
  tileCount: { fontSize: 12, lineHeight: 15, fontWeight: '400' },
  /** Odznak, „povinné“, odkaz S („Vrátit“ ve stopě), popisek nad bublinou v místnosti: 12, polotučně. */
  caption: { fontSize: 12, lineHeight: 16, fontWeight: '600' },
  /** Poznámka nad bublinou („hlasem · 0:06“) a původ údaje (kdo a kdy): 12. */
  note: { fontSize: 12, lineHeight: 16, fontWeight: '400' },
  /** Bubliny v místnosti (obrazovky 9a, 17a–c, 30d, 7d, 7i, 7j): 15. */
  message: { fontSize: 15, lineHeight: 21, fontWeight: '400' },
  /** Menší běžný text: tichá varianta widgetu, věta pod nadpisem stránky Šuplíku a text v kartě Šuplíku (krok kapitoly, deník, paměť, věta prázdného stavu), 14. */
  remark: { fontSize: 14, lineHeight: 20, fontWeight: '400' },
  /** Částka položky v řádku karty widgetu („8 400“): 16, tučně. */
  rowPrice: { fontSize: 16, lineHeight: 20, fontWeight: '700' },
  /** Součet ve widgetu („15 130 Kč“): 20, extra tučně. */
  total: { fontSize: 20, lineHeight: 24, fontWeight: '800' },
  /** Iniciály v avataru 96: 37 přepočtené podle 72 → 28 (rozhodnutí zakladatele k #424). */
  initialsLarge: { fontSize: 37, lineHeight: 41, fontWeight: '800' },
  /** Iniciály v avataru 48: 17, tučně. */
  initialsMedium: { fontSize: 17, lineHeight: 20, fontWeight: '700' },
  /** Iniciály v avataru 40: 15, tučně. */
  initialsSmall: { fontSize: 15, lineHeight: 18, fontWeight: '700' },
  // TODO(#441): avatar 18 dokreslí návrh; zatím 7 přepočtené podle 40 → 15.
  initialsTiny: { fontSize: 7, lineHeight: 9, fontWeight: '700' },
  /** Zkratka dne v dlaždici dne („ČT“): 11, polotučně. */
  dayName: { fontSize: 11, lineHeight: 13, fontWeight: '600' },
  /** Číslice v kódu z SMS: 24, tučně. */
  code: { fontSize: 24, lineHeight: 28, fontWeight: '700' },
} as const satisfies Record<string, TextStyle>;

export type TypographyRole = keyof typeof typography;
