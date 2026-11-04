import type { IconName } from '../../icon/icons';
import { colors, headerPillSizes, type FillColor } from '../../theme';

/** Druh pilulky v hlavičce: ikona, její velikost, odsazení zleva a podklad v klidu a při stisku. */
export type HeaderPillKind = {
  readonly icon: IconName;
  readonly iconSize: number;
  readonly paddingStart: number;
  readonly background: FillColor;
  readonly pressedBackground: FillColor;
};

/**
 * Registr pilulek hlavičky (návrh „Vstup a hlavička“, „Hlavička stránky“). Zpět je na Ploše
 * s šipkou a nese název, kam se vracíš („Zpět k Báře“). Šuplík stojí nad aurou rozhovoru,
 * proto má poloprůhledný Papír. Stisk návrh nekreslí: Zpět ztmavne jako secondary, Šuplík
 * přejde na plný Papír (volba agenta k #426). Nový druh = nový záznam.
 */
export const headerPillKinds = {
  back: {
    icon: 'back',
    ...headerPillSizes.back,
    background: colors.fill.surface,
    pressedBackground: colors.fill.surfacePressed,
  },
  drawer: {
    icon: 'archive',
    ...headerPillSizes.drawer,
    background: colors.fill.paperOnAura,
    pressedBackground: colors.fill.paper,
  },
} as const satisfies Record<string, HeaderPillKind>;

export type HeaderPillKindName = keyof typeof headerPillKinds;
