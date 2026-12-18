import { QueryClientProvider, type QueryClient } from '@tanstack/react-query';
import type { ReactElement } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { HomeScreen } from '@/home/HomeScreen';
import { createQueryClient } from '@/query/createQueryClient';
import { useForgetDataOnSignOut } from '@/session/useForgetDataOnSignOut';
import { settle } from '@/testSupport/conversationScreen';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, readableOf, renderNative, tap, textsOf as shownTexts, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { useSessionState } from '@/session/useSession';
import { provideServices } from '@/testSupport/servicesMock';
import { minimumTouchTarget } from '@/ui/theme';
import { AccountScreen } from './AccountScreen';
import type { AccountOverview } from './overview/useAccountOverview';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('expo-router/react-navigation', async () => (await import('@/testSupport/nativeMock')).navigationMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Obrazovka Účet (#315, návrh 22a): přehled z #1630, dokumenty, odhlášení; uživatel bez firmy. */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const COMPANY = me.companies[0]!.id;
const ACCOUNT_PATH = `/companies/${COMPANY}/account`;
const SIGN_OUT = 'Odhlásit se';
const CONFIRM = 'Odhlásit';
const CANCEL = 'Zrušit';

/** Pilotní firma ve zkušebním období: platby vypnuté, útrata pod stropy (částky v haléřích). */
const pilot: AccountOverview = {
  plan: 'assistant',
  minutes: { used: 0, included: 60, month_start: '2026-12-01T09:00:00+01:00' },
  overage_cap: 20_000,
  model_spend: { spent: 4_250, soft_cap: 10_000, hard_cap: 30_000, state: 'below' },
  mode: 'trial',
  mode_reason: null,
  payment: null,
};

const privacy = { name: 'privacy_notice', version: '2026-11-03.1', language: 'cs', hash: 'd'.repeat(64), content: '# Zásady', title: 'Ochrana osobních údajů' };
const legalDocuments = {
  consents: [],
  registration_texts: { name: 'registration_texts', version: '1', language: 'cs', hash: 'c'.repeat(64), content: '', sections: { title: '', explanation: '', consents: [], note: '', submit: '' } },
  documents: [privacy],
};

type Reply = { status: number; body?: unknown } | 'network';
type Handler = (request: Recorded) => Reply | Promise<Reply> | undefined;

/** Přihlášený uživatel `user` nad serverem, který na přehled odpoví `account` a ostatní dotazy vyřídí sám. */
async function signedIn(account: Handler, user = me) {
  const { server, services } = fakeServices(async (request) => {
    const answered = await account(request);
    if (answered !== undefined) return answered;
    if (request.path === '/me') return { status: 200, body: user };
    if (request.path === '/legal-documents') return { status: 200, body: legalDocuments };
    if (request.path === '/auth/token') return { status: 204 };

    return { status: 404 };
  });
  provideServices(services);
  await services.session.signedIn('t-1');

  return { server, services };
}

/** Kořen jako v aplikaci: cache dotazů a obrazovky jen pro přihlášeného (`navigationGuards`). */
function Root({ client, children }: { client: QueryClient; children: ReactElement }) {
  return (
    <QueryClientProvider client={client}>
      <Guarded>{children}</Guarded>
    </QueryClientProvider>
  );
}
function Guarded({ children }: { children: ReactElement }) {
  return useSessionState().status === 'signedIn' ? <SignedIn>{children}</SignedIn> : null;
}
/** Rozvržení přihlášeného uživatele (`(app)/_layout`): po odhlášení se odpojí a data zapomene. */
function SignedIn({ children }: { children: ReactElement }) {
  useForgetDataOnSignOut();

  return children;
}

/** Částky drží nezlomitelnou mezeru; v očekávaných textech je obyčejná. */
const plain = (text: string) => text.replaceAll('\u00A0', ' ');
const textsOf = (screen: Parameters<typeof shownTexts>[0]) => shownTexts(screen).map(plain);

async function open(account: Handler) {
  const { server, services } = await signedIn(account);
  const client = createQueryClient();
  const screen = await renderNative(
    <Root client={client}>
      <AccountScreen companyId={COMPANY} />
    </Root>,
  );
  await settle();

  return { screen, server, services, client };
}

const serving = (overview: AccountOverview) => (request: Recorded) => (request.path === ACCOUNT_PATH ? { status: 200, body: overview } : undefined);
type Screen = Awaited<ReturnType<typeof open>>['screen'];
const headings = (screen: Screen) => visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'header').map((node) => node.children.join(''));
const labels = (screen: Screen) => readableOf(screen).map((node) => plain(String(node.props.accessibilityLabel)));
const progressBars = (screen: Screen) => visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'progressbar');

