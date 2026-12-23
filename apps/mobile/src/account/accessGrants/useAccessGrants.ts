import { useQuery, useQueryClient } from '@tanstack/react-query';
import type { ApiClient } from '@remeslobot/contracts';
import { useMemo, useRef } from 'react';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection } from '@/api/rejection';
import { proposalsKey } from '@/conversation/proposals/proposalSource';
import { useFailureMessage } from '@/drawer/source/useDrawerRead';
import { throwUnlessRejection } from '@/query/throwUnlessRejection';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { requestOrDenied } from '@/access/phoneAccess';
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

/** Klíč dotazu přístupů; sdílí ho i synchronizace kontaktů, která si přístup ověřuje čerstvě (#238). */
export const grantsKey = (userId: string | null, companyId: string) => [...accountKey(userId, companyId), 'access-grants'];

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

/** Telefon oprávnění nedal: hlášení s odkazem do nastavení. */
const DENIED = 'denied';
/** Nic se nezapsalo a není co hlásit: modul v tomhle sestavení chybí nebo se mezitím změnil přihlášený uživatel. */
const SKIPPED = 'skipped';

/** Jedna změna od ťuknutí přes případný systémový dialog až po odpověď serveru. */
export function useChangeAccess(companyId: string) {
  const { api, session } = useServices();
  const client = useQueryClient();
  const current = useSessionState();
  const userId = current.status === 'signedIn' ? current.me.id : null;
  const lastAction = useRef<string | null>(null);
  const mutation = useIdempotentMutation(async (key, { grant, module, on }: AccessRow) => {
    const params = { path: { company: companyId, kind: grant.kind }, header: key.headers() };
    if (on) return answer(api.DELETE('/companies/{company}/access-grants/{kind}', { params }));

    const { permission } = module;
    if (permission) {
      if (!permission.available()) return SKIPPED;
      if ((await requestOrDenied(permission)) !== 'granted') return DENIED;
    }
    const active = session.getState();
    if (active.status !== 'signedIn' || active.me.id !== userId) return SKIPPED;

    return answer(api.PUT('/companies/{company}/access-grants/{kind}/grant', { params }));
  });

  const change = (row: AccessRow) => {
    const action = JSON.stringify([userId, companyId, row.grant.kind, row.on]);
    if (lastAction.current !== action) mutation.resetKey();
    lastAction.current = action;
    mutation.mutate(row, {
      onSuccess: async (result) => {
        if (result === DENIED || result === SKIPPED) return;
        const queryKey = grantsKey(userId, companyId);
        // I při výpadku následného čtení platí potvrzený stav ze zápisu. Rozsah vrací jen GET.
        client.setQueryData<AccessGrant[]>(queryKey, (list) => list?.map((item) => item.kind === result.kind ? { ...item, ...result } : item));
        announce(result.state === 'granted' ? texts.turnedOn(row.module.title) : texts.turnedOff(row.module.title));
        // Zapnutí z Účtu vyřídí na serveru i čekající kartu nabídky: konverzace ji hned ukáže jako vyřízenou.
        if (userId !== null && result.state === 'granted') void client.invalidateQueries({ queryKey: proposalsKey(userId, companyId) });
        await client.invalidateQueries({ queryKey });
      },
    });
  };

  return {
    change,
    busy: mutation.isPending,
    denied: mutation.data === DENIED ? mutation.variables?.grant.kind ?? null : null,
    error: isRejection(mutation.error) ? mutation.error.message : null,
  };
}
