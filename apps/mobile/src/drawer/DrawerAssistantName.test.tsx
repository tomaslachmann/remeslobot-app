import { QueryClientProvider } from '@tanstack/react-query';
import type { ReactElement } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createQueryClient } from '@/query/createQueryClient';
import { namingBara, shownAndHeard } from '@/testSupport/assistantName';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import { tomasAssistant as tomas } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { renderNative, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { MissingPriceItem } from '@/ui/drawer/priceList/item/missing/MissingPriceItem';
import { AssistantContext, defaultAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { DrawerSearchScreen } from './search/result/DrawerSearchScreen';
import { DrawerSectionScreen } from './section/DrawerSectionScreen';
import { emptyAgreements, fullAgreements } from './sections/agreements/agreementsFixtures';
import { DayDetailScreen } from './sections/days/detail/DayDetailScreen';
import type { DrawerStep } from './sections/stepLog/useSteps';
import { WholeDrawerScreen } from './whole/WholeDrawerScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Šuplík firmy, jejíž parťák není Bára (#457, díl B2): jméno, jeho tvary i rod sloves jsou z API. */

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date(2026, 10, 9, 8, 0));
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

type Message = NonNullable<DrawerStep['message']>;

const step = (overrides: Partial<DrawerStep> = {}): DrawerStep => ({ id: 's-1', kind: 'did', at: '2026-11-09T15:07:00+01:00', command: null, command_outcome: null, proposal: null, room_id: null, message: null, undoable: false, ...overrides });
const message = (overrides: Partial<Message> = {}): Message => ({ id: 'm-1', room_id: 'room-1', channel: 'email', template: null, status: 'sent', status_reason: null, undo_until: null, ...overrides });

/** Deník, ve kterém je každá věta, která mluví o parťákovi. */
const steps: DrawerStep[] = [
  step({ id: 's-1' }),
  step({ id: 's-2', kind: 'proposed' }),
  step({ id: 's-3', kind: 'discarded' }),
  step({ id: 's-4', command_outcome: 'rejected_hard_limit' }),
  step({ id: 's-5', command: 'customer_reply', message: message() }),
  step({ id: 's-6', command: 'customer_reply', message: message({ status: 'withdrawn' }) }),
  step({ id: 's-7', command: 'customer_reply', message: message({ status: 'withdrawn', status_reason: 'expired' }) }),
  step({ id: 's-8', command: 'customer_reply', message: message({ status: 'withdrawn', status_reason: 'initiated_limit' }) }),
  step({ id: 's-9', command: 'customer_reply', message: message({ status: 'withdrawn', status_reason: 'initiation_closed' }) }),
  step({ id: 's-10', command: 'customer_reply', message: message({ status: 'withdrawn', status_reason: 'contact_refused' }) }),
  step({ id: 's-11', change: 'contact_refused' }),
  step({ id: 's-12', change: 'contact_allowed' }),
  step({ id: 's-13', change: 'data_exported' }),
];
const stepsPage = { items: steps, count: steps.length, next_cursor: null, days: [{ date: '2026-11-09', count: steps.length }] };
const drawer = { today: '2026-11-09', recent_days: [], sections: [{ name: 'agreements' }, { name: 'step_log' }] };
const day = { day: { date: '2026-11-09', things: 3, line: 'Dnes · 3 věci' }, stops: [], steps: [{ id: 'k-1', kind: 'did', at: '2026-11-09T09:00:00+01:00' }, { id: 'k-2', kind: 'proposed', at: '2026-11-09T10:00:00+01:00' }, { id: 'k-3', kind: 'discarded', at: '2026-11-09T11:00:00+01:00' }] };
const search = { id: 'h-1', question: 'Kolik dluží Novák?', section: 'step_log', state: 'searching', status_text: null, answer: null };

const bodies: Readonly<Record<string, unknown>> = {
  [`/companies/${COMPANY}/drawer`]: drawer,
  [`/companies/${COMPANY}/drawer/agreements`]: fullAgreements,
  [`/companies/${COMPANY}/drawer/steps`]: stepsPage,
  [`/companies/${COMPANY}/drawer/days/2026-11-09`]: day,
  [`/companies/${COMPANY}/drawer/searches/h-1`]: search,
};

/** Všechno, co obrazovka šuplíku firmy s parťákem `assistant` napíše a co přečte čtečka. */
async function shown(element: ReactElement, assistant: Assistant, served: Readonly<Record<string, unknown>> = bodies): Promise<string[]> {
  const { services } = fakeServices(({ path }) => ({ status: 200, body: served[path] }));
  provideServices(services);
  const screen: TestInstance = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <AssistantContext.Provider value={assistant}>{element}</AssistantContext.Provider>
    </QueryClientProvider>,
  );
  await settle();

  return shownAndHeard(screen);
}

