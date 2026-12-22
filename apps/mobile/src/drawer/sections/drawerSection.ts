import type { components } from '@remeslobot/contracts';
import type { ComponentType } from 'react';
import type { SegmentOption } from '@/ui/controls/segment/Segment';
import type { IconName } from '@/ui/icon/icons';
import type { ByAssistant } from '@/ui/identity/assistant/assistantIdentity';

/** Přepínač pohledu v přihrádce (návrh 11, šedý segment „A–Z / Naposledy“); výchozí je první volba. */
export type DrawerSectionToggle = {
  /** Co se přepíná; čtečka to přečte u skupiny. */
  readonly label: string;
  /**
   * Volby přepínače firmy `companyId`. Je to hook, ať popisek volby může nést i údaj ze serveru
   * (počet zakázek v pohledu, návrh 11c); hodnoty voleb a jejich pořadí se mezi rendery nemění.
   */
  readonly useOptions: (companyId: string) => readonly SegmentOption<string>[];
};

/** Co kostra přihrádky předá jejímu obsahu. */
export type DrawerSectionContentProps = {
  readonly companyId: string;
  /** Zvolená volba přepínače (`toggle`); `null` u přihrádky bez něj. */
  readonly view: string | null;
};

/** Údaje na dlaždici navíc k počtu (`DrawerSectionResource.figures`); prázdné u přihrádky, která je nemá. */
export type DrawerTileFigures = Readonly<Record<string, number | undefined>>;

/** Stálé jméno přihrádky, jak ho zná kontrakt (výčet u hledání, `StartDrawerSearchRequest.section`). */
export type DrawerSectionName = NonNullable<components['schemas']['StartDrawerSearchRequest']['section']>;

/**
 * Jedna přihrádka šuplíku (CONTEXT: Přihrádka). Všech devět je za tímhle rozhraním a jádro se
 * podle jména nevětví: nová přihrádka je nový modul ve vlastní podsložce a zápis v registru.
 */
export type DrawerSectionModule = {
  /** Stálé jméno z kontraktu (`DrawerSectionResource.name`). */
  readonly name: DrawerSectionName;
  /** Název pro řemeslníka na dlaždici i v hlavičce přihrádky; název o parťákovi nese jeho jméno a rod (#457, `forAssistant`). */
  readonly title: string | ByAssistant;
  readonly icon: IconName;
  /** Co lišta říká, když Bára hledá v téhle přihrádce („Hledám v Dokladech…“); celá věta, název se neskloňuje kódem. */
  readonly searching: string | ByAssistant;
  /** Co přihrádka řekne, dokud v ní nic není (`EmptyState`). */
  readonly empty: { readonly title: string; readonly message: string };
  /** Nejvýš jeden; přihrádka bez něj ukáže jen seznam. */
  readonly toggle?: DrawerSectionToggle;
  /** Obsah pod názvem a přepínačem; čtení, stránkování i vlastní prázdný stav si nese sám. Bez něj kostra ukáže `empty`. */
  readonly Content?: ComponentType<DrawerSectionContentProps>;
  /**
   * Údaj na dlaždici v celém šuplíku z počtu a údajů navíc (`figures`), které k přihrádce poslal server („3 rozdělané“,
   * „dluží 89 740 Kč“). Bez něj, nebo když vrátí `undefined`, má dlaždice jen název.
   */
  readonly tileCount?: (count: number, figures: DrawerTileFigures) => string | undefined;
  /** Tečka v rohu dlaždice z týchž údajů („něco čeká“, třeba faktura po splatnosti); bez ní dlaždice tečku nemá. */
  readonly tileAttention?: (count: number, figures: DrawerTileFigures) => boolean;
};
