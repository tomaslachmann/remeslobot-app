import { personAvatar } from '@/people/avatar/personAvatar';
import { shortName } from '@/people/names/personNames';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';

/** Zákazník u návrhu: avatar, jméno, které stojí samo, a jeho 4. pád, když ho model dodal. */
export type ProposalPerson = ReturnType<typeof personAvatar> & {
  readonly shown: string;
  readonly accusative: string | null;
};

/**
 * Komu návrh patří. `null`: návrh bez místnosti, není koho ukázat. Místnost bez `customer` je
 * neznámý ze skrytého čísla (kontrakt `OpenProposal.customer`), proto se `customer ?? null` smí
 * jen tady za kontrolou `room_id`; text pro něj dodá {@link shortName}. Tvary jmen jsou data od
 * modelu, nic se tu neskloňuje (ADR 0041).
 */
export function proposalPerson({ room_id: roomId, customer }: Pick<OpenProposal, 'room_id' | 'customer'>): ProposalPerson | null {
  if (roomId === null) return null;
  const person = customer ?? null;

  return { ...personAvatar(person, roomId), shown: shortName(person), accusative: person?.name_forms?.accusative ?? null };
}
