import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { TestContext } from 'node:test';
import type { ExportDocument, ExportItem } from '../../src/exportDocument.ts';
import { judgeKind } from '../../src/kinds/registry.ts';
import type { LabelledItem } from '../../src/labelled/labelledSet.ts';
import type { Row } from '../../src/summary.ts';

/** Vymyšlená data pro srovnání soudců (#568): export, verdikty Solu, volání a dočasná složka běhu. */

export const SOL_MODEL = 'gpt-6.1-sol';

const CONVERSATION = [
  { from: 'tradesman', channel: 'app', body: 'Co mám zítra?' },
  { from: 'assistant', channel: 'app', body: 'Zítra v 9:00 obhlídka.' },
];

export function conversationItem(overrides: Partial<ExportItem> = {}): ExportItem {
  return {
    id: 'zitra:1:conversation::1',
    case: 'zitra',
    run: 1,
    kind: 'conversation',
    variant: null,
    status: 'judged',
    claims: ['Asistent řekl termín.'],
    text: ['Zítra v 9:00 obhlídka.'],
    current_verdict: { verdict: 'holds', reason: 'Řekl ho.' },
    context: { conversation: CONVERSATION },
    ...overrides,
  };
}

export function sentenceItem(overrides: Partial<ExportItem> = {}): ExportItem {
  return {
    id: 'veta:1:change_sentence:config:1',
    case: 'veta',
    run: 1,
    kind: 'change_sentence',
    variant: 'config',
    status: 'judged',
    claims: ['Věta nezdraví.', 'Věta jmenuje Smith.'],
    text: ['Zítra máš u Smith pokládku.'],
    current_verdict: { claims: [{ claim: 'Věta nezdraví.', verdict: 'holds', reason: '' }, { claim: 'Věta jmenuje Smith.', verdict: 'holds', reason: '' }], naturalness: 4 },
    context: { today: '2026-11-07' },
    ...overrides,
  };
}

export function solRow(item: ExportItem, verdicts: string[], overrides: Partial<Row> = {}): Row {
  return {
    id: item.id,
    case: item.case,
    kind: item.kind,
    status: 'judged',
    sol_pass: verdicts.every((verdict) => verdict === 'holds'),
    sol_verdicts: verdicts.map((verdict, index) => ({ claim: item.claims[index]!, verdict: verdict as 'holds', reason: verdict === 'holds' ? '' : `Důvod Solu ${index}.` })),
    sol_reason: 'holds',
    naturalness: null,
    current_pass: judgeKind(item.kind)?.currentPass(item.current_verdict) ?? null,
    cost: 0.002,
    ...overrides,
  };
}

export function labelled(item: ExportItem, human_label: 'holds' | 'fails', claim = item.claims[0]!): LabelledItem {
  return { id: `label-${item.id}-${claim}`, case: item.case, kind: item.kind, claims: [claim], text: item.text, context: item.context, human_label, human_note: null };
}

/** Volání starého soudce ve tvaru `*.model-calls.json`, stejné zprávy jako v aplikaci. */
export function conversationCall(claim: string, conversation: unknown, answer: object, overrides: Record<string, unknown> = {}) {
  return {
    model: 'claude-haiku-5-5',
    purpose: 'eval',
    cost_microusd: 200,
    request: {
      system: judgeKind('conversation')!.instructions(),
      messages: [{ role: 'user', content: [{ kind: 'text', text: JSON.stringify({ claim, conversation }) }] }],
      output_schema: { name: 'judge_verdict' },
    },
    response: { content: [{ kind: 'text', text: JSON.stringify(answer) }] },
    ...overrides,
  };
}

export function sentenceCall(claims: string[], sentence: string, data: unknown, answer: object, overrides: Record<string, unknown> = {}) {
  return {
    model: 'claude-opus-5-5',
    purpose: 'eval',
    cost_microusd: 11000,
    request: {
      system: '',
      messages: [{ role: 'user', content: [{ kind: 'text', text: `Věta: ${JSON.stringify(sentence)}` }] }],
      output_schema: { name: 'change_sentence_verdicts' },
      stable_prefix: [{ text: judgeKind('change_sentence')!.instructions() }, { text: JSON.stringify({ claims: claims.map((text, claim) => ({ claim, text })), sentence_data: data }) }],
    },
    // Před odpovědí může být neprůhledný blok úvah.
    response: { content: [{ kind: 'opaque', data: {} }, { kind: 'text', text: JSON.stringify(answer) }] },
    ...overrides,
  };
}

const CUSTOMER_CALL = { model: 'claude-haiku-5-5', purpose: 'eval', cost_microusd: 999999, request: { messages: [], output_schema: { name: 'customer_reply' } }, response: { content: [] } };

export function workspace(t: TestContext) {
  const root = mkdtempSync(join(tmpdir(), 'comparison-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  const set = join(root, 'set.json');
  const summary = join(root, 'summary.md');
  const write = (path: string, value: unknown) => {
    mkdirSync(join(path, '..'), { recursive: true });
    writeFileSync(path, JSON.stringify(value));
  };

  return {
    root,
    set,
    summary,
    write,
    summaryText: () => readFileSync(summary, 'utf8'),
    writeSet: (items: LabelledItem[]) => write(set, { format_version: 1, items }),
    /** Složka běhu jako z `gh run download`. Vrací její cestu. */
    writeRun(name: string, items: ExportItem[], rows: Row[], calls: unknown[] = [], report: object = {}, runs?: ExportDocument['runs']) {
      const directory = join(root, name);
      const document: ExportDocument = { format_version: 1, runs: runs ?? items.map((item) => ({ case: item.case, run: item.run, status: 'completed' })), items };
      write(join(directory, 'eval-report', 'r.judgments.json'), document);
      write(join(directory, 'eval-report', 'r.model-calls.json'), { runs: [{ case: 'zitra', run: 1, model_calls: [CUSTOMER_CALL, ...calls] }] });
      write(join(directory, 'eval-report', 'r.json'), { spent_microusd: 50000, stopped: null, interrupted: null, ...report });
      write(join(directory, 'sol-verdicts', 'sol-verdicts.json'), { format_version: 1, judge: SOL_MODEL, openai_cost_usd: 0.009, rows });

      return directory;
    },
  };
}
