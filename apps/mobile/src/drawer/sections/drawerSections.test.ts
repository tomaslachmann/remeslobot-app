import { expect, it, vi } from 'vitest';
import { drawerSection } from './drawerSections';
import { defaultAssistant, forAssistant } from '@/ui/identity/assistant/assistantIdentity';

// Modul přihrádky nese i svůj obsah (komponentu), registr proto načítá nativní moduly.
vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/**
 * Jména přihrádek, jak je posílá API (`DrawerSectionResource.name`, moduly `Domain\Drawer\Sections`),
 * a ikona, kterou má modul nést (návrh 10b).
 */
const SECTIONS = [
  ['people', 'usersLine'],
  ['jobs', 'hammerLine'],
  ['documents', 'receiptLine'],
  ['money', 'coinsLine'],
  ['days', 'calendarCheckLine'],
  ['notebook', 'notepadLine'],
  ['price_list', 'tagLine'],
  ['agreements', 'handshakeLine'],
  ['step_log', 'notebookLine'],
] as const;

const NAMES = SECTIONS.map(([name]) => name);

it.each(SECTIONS)('přihrádka %s má modul se svým jménem, ikonou %s, názvem a prázdným stavem', (name, icon) => {
  const section = drawerSection(name);

  expect(section?.name).toBe(name);
  expect(section?.icon).toBe(icon);
  expect(section && forAssistant(section.title, defaultAssistant).trim()).not.toBe('');
  expect(section?.empty.title.trim()).not.toBe('');
  expect(section?.empty.message.trim()).not.toBe('');
});

it('každá přihrádka má vlastní název a vlastní text prázdného stavu', () => {
  const sections = NAMES.map((name) => drawerSection(name));

  expect(new Set(sections.map((section) => section?.title)).size).toBe(NAMES.length);
  expect(new Set(sections.map((section) => section?.empty.title)).size).toBe(NAMES.length);
  expect(new Set(sections.map((section) => section?.empty.message)).size).toBe(NAMES.length);
});

it.each(['warehouse', '', 'People', 'constructor', 'toString', '__proto__'])('neznámé jméno „%s“ nevrátí nic a nic neshodí', (name) => {
  expect(drawerSection(name)).toBeNull();
});
