import { QueryClientProvider } from '@tanstack/react-query';
import type { ReactElement } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { installNativeProbe } from '@/access/nativeAccess';
import { createQueryClient } from '@/query/createQueryClient';
import type { Me } from '@/session/Session';
import { SessionAssistant } from '@/session/assistant/SessionAssistant';
import { settle } from '@/testSupport/conversationScreen';
import { me, tomasAssistant as tomas } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { renderNative, tap, textsOf, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { AccessGrantsSection } from './accessGrants/AccessGrantsSection';
import { allGiven, nothingGiven } from './accessGrants/accessFixtures';
import { CompanySection } from './company/CompanySection';
import { registered } from './company/companyFixtures';
import { NoCompanyScreen } from './noCompany/NoCompanyScreen';
import { AccountOverviewCard } from './overview/AccountOverviewCard';
import type { AccountOverview } from './overview/useAccountOverview';
import { SettingsSection } from './settings/SettingsSection';
import { hajek, told } from './settings/settingsFixtures';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('expo-router/react-navigation', async () => (await import('@/testSupport/nativeMock')).navigationMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);
vi.mock('expo-calendar', () => ({ requestCalendarPermissions: async () => ({ granted: true }) }));
vi.mock('expo-contacts', () => ({ requestPermissionsAsync: async () => ({ granted: true }) }));

/* Účet firmy, jejíž parťák není Bára (#457, díl B2): jméno a jeho tvary jsou z `/me`, nic se neskloňuje. */

beforeEach(() => {
  resetNativeSystem();
  installNativeProbe(() => true);
});
afterEach(async () => {
  installNativeProbe(() => false);
  await unmountAll();
});

const [company] = me.companies;
const COMPANY = company!.id;

/** Firma v úsporném režimu po zkušebním období. */
const reduced: AccountOverview = {
  plan: 'assistant',
  minutes: { used: 0, included: 60, month_start: '2026-12-01T09:00:00+01:00' },
  overage_cap: 20_000,
  model_spend: { spent: 4_250, soft_cap: 10_000, hard_cap: 30_000, state: 'below' },
  mode: 'reduced',
  mode_reason: 'trial_end',
  payment: null,
};

type Grants = typeof allGiven;

/** Oddíl Účtu, jak ho vidí přihlášený řemeslník firmy s parťákem `assistant`; vrací obrazovku. */
async function open(element: ReactElement, assistant: Me['companies'][number]['assistant'] | null, grants: Grants = allGiven) {
  const bodies: Readonly<Record<string, unknown>> = {
    '/me': { ...me, companies: assistant === null ? [] : [{ ...company, assistant }] },
    '/me/name-forms': hajek,
    [`/companies/${COMPANY}/details`]: { ...registered, bank_accounts: [] },
    [`/companies/${COMPANY}/settings`]: told,
    [`/companies/${COMPANY}/access-grants`]: { grants },
  };
  const { services } = fakeServices(({ path }) => (path in bodies ? { status: 200, body: bodies[path] } : { status: 404 }));
  provideServices(services);
  await services.session.signedIn('t-1');
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <SessionAssistant>{element}</SessionAssistant>
    </QueryClientProvider>,
  );
  await settle();

  return screen;
}

type Screen = Awaited<ReturnType<typeof open>>;

/** Všechno, co oddíl napíše a co přečte čtečka (popisky i nápovědy). */
const shownAndHeard = (screen: Screen): string[] => [
  ...textsOf(screen),
  ...screen.queryAll((node) => typeof node.props.accessibilityLabel === 'string').map((node) => String(node.props.accessibilityLabel)),
  ...screen.queryAll((node) => typeof node.props.accessibilityHint === 'string').map((node) => String(node.props.accessibilityHint)),
];
const namingBara = (all: readonly string[]) => all.filter((text) => text.includes('Bár') || text.includes('Bář'));

it('přehled účtu mluví o Tomášovi: co dostanou zákazníci v úsporném režimu a přes koho se mění strop', async () => {
  const all = shownAndHeard(await open(<AccountOverviewCard overview={reduced} />, tomas));

  expect(all).toContain('Skončilo zkušební období. Tomáš zákazníkům zatím jen potvrdí, že zpráva došla, a zprávy předá tobě.');
  expect(all).toContain('Změníš ho přes Tomáše.');
  expect(namingBara(all)).toEqual([]);
});

it('oddíl Firma posílá s účtem i se změnou za Tomášem', async () => {
  const all = shownAndHeard(await open(<CompanySection companyId={COMPANY} />, tomas));

  expect(all).toContain('Řekni Tomášovi číslo účtu, na který ti mají zákazníci platit. Přidá ho, až to potvrdíš.');
  expect(all).toContain('Změnit údaje firmy a účty přes Tomáše');
  expect(namingBara(all)).toEqual([]);
});

it('oddíl Nastavení se mění přes Tomáše', async () => {
  const all = shownAndHeard(await open(<SettingsSection companyId={COMPANY} />, tomas));

  expect(all).toContain('Změnit nastavení přes Tomáše');
  expect(namingBara(all)).toEqual([]);
});

it('Přístupy říkají, co Tomáš uvidí, co smaže a co mu řemeslník řekl sám', async () => {
  const screen = await open(<AccessGrantsSection companyId={COMPANY} />, tomas);
  await tap(touchableOf(screen).find((node) => node.props.accessibilityRole === 'switch' && node.props.accessibilityLabel === 'Kalendář'));
  await settle();
  const all = shownAndHeard(screen);

  expect(all).toContain('Tomáš uvidí, kdy máš v kalendáři obsazeno, aby uměl nabídnout volné termíny.');
  expect(all).toContain('Tomáš pozná soukromá čísla a nevede je jako zákazníky.');
  expect(all).toContain('Tomáš smaže obsazené časy načtené z kalendáře. To, co jsi mu o svém čase řekl sám, zůstane.');
  expect(namingBara(all)).toEqual([]);
});

it('vypnutý přístup říká, podle čeho Tomáš nabídne termíny', async () => {
  const all = shownAndHeard(await open(<AccessGrantsSection companyId={COMPANY} />, tomas, nothingGiven.map((grant) => ({ ...grant, state: 'revoked' as const }))));

  expect(all).toContain('Obsazené časy z kalendáře jsou smazané. Termíny nabídne jen podle toho, co mu řekneš sám.');
  expect(all).toContain('Otisky čísel z kontaktů jsou smazané. Čísla, která jsi mu sám označil jako soukromá, zná dál.');
  expect(namingBara(all)).toEqual([]);
});

it('firma s Bárou vidí Účet beze změny', async () => {
  const all = shownAndHeard(await open(<AccountOverviewCard overview={reduced} />, company!.assistant));

  expect(all).toContain('Skončilo zkušební období. Bára zákazníkům zatím jen potvrdí, že zpráva došla, a zprávy předá tobě.');
  expect(all).toContain('Změníš ho přes Báru.');
});

it('účet bez firmy žádného parťáka nemá, obrazovka proto mluví o výchozím', async () => {
  const all = shownAndHeard(await open(<NoCompanyScreen signOut={<></>} />, null));

  expect(all).toContain('Tenhle účet nepatří k žádné firmě, takže tu Bára nemá co dělat. Když je to špatný účet, odhlas se a přihlas se tím správným.');
});
