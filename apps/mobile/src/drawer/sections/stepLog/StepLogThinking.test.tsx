import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { DrawerSectionScreen } from '../../section/DrawerSectionScreen';
import type { SilentDay, SilentDecision } from './silence/useSilentDays';
import type { DrawerStep } from './useSteps';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
});

/*
 * Deník říká, proč se Bára ozvala a neozvala (#197 díl 2), nad falešným serverem.
 *
 * | Situace | Co deník ukáže |
 * |---|---|
 * | krok z myšlení po události, podle dohody | za tím, jak krok dopadl: „něco se změnilo, podle dohody „…““ |
 * | krok po vlastním „podívám se znovu“ a lhůtě | „chtěla se podívat znovu, vypršela lhůta“ (každý druh podnětu jednou) |
 * | krok z rozhovoru, nebo jen s podnětem, který aplikace nezná | řádek jako dosud |
 * | den, kdy zvažovala a mlčela | první řádek dne „Zvažovala 4×, mlčela 3×“, „Rozbalit“ |
 * | rozbalení | u koho, kdy a proč; u odkladu i kdy se podívá znovu; ťuknutí na zákazníka vede do jeho místnosti |
 * | den, kdy jen mlčela | vlastní den bez počtu kroků |
 * | den, kdy jen jednala | řádek bez „Rozbalit“ |
 * | přepínač „Odeslala“ | mlčení tam není |
 * | deník bez kroků, ale s mlčením | není prázdný |
 * | mlčení má další stránky | dočte je samo, jen dokud nesahá za nejstarší načtený krok |
 * | další stránka mlčení spadne (i bez signálu) | zkusí ji jednou, kroky a načtené mlčení zůstanou |
 * | první čtení mlčení spadne | deník to řekne a „Zkusit znovu“ načte i mlčení |
 */

const STEPS_PATH = `/companies/${COMPANY}/drawer/steps`;
const SILENCE_PATH = `${STEPS_PATH}/silence`;

type Thinking = NonNullable<DrawerStep['thinking']>;

const horakova = { id: 'p-1', name: 'Jana Horáková', short_name: 'Horáková', initial: 'H', name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' }, identifier: null, unverified_contacts: [] };
const step = (overrides: Partial<DrawerStep> = {}): DrawerStep => ({ id: 's-1', kind: 'proposed', at: '2026-11-09T15:07:00+01:00', command: null, command_outcome: null, proposal: { id: 'n-1', type: 'approval', outcome: null }, room_id: 'room-1', customer: horakova, message: null, undoable: false, ...overrides });
const cue = (kind: string) => ({ kind, due_at: '2026-11-09T15:00:00+01:00', event: null });
const thinking = (overrides: Partial<Thinking> = {}): Thinking => ({ cues: [cue('event')], agreement: null, decision: { at: '2026-11-09T15:07:00+01:00', kind: 'acted', reason: 'other', note: null, revisit_at: null }, ...overrides });
const decision = (overrides: Partial<SilentDecision> = {}): SilentDecision => ({ id: 'd-1', at: '2026-11-09T11:00:00+01:00', kind: 'silent', reason: 'waiting_for_customer', note: null, revisit_at: null, subject_type: 'room', subject_id: 'room-1', room_id: 'room-1', customer: horakova, ...overrides });
const silentDay = (overrides: Partial<SilentDay> = {}): SilentDay => ({ date: '2026-11-09', considered: 1, silent: 1, decisions: [decision()], ...overrides });

type Reply = { status: number; body?: unknown } | 'network';
type SilencePage = (cursor: string | undefined, read: number) => Reply;

const silencePage = (items: SilentDay[], next_cursor: string | null = null): Reply => ({ status: 200, body: { items, next_cursor } });

/**
 * Přihrádka Co udělala Bára nad falešným serverem s kroky `steps` (`moreSteps` = server má další stránku kroků)
 * a mlčením: dny jedné stránky, nebo odpověď podle kurzoru a pořadí čtení.
 */
async function openLog(steps: DrawerStep[], silence: SilentDay[] | SilencePage = [], moreSteps = false) {
  const days = [...new Set(steps.map(({ at }) => at.slice(0, 10)))].map((date) => ({ date, count: steps.filter(({ at }) => at.slice(0, 10) === date).length }));
  const cursors: (string | undefined)[] = [];
  const { services } = fakeServices(({ path, query }): Reply => {
    if (path === STEPS_PATH) return { status: 200, body: { items: steps, count: steps.length, next_cursor: moreSteps ? 'dalsi' : null, days } };
    if (path !== SILENCE_PATH) return { status: 200, body: { today: '2026-11-09', recent_days: [], sections: [] } };
    cursors.push(query.cursor);

    return typeof silence === 'function' ? silence(query.cursor, cursors.length) : silencePage(silence);
  });
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name="step_log" />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, cursors };
}

