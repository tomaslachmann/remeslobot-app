import type { SegmentOption } from '@/ui/controls/segment/Segment';
import type { IconName } from '@/ui/icon/icons';

/** Přepínač pohledu v přihrádce (návrh 11, šedý segment „A–Z / Naposledy“); výchozí je první volba. */
export type DrawerSectionToggle = {
  /** Co se přepíná; čtečka to přečte u skupiny. */
  readonly label: string;
  readonly options: readonly SegmentOption<string>[];
};

/**
 * Jedna přihrádka šuplíku (CONTEXT: Přihrádka). Všech devět je za tímhle rozhraním a jádro se
 * podle jména nevětví: nová přihrádka je nový modul ve vlastní podsložce a zápis v registru.
 */
export type DrawerSectionModule = {
  /** Stálé jméno z kontraktu (`DrawerSectionResource.name`). */
  readonly name: string;
  /** Název pro řemeslníka na dlaždici i v hlavičce přihrádky. */
  readonly title: string;
  readonly icon: IconName;
  /** Co přihrádka řekne, dokud v ní nic není (`EmptyState`). */
  readonly empty: { readonly title: string; readonly message: string };
  /** Nejvýš jeden; přihrádka bez něj ukáže jen seznam. */
  readonly toggle?: DrawerSectionToggle;
};
