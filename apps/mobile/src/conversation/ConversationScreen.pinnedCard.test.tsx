import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { entry, open, page, settle } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem, setAppState, setScreenFocused } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { spacing } from '@/ui/theme';
import { LIST_QUIET_MS } from './pinned/usePinnedCard';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  vi.useRealTimers();
  await unmountAll();
});

const proposal = (id: string, createdAt = '2026-11-06T08:00:00Z') => ({
  id,
  type: 'approval',
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: createdAt,
  room_id: null,
  turn_id: null,
  appointments: [],
  payload: { text: `Text ${id}`, command: { type: 'customer_reply', input: { reply: { text: `Odpověď ${id}`, claims: [] } } } },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
});

const PIN = 'Potřebuju od tebe schválení.';
/** Výška připnutí, než ji seznam změří, a odsazení nad i pod ním. */
const NO_PIN_YET = 2 * spacing.s;
const toRow = (index: number, viewOffset = NO_PIN_YET) => ({ index, viewPosition: 0, viewOffset });
const ROW = 'proposal-p-a';
const OLDER_ROW = 'proposal-p-b';

const today = page([entry(3, 'tradesman', 'Dnes ráno'), entry(4, 'assistant', 'Dobře.')], { changes: null, previous_day: { date: '2026-11-05', line: 'Včera' } as never });
const yesterday = page([entry(1, 'tradesman', 'Včera večer')], { date: '2026-11-05', changes: null });

type Shown = () => unknown[];

async function conversation(shown: Shown) {
  const { screen, client } = await open(
    (request) => {
      if (request.method === 'POST') return { status: 200, body: { proposal_id: 'p-a', status: 'answered' } };

      return { status: 200, body: request.query.date ? yesterday : today };
    },
    () => ({ status: 200, body: { proposals: shown() } }),
  );

  return { screen, client };
}

const list = (screen: TestInstance) => byType(screen, 'FlatList')[0];

const quiet = async (ms = LIST_QUIET_MS) => act(async () => vi.advanceTimersByTimeAsync(ms));

/** Nové časovače až odteď: co naplánuje další krok, ovládá test. */
const fakeTimers = () => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });

/** Seznam změří obsah vyšší než obrazovka a dojede dolů k nejnovějšímu. */
const arriveAtNewest = async (screen: TestInstance) => {
  await act(async () => list(screen)?.props.onContentSizeChange(390, 4000));
};

/** Změna výpisu dorazí přes časovač a karta se podrží až v dalším kole: bez toho by opakování posunu závodilo s vykreslením bez karty. */
const deliverListChange = async () => {
  await quiet(1);
  await quiet(1);
};

const viewable = async (screen: TestInstance, ...keys: string[]) => {
  await act(async () => list(screen)?.props.onViewableItemsChanged({ viewableItems: keys.map((key) => ({ item: { key } })) }));
};

const loadOlder = async (screen: TestInstance) => {
  await act(async () => {
    screen
      .queryAll((node) => node.props.accessibilityRole === 'button' && typeof node.props.onPress === 'function')
      .find((node) => textsOf(node).includes('Včera'))
      ?.props.onPress();
  });
  await settle();
};

const focused = () => nativeSystem.accessibilityEvents[0]?.node as TestInstance | undefined;

const pinWrapper = (screen: TestInstance) => byType(screen, 'View').find((node) => typeof node.props.onLayout === 'function');

const openPinned = async (shown: Shown = () => [proposal('p-a')]) => {
  const opened = await conversation(shown);
  fakeTimers();
  await arriveAtNewest(opened.screen);
  await quiet();

  return opened;
};

it('nevyřízená karta mimo obrazovku je nahoře připnutá a ťuknutí k ní sjede', async () => {
  const { screen } = await openPinned();
  const pin = buttonNamed(screen, PIN);

  expect(pin?.props.accessibilityHint).toBe('Sjede ke kartě v rozhovoru.');
  await tap(pin);

  expect(nativeSystem.scrollsToIndex).toEqual([toRow(0)]);
});

it('čtečka přečte připnutou kartu před rozhovorem, ve stejném pořadí jako oko', async () => {
  const { screen } = await openPinned();
  const texts = textsOf(screen);

  expect(texts.indexOf(PIN)).toBeGreaterThanOrEqual(0);
  expect(texts.indexOf(PIN)).toBeLessThan(texts.indexOf('Dnes ráno'));
  expect(byLabel(screen, PIN)).toBeDefined();
});

it('samotné ťuknutí připnutí neschová: zmizí, až karta přijede na obrazovku', async () => {
  const { screen } = await openPinned();

  await tap(buttonNamed(screen, PIN));
  await quiet();
  expect(buttonNamed(screen, PIN)).toBeDefined();

  await viewable(screen, ROW);
  await quiet();

  expect(buttonNamed(screen, PIN)).toBeUndefined();
});