const rows = (screen: Awaited<ReturnType<typeof openLog>>['screen']) => readableOf(screen).map((node) => node.props.accessibilityLabel);
/** Texty deníku pod přepínačem. */
const logTexts = (screen: Awaited<ReturnType<typeof openLog>>['screen']) => textsOf(screen).slice(textsOf(screen).indexOf('Zahodila') + 1);

it('krok z myšlení řekne, proč se Bára ozvala: co ji k tomu přivedlo a podle které dohody', async () => {
  const { screen } = await openLog([
    step({ id: 's-3', thinking: thinking({ agreement: { id: 'v-1', rule_id: 'r-1', sentence: 'Nabídky urguj po pěti dnech.' } }) }),
    step({ id: 's-2', thinking: thinking({ cues: [cue('revisit'), cue('timer'), cue('revisit')] }) }),
    step({ id: 's-1', thinking: thinking({ cues: [cue('clock')] }) }),
  ]);

  expect(rows(screen).filter((label) => label.startsWith('15:07'))).toEqual([
    '15:07, Návrh pro Horákovou, navrhla, čeká na tebe · něco se změnilo, podle dohody „Nabídky urguj po pěti dnech.“',
    '15:07, Návrh pro Horákovou, navrhla, čeká na tebe · chtěla se podívat znovu, vypršela lhůta',
    '15:07, Návrh pro Horákovou, navrhla, čeká na tebe · při poradě',
  ]);
});

it('krok z rozhovoru a krok s podnětem, který aplikace nezná, čtou jako dosud', async () => {
  const { screen } = await openLog([step({ id: 's-2' }), step({ id: 's-1', thinking: thinking({ cues: [cue('novy_druh')] }) })]);

  expect(rows(screen).filter((label) => label.startsWith('15:07'))).toEqual(['15:07, Návrh pro Horákovou, navrhla, čeká na tebe', '15:07, Návrh pro Horákovou, navrhla, čeká na tebe']);
});

it('mlčení je první řádek dne; rozbalí se na to, u koho, kdy a proč mlčela, a zase sbalí', async () => {
  const { screen } = await openLog(
    [step()],
    [
      silentDay({
        considered: 4,
        silent: 3,
        decisions: [
          decision({ id: 'd-3', at: '2026-11-09T23:30:00+01:00', kind: 'revisit', reason: 'outside_hours', revisit_at: '2026-11-10T09:00:00+01:00', subject_type: 'company', subject_id: COMPANY, room_id: undefined, customer: undefined }),
          decision({ id: 'd-2', at: '2026-11-09T12:00:00+01:00', reason: 'neznamy_duvod', subject_type: 'job', subject_id: 'job-1', room_id: undefined, customer: undefined }),
          decision({ id: 'd-1' }),
        ],
      }),
    ],
  );

  expect(logTexts(screen)).toEqual(['Dnes · 1 krok', 'Zvažovala 4×, mlčela 3×', 'Rozbalit', '15:07', 'Návrh pro Horákovou', 'navrhla, čeká na tebe']);

  await tap(buttonNamed(screen, 'Zvažovala 4×, mlčela 3×, Rozbalit'));

  expect(logTexts(screen).slice(1, 9)).toEqual([
    'Zvažovala 4×, mlčela 3×',
    'Sbalit',
    'Celá firma',
    '23:30 · je mimo pracovní dobu · podívá se znovu 10. 11. v 9:00',
    'Zakázka',
    '12:00 · jiný důvod',
    'Jana Horáková',
    '11:00 · čeká se na zákazníka',
  ]);

  await tap(buttonNamed(screen, 'Zvažovala 4×, mlčela 3×, Sbalit'));

  expect(logTexts(screen)).not.toContain('Celá firma');
});

it('ťuknutí na mlčení u zákazníka vede do jeho místnosti; mlčení nad firmou nikam nevede', async () => {
  const { screen } = await openLog([step()], [silentDay({ considered: 2, silent: 2, decisions: [decision({ id: 'd-2', subject_type: 'company', room_id: undefined, customer: undefined }), decision()] })]);
  await tap(buttonNamed(screen, 'Zvažovala 2×, mlčela 2×, Rozbalit'));

  expect(buttonNamed(screen, 'Celá firma, 11:00 · čeká se na zákazníka')).toBeUndefined();
  await tap(buttonNamed(screen, 'Jana Horáková, 11:00 · čeká se na zákazníka'));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: COMPANY, room: 'room-1' } } }]);
});