it('přehled čte jedním dotazem a ukáže tarif, stav, minuty, strop doplatku a útratu proti stropům; pilot je bez řádku platby', async () => {
  const { screen, server } = await open(serving(pilot));

  expect(server.requests.filter(({ path }) => path === ACCOUNT_PATH).map(({ method }) => method)).toEqual(['GET']);
  expect(headings(screen)).toEqual(['Účet', 'Tarif Parťák', 'Dokumenty']);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['František Hájek · Hájek', 'Běží naplno', '0 / 60', '200 Kč', 'Změníš ho přes Báru.', 'Od 100 Kč se šetří, od 300 Kč je úsporný režim.']));
  expect(labels(screen)).toEqual(
    expect.arrayContaining(['Minuty tento měsíc, použito 0, v ceně 60', 'Strop doplatku, Změníš ho přes Báru., 200 Kč', 'Útrata za AI tento měsíc, 42,50 Kč ze stropu 300 Kč']),
  );
  expect(progressBars(screen).map(({ props }) => [props.accessibilityLabel, props.accessibilityValue.now])).toEqual([
    ['Minuty tento měsíc', 0],
    ['Útrata za AI tento měsíc', 14],
  ]);
  expect(textsOf(screen).join(' ')).not.toContain('Platba');
});

it('firma v úsporném režimu z tvrdého stropu řekne stav a proč', async () => {
  const { screen } = await open(serving({ ...pilot, mode: 'reduced', mode_reason: 'hard_cap', model_spend: { ...pilot.model_spend, spent: 30_100, state: 'hard' } }));

  expect(textsOf(screen)).toEqual(
    expect.arrayContaining(['Úsporný režim', 'Útrata za AI dosáhla tvrdého stropu. Zákazníkům zatím jen potvrdí, že zpráva došla, a zprávy předá tobě. Začátkem dalšího měsíce se to samo vrátí.']),
  );
  expect(textsOf(screen)).not.toContain('Běží naplno');
});

it('přes měkký strop Bára šetří a řekne, co to znamená', async () => {
  const { screen } = await open(serving({ ...pilot, model_spend: { ...pilot.model_spend, spent: 15_000, state: 'soft' } }));

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Šetří', 'Šetří se: diktát se zpracuje až po domluvení a práce na pozadí je omezená. Zákazníkům se odpovídá dál jako obvykle.']));
});

it('úsporný režim s důvodem, který aplikace nezná, řekne jen, co dostanou zákazníci', async () => {
  const { screen } = await open(serving({ ...pilot, mode: 'reduced', mode_reason: 'brand_new_reason' }));

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Úsporný režim', 'Zákazníkům zatím jen potvrdí, že zpráva došla, a zprávy předá tobě.']));
});

it('se zapnutými platbami ukáže řádek platby s DPH, bez DPH, obdobím a koncem zkušebního období', async () => {
  const payment = { price_point: 49_900, price_point_with_vat: 60_379, currency: 'CZK', billing_period: 'month', trial_ends_at: '2026-12-31T23:59:59+01:00' };
  const { screen } = await open(serving({ ...pilot, payment }));

  expect(labels(screen)).toContain('Platba, 499 Kč bez DPH · Zkušební období do 31. prosince, 603,79 Kč s DPH měsíčně');
});

it('bez kurzu ČNB útratu neodhaduje: řekne, že ji teď nejde spočítat, a proužek útraty není', async () => {
  const { screen } = await open(serving({ ...pilot, model_spend: { ...pilot.model_spend, spent: null } }));

  expect(textsOf(screen)).toContain('Útratu teď nejde spočítat, chybí kurz ČNB.');
  expect(progressBars(screen).map(({ props }) => props.accessibilityLabel)).toEqual(['Minuty tento měsíc']);
});

it('když se přehled nenačte, řekne to a „Zkusit znovu“ ho načte; dokumenty a odhlášení jsou vidět i tak', async () => {
  let reply: Reply = 'network';
  const { screen } = await open((request) => (request.path === ACCOUNT_PATH ? reply : undefined));

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(buttonNamed(screen, 'Ochrana osobních údajů')).toBeDefined();
  expect(buttonNamed(screen, SIGN_OUT)).toBeDefined();

  reply = { status: 200, body: pilot };
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(headings(screen)).toContain('Tarif Parťák');
});

it('„Šuplík“ vrátí zpět a dokument se otevře ťuknutím', async () => {
  const { screen } = await open(serving(pilot));

  await tap(buttonNamed(screen, 'Šuplík'));
  await tap(buttonNamed(screen, 'Ochrana osobních údajů'));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }, { method: 'push', href: { pathname: '/(app)/document', params: { name: 'privacy_notice' } } }]);
});

