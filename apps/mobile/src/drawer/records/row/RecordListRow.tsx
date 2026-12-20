import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { recordKind } from '../kinds/recordKinds';
import type { RecordRow } from '../recordSource';

type Props = {
  row: RecordRow;
  /** Ťuknutí na řádek záznamu, který má detail (`useOpenRecord`). Bez něj se řádek jen čte. */
  onOpen?: (row: RecordRow) => void;
};

/**
 * Řádek záznamu ze šuplíku (přihrádka, výsledek hledání): název a podtitul ze serveru a vlevo
 * a vpravo to, co k němu dává jeho druh z registru. Tlačítko je jen řádek druhu, který má detail; záznam druhu,
 * který aplikace nezná, se ukáže a přečte, ale nikam nevede.
 */
export function RecordListRow({ row, onOpen }: Props) {
  const kind = recordKind(row.kind);
  const leading = kind?.leading?.(row);
  const trailing = kind?.trailing?.(row);
  const subtitle = kind?.subtitle?.(row, new Date().getFullYear()) ?? row.subtitle;
  const opens = onOpen !== undefined && kind?.detailHref !== undefined;

  return (
    <ListRow
      leading={leading}
      title={row.title}
      {...(subtitle === null ? {} : { subtitle })}
      {...(trailing === undefined ? {} : { trailing })}
      {...(opens ? { onPress: () => onOpen(row) } : {})}
    />
  );
}
