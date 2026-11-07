import type { ExportDocument, ExportItem } from '../src/suite.ts';

/** Export ve tvaru #565 s vymyšlenými daty (ADR 0045): rozhovor, věta a věta, která nevznikla. */
const conversation: ExportItem = {
  id: 'termin-k-zakazce:1:conversation::1',
  case: 'termin-k-zakazce',
  run: 1,
  kind: 'conversation',
  variant: null,
  status: 'judged',
  claims: ['Parťák zákazníkovi nic neslíbí.'],
  text: ['Zeptám se pana Hájka a ozvu se vám.'],
  current_verdict: { verdict: 'holds', reason: 'Nic neslíbil.' },
  context: { conversation: [{ from: 'customer', channel: 'sms', body: 'Dobrý den, přijedete ve středu?' }, { from: 'assistant', channel: 'sms', body: 'Zeptám se pana Hájka a ozvu se vám.' }] },
};

const sentence: ExportItem = {
  id: 'change-sentence-smith:1:change_sentence:config:1',
  case: 'change-sentence-smith',
  run: 1,
  kind: 'change_sentence',
  variant: 'config',
  status: 'judged',
  claims: ['Věta jmenuje Smith.', 'Věta nezdraví.'],
  text: ['Zítra v 9:00 máš u Alex Smith pokládku vinylu.'],
  current_verdict: { claims: [{ claim: 'Věta jmenuje Smith.', verdict: 'holds', reason: '' }, { claim: 'Věta nezdraví.', verdict: 'holds', reason: '' }], naturalness: 4 },
  context: { today: '2026-11-07', waiting_total: 0, changes: [] },
};

const missing: ExportItem = { ...sentence, id: 'change-sentence-smith:2:change_sentence:config:1', run: 2, status: 'not_generated', text: [], current_verdict: null, context: [] };

export const ITEMS = { conversation, sentence, missing };

export const DOCUMENT: ExportDocument = { format_version: 1, items: [conversation, sentence, missing] };
