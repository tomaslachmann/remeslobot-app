import type { ReactElement } from 'react';
import type { IconName } from '@/ui/icon/icons';
import type { BadgeKindName } from '@/ui/status/badge/badgeKinds';

/**
 * Obsah karty widgetu. Karta nezná druhy dokladů: faktura, nabídka i e-mail jsou jen hlavička,
 * text, řádky a součet, které podá obrazovka.
 */
export type CardContent = {
  /**
   * Hlavička: ikona, název („Faktura 2026-042“), odznak stavu („Koncept“), název větou pro čtečku, když se napsaný nedá přečíst
   * („26. 10. – 1. 11.“), a šedá poznámka vpravo, odkud karta je („z kalendáře“).
   */
  readonly header?: { readonly icon?: IconName; readonly title: string; readonly badge?: BadgeKindName; readonly spoken?: string; readonly note?: string };
  /** Řádky nad textem bez oddělovačů, když karta nejdřív říká, komu a kudy (`ListRow`, 7j). */
  readonly lead?: readonly ReactElement[];
  /** Slova někoho jiného nad textem, odlišená podkladem, ať se nepletou s tím, co říká karta. */
  readonly quote?: CardQuoteContent;
  /** Text: nadpis („E-mail pro Svobodu“), ukázka obsahu a co místo nadpisu a ukázky řekne čtečka, když napsané nestačí („…“ u zkrácené zprávy). */
  readonly text?: { readonly title?: string; readonly spokenTitle?: string; readonly body: string; readonly spoken?: string };
  /** Řádky položek pod sebou (řádek seznamu `ListRow`: dlaždice kategorie nebo avatar, dva řádky textu, hodnota vpravo); karta mezi ně dá oddělovače. */
  readonly rows?: readonly ReactElement[];
  /** Podklad pod řádky: z čeho karta vychází, slova někoho jiného na vlastním podkladu jako `quote`. */
  readonly source?: CardQuoteContent;
  /** Patička se součtem („Celkem“, „15 130 Kč“). */
  readonly total?: { readonly label: string; readonly value: string };
};

/** Slova někoho jiného v kartě (`quote` nad textem, `source` pod řádky): čí jsou a co říkají; kreslí je `CardQuote`. */
export type CardQuoteContent = Pick<CardContent, 'header' | 'text'>;
