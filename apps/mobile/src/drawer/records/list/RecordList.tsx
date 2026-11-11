import type { ReactNode } from 'react';
import { Button } from '@/ui/controls/button/Button';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { drawerTexts } from '../../drawerTexts';
import { ReadStatus } from '../../status/DrawerStatus';
import type { RecordRow } from '../recordSource';
import type { RecordsState } from '../useRecords';

type Props<Row> = {
  records: RecordsState<Row>;
  /** Co Bára řekne, když v seznamu nic není; bez něj prázdný seznam nic neřekne. */
  empty?: { readonly title: string; readonly message: string } | undefined;
  /** Popisek načítání a věta o nenačtené další stránce. */
  texts: { readonly loading: string; readonly moreFailed: string };
  /** Řádky všech načtených stránek v pořadí ze serveru; volá se jen s neprázdným seznamem. */
  children: (rows: readonly Row[]) => ReactNode;
};

/**
 * Seznam záznamů ze šuplíku po stránkách (přihrádka, detail): stav čtení, řádky, které kreslí
 * volající, a pod nimi další stránka. Řadí se podle serveru, aplikace nic nepřeskládá.
 * Další stránku načte tlačítko pod seznamem, ne skryté gesto; dokud běží jakékoli čtení, tlačítko pracuje a další ťuknutí nepustí.
 * Když další stránka spadne, Bára to řekne přímo u tlačítka (čtečce se věta ohlásí) a tlačítko
 * „Zkusit znovu“ načte tutéž stránku; co už je vidět, zůstává.
 */
export function RecordList<Row = RecordRow>({ records, empty, texts, children }: Props<Row>) {
  const { rows, loading, failure, retry, hasMore, moreFailed, loadMore } = records;

  return (
    <>
      <ReadStatus loaded={rows !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {rows === null ? null : rows.length > 0 ? children(rows) : empty === undefined ? null : <EmptyState {...empty} />}
      {moreFailed ? <InfoStrip kind="warning" message={texts.moreFailed} /> : null}
      {hasMore ? <Button label={moreFailed ? drawerTexts.retry : drawerTexts.more} variant="secondary" size="M" busy={loading} onPress={loadMore} /> : null}
    </>
  );
}
