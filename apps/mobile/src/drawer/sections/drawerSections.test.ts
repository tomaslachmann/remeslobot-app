import { expect, it } from 'vitest';
import { drawerSection } from './drawerSections';

/** Jména přihrádek, jak je posílá API (`DrawerSectionResource.name`, moduly `Domain\Drawer\Sections`). */
const NAMES = ['people', 'jobs', 'documents', 'money', 'days', 'notebook', 'price_list', 'agreements', 'step_log'];

it.each(NAMES)('přihrádka %s má modul se svým jménem, názvem a prázdným stavem', (name) => {
  const section = drawerSection(name);

  expect(section?.name).toBe(name);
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

it('přepínač pohledu zatím žádná přihrádka nedeklaruje', () => {
  expect(NAMES.filter((name) => drawerSection(name)?.toggle)).toEqual([]);
});

it.each(['warehouse', '', 'People', 'constructor', 'toString', '__proto__'])('neznámé jméno „%s“ nevrátí nic a nic neshodí', (name) => {
  expect(drawerSection(name)).toBeNull();
});