it('den, kdy Bára jen mlčela, má vlastní den bez počtu kroků; den, kdy jen jednala, rozbalit nejde', async () => {
  const { screen } = await openLog([step()], [silentDay({ considered: 1, silent: 0, decisions: [] }), silentDay({ date: '2026-11-07' })]);

  expect(logTexts(screen)).toEqual(['Dnes · 1 krok', 'Zvažovala 1×, mlčela 0×', '15:07', 'Návrh pro Horákovou', 'navrhla, čeká na tebe', 'sobota 7. listopadu', 'Zvažovala 1×, mlčela 1×', 'Rozbalit']);
  expect(buttonNamed(screen, 'Zvažovala 1×, mlčela 0×')).toBeUndefined();
});

it('deník bez kroků, ale s mlčením, není prázdný; ve výběru „Odeslala“ mlčení není', async () => {
  const { screen } = await openLog([], [silentDay()]);

  expect(logTexts(screen)).toEqual(['Dnes', 'Zvažovala 1×, mlčela 1×', 'Rozbalit']);

  await tap(byLabel(screen, 'Odeslala'));
  await settle();

  expect(logTexts(screen)).not.toContain('Zvažovala 1×, mlčela 1×');
});

it('mlčení dočítá další stránky samo, jen dokud nesahá za nejstarší načtený krok', async () => {
  const pages: Record<string, Reply> = {
    first: silencePage([silentDay({ date: '2026-11-12' })], '2026-11-12'),
    '2026-11-12': silencePage([silentDay({ date: '2026-11-08' })], '2026-11-08'),
    '2026-11-08': silencePage([silentDay({ date: '2026-11-01' })], null),
  };
  const partial = await openLog([step()], (cursor) => pages[cursor ?? 'first'], true);

  // Kroky mají další stránku: mlčení z 8. 11. už je starší než nejstarší krok, dál se nečte a den počká.
  expect(partial.cursors).toEqual([undefined, '2026-11-12']);
  expect(logTexts(partial.screen)).not.toContain('neděle 8. listopadu');
  expect(logTexts(partial.screen)).toContain('čtvrtek 12. listopadu');
  await unmountAll();

  const whole = await openLog([step()], (cursor) => pages[cursor ?? 'first']);

  // Všechny kroky jsou načtené: mlčení se dočte do konce a ukáže i starší dny.
  expect(whole.cursors).toEqual([undefined, '2026-11-12', '2026-11-08']);
  expect(logTexts(whole.screen)).toEqual(expect.arrayContaining(['čtvrtek 12. listopadu', 'neděle 8. listopadu', 'neděle 1. listopadu']));
});

it.each([
  ['odmítnutím serveru', { status: 500 } as Reply, true],
  ['bez signálu', 'network' as Reply, false],
])('když další stránka mlčení spadne %s, zkusí ji jen jednou; kroky a načtené mlčení zůstanou', async (_, failed, online) => {
  if (!online) onlineManager.setOnline(false);
  const { screen, cursors } = await openLog([step()], (cursor) => (cursor === undefined ? silencePage([silentDay()], '2026-11-09') : failed));
  await settle();
  await settle();

  expect(cursors).toEqual([undefined, '2026-11-09']);
  expect(logTexts(screen).slice(0, 6)).toEqual(['Dnes · 1 krok', 'Zvažovala 1×, mlčela 1×', 'Rozbalit', '15:07', 'Návrh pro Horákovou', 'navrhla, čeká na tebe']);
});

it('když spadne první čtení mlčení, deník to řekne, kroky ukáže a „Zkusit znovu“ načte i mlčení', async () => {
  const { screen, cursors } = await openLog([step()], (_, read) => (read === 1 ? { status: 500 } : silencePage([silentDay()])));

  expect(logTexts(screen)).toEqual(expect.arrayContaining(['Dnes · 1 krok', 'navrhla, čeká na tebe']));
  expect(logTexts(screen)).not.toContain('Zvažovala 1×, mlčela 1×');

  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(cursors).toHaveLength(2);
  expect(logTexts(screen)).toContain('Zvažovala 1×, mlčela 1×');
});

it('čtečka slyší, jestli je řádek mlčení rozbalený', async () => {
  const { screen } = await openLog([step()], [silentDay()]);

  expect(buttonNamed(screen, 'Zvažovala 1×, mlčela 1×, Rozbalit')?.props.accessibilityState).toEqual({ expanded: false });
  await tap(buttonNamed(screen, 'Zvažovala 1×, mlčela 1×, Rozbalit'));

  expect(buttonNamed(screen, 'Zvažovala 1×, mlčela 1×, Sbalit')?.props.accessibilityState).toEqual({ expanded: true });
});