it('celý šuplík vede zpět k Tomášovi a přihrádka deníku se jmenuje po něm v mužském rodě', async () => {
  const all = await shown(<WholeDrawerScreen companyId={COMPANY} />, tomas);

  expect(all).toContain('Zpět k Tomášovi');
  expect(all).toContain('Co udělal Tomáš');
  expect(namingBara(all)).toEqual([]);
});

it('Dohody mluví o Tomášovi jeho jménem, tvary a v mužském rodě', async () => {
  const all = await shown(<DrawerSectionScreen companyId={COMPANY} name="agreements" />, tomas);

  expect(all).toContain('Na čem jsme se domluvili. Měníš to větou Tomášovi.');
  expect(all).toContain('1 · Co smí Tomáš sám');
  expect(all).toContain('Zprávy vlastními slovy, Jednej sám');
  expect(all).toContain('3 · Co se naučil');
  expect(all).toContain('Řekni „tohle zapomeň“ a Tomáš to smaže.');
  expect(all).toContain('Platbu, dobropis ani změnu ceníku nikdy nepotvrdí sám');
  expect(all).toContain('Mezi 22:00 a 06:00 zákazníkům sám nezačne');
  expect(all).toContain('Sám zahájí nejvýš 3 zprávy zákazníkovi denně');
  expect(all).toContain('Slevu ani storno neudělá sám, fakturu jen podle dohody, kterou mu potvrdíš');
  expect(namingBara(all)).toEqual([]);
});

it('prázdné Dohody říká Tomáš v mužském rodě', async () => {
  const all = await shown(<DrawerSectionScreen companyId={COMPANY} name="agreements" />, tomas, { ...bodies, [`/companies/${COMPANY}/drawer/agreements`]: emptyAgreements });

  expect(all).toContain('Až mi řekneš, co smím dělat sám, uvidíš to tady.');
  expect(all).toContain('Zatím jsem se nic nenaučil');
  expect(namingBara(all)).toEqual([]);
});

it('deník kroků má název, přepínač i věty kroků v mužském rodě a se jménem Tomáše', async () => {
  const all = await shown(<DrawerSectionScreen companyId={COMPANY} name="step_log" />, tomas);

  expect(all).toContain('Co udělal Tomáš');
  expect(all).toEqual(expect.arrayContaining(['Vše', 'Odeslal', 'Zahodil']));
  expect(all.filter((text) => text.startsWith('15:07, '))).toEqual([
    '15:07, Krok, udělal sám',
    '15:07, Krok, navrhl',
    '15:07, Krok, zahodil, důvod si nezapsal',
    '15:07, Krok, zahodil, narazil na pevnou hranici',
    '15:07, Odpověď, poslal',
    '15:07, Odpověď, nakonec neposlal',
    '15:07, Odpověď, nakonec neposlal, protože čekal moc dlouho',
    '15:07, Odpověď, nakonec neposlal, protože by překročil denní strop zpráv',
    '15:07, Odpověď, nakonec neposlal, protože jsi mu psaní zákazníkům sám od sebe vypnul',
    '15:07, Odpověď, nakonec neposlal, protože zákazník nechce zprávy od Tomáše',
    '15:07, Zákaz zpráv od Tomáše, udělal sám',
    '15:07, Zrušení zákazu zpráv od Tomáše, udělal sám',
    '15:07, Připravil jsem export, udělal sám',
  ]);
  expect(namingBara(all)).toEqual([]);
});

