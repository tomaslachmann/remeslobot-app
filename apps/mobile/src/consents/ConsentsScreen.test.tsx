import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, renderNative, tap, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { ConsentsScreen } from './ConsentsScreen';
import { RegistrationFlowProvider } from './RegistrationFlow';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router/react-navigation', async () => (await import('@/testSupport/nativeMock')).navigationMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const hash = (digit: string) => digit.repeat(64);
const document = (name: string, digit: string) => ({ name, version: '2026-11-03.1', language: 'cs', hash: hash(digit), content: `# ${name}` });
const consentLabels = ['Souhlasím s obchodními podmínkami.', 'Rozumím, že Bára je AI.'];
const legalDocuments = {
  consents: [document('terms', 'a'), document('ai_assistant', 'b')],
  registration_texts: {
    ...document('registration_texts', 'c'),
    sections: {
      title: 'Než spolu začneme',
      explanation: 'Bára je tvoje AI asistentka.',
      consents: [
        { name: 'terms', label: consentLabels[0] },
        { name: 'ai_assistant', label: consentLabels[1] },
      ],
      note: 'Jak pracujeme s tvými údaji, najdeš v Informacích o zpracování osobních údajů.',
      submit: 'Vytvořit účet',
    },
  },
  documents: [],
};
const signedIn = { status: 201, body: { token: 't-1', user_id: 'user-1', registered: true, missing: [] } };

/** Obrazovka souhlasů nad serverem, který registraci přijme; přihlášení telefonem čeká na souhlasy. */
async function registering() {
  const { server, services } = fakeServices((request: Recorded) => {
    if (request.path === '/legal-documents') return { status: 200, body: legalDocuments };
    if (request.path === '/me') return { status: 200, body: me };

    return signedIn;
  });
  services.pending.set({ method: 'phone', credentials: { phone: '603118427', code: '482913' } });
  provideServices(services);
  const screen = await renderNative(
    <RegistrationFlowProvider>
      <ConsentsScreen />
    </RegistrationFlowProvider>,
  );
  await vi.waitFor(() => expect(buttonNamed(screen, 'Vytvořit účet')).toBeDefined());

  return { screen, registrations: () => server.requests.filter((request) => request.path === '/auth/phone') };
}

const submit = (screen: TestInstance) => buttonNamed(screen, 'Vytvořit účet');
const genderOptions = (screen: TestInstance) => visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'radio');

async function acceptAll(screen: TestInstance) {
  for (const label of consentLabels) await tap(byLabel(screen, label));
}

it('rod je skupina dvou voleb „Pan“ a „Paní“, na začátku není vybraná žádná a čtečka otázku řekne jednou', async () => {
  const { screen } = await registering();

  // Otázku čtečka přečte jednou, jako popisek skupiny; viditelný nadpis je před ní skrytý.
  const question = visibleToReaderOf(screen).filter((node) => node.props.accessibilityLabel === 'Pan, nebo paní?' || node.children.includes('Pan, nebo paní?'));
  expect(question.map((node) => node.props.accessibilityRole)).toEqual(['radiogroup']);
  expect(genderOptions(screen).map((option) => [option.props.accessibilityLabel, option.props.accessibilityState.checked])).toEqual([
    ['Pan', false],
    ['Paní', false],
  ]);
});

it('bez rodu registrace nepokračuje, ani když jsou zaškrtnuté všechny souhlasy', async () => {
  const { screen, registrations } = await registering();
  await acceptAll(screen);

  expect(submit(screen)?.props.accessibilityState.disabled).toBe(true);
  await tap(submit(screen));
  expect(registrations()).toHaveLength(0);
});

it('s rodem bez souhlasů registrace nepokračuje', async () => {
  const { screen, registrations } = await registering();
  await tap(byLabel(screen, 'Paní'));

  expect(submit(screen)?.props.accessibilityState.disabled).toBe(true);
  await tap(submit(screen));
  expect(registrations()).toHaveLength(0);
});

it('vybraný rod odejde s registrací; poslední ťuknutí platí', async () => {
  const { screen, registrations } = await registering();
  await tap(byLabel(screen, 'Pan'));
  await tap(byLabel(screen, 'Paní'));
  expect(genderOptions(screen).map((option) => option.props.accessibilityState.checked)).toEqual([false, true]);
  await acceptAll(screen);

  expect(submit(screen)?.props.accessibilityState.disabled).toBe(false);
  await tap(submit(screen));
  await vi.waitFor(() => expect(registrations()).toHaveLength(1));
  expect(registrations()[0]?.body).toMatchObject({ phone: '603118427', code: '482913', gender: 'female' });
});
