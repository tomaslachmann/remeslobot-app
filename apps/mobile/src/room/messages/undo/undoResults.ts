import type { RoomMessage } from '@/room/history/roomSource';
import { roomTexts } from '@/room/roomTexts';

/**
 * Jak „Vrátit“ dopadlo. `retracted`: zpráva z historie mizí a její text jde opravit a poslat znovu;
 * jinak v historii zůstává ve stavu z odpovědi a text se do psaní nevrací. `notice` je věta pro
 * řemeslníka (`null` = není co říct).
 */
export type UndoResult = { readonly retracted: boolean; readonly notice: string | null };

/** Zpráva po „Vrátit“ zůstala ve stavu, se kterým aplikace nepočítá: ukáže se tak, jak ji poslal server. */
const kept: UndoResult = { retracted: false, notice: null };

/**
 * Výsledek „Vrátit“ podle stavu zprávy v odpovědi (`POST …/messages/{message}/undo`). `undone`:
 * čekající zpráva neodešla. `unknown`: vrátil se jen nový pokus zprávy, jejíž dřívější pokus možná
 * došel; zpráva je zase „neznámá“ (rozhodnutí zakladatele 14. 11. 2026, #752 a #1055), takže věta
 * nesmí tvrdit, že nic neodešlo. Nový stav z odpovědi = nový záznam.
 */
const undoResults: { readonly [Status in NonNullable<RoomMessage['status']>]?: UndoResult } = {
  undone: { retracted: true, notice: roomTexts.undone },
  unknown: { retracted: false, notice: roomTexts.undoneToUnknown },
};

export function undoResultOf(status: RoomMessage['status']): UndoResult {
  return (status === null ? undefined : undoResults[status]) ?? kept;
}