it('osa dne jmenuje u kroků Tomáše v mužském rodě', async () => {
  const all = await shown(<DayDetailScreen companyId={COMPANY} date="2026-11-09" />, tomas);

  expect(all).toEqual(expect.arrayContaining(['9:00, Tomáš udělal', '10:00, Tomáš navrhl', '11:00, Tomáš zahodil']));
  expect(namingBara(all)).toEqual([]);
});

it('hledání v deníku říká lišta v mužském rodě', async () => {
  const all = await shown(<DrawerSearchScreen companyId={COMPANY} searchId="h-1" />, tomas);

  expect(all).toContain('Hledám v tom, co jsem udělal…');
  expect(namingBara(all)).toEqual([]);
});

it('druh kroku, který aplikace nezná (novější server), osu dne neshodí a řekne se obecně', async () => {
  const newer = { ...day, steps: [{ id: 'k-9', kind: 'delegated', at: '2026-11-09T12:00:00+01:00' }] };

  expect(await shown(<DayDetailScreen companyId={COMPANY} date="2026-11-09" />, tomas, { ...bodies, [`/companies/${COMPANY}/drawer/days/2026-11-09`]: newer })).toContain('12:00, Tomáš udělal');
  expect(await shown(<DayDetailScreen companyId={COMPANY} date="2026-11-09" />, defaultAssistant, { ...bodies, [`/companies/${COMPANY}/drawer/days/2026-11-09`]: newer })).toContain('12:00, Bára udělala');
});

it('prázdný den říká, že v něm není ani krok Tomáše', async () => {
  const all = await shown(<DayDetailScreen companyId={COMPANY} date="2026-11-09" />, tomas, { ...bodies, [`/companies/${COMPANY}/drawer/days/2026-11-09`]: { ...day, steps: [] } });

  expect(all).toContain('Zastávka ani krok Tomáše z tohohle dne tu zatím nejsou.');
});

it('odpověď hledání čte čtečka jménem Tomáše', async () => {
  const answered = { ...search, state: 'done', answer: { sentence: 'Novák dluží 4 200 Kč.', records: [] } };
  const all = await shown(<DrawerSearchScreen companyId={COMPANY} searchId="h-1" />, tomas, { ...bodies, [`/companies/${COMPANY}/drawer/searches/h-1`]: answered });

  expect(all).toContain('Tomáš: Novák dluží 4 200 Kč.');
  expect(namingBara(all)).toEqual([]);
});

it('položka ceníku bez ceny posílá za Tomášem', async () => {
  const all = await shown(<MissingPriceItem name="Vyrovnání podkladu" detail="na fotce nečitelné" />, tomas);

  expect(all).toEqual(['Vyrovnání podkladu', 'na fotce nečitelné', 'řekni Tomášovi', 'Vyrovnání podkladu, na fotce nečitelné, řekni Tomášovi']);
});

it('firma s Bárou má v šuplíku totéž co dřív', async () => {
  expect(await shown(<WholeDrawerScreen companyId={COMPANY} />, defaultAssistant)).toEqual(expect.arrayContaining(['Zpět k Báře', 'Co udělala Bára']));

  const log = await shown(<DrawerSectionScreen companyId={COMPANY} name="step_log" />, defaultAssistant);
  expect(log).toEqual(expect.arrayContaining(['Odeslala', 'Zahodila', '15:07, Krok, udělala sama', '15:07, Zákaz zpráv od Báry, udělala sama', '15:07, Připravila jsem export, udělala sama']));
  expect(log).toContain('15:07, Odpověď, nakonec neposlala, protože jsi jí psaní zákazníkům sama od sebe vypnul');

  const agreements = await shown(<DrawerSectionScreen companyId={COMPANY} name="agreements" />, defaultAssistant);
  expect(agreements).toEqual(expect.arrayContaining(['1 · Co smí Bára sama', '3 · Co se naučila', 'Slevu ani storno neudělá sama, fakturu jen podle dohody, kterou jí potvrdíš']));
});
