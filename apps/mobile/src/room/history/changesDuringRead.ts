import type { RoomPages } from './roomPages';

type Change = (data: RoomPages) => RoomPages;

/**
 * Zápisy a vrácení během rozběhlého čtení historie. Odpověď čtení je mít nemusí: server ji mohl
 * poskládat dřív, než změna proběhla, a dočtení starších přidá stránku k tomu, co bylo v cache na
 * jeho začátku. Do odpovědi se proto promítnou znovu (`applyTo`); změny jsou idempotentní, takže
 * nevadí, když už v ní jsou. Nové čtení (nový `signal`) začíná s prázdným seznamem, doběhlé čtení
 * a odchod z místnosti ho vyprázdní (`clear`): dotaz si `applyTo` nechá i bez pozorovatele.
 */
export function changesDuringRead() {
  let read: AbortSignal | null = null;
  let changes: readonly Change[] = [];

  return {
    started: (signal: AbortSignal) => {
      if (signal === read) return;
      read = signal;
      changes = [];
    },
    record: (change: Change) => {
      changes = [...changes, change];
    },
    clear: () => {
      changes = [];
    },
    applyTo: (data: RoomPages): RoomPages => changes.reduce((each, change) => change(each), data),
  };
}
