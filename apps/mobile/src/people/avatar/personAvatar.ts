/**
 * Avatar člověka z API: ID pro barvu a iniciála. Místnost bez člověka (skryté číslo) má barvu podle
 * své místnosti. Bez iniciály od modelu je avatar jen barva; aplikace si ji neodvozuje (ADR 0041, #458).
 */
export function personAvatar(person: { readonly id: string; readonly initial: string | null } | null, roomId: string): { personId: string; initial: string } {
  return { personId: person?.id ?? roomId, initial: person?.initial ?? '' };
}
