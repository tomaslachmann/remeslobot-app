// Veřejné typy krystalizace (ADR 0037). Všechno je neměnné a serializovatelné do JSON.

/** Jednotka položky ceníku. */
export type JednotkaCeniku = 'm2' | 'bm' | 'ks' | 'h';

/**
 * Jednotka řečeného množství. `m` jsou metry bez upřesnění („dvacet dva metrů“);
 * podle položky ceníku znamenají m² nebo běžné metry.
 */
export type Jednotka = JednotkaCeniku | 'm';

/** Člověk z cache firmy (CONTEXT.md: Člověk). */
export interface Clovek {
  readonly id: string;
  /** Celé jméno, jak ho řemeslník zná: „Jana Horáková“, „Petr Svoboda“, „Stavby Novák“. */
  readonly jmeno: string;
}

/** Položka ceníku z cache firmy (CONTEXT.md: Položka ceníku). */
export interface PolozkaCeniku {
  readonly id: string;
  /** „pokládka vinylu“, „soklové lišty“, „práce“. */
  readonly nazev: string;
  readonly jednotka: JednotkaCeniku;
  /** Cena za jednotku v haléřích (celé číslo). */
  readonly cenaHalere: number;
  /** Další názvy, kterými řemeslník položku říká („kolínko“). */
  readonly aliasy?: readonly string[];
}

/** Data, nad kterými krystalizace pracuje. Přicházejí zvenku, modul nic nenačítá. */
export interface Kontext {
  readonly lide: readonly Clovek[];
  readonly cenik: readonly PolozkaCeniku[];
  /** Dnešní datum `YYYY-MM-DD`, od kterého se počítá „zítra“ nebo „v úterý“. */
  readonly dnes: string;
  /** Jak dlouhé ticho je pauza v řeči. Výchozí 800 ms. */
  readonly pauzaMs?: number;
}

/**
 * Jedna událost z rozpoznávače.
 *
 * - `zacatek`: řemeslník stiskl mikrofon, začíná nová nahrávka. Před první nahrávkou bloku
 *   ho posílat nemusí. Další nahrávka odpovídá na otázky, přidává řádky a opravuje; řádky
 *   z dřívějších nahrávek mění jen opravou nebo odpovědí na otázku k tomu slotu. Když
 *   předchozí nahrávka nedostala `domluveno`, `zacatek` ji ukončí stejně jako `domluveno`.
 * - `prepis`: celý dosavadní text nahrávky (rozpoznávač smí přepsat i starší slova).
 *   Přepis po `domluveno` bez nového `zacatek` je pozdní finální přepis téže nahrávky
 *   (iOS i Android ho posílají až po uvolnění mikrofonu): co mění ve spotřebované části,
 *   se ignoruje, nová slova na konci se zpracují jako před `domluveno`.
 * - `ticho`: tik hodin bez nového slova, aby šla poznat pauza, i když rozpoznávač mlčí.
 * - `domluveno`: řemeslník domluvil (pustil mikrofon).
 *
 * `cas` je v milisekundách od libovolného pevného bodu a neklesá.
 */
export type Vstup =
  | { readonly druh: 'zacatek'; readonly cas: number }
  | { readonly druh: 'prepis'; readonly text: string; readonly cas: number }
  | { readonly druh: 'ticho'; readonly cas: number }
  | { readonly druh: 'domluveno'; readonly cas: number };

/** Slot byl změněn explicitní opravou nebo odpovědí; `predchozi` je hodnota před ní. */
export interface Oprava<T> {
  readonly predchozi: T | null;
}

/**
 * Slot bloku.
 *
 * - `kandidat`: zatím nejistý, může se s dalšími slovy změnit.
 * - `ztuhly`: po pauze a jednoznačné shodě; mění se jen explicitní opravou.
 * - `nejasny`: víc možností nebo nesrozumitelné; po domluvení k němu vznikne jedna otázka.
 */
