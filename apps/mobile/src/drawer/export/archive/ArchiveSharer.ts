/**
 * Stáhne archiv exportu s přihlášením a nabídne ho systémovým sdílením (uložit do Souborů, poslat).
 * Port, ať karta jde vyzkoušet bez nativních modulů; v aplikaci `nativeArchiveSharer`.
 */
export type ArchiveSharer = {
  share: (url: string, headers: Record<string, string>) => Promise<void>;
  /** Smaže stažený archiv z telefonu (odhlášení): jsou v něm všechna data firmy. */
  clear: () => void;
};
