import { useQueryClient } from '@tanstack/react-query';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection } from '@/api/rejection';
import { useOnline } from '@/connectivity/useOnline';
import { useServices } from '@/services/ServicesContext';
import { useDrawerKey } from '../../../source/useDrawerRead';

/** „Napsat“ u člověka bez místnosti: co běží a proč to neprošlo. */
export type WriteToPerson = {
  /** Otevře člověku místnost a přejde do ní. */
  readonly run: () => void;
  /** Otevření je na cestě, nebo aplikace není online: tlačítko nejde ťuknout. */
  readonly disabled: boolean;
  readonly busy: boolean;
  /** Věta serveru, proč místnost nevznikla (člověk nemá kontakt, nebo na něj teď nejde psát); jinak `null`. */
  readonly failure: string | null;
};

/**
 * „Napsat“ člověku `personId` firmy `companyId` (#2013): server vrátí jeho místnost, nebo ji založí,
 * když mu jde napsat (`POST …/people/{person}/room`, #1992); nic neposílá, zprávu pak píše řemeslník
 * sám v místnosti. Aplikace pravidlo o kontaktu nezná: odmítnutí (`person_no_contact`,
 * `person_unreachable`) řekne větou ze serveru. Po úspěchu se šuplík načte znovu, ať Lidé i detail ukážou
 * novou místnost, a otevře se `openRoom`. Opakované ťuknutí po výpadku nese stejný idempotenční klíč
 * (ADR 0043), nic nečeká ve frontě.
 */
export function useWriteToPerson(companyId: string, personId: string, openRoom: (roomId: string) => void): WriteToPerson {
  const { api } = useServices();
  const online = useOnline();
  const client = useQueryClient();
  const drawerKey = useDrawerKey(companyId, []);
  const { mutate, isPending, error } = useIdempotentMutation((key) => answer(api.POST('/companies/{company}/people/{person}/room', { params: { path: { company: companyId, person: personId }, header: key.headers() } })));

  return {
    run: () =>
      mutate(undefined, {
        onSuccess: ({ room_id }) => {
          void client.invalidateQueries({ queryKey: drawerKey });
          if (room_id !== null) openRoom(room_id);
        },
      }),
    disabled: isPending || !online,
    busy: isPending,
    failure: isRejection(error) ? error.message : null,
  };
}
