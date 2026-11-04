import { stateSwitch } from '../../kinds/stateSwitch';
import { chapterKinds } from './chapterKinds';

/**
 * Kapitola vztahu se zákazníkem = jedna zakázka (`CONTEXT.md`, Zakázka). Podobu (otevřená
 * karta, nebo sbalený řádek) bere z registru `chapterKinds`, sama se podle ní nevětví.
 */
export const Chapter = stateSwitch(chapterKinds);
