import { useQuery, useQueryClient } from '@tanstack/react-query';
import type { ApiClient, paths } from '@remeslobot/contracts';
import { useMemo, useRef } from 'react';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection, type Rejection } from '@/api/rejection';
import { useFailureMessage } from '@/drawer/source/useDrawerRead';
import { throwUnlessRejection } from '@/query/throwUnlessRejection';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { signDeviceSignOut } from '@/signature/deviceSignOutSignature';
import { signedAction } from '@/signature/signedAction';
import { announce } from '@/ui/accessibility/useAnnouncement';
import { deviceTexts as texts } from './deviceTexts';

/** Zařízení přihlášeného uživatele z API (#515): platforma, poslední přihlášení a použití, `current` = tento telefon. */
export type OwnDevice = paths['/devices']['get']['responses'][200]['content']['application/json']['devices'][number];

/** Co oddíl Zařízení ví o čtení; `devices` je `null`, dokud nepřišla první odpověď. */
export type DevicesRead = {
  readonly devices: readonly OwnDevice[] | null;
  readonly loading: boolean;
  readonly failure: string | null;
  readonly retry: () => void;
};

/** Odhlášení bez přihlášeného uživatele nemá koho podepsat: nic se neodešle. */
const notSignedIn: Rejection = { code: null, message: texts.notSignedIn, retryAfter: null };

export const devicesKey = (userId: string | null) => ['account', userId, 'devices'];

/** Zařízení přihlášeného uživatele; neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export const readDevices = (api: ApiClient): Promise<OwnDevice[]> => answer(api.GET('/devices')).then(({ devices }) => devices);

/** Seznam zařízení jedním čtením (`GET /devices`), pod klíčem Účtu (po odhlášení se zapomene). Online, ADR 0043. */
export function useDevices(): DevicesRead {
  const { api } = useServices();
  const session = useSessionState();
  const query = useQuery({
    queryKey: devicesKey(session.status === 'signedIn' ? session.me.id : null),
    queryFn: () => readDevices(api),
    throwOnError: throwUnlessRejection,
    enabled: session.status === 'signedIn',
  });
  const failure = useFailureMessage(query);
  const { refetch } = query;

  return useMemo(() => ({ devices: query.data ?? null, loading: query.isFetching, failure, retry: () => void refetch() }), [failure, query.data, query.isFetching, refetch]);
}

/**
 * Odhlášení cizího zařízení podepsané tímto telefonem (#515, #276): podpis pravidlem `signedAction`
 * a `POST /devices/{device}/sign-out` s `signed_in_at` ze seznamu. Po odpovědi se seznam čte znovu
 * (i když zařízení už odhlášené bylo, `signed_out: false`); čtečka řekne, co se stalo, vidět je to na řádku
 * („Odhlášené“). Neúspěch je text pro oddíl; nic se neodešle
 * bez podpisu a nic se neopakuje samo (ADR 0043).
 */
export function useSignOutDevice() {
  const { api, signer, signingKey, sha256Hex, biometricLock } = useServices();
  const session = useSessionState();
  const client = useQueryClient();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const lastDevice = useRef<string | null>(null);
  const mutation = useIdempotentMutation((key, device: OwnDevice) =>
    userId === null ? Promise.reject(notSignedIn) : signedAction(
      { signer, signingKey, sha256Hex, biometricLock },
      texts.failures,
      () => signDeviceSignOut(signer, { userId, deviceId: device.id, signedInAt: device.signed_in_at, reason: texts.reason }),
      (signature) => answer(api.POST('/devices/{device}/sign-out', { params: { path: { device: device.id }, header: key.headers() }, body: { signed_in_at: device.signed_in_at, signature } })),
    ),
  );
  const { mutate, resetKey, reset } = mutation;

  const signOut = (device: OwnDevice) => {
    // Jiné zařízení je jiná akce, tedy nový idempotenční klíč; po výpadku sítě tentýž telefon nese klíč dál.
    if (lastDevice.current !== device.id) resetKey();
    lastDevice.current = device.id;
    reset();
    mutate(device, {
      onSuccess: async ({ signed_out }) => {
        announce(signed_out ? texts.signedOutNow : texts.alreadySignedOut);
        await client.invalidateQueries({ queryKey: devicesKey(userId) });
      },
    });
  };

  return { signOut, busy: mutation.isPending, error: isRejection(mutation.error) ? mutation.error.message : null };
}
