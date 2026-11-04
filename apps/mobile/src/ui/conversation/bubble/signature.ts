import type { ReactElement } from 'react';
import type { TextColor } from '../../theme';

/**
 * Kdo mluví, jak ho bublina podepíše. Mluvčí jsou části podpisu („Bára“, „AI za tebe“):
 * čtečka je spojí čárkou, popisek nad bublinou v místnosti tečkou („Bára · AI za tebe“).
 * Jeden zdroj pro oboje, ať čtečka i oči slyší totéž.
 */
export type Signature = {
  readonly speaker: readonly string[];
  /** Barva mluvčího v popisku (zákazník ve své barvě). */
  readonly tint: TextColor;
  /** Značka před podpisem (malá koule Báry), nebo nic. */
  readonly mark: ReactElement | null;
};
