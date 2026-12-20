import { useQuery, useQueryClient } from '@tanstack/react-query';
import type { ApiClient } from '@remeslobot/contracts';
import { useMemo, useRef } from 'react';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection } from '@/api/rejection';
import { useFailureMessage } from '@/drawer/source/useDrawerRead';
import { throwUnlessRejection } from '@/query/throwUnlessRejection';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { announce } from '@/ui/accessibility/useAnnouncement';
import { accountKey } from '../overview/useAccountOverview';
import { accessTexts as texts } from './accessTexts';
import type { AccessGrant } from './kinds/accessKind';
import type { AccessRow } from './kinds/accessKinds';

/** Co oddíl Přístupy ví o čtení; `grants` je `null`, dokud nepřišla první odpověď. */
export type AccessGrantsRead = {
  readonly grants: readonly AccessGrant[] | null;
  readonly loading: boolean;
  readonly failure: string | null;
  readonly retry: () => void;
};

const grantsKey = (userId: string | null, companyId: string) => [...accountKey(userId, companyId), 'access-grants'];

/** Přístupy přihlášeného uživatele ve firmě `companyId`; neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export const readAccessGrants = (api: ApiClient, companyId: string): Promise<AccessGrant[]> =>
  answer(api.GET('/companies/{company}/access-grants', { params: { path: { company: companyId } } })).then(({ grants }) => grants);

/** Přístupy jedním čtením (`GET /companies/{company}/access-grants`), pod klíčem Účtu (po odhlášení se zapomenou). Online, ADR 0043. */
export function useAccessGrants(companyId: string): AccessGrantsRead {
  const { api } = useServices();
  const session = useSessionState();
  const query = useQuery({
    queryKey: grantsKey(session.status === 'signedIn' ? session.me.id : null, companyId),
    queryFn: () => readAccessGrants(api, companyId),
    throwOnError: throwUnlessRejection,
    enabled: session.status === 'signedIn',
  });
  const failure = useFailureMessage(query);
  const { refetch } = query;

  return useMemo(() => ({ grants: query.data ?? null, loading: query.isFetching, failure, retry: () => void refetch() }), [failure, query.data, query.isFetching, refetch]);
}

/**
 * Vypnutí přístupu (#1636): `DELETE …/access-grants/{kind}` smaže, co Bára přístupem dostala. Zapnout z Účtu nejde
 * (TODO(#1635)). Po odpovědi se přístupy čtou znovu; neúspěch je text pro oddíl a nic se neopakuje samo (ADR 0043).
 */
export function useRevokeAccess(companyId: string) {
  const { api } = useServices();
  const session = useSessionState();
  const client = useQueryClient();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const lastKind = useRef<string | null>(null);
  const mutation = useIdempotentMutation((key, kind: string) =>
    answer(api.DELETE('/companies/{company}/access-grants/{kind}', { params: { path: { company: companyId, kind }, header: key.headers() } })),
  );
  const { mutate, resetKey, reset } = mutation;

  const revoke = ({ grant, module }: AccessRow) => {
    // Opakování téhož přístupu po výpadku sítě nese stejný klíč, ať se neprovede dvakrát; jiný druh je jiná akce a nový klíč.
    if (lastKind.current !== grant.kind) resetKey();
    lastKind.current = grant.kind;
    reset();
    mutate(grant.kind, {
      onSuccess: async () => {
        announce(texts.turnedOff(module.title));
        await client.invalidateQueries({ queryKey: grantsKey(userId, companyId) });
      },
    });
  };

  return { revoke, busy: mutation.isPending, error: isRejection(mutation.error) ? mutation.error.message : null };
}