it('po ťuknutí čtečka přejde na kartu, až karta přijede', async () => {
  const { screen } = await openPinned();
  await tap(buttonNamed(screen, PIN));
  expect(nativeSystem.accessibilityEvents).toEqual([]);

  await viewable(screen, ROW);
  await quiet();

  expect(nativeSystem.accessibilityEvents.map(({ type }) => type)).toEqual(['focus']);
  expect(focused()).toMatchObject({ props: { accessible: true, accessibilityLabel: 'Bára: Text p-a' } });
});

it('u karty bez věty čtečka přejde na její rám', async () => {
  const { screen } = await openPinned(() => [{ ...proposal('p-a'), type: 'notice', payload: { text: 'Novák potvrdil.' }, answer_options: [{ acknowledged: true }] }]);
  await tap(buttonNamed(screen, 'Mám pro tebe zprávu.'));
  await viewable(screen, ROW);
  await quiet();
  const frame = focused();

  expect(frame?.props.accessible).toBe(true);
  expect(textsOf(frame as TestInstance)).toContain('Novák potvrdil.');
});

it('viděná karta se nepřipne znovu, ani když odjede a pořád čeká', async () => {
  const { screen } = await openPinned();
  await viewable(screen, ROW);
  await quiet();
  await viewable(screen, 'entry-4');
  await quiet();

  expect(buttonNamed(screen, PIN)).toBeUndefined();
});

it('karta na obrazovce se nepřipne', async () => {
  const { screen } = await conversation(() => [proposal('p-a')]);
  fakeTimers();
  await arriveAtNewest(screen);
  await viewable(screen, ROW);
  await quiet();

  expect(buttonNamed(screen, PIN)).toBeUndefined();
});

it('dokud seznam nedojel dolů, je skrytý: nic se nepřipne a nic se nepočítá za viděné', async () => {
  const { screen } = await conversation(() => [proposal('p-a')]);
  fakeTimers();
  await viewable(screen, ROW);
  await quiet();
  expect(buttonNamed(screen, PIN)).toBeUndefined();

  await viewable(screen, 'entry-4');
  await arriveAtNewest(screen);
  await quiet();

  expect(buttonNamed(screen, PIN)).toBeDefined();
});

it('co je na obrazovce jen na okamžik při dojíždění, karta neviděla', async () => {
  const { screen } = await conversation(() => [proposal('p-a')]);
  fakeTimers();
  await arriveAtNewest(screen);
  await viewable(screen, ROW);
  await quiet(LIST_QUIET_MS - 1);
  await viewable(screen, 'entry-4');
  await quiet();

  expect(buttonNamed(screen, PIN)).toBeDefined();
});

it('pod místností se karta nepočítá za viděnou; po návratu ano, i když se seznam neozve', async () => {
  const { screen } = await openPinned();
  await act(async () => setScreenFocused(false));
  await quiet();
  await viewable(screen, ROW);
  await quiet();
  expect(buttonNamed(screen, PIN)).toBeDefined();

  await act(async () => setScreenFocused(true));
  await quiet();

  expect(buttonNamed(screen, PIN)).toBeUndefined();
});

it('v pozadí se karta nepočítá za viděnou; po návratu ano', async () => {
  const { screen } = await openPinned();
  await act(async () => setAppState('background'));
  await viewable(screen, ROW);
  await quiet();
  expect(buttonNamed(screen, PIN)).toBeDefined();

  await act(async () => setAppState('active'));
  await quiet();

  expect(buttonNamed(screen, PIN)).toBeUndefined();
});

it('vyřízená karta se odepne, i když ji řemeslník neviděl', async () => {
  let shown = [proposal('p-a')];
  const { screen, client } = await openPinned(() => shown);
  expect(buttonNamed(screen, PIN)).toBeDefined();

  shown = [];
  vi.useRealTimers();
  await act(async () => void client.refetchQueries());
  await settle();

  expect(buttonNamed(screen, PIN)).toBeUndefined();
});

it('víc čekajících: připnutá je první a řekne, kolik jich čeká; po ní přijde na řadu další', async () => {
  const { screen } = await openPinned(() => [proposal('p-a', '2026-11-06T07:00:00Z'), proposal('p-b', '2026-11-06T08:00:00Z')]);
  const both = `${PIN} Celkem na tebe čeká 2.`;

  await tap(buttonNamed(screen, both));
  expect(nativeSystem.scrollsToIndex).toEqual([toRow(0)]);

  await viewable(screen, ROW);
  await quiet();

  // První viděná pořád čeká: počet zůstává, připnutá je ta další.
  await tap(buttonNamed(screen, both));
  expect(nativeSystem.scrollsToIndex.at(-1)).toEqual(toRow(1));

  await viewable(screen, ROW, OLDER_ROW);
  await quiet();
  expect(buttonNamed(screen, both)).toBeUndefined();
});

it('karta ze včerejška zůstane připnutá i po načtení staršího dne a ťuknutí najde její nové místo', async () => {
  const { screen } = await openPinned(() => [proposal('p-a', '2026-11-05T20:00:00Z')]);

  vi.useRealTimers();
  await loadOlder(screen);

  await tap(buttonNamed(screen, PIN));

  expect(nativeSystem.scrollsToIndex.at(-1)).toEqual(toRow(1));
  expect(textsOf(screen).indexOf('Včera večer')).toBeLessThan(textsOf(screen).indexOf('Text p-a'));
});

