import { useQuery } from '@tanstack/react-query';
import type { ApiClient, components, paths } from '@remeslobot/contracts';
import { useMemo } from 'react';
import { answer } from '@/api/answer';
import { useFailureMessage } from '@/drawer/source/useDrawerRead';
import { throwUnlessRejection } from '@/query/throwUnlessRejection';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { accountKey } from '../overview/useAccountOverview';

/** Nastavení firmy a přihlášeného člena z API (#1648): obor, region, pracovní doba, výchozí místo, oslovení. */
export type AccountSettings = components['schemas']['MemberSettingsResource'];

/** Jak se o přihlášeném uživateli mluví (#1060): krátké jméno a jeho pády; `null`, dokud je model nenavrhl. */
export type NameForms = paths['/me/name-forms']['get']['responses'][200]['content']['application/json'];

/** Co oddíl Nastavení ví o čtení; `settings` je `null`, dokud nepřišla první odpověď. */
export type SettingsRead = {
  readonly settings: AccountSettings | null;
  /** Tvary jména: `null`, když je server nemá; `undefined`, dokud se čtou nebo když se nenačetly (řádek tvarů se pak nevypisuje). */
  readonly nameForms: NameForms | null | undefined;
  readonly loading: boolean;
  readonly failure: string | null;
  readonly retry: () => void;
};

/** Nastavení firmy `companyId`; neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export const readAccountSettings = (api: ApiClient, companyId: string): Promise<AccountSettings> =>
  answer(api.GET('/companies/{company}/settings', { params: { path: { company: companyId } } }));

/** Tvary jména přihlášeného uživatele. */
export const readNameForms = (api: ApiClient): Promise<NameForms> => answer(api.GET('/me/name-forms'));

/**
 * Nastavení a tvary jména jedním oddílem (`GET /companies/{company}/settings`, `GET /me/name-forms`), pod
 * klíčem Účtu (po odhlášení se zapomenou jako přehled). Online (ADR 0043): bez nastavení chybu řekne oddíl a
 * jde to zkusit znovu. Tvary jména jsou jen jeden řádek navíc: když se nenačtou, řádek řekne „Zatím neřečeno“
 * a ostatní údaje zůstanou. Po návratu z rozhovoru s Bárou se čte znovu, takže uložená změna je vidět.
 */
export function useAccountSettings(companyId: string): SettingsRead {
  const { api } = useServices();
  const session = useSessionState();
  const key = accountKey(session.status === 'signedIn' ? session.me.id : null, companyId);
  const enabled = session.status === 'signedIn';
  const settings = useQuery({ queryKey: [...key, 'settings'], queryFn: () => readAccountSettings(api, companyId), throwOnError: throwUnlessRejection, enabled });
  const forms = useQuery({ queryKey: [...key, 'name-forms'], queryFn: () => readNameForms(api), throwOnError: throwUnlessRejection, enabled, retry: false });
  const settingsFailure = useFailureMessage(settings);
  const formsFailure = useFailureMessage(forms);
  const failure = settingsFailure ?? formsFailure;
  const { refetch: readSettings } = settings;
  const { refetch: readForms } = forms;

  return useMemo(
    () => ({
      settings: settings.data === undefined || forms.isPending ? null : settings.data,
      nameForms: forms.isPending || forms.isError ? undefined : (forms.data ?? null),
      loading: settings.isFetching || forms.isFetching,
      failure,
      retry: () => {
        void readSettings();
        void readForms();
      },
    }),
    [failure, forms.data, forms.isError, forms.isFetching, forms.isPending, readForms, readSettings, settings.data, settings.isFetching],
  );
}
