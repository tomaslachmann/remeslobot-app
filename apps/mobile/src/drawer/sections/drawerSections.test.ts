import { expect, it } from 'vitest';
import { drawerSection } from './drawerSections';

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
  expect(section?.title.trim()).not.toBe('');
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