export type Slot<T> =
  | {
      readonly stav: 'kandidat' | 'ztuhly';
      readonly hodnota: T;
      /** Řečený úsek, ze kterého slot vznikl. */
      readonly text: string;
      readonly oprava: Oprava<T> | null;
    }
  | {
      readonly stav: 'nejasny';
      readonly moznosti: readonly T[];
      readonly text: string;
      readonly oprava: Oprava<T> | null;
    };

/** Tři věty, které krystalizace umí. */
export type Veta = 'faktura' | 'polozka' | 'termin';

/** Druh termínu (CONTEXT.md: Zaměření, nebo práce). */
export type DruhTerminu = 'zamereni' | 'prace';

/** Co se fakturuje nebo přidává: položka ceníku, nebo volný text („baterie“). */
export type Co =
  | { readonly druh: 'cenik'; readonly polozka: PolozkaCeniku }
  | { readonly druh: 'volny'; readonly text: string };

/**
 * Množství s pevnou přesností na tisíciny (numeric(12,3)). Minuty se převádějí na tisíciny hodiny
 * zaokrouhlením half-up: „hodina dvacet“ = 1,333 h, „dvacet minut“ = 0,333 h, „40 minut“ = 0,667 h.
 */
export interface Mnozstvi {
  /** 1,5 h = 1500. */
  readonly tisiciny: number;
  readonly jednotka: Jednotka | null;
  /**
   * Činitelé součinu „čtyři krát tři sedmdesát“ v tisícinách ([4000, 3700]), jinak null.
   * Součin rozměrů je vždy množství, nikdy cena; u volného textu bez jednotky jsou to m².
   */
  readonly cinitele: readonly number[] | null;
}

/** Řečená cena v haléřích: za jednotku („po šesti stech“), nebo za celý řádek („za osm tisíc“). */
export interface Cena {
  readonly halere: number;
  readonly za: 'jednotku' | 'radek';
}

export interface Radek {
  readonly co: Slot<Co> | null;
  readonly kolik: Slot<Mnozstvi> | null;
  /** Jen když cenu řekl řemeslník; jinak platí cena z ceníku. */
  readonly cena: Slot<Cena> | null;
  /**
   * Náhled částky řádku v haléřích **bez DPH**, null když chybí údaj. Jen náhled pro oko;
   * závazně (DPH, zaokrouhlení, doklad) počítá server (ADR 0039).
   */
  readonly castkaHalere: number | null;
}

/**
 * Náhled součtu v haléřích **bez DPH**, jen pro oko při diktování. Není závazný: celkem, DPH,
 * zaokrouhlení i doklad počítá znovu server (`DocumentTotals`, ADR 0039) z ceníku a profilu firmy.
 * `uplne` je false, když některému řádku chybí částka.
 */
export interface Celkem {
  readonly halere: number;
  readonly uplne: boolean;
}

/** Blok, který v rozhovoru vzniká z řeči. */
export interface Blok {
  readonly veta: Slot<Veta> | null;
  readonly kdo: Slot<Clovek> | null;
  /** Řádky faktury nebo položek; řádky se jen přidávají, jejich pořadí se nemění. */
  readonly radky: readonly Radek[];
  /** Termín: druh, den (`YYYY-MM-DD`) a čas (`HH:MM`). */
  readonly druh: Slot<DruhTerminu> | null;
  readonly den: Slot<string> | null;
  readonly cas: Slot<string> | null;
  /** Náhled součtu bez DPH, nikdy závazný; závazně počítá server (ADR 0039). */
  readonly celkem: Celkem | null;
  /** Úseky, kterým stabilizátor nerozuměl, pro model na serveru. */
  readonly zbytek: readonly string[];
}

/** Adresa slotu v bloku. */
export type SlotId =
  | 'veta'
  | 'kdo'
  | 'druh'
  | 'den'
  | 'cas'
  | `radky.${number}.${'co' | 'kolik' | 'cena'}`;

/** Otázka po domluvení; nejvýš jedna na slot. */
export interface Otazka {
  readonly slot: SlotId;
  readonly text: string;
}
