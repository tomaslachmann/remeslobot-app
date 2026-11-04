import type { ComponentType } from 'react';
import type { TextStyle, ViewStyle } from 'react-native';
import type { Signature } from '../signature';

/** Popisek nad bublinou: podpis mluvčího a podrobnosti (kanál, čas). */
export type BubbleLabelProps = { readonly signature: Signature; readonly details: readonly string[] };

/**
 * Tvar bubliny: zaoblení a odsazení rámu, písmo textu a popisek nad bublinou. `Stamp` je to,
 * co tvar potřebuje od obrazovky (v místnosti čas a kanál), nebo nic.
 */
export type BubbleForm<Stamp> = {
  readonly frame: ViewStyle;
  readonly text: TextStyle;
  /** Podrobnosti do popisku i pro čtečku (kanál a čas). */
  readonly details: (stamp: Stamp) => readonly string[];
  readonly Label: ComponentType<BubbleLabelProps>;
};
