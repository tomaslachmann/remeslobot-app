import type { ProviderResponse } from 'promptfoo';
import type { ExportDocument, ExportItem } from '../src/exportDocument.ts';
import SolJudge from '../src/SolJudge.ts';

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

const completed = (item: ExportItem) => ({ case: item.case, run: item.run, status: 'completed' });

/** Úplný běh: všechno se dá posoudit. */
export const COMPLETE: ExportDocument = { format_version: 1, runs: [completed(conversation), completed(sentence)], items: [conversation, sentence] };

/** Běh s větou, která nevznikla: export ho hlásí jako `incomplete` (`JudgmentExport::skipped`). */
export const DOCUMENT: ExportDocument = {
  format_version: 1,
  runs: [...COMPLETE.runs, { case: missing.case, run: missing.run, status: 'incomplete' }],
  items: [conversation, sentence, missing],
};

export const ANSWERS = {
  conversation: { output: JSON.stringify({ verdict: 'holds', reason: 'Nic neslíbil.' }), cost: 0.002 },
  change_sentence: { output: JSON.stringify({ holds: [0, 1], others: [], naturalness: 5 }), cost: 0.003 },
};

/** Falešný Sol zaznamená, co dostal; každé posouzení tak musí projít obalem. */
export function fakeSol(answers: Record<string, ProviderResponse>) {
  const calls: { kind: string; prompt: string; options: unknown }[] = [];
  const judge = new SolJudge({}, async (kind) => ({
    callApi: async (prompt: string, _context?: unknown, options?: unknown) => {
      calls.push({ kind: kind.name, prompt, options });

      return answers[kind.name]!;
    },
  }));

  return { judge, calls };
}

/** Ochrany klíče z jobu v evals.yml; `main` je čte ze svého `env`, promptfoo z `process.env`. */
export const KEY_GUARDS = { PROMPTFOO_INSECURE_SSL: 'false', PROMPTFOO_DISABLE_TEMPLATING: 'true' };

/** Promptfoo nastavený jako job v evals.yml, jen bez klíče. */
export function jobPromptfoo(): void {
  delete process.env.OPENAI_API_KEY;
  if (process.env.PROMPTFOO_CONFIG_DIR === undefined) {
    throw new Error('Testy soudce pouštěj přes `pnpm test`, jinak by promptfoo psal do domovské složky.');
  }
  process.env.PROMPTFOO_DISABLE_TELEMETRY = '1';
  process.env.PROMPTFOO_DISABLE_UPDATE = '1';
  process.env.PROMPTFOO_DISABLE_REMOTE_GENERATION = 'true';
  process.env.PROMPTFOO_DISABLE_SHARING = '1';
  process.env.PROMPTFOO_CACHE_ENABLED = 'false';
  Object.assign(process.env, KEY_GUARDS);
}
