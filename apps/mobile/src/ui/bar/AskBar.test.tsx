import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, tap, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { barProps, renderBar } from '@/testSupport/askBar';
import { tomasAssistant } from '@/testSupport/fakeServer';
import { renderNative } from '@/testSupport/renderNative';
import { AssistantContext } from '@/ui/identity/assistant/assistantIdentity';
import { AskBar } from './AskBar';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const field = (bar: Awaited<ReturnType<typeof renderBar>>) => byType(bar, 'TextInput')[0];

it('v rozhovoru má lišta pole „Napiš, nebo vyfoť…“ s klávesnicí a čtečka pole přečte touto větou', async () => {
  const bar = await renderBar(barProps());

  expect(field(bar).props.placeholder).toBe('Napiš, nebo vyfoť…');
  expect(field(bar).props.accessibilityLabel).toBe('Napiš, nebo vyfoť…');
  expect(visibleToReaderOf(bar)).toContain(field(bar));
  expect(byType(bar, 'Icon').map((icon) => icon.props.name)).toEqual(['keyboardLine', 'microphone']);
});

it('v Šuplíku má lišta malou kouli a pole „Zeptej se Báry, najde to za tebe“; koule nezazní zvlášť', async () => {
  const bar = await renderBar(barProps({ kind: 'search' }));

  expect(field(bar).props.accessibilityLabel).toBe('Zeptej se Báry, najde to za tebe');
  expect(visibleToReaderOf(bar)).toContain(field(bar));
  expect(byType(bar, 'Svg').length).toBeGreaterThan(0);
  expect(visibleToReaderOf(bar).map((node) => node.props.accessibilityLabel)).not.toContain('Bára, mlčí');
});

it('foťák je v poli, jen když ho obrazovka umí, a zůstane i vedle šipky', async () => {
  const props = barProps({ onCamera: vi.fn() });
  const bar = await renderBar(props);
  expect(byType(bar, 'Icon').map((icon) => icon.props.name)).toEqual(['keyboardLine', 'camera', 'microphone']);
  await tap(buttonNamed(bar, 'Přidat fotku'));
  expect(props.onCamera).toHaveBeenCalledTimes(1);

  const typing = await renderBar(barProps({ onCamera: vi.fn(), text: 'účtenka' }));
  expect(byType(typing, 'Icon').map((icon) => icon.props.name)).toEqual(['keyboardLine', 'camera', 'arrowUp', 'microphone']);
});

it('s přiloženou fotkou jde odeslat i prázdné pole, šipkou i klávesou', async () => {
  const props = barProps({ attached: true });
  const bar = await renderBar(props);
  await tap(buttonNamed(bar, 'Odeslat'));
  field(bar).props.onSubmitEditing();

  expect(props.onSend).toHaveBeenCalledTimes(2);
});

it('prázdné pole bez fotky klávesa Odeslat neodešle', async () => {
  const props = barProps({ text: '  ' });
  const bar = await renderBar(props);
  field(bar).props.onSubmitEditing();

  expect(props.onSend).not.toHaveBeenCalled();
});

it('ťuknutí na mikrofon začne nahrávání; čtečka ohlásí „Poslouchám“ dřív, než mikrofon dostane volající', async () => {
  const heardBeforeStart: string[][] = [];
  const props = barProps({ onMicrophonePress: vi.fn(() => heardBeforeStart.push([...nativeSystem.announcements])) });
  const bar = await renderBar(props);
  await tap(buttonNamed(bar, 'Mluvit'));

  expect(props.onMicrophonePress).toHaveBeenCalledTimes(1);
  expect(heardBeforeStart).toEqual([['Poslouchám']]);
});

it('psaní předá text a prázdné pole šipku Odeslat nemá', async () => {
  const props = barProps();
  const bar = await renderBar(props);
  field(bar).props.onChangeText('kdy jsem byl u Malého');

  expect(props.onChangeText).toHaveBeenCalledWith('kdy jsem byl u Malého');
  expect(buttonNamed(bar, 'Odeslat')).toBeUndefined();
});

it('s napsaným textem je v poli šipka Odeslat, která text pošle, a mikrofon zůstane', async () => {
  const props = barProps({ text: 'kdy jsem byl u Malého' });
  const bar = await renderBar(props);
  await tap(buttonNamed(bar, 'Odeslat'));

  expect(props.onSend).toHaveBeenCalledTimes(1);
  expect(buttonNamed(bar, 'Mluvit')).toBeDefined();
});

it('klávesa Odeslat pošle napsaný text, prázdné pole nepošle nic', async () => {
  const empty = barProps();
  field(await renderBar(empty)).props.onSubmitEditing();
  const typed = barProps({ text: 'kdy jsem byl u Malého' });
  field(await renderBar(typed)).props.onSubmitEditing();

  expect(empty.onSend).not.toHaveBeenCalled();
  expect(typed.onSend).toHaveBeenCalledTimes(1);
});

it('pole se samými mezerami se chová jako prázdné: šipka Odeslat není a klávesa Odeslat nic nepošle', async () => {
  const props = barProps({ text: '   ' });
  const bar = await renderBar(props);
  field(bar).props.onSubmitEditing();

  expect(buttonNamed(bar, 'Odeslat')).toBeUndefined();
  expect(props.onSend).not.toHaveBeenCalled();
});

it('vypnutá lišta nepřijme text a mikrofon ani šipka nejdou stisknout; čtečka řekne, že jsou nedostupné', async () => {
  const bar = await renderBar(barProps({ text: 'kdy jsem byl u Malého', disabled: true }));

  expect(field(bar).props).toMatchObject({ editable: false, accessibilityState: { disabled: true } });
  for (const label of ['Mluvit', 'Odeslat']) {
    expect(buttonNamed(bar, label)?.props).toMatchObject({ disabled: true, accessibilityState: { disabled: true } });
  }
});

it('v klidu lišta nic neohlásí a nic se nehýbe', async () => {
  await renderBar(barProps());

  expect(nativeSystem.announcements).toEqual([]);
  expect(nativeSystem.loops.size).toBe(0);
});

it('lišta v Šuplíku se ptá jménem parťáka firmy ve 2. pádě (#457)', async () => {
  const bar = await renderNative(
    <AssistantContext.Provider value={tomasAssistant}>
      <AskBar {...barProps({ kind: 'search' })} />
    </AssistantContext.Provider>,
  );

  expect(field(bar).props.accessibilityLabel).toBe('Zeptej se Tomáše, najde to za tebe');
});
