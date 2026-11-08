import type { ComponentType } from 'react';
import type { TextStyle, ViewStyle } from 'react-native';
import type { IconName } from '@/ui/icon/icons';
import type { Signature } from '@/ui/conversation/bubble/signature';

/** Podrobnost v popisku: slovo (čas, kanál) a případně ikona před ním. */
export type BubbleDetail = { readonly label: string; readonly icon?: IconName };

/** Popisek nad bublinou: podpis mluvčího a podrobnosti (kanál, čas). */
export type BubbleLabelProps = { readonly signature: Signature; readonly details: readonly BubbleDetail[] };

/**
 * Tvar bubliny: zaoblení a odsazení rámu, písmo textu a popisek nad bublinou. `Stamp` je to,
 * co tvar potřebuje od obrazovky (v místnosti čas a kanál), nebo nic.
 */
export type BubbleForm<Stamp> = {
  /** Zpráva i s popiskem: jak široká nejvýš smí být. */
  readonly message: ViewStyle;
  readonly frame: ViewStyle;
  readonly text: TextStyle;
  /** Podrobnosti do popisku i pro čtečku (kanál a čas). */
  readonly details: (stamp: Stamp) => readonly BubbleDetail[];
  readonly Label: ComponentType<BubbleLabelProps>;
};
