import type { StateKinds, StateProps } from '../../kinds/stateSwitch';
import { ClosedChapter, type ClosedChapterProps } from './closed/ClosedChapter';
import { OpenChapter, type OpenChapterProps } from './open/OpenChapter';

/** Co která podoba kapitoly potřebuje. */
type KindProps = { open: OpenChapterProps; closed: ClosedChapterProps };

/** Vlastnosti kapitoly v podobě `state`: každá podoba chce svoje údaje. */
export type ChapterProps = StateProps<KindProps>;

/**
 * Registr podob kapitoly (návrh „Kapitola (zakázka)“): otevřená zakázka je karta s kroky,
 * uzavřená se sbalí na řádek se stavem. Nová podoba = nový modul a záznam tady.
 */
export const chapterKinds: StateKinds<KindProps> = {
  open: OpenChapter,
  closed: ClosedChapter,
};