it('„Odhlásit se“ nejdřív zeptá; „Zrušit“ nic nepošle a uživatel zůstane přihlášený', async () => {
  const { screen, server, services } = await open(serving(pilot));

  await tap(buttonNamed(screen, SIGN_OUT));

  expect(byType(screen, 'Modal')).toHaveLength(1);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Odhlásit tenhle telefon?', 'Oznámení sem chodit přestanou. Přihlásit se můžeš zase kdykoli.']));

  await tap(buttonNamed(screen, CANCEL));

  expect(byType(screen, 'Modal')).toHaveLength(0);
  expect(server.requests.some(({ path }) => path === '/auth/token')).toBe(false);
  expect(services.session.getState().status).toBe('signedIn');
});

it('potvrzené odhlášení smaže token na serveru i v telefonu a v paměti aplikace nezůstanou data účtu', async () => {
  const { screen, server, services, client } = await open(serving(pilot));
  expect(client.getQueryCache().getAll().length).toBeGreaterThan(0);

  await tap(buttonNamed(screen, SIGN_OUT));
  await tap(buttonNamed(screen, CONFIRM));
  await settle();

  expect(server.requests.filter(({ path }) => path === '/auth/token').map(({ method }) => method)).toEqual(['DELETE']);
  expect(services.session.getState().status).toBe('signedOut');
  expect(services.session.token()).toBeNull();
  expect(client.getQueryCache().getAll()).toEqual([]);
});

it('bez spojení odhlášení neprojde: list řekne proč a uživatel zůstane přihlášený s daty', async () => {
  const { screen, services, client } = await open((request) => (request.path === '/auth/token' ? 'network' : serving(pilot)(request)));

  await tap(buttonNamed(screen, SIGN_OUT));
  await tap(buttonNamed(screen, CONFIRM));
  await settle();

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(byType(screen, 'Modal')).toHaveLength(1);
  expect(services.session.getState().status).toBe('signedIn');
  expect(client.getQueryCache().getAll().length).toBeGreaterThan(0);
});

it('během odhlašování „Odhlásit“ pracuje a „Zrušit“ je vypnuté, čtečka to slyší', async () => {
  let release = () => undefined as void;
  const { screen } = await open((request) =>
    request.path === '/auth/token' ? new Promise<Reply>((resolve) => (release = () => resolve({ status: 204 }))) : serving(pilot)(request),
  );

  await tap(buttonNamed(screen, SIGN_OUT));
  await tap(buttonNamed(screen, CONFIRM));

  expect(buttonNamed(screen, CONFIRM)?.props.accessibilityState).toMatchObject({ busy: true });
  expect(buttonNamed(screen, CANCEL)?.props.accessibilityState).toMatchObject({ disabled: true });
  release();
  await settle();
});

it('ovládání má roli tlačítka, popisek a dotykový cíl aspoň 44 bodů', async () => {
  const { screen } = await open(serving(pilot));
  const buttons = visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'button');

  expect(buttons.map(({ props }) => props.accessibilityLabel)).toEqual(expect.arrayContaining(['Šuplík', 'Ochrana osobních údajů', SIGN_OUT]));
  for (const button of buttons) {
    const style = Object.assign({}, ...[button.props.style].flat(Infinity).filter(Boolean)) as { minHeight?: number; height?: number };
    const slop = (button.props.hitSlop as { top?: number; bottom?: number } | undefined) ?? {};
    expect((style.minHeight ?? style.height ?? 0) + (slop.top ?? 0) + (slop.bottom ?? 0)).toBeGreaterThanOrEqual(minimumTouchTarget);
  }
});

it('uživatel bez firmy dostane místo rozhovoru text a odhlášení, nic jiného', async () => {
  const { server } = await signedIn(() => undefined, { ...me, companies: [] });
  const screen = await renderNative(
    <Root client={createQueryClient()}>
      <HomeScreen />
    </Root>,
  );
  await settle();

  expect(headings(screen)).toEqual(['Zatím nemáš žádnou firmu.']);
  expect(textsOf(screen)).toContain('Tenhle účet nepatří k žádné firmě, takže tu Bára nemá co dělat. Když je to špatný účet, odhlas se a přihlas se tím správným.');
  expect(visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'button').map(({ props }) => props.accessibilityLabel)).toEqual([SIGN_OUT]);
  expect(server.requests.map(({ path }) => path)).toEqual(['/me']);

  await tap(buttonNamed(screen, SIGN_OUT));
  await tap(buttonNamed(screen, CONFIRM));
  await settle();

  expect(server.requests.map(({ method, path }) => `${method} ${path}`)).toEqual(['GET /me', 'DELETE /auth/token']);
});
