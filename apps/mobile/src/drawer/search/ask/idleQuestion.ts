import type { DrawerQuestion } from './useDrawerQuestion';

const noop = () => undefined;

/** Lišta v klidu, kterou stačí podstrčit příběhu a testu, jemuž na otázce nezáleží; aplikace ji nepoužívá. */
export const idleQuestion: DrawerQuestion = { text: '', changeText: noop, send: noop, searching: null, failure: null, disabled: false };
