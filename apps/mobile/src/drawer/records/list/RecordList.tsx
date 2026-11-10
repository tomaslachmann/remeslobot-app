import type { ReactNode } from 'react';
import { Button } from '@/ui/controls/button/Button';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { drawerTexts } from '../../drawerTexts';
import { ReadStatus } from '../../status/DrawerStatus';
import type { RecordRow } from '../recordSource';
import type { RecordsState } from '../useRecords';

type Props = {
  records: RecordsState;
  /** Co Bára řekne, když v seznamu nic není. */
  empty: { readonly title: string; readonly message: string };
  /** Popisek načítání, „Ukázat další“ a věta o nenačtené další stránce. */
  texts: { readonly loading: string; readonly more: string; readonly moreFailed: string };
  /** Řádky všech načtených stránek v pořadí ze serveru; volá se jen s neprázdným seznamem. */
  children: (rows: readonly RecordRow[]) => ReactNode;
};

/**
 * Seznam záznamů ze šuplíku po stránkách (přihrádka, detail): stav čtení, řádky, které kreslí
 * volající, a pod nimi další stránka. Řadí se podle serveru, aplikace nic nepřeskládá.
 * Další stránku načte tlačítko pod seznamem, ne skryté gesto; dokud běží jakékoli čtení, tlačítko pracuje a další ťuknutí nepustí.
 * Když další stránka spadne, Bára to řekne přímo u tlačítka (čtečce se věta ohlásí) a tlačítko
 * „Zkusit znovu“ načte tutéž stránku; co už je vidět, zůstává.
 */
export function RecordList({ records, empty, texts, children }: Props) {
  const { rows, loading, failure, retry, hasMore, moreFailed, loadMore } = records;

  return (
    <>
      <ReadStatus loaded={rows !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {rows === null ? null : rows.length === 0 ? <EmptyState {...empty} /> : children(rows)}
      {moreFailed ? <InfoStrip kind="warning" message={texts.moreFailed} /> : null}
      {hasMore ? <Button label={moreFailed ? drawerTexts.retry : texts.more} variant="secondary" size="M" busy={loading} onPress={loadMore} /> : null}
    </>
  );
}
