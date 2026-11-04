import type { ComponentType } from 'react';
import { chapterKinds, type ChapterProps } from './chapterKinds';

/**
 * Kapitola vztahu se zákazníkem = jedna zakázka (`CONTEXT.md`, Zakázka). Podobu (otevřená
 * karta, nebo sbalený řádek) bere z registru `chapterKinds`, sama se podle ní nevětví.
 */
export function Chapter(props: ChapterProps) {
  const Kind = chapterKinds[props.state] as ComponentType<ChapterProps>;

  return <Kind {...props} />;
}
