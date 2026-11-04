import type { ComponentType } from 'react';
import { ClosedChapter, type ClosedChapterProps } from './closed/ClosedChapter';
import { OpenChapter, type OpenChapterProps } from './open/OpenChapter';

/** Co která podoba kapitoly potřebuje. */
type KindProps = { open: OpenChapterProps; closed: ClosedChapterProps };

export type ChapterKindName = keyof KindProps;

/** Vlastnosti kapitoly v podobě `state`: každá podoba chce svoje údaje. */
export type ChapterProps = { [Kind in ChapterKindName]: { readonly state: Kind } & KindProps[Kind] }[ChapterKindName];

/**
 * Registr podob kapitoly (návrh „Kapitola (zakázka)“): otevřená zakázka je karta s kroky,
 * uzavřená se sbalí na řádek se stavem. Nová podoba = nový modul a záznam tady.
 */
export const chapterKinds: { readonly [Kind in ChapterKindName]: ComponentType<KindProps[Kind]> } = {
  open: OpenChapter,
  closed: ClosedChapter,
};