const stillNotThere = async (screen: TestInstance) => {
  await viewable(screen, 'entry-4', `entry-${nativeSystem.scrollsToIndex.length}`);
  await quiet();
};

it('řádek za změřeným úsekem seznam dorovná: skočí na odhad a zkusí to znovu', async () => {
  const { screen } = await openPinned();
  await tap(buttonNamed(screen, PIN));

  await act(async () => list(screen)?.props.onScrollToIndexFailed({ index: 3, highestMeasuredFrameIndex: 1, averageItemLength: 100 }));
  expect(nativeSystem.scrollsToOffset).toEqual([{ offset: 300 }]);
  await quiet(200);

  expect(nativeSystem.scrollsToIndex).toEqual([toRow(0), toRow(0)]);
});

it('karta, která při opakování zmizí z výpisu, zůstane v rozhovoru jako stopa a posun ji dál najde', async () => {
  let shown = [proposal('p-a')];
  const { screen, client } = await openPinned(() => shown);
  await tap(buttonNamed(screen, PIN));
  await act(async () => list(screen)?.props.onScrollToIndexFailed({ index: 3, highestMeasuredFrameIndex: 1, averageItemLength: 100 }));

  shown = [];
  await act(async () => {
    await client.refetchQueries();
  });
  await deliverListChange();
  await quiet(198);

  expect(textsOf(screen)).toContain('Už vyřízeno.');
  expect(nativeSystem.scrollsToIndex).toEqual([toRow(0), toRow(0)]);
});

it('odhad se netrefil: po dojetí se posun zkusí znovu, jen omezeněkrát', async () => {
  const { screen } = await openPinned();
  await tap(buttonNamed(screen, PIN));

  for (let round = 0; round < 6; round++) await stillNotThere(screen);

  expect(nativeSystem.scrollsToIndex).toEqual([toRow(0), toRow(0), toRow(0), toRow(0)]);
});

it('opakování hledá kartu znovu: starší den jí mezitím posunul místo', async () => {
  const { screen } = await openPinned(() => [proposal('p-a', '2026-11-05T20:00:00Z')]);
  await tap(buttonNamed(screen, PIN));
  expect(nativeSystem.scrollsToIndex).toEqual([toRow(0)]);

  vi.useRealTimers();
  await loadOlder(screen);
  fakeTimers();
  await stillNotThere(screen);

  expect(nativeSystem.scrollsToIndex.at(-1)).toEqual(toRow(1));
});

it('karta přijela: další pokus už není', async () => {
  const { screen } = await openPinned();
  await tap(buttonNamed(screen, PIN));
  await viewable(screen, ROW);
  await quiet();
  await viewable(screen, 'entry-4');
  await quiet();

  expect(nativeSystem.scrollsToIndex).toHaveLength(1);
});

it('kdo si seznam táhne prstem, tomu ho opakování nevezme', async () => {
  const { screen } = await openPinned();
  await tap(buttonNamed(screen, PIN));
  await act(async () => list(screen)?.props.onScrollBeginDrag());
  await stillNotThere(screen);

  expect(nativeSystem.scrollsToIndex).toHaveLength(1);
});

it('místo nad kartou i nad začátkem seznamu je podle skutečné výšky připnutí', async () => {
  const { screen } = await openPinned();
  await act(async () => pinWrapper(screen)?.props.onLayout({ nativeEvent: { layout: { x: 0, y: 0, width: 370, height: 104 } } }));
  const clearance = 104 + NO_PIN_YET;

  expect(list(screen)?.props.contentContainerStyle).toContainEqual({ paddingTop: clearance });
  await tap(buttonNamed(screen, PIN));

  expect(nativeSystem.scrollsToIndex).toEqual([toRow(0, clearance)]);
});

it('čtečka připnutí ohlásí jednou, i když se objeví další karta', async () => {
  const { screen } = await openPinned(() => [proposal('p-a', '2026-11-06T07:00:00Z'), proposal('p-b', '2026-11-06T08:00:00Z')]);
  const both = `${PIN} Celkem na tebe čeká 2.`;
  expect(nativeSystem.queuedAnnouncements.filter((message) => message === both)).toHaveLength(1);

  await viewable(screen, ROW);
  await quiet();

  expect(nativeSystem.queuedAnnouncements.filter((message) => message.startsWith(PIN))).toHaveLength(1);
});

it('karta, která se hlásí sama, se při připnutí znovu neohlásí', async () => {
  let shown: unknown[] = [];
  const { client } = await openPinned(() => shown);

  shown = [proposal('p-a')];
  vi.useRealTimers();
  await act(async () => void client.refetchQueries());
  await settle();
  await new Promise((resolve) => setTimeout(resolve, LIST_QUIET_MS + 20));
  await settle();

  expect(nativeSystem.announcements.filter((message) => message === PIN)).toHaveLength(1);
});
