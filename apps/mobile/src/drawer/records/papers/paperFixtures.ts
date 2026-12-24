import type { RecordRow } from '../recordSource';

/** Řádek dokumentu pro testy a Storybook, jak ho posílá druh `papers`. */
export const paperRow = (id: string, title: string, date: string, status = 'draft'): RecordRow => ({
  address: `papers/${id}`,
  kind: 'papers',
  title,
  subtitle: 'Jana Horáková',
  date,
  status,
  initial: null,
  origin: null,
  job: null,
});
