import { useQuery, useQueryClient } from '@tanstack/react-query';
import type { ApiClient } from '@remeslobot/contracts';
import { Linking } from 'react-native';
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

/**
 * Otevře nastavení této aplikace v telefonu (oprávnění drží systém). Když ho otevřít nejde, `openSettings`
 * odmítne a ťuknutí nic neudělá: slib se vždy splní.
 */
const openPhoneSettings = (): Promise<void> =>
  Linking.openSettings().then(
    () => undefined,
    () => undefined,
  );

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
 * Přepnutí vypínače přístupu (#1636). Co se přepnutím stane, říká modul druhu: zapsat na server (`PUT …/grant`,
 * `DELETE …/access-grants/{kind}` smaže, co Bára přístupem dostala), nebo otevřít nastavení telefonu (oznámení).
 * Druh, který zapnout z Účtu nejde, se nepřepne. Po odpovědi se přístupy čtou znovu; neúspěch je text pro oddíl a
 * nic se neopakuje samo (ADR 0043).
 */
export function useAccessToggle(companyId: string) {
  const { api } = useServices();
  const session = useSessionState();
  const client = useQueryClient();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const lastChange = useRef<string | null>(null);
  const mutation = useIdempotentMutation((key, { kind, on }: { kind: string; on: boolean }) =>
    answer(
      on
        ? api.DELETE('/companies/{company}/access-grants/{kind}', { params: { path: { company: companyId, kind }, header: key.headers() } })
        : api.PUT('/companies/{company}/access-grants/{kind}/grant', { params: { path: { company: companyId, kind }, header: key.headers() } }),
    ),
  );
  const { mutate, resetKey, reset } = mutation;

  const toggle = ({ grant, module, on }: AccessRow) => {
    const turn = on ? module.turnOff : module.turnOn;
    if (turn === null || turn({ open: () => void openPhoneSettings() }) === 'handled') return;
    // Jiný přístup nebo druhý směr je jiná akce, tedy nový idempotenční klíč; po výpadku sítě tatáž akce nese klíč dál.
    const change = `${grant.kind}:${on}`;
    if (lastChange.current !== change) resetKey();
    lastChange.current = change;
    reset();
    mutate(
      { kind: grant.kind, on },
      {
        onSuccess: async () => {
          announce(on ? texts.turnedOff : texts.turnedOn);
          await client.invalidateQueries({ queryKey: grantsKey(userId, companyId) });
        },
      },
    );
  };

  return { toggle, busy: mutation.isPending, error: isRejection(mutation.error) ? mutation.error.message : null };
}
