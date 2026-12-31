import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, readFileSync, statSync } from 'node:fs';
import { test, type TestContext } from 'node:test';
import { judgeKind } from '../src/kinds/registry.ts';
import { labelledMain } from '../src/labelled/main.ts';
import Judge from '../src/Judge.ts';
import { KEY_GUARDS, jobPromptfoo } from './fixtures.ts';
import { conversationAnswer, conversationItem, everythingHoldsSol, item, REAL_SET, REASON, scriptedSol, sentenceAnswer, sentenceItem, workspace, type Answer } from './labelledFixtures.ts';

/*
 * False-pass rate přes `labelledMain(argv, env)` jako v jobu `judge`: sada ze souboru, falešný Sol,
 * bez klíče a bez volání modelu. Sol odpovídá podle značky v textu tvrzení, ta prochází celým promptem.
 */

jobPromptfoo();

test('značka fails a Sol holds je falešně puštěná; seznam nese id, tvrzení, případ, poznámku a důvod', async (t) => {
  const w = workspace(t);
  const leaked = conversationItem('fails', 'holds', 'ale toto nemusí být špatně');
  w.write([leaked, conversationItem('fails', 'fails')]);
  const { judge, calls } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 0);
  assert.equal(calls.length, 2);
  const output = w.output();
  assert.deepEqual(output.total.by_label.fails, { holds: 1, fails: 1, unsure: 0, not_judged: 0 });
  assert.deepEqual({ count: output.total.false_pass.count, of: output.total.false_pass.of, share: output.total.false_pass.share }, { count: 1, of: 2, share: 0.5 });
  assert.deepEqual(output.false_passes, [{ id: leaked.id, kind: 'conversation', case: 'case-conversation', claims: leaked.claims, human_note: 'ale toto nemusí být špatně', sol_reason: REASON }]);
  assert.equal(statSync(w.verdicts).mode & 0o777, 0o600);
  const summary = w.readSummary();
  assert.ok(summary.includes('false-pass 1 z 2 (50,0 %)'), summary);
  assert.ok(summary.includes(`| ${leaked.id} | conversation | case-conversation | ${leaked.claims[0]} | ale toto nemusí být špatně | ${REASON} |`), summary);
  assert.ok(summary.includes('Útrata soudce: 0.004000 USD.'), summary);
  assert.doesNotMatch(summary, /\*\*Neposouzeno:/);
});

test('značka holds a Sol fails je falešně odmítnutá a do false-pass nejde', async (t) => {
  const w = workspace(t);
  w.write([conversationItem('holds', 'fails'), conversationItem('holds', 'holds'), conversationItem('fails', 'fails')]);
  const { judge } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 0);
  const output = w.output();
  assert.deepEqual(output.total.by_label.holds, { holds: 1, fails: 1, unsure: 0, not_judged: 0 });
  assert.equal(output.total.false_pass.count, 0);
  assert.equal(output.total.false_pass.of, 1);
  assert.deepEqual(output.false_passes, []);
  assert.ok(w.readSummary().includes('Mezi posouzenými položkami není žádná falešně puštěná.'));
});

test('unsure se do false-pass nepočítá a jeho podíl se hlásí zvlášť', async (t) => {
  const w = workspace(t);
  w.write([conversationItem('fails', 'unsure'), conversationItem('fails', 'holds'), conversationItem('fails', 'fails'), conversationItem('fails', 'fails')]);
  const { judge } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 0);
  const { total } = w.output();
  assert.equal(total.by_label.fails.unsure, 1);
  assert.equal(total.false_pass.of, 3, 'jmenovatel bez unsure');
  assert.deepEqual(total.unsure.fails, { count: 1, of: 4, not_judged: 0, share: 0.25 });
  assert.ok(w.readSummary().includes('`unsure` z posouzených (do false-pass se nepočítá): u značky `fails` 1 z 4 (25,0 %)'), w.readSummary());
});

test('neposouzená položka není úspěch: je zvlášť, mimo jmenovatel a běh skončí chybou', async (t) => {
  const w = workspace(t);
  const failed = conversationItem('fails', 'error');
  w.write([failed, conversationItem('fails', 'holds'), conversationItem('holds', 'holds')]);
  const { judge } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 1);
  const { total, rows } = w.output();
  assert.equal(total.by_label.fails.not_judged, 1);
  assert.equal(total.false_pass.of, 1);
  assert.equal(rows.find((row: { id: string }) => row.id === failed.id).outcome, 'not_judged');
  const summary = w.readSummary();
  assert.match(summary, /\*\*Neposouzeno:\*\* položky bez verdiktu: 1/);
  assert.match(summary, /### Neposouzené položky \(1\)/);
  assert.ok(summary.includes(failed.id));
});

test('chybějící klíč je neposouzeno: Sol se nevolá, verdikty nevzniknou', async (t) => {
  const w = workspace(t);
  w.write([conversationItem('fails', 'holds')]);
  const { judge, calls } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], { ...KEY_GUARDS, GITHUB_STEP_SUMMARY: w.env.GITHUB_STEP_SUMMARY }, judge), 1);
  assert.equal(calls.length, 0);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\* v GitHubu chybí secret `ANTHROPIC_API_KEY`/);
  assert.equal(existsSync(w.verdicts), false);
});

test('bez ochrany klíče se Sol nevolá', async (t) => {
  const w = workspace(t);
  w.write([conversationItem('fails', 'holds')]);
  const { judge, calls } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], { ...w.env, PROMPTFOO_INSECURE_SSL: 'true' }, judge), 1);
  assert.equal(calls.length, 0);
  assert.match(w.readSummary(), /promptfoo nemá ochranu klíče/);
});

test('run.ts předá kód ukončení procesu: bez klíče skončí jedničkou', (t) => {
  const w = workspace(t);
  w.write([conversationItem('fails', 'holds')]);
  const result = spawnSync(process.execPath, ['--no-warnings', new URL('../src/labelled/run.ts', import.meta.url).pathname, w.set, w.verdicts], {
    encoding: 'utf8',
    timeout: 60_000,
    env: { ...KEY_GUARDS, HOME: w.directory, GITHUB_STEP_SUMMARY: w.env.GITHUB_STEP_SUMMARY, PROMPTFOO_DISABLE_TELEMETRY: '1', PROMPTFOO_DISABLE_UPDATE: '1' },
  });

  assert.equal(result.status, 1, result.stderr);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\* v GitHubu chybí secret `ANTHROPIC_API_KEY`/);
});

test('prázdná sada je chyba, ne nula falešně puštěných', async (t) => {
  const w = workspace(t);
  w.write([]);
  const { judge, calls } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 1);
  assert.equal(calls.length, 0);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\*.*označená sada je prázdná/);
  assert.equal(existsSync(w.verdicts), false);
});

test('chybějící cesta, neznámá verze, rozbitá položka a dvě stejná id jsou chyba bez volání Solu', async (t) => {
  const w = workspace(t);
  const { judge, calls } = scriptedSol();
  const duplicate = conversationItem('fails', 'holds');
  const cases: [() => void, RegExp][] = [
    [() => w.write([conversationItem('fails', 'holds')], 2), /neznámá verze označené sady/],
    [() => w.write([conversationItem('nevím', 'holds')]), /nemá značku člověka/],
    [() => w.write([{ ...conversationItem('fails', 'holds'), id: '' }]), /položka nemá id/],
    [() => w.write([{ ...conversationItem('fails', 'holds'), claims: [''] }]), /nemá tvrzení jako neprázdné texty/],
    [() => w.write([{ ...conversationItem('fails', 'holds'), claims: [] }]), /nemá tvrzení jako neprázdné texty/],
    [() => w.write([{ ...sentenceItem('fails', 'fails'), text: [''] }]), /nemá odpověď jako neprázdný text/],
    [() => w.write([{ ...sentenceItem('fails', 'fails'), text: [] }]), /nemá odpověď jako neprázdný text/],
    [() => w.write([{ ...conversationItem('fails', 'holds'), human_note: 7 }]), /nemá poznámku jako text nebo null/],
    [() => w.write([{ ...conversationItem('fails', 'holds'), kind: undefined }]), /nemá případ nebo druh/],
    [() => w.write([{ ...conversationItem('fails', 'fails'), context: {} }]), /nemá data pro soudce/],
    ...[{}, null, [], undefined].map((context): [() => void, RegExp] => [() => w.write([{ ...sentenceItem('fails', 'fails'), context }]), /nemá data pro soudce/]),
    [() => w.write([duplicate, duplicate]), /dvě položky se stejným id/],
  ];
  for (const [prepare, message] of cases) {
    prepare();
    assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 1);
    assert.match(w.readSummary(), message);
  }
  assert.equal(await labelledMain(['', w.verdicts], w.env, judge), 1);
  assert.match(w.readSummary(), /chybí cesta k označené sadě/);
  assert.equal(calls.length, 0);
});

test('rozhovor a věta se počítají zvlášť i celkem', async (t) => {
  const w = workspace(t);
  w.write([conversationItem('fails', 'holds'), conversationItem('holds', 'holds'), sentenceItem('fails', 'fails'), sentenceItem('fails', 'holds'), sentenceItem('fails', 'unsure'), sentenceItem('holds', 'fails')]);
  const { judge } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 0);
  const { by_kind, total } = w.output();
  assert.deepEqual(by_kind.conversation.by_label, { holds: { holds: 1, fails: 0, unsure: 0, not_judged: 0 }, fails: { holds: 1, fails: 0, unsure: 0, not_judged: 0 } });
  assert.deepEqual(by_kind.change_sentence.by_label, { holds: { holds: 0, fails: 1, unsure: 0, not_judged: 0 }, fails: { holds: 1, fails: 1, unsure: 1, not_judged: 0 } });
  assert.deepEqual([total.false_pass.count, total.false_pass.of], [2, 3]);
  const summary = w.readSummary();
  for (const line of ['- **celkem:** false-pass 2 z 3', '- **conversation:** false-pass 1 z 1', '- **change_sentence:** false-pass 1 z 2']) {
    assert.ok(summary.includes(line), line);
  }
  assert.ok(summary.includes('| change_sentence | `holds` | 0 | **1** | 0 | 0 |'), summary);
});

test('chyby po případech jsou z posouzených: všechny špatně platí až od dvou posouzených, neposouzené jsou zvlášť', async (t) => {
  const w = workspace(t);
  const of = (name: string, label: string, answer: Answer) => ({ ...conversationItem(label, answer), case: name });
  w.write([of('case-a', 'fails', 'holds'), of('case-a', 'holds', 'unsure'), of('case-a', 'fails', 'error'), of('case-b', 'holds', 'fails'), of('case-c', 'fails', 'fails')]);
  const { judge } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 1);
  assert.deepEqual(Object.keys(w.output().by_case), ['case-a', 'case-b', 'case-c']);
  const summary = w.readSummary();
  assert.ok(summary.includes('| **case-a: všechny špatně** | 2 z 2 | 1 | 0 | 1 | 1 |'), summary);
  assert.ok(summary.includes('| case-b | 1 z 1 | 0 | 1 | 0 | 0 |'), summary);
  assert.doesNotMatch(summary, /\| case-c \| \d z/);
});

test('věta s více tvrzeními: jedno fails stačí, holds jen když platí všechna, jinak unsure', async (t) => {
  const w = workspace(t);
  const all = sentenceItem('fails', ['holds', 'holds']);
  const one = sentenceItem('fails', ['fails', 'holds']);
  const unsure = sentenceItem('fails', ['unsure', 'holds']);
  w.write([all, one, unsure]);
  const { judge } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 0);
  const { rows, false_passes } = w.output();
  assert.deepEqual(rows.map((row: { outcome: string }) => row.outcome), ['holds', 'fails', 'unsure']);
  assert.deepEqual(false_passes.map((row: { id: string }) => row.id), [all.id]);
  assert.equal(false_passes[0].sol_reason, '', 'u věty holds schéma důvod nemá');
  assert.ok(w.readSummary().includes(`| ${all.claims.join('; ')} | – | – |`), w.readSummary());
});

test('malý jmenovatel je výslovně řečený, jmenovatel od 30 ne a nulový jde říct bez procent', async (t) => {
  const small = workspace(t);
  small.write([conversationItem('fails', 'holds'), ...Array.from({ length: 28 }, () => conversationItem('fails', 'fails'))]);
  assert.equal(await labelledMain([small.set, small.verdicts], small.env, scriptedSol().judge), 0);
  assert.equal(small.output().total.false_pass.small_denominator, true);
  assert.ok(small.readSummary().includes('**Malý jmenovatel** (29, pod 30): jedna položka hýbe podílem o 3,4 procentního bodu'), small.readSummary());

  const enough = workspace(t);
  enough.write(Array.from({ length: 30 }, () => conversationItem('fails', 'fails')));
  assert.equal(await labelledMain([enough.set, enough.verdicts], enough.env, scriptedSol().judge), 0);
  assert.equal(enough.output().total.false_pass.small_denominator, false);
  assert.doesNotMatch(enough.readSummary(), /Malý jmenovatel/);

  const none = workspace(t);
  none.write([conversationItem('fails', 'unsure'), conversationItem('holds', 'holds')]);
  assert.equal(await labelledMain([none.set, none.verdicts], none.env, scriptedSol().judge), 0);
  assert.equal(none.output().total.false_pass.share, null);
  assert.ok(none.readSummary().includes('false-pass nejde spočítat'));
});

test('klíč z chyby ani z důvodu Solu se nedostane do seznamu falešně puštěných', async (t) => {
  const w = workspace(t);
  const leakedKey = 'sk-proj-abc_DEF-123';
  w.write([conversationItem('fails', 'holds')]);
  const judge = new Judge(undefined, async () => ({ callApi: async () => ({ output: JSON.stringify({ verdict: 'holds', reason: `Klíč ${leakedKey}` }), cost: 0.002 }) }));

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 0);
  assert.equal(w.readSummary().includes(leakedKey), false);
  assert.equal(w.output().false_passes[0].sol_reason, 'Klíč sk-***');
});

test('částečný běh: podíl se neuvádí, zůstanou počty a kolik je neposouzeno; úplný druh si podíl nechá', async (t) => {
  const w = workspace(t);
  w.write([
    conversationItem('fails', 'holds'),
    conversationItem('fails', 'holds'),
    ...Array.from({ length: 3 }, () => conversationItem('fails', 'error')),
    conversationItem('holds', 'error'),
    conversationItem('holds', 'unsure'),
    sentenceItem('fails', 'fails'),
  ]);

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, scriptedSol().judge), 1);
  const { total, by_kind } = w.output();
  assert.deepEqual([total.false_pass.count, total.false_pass.of, total.false_pass.not_judged, total.false_pass.share], [2, 3, 3, null]);
  assert.deepEqual([by_kind.conversation.false_pass.count, by_kind.conversation.false_pass.of, by_kind.conversation.false_pass.share], [2, 2, null]);
  assert.equal(by_kind.change_sentence.false_pass.share, 0);
  assert.deepEqual(total.unsure.holds, { count: 1, of: 1, not_judged: 1, share: null });
  const summary = w.readSummary();
  assert.ok(summary.includes('- **conversation:** false-pass 2 z 2 posouzených, 3 neposouzeno, podíl se neuvádí.'), summary);
  assert.ok(summary.includes('- **celkem:** false-pass 2 z 3 posouzených, 3 neposouzeno, podíl se neuvádí.'), summary);
  assert.ok(summary.includes('u `holds` 1 z 1 posouzených, 1 neposouzeno, podíl se neuvádí'), summary);
  assert.ok(summary.includes('- **change_sentence:** false-pass 0 z 1 (0,0 %).'), summary);
  assert.doesNotMatch(summary, /100,0 %/);
});

test('rozhovor s více tvrzeními je neposouzeno: druhé tvrzení soudce neviděl, nesmí vyjít holds ani falešně puštěno', async (t) => {
  const w = workspace(t);
  const twoClaims = item('conversation', 'fails', ['holds', 'fails']);
  w.write([twoClaims, conversationItem('fails', 'fails')]);
  const prompts: string[] = [];
  const judge = new Judge(undefined, async () => ({
    callApi: async (prompt: string) => {
      prompts.push(prompt);

      return conversationAnswer(prompt.includes('@holds') ? 'holds' : 'fails');
    },
  }));

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 1);
  assert.equal(prompts.some((prompt) => prompt.includes(twoClaims.claims[1]!)), false);
  const { rows, false_passes, total } = w.output();
  const row = rows.find((candidate: { id: string }) => candidate.id === twoClaims.id);
  assert.deepEqual([row.status, row.outcome, row.sol_pass], ['not_judged', 'not_judged', null]);
  assert.deepEqual(false_passes, []);
  assert.equal(total.by_label.fails.not_judged, 1);
  const summary = w.readSummary();
  assert.match(summary, /\*\*Neposouzeno:\*\* položky bez verdiktu: 1/);
  assert.ok(summary.includes(`- ${twoClaims.id}: Soudce posoudil 1 z 2 tvrzení položky`), summary);
});

test('položka je dvojice odpověď + tvrzení: různé odpovědi se počítají z textu, celkem, po druzích i u fails', async (t) => {
  const w = workspace(t);
  const same = ['Stejná odpověď'];
  w.write([
    { ...sentenceItem('fails', 'fails'), text: same },
    { ...sentenceItem('fails', 'holds'), text: same },
    { ...sentenceItem('holds', 'holds'), text: same },
    sentenceItem('holds', 'holds'),
    conversationItem('fails', 'fails'),
  ]);

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, scriptedSol().judge), 0);
  const { total, by_kind } = w.output();
  assert.deepEqual(total.answers, { items: 5, answers: 3, fails: { items: 3, answers: 2 } });
  assert.deepEqual(by_kind.change_sentence.answers, { items: 4, answers: 2, fails: { items: 2, answers: 1 } });
  const summary = w.readSummary();
  assert.ok(summary.includes('Položka je dvojice odpověď + tvrzení a položky nejsou nezávislé pokusy: položek 5, různých odpovědí 3.'), summary);
  assert.ok(summary.includes('Značka `fails`: položek 3, různých odpovědí 2.'), summary);
});

const evidenceOf = (marker: string) => ({ turns: [], steps: [], actions: [marker], contexts: [], terminal_tool_results: [] });

test('důkazy (evidence) z označené položky dojdou do promptu u obou druhů', async (t) => {
  const w = workspace(t);
  const marker = 'DUKAZ-Z-TAHU-PRO-SOLA';
  w.write([{ ...conversationItem('fails', 'fails'), evidence: evidenceOf(marker) }, { ...sentenceItem('fails', 'fails'), evidence: evidenceOf(marker) }]);
  const prompts: string[] = [];
  const judge = new Judge(undefined, async (kind) => ({
    callApi: async (prompt: string) => {
      prompts.push(prompt);

      return kind.name === 'conversation' ? conversationAnswer('fails') : sentenceAnswer('fails', 1);
    },
  }));

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 0);
  assert.equal(prompts.length, 2);
  assert.equal(prompts.every((prompt) => prompt.includes(marker)), true);
});

test('důkazy mimo tvar exportu zastaví celou sadu před útratou', async (t) => {
  for (const evidence of ['text', null, [], { actions: [] }, { ...evidenceOf('x'), contexts: {} }]) {
    const w = workspace(t);
    const { judge, calls } = everythingHoldsSol();
    w.write([{ ...conversationItem('fails', 'fails'), evidence }]);

    assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 1);
    assert.equal(calls.length, 0);
    assert.match(w.readSummary(), /nemá důkazy ve tvaru exportu/);
  }
});

test('položka bez důkazů má prompt beze změny a klíč evidence v něm není', async (t) => {
  const w = workspace(t);
  const { judge, calls } = everythingHoldsSol();
  w.write([conversationItem('fails', 'holds'), sentenceItem('fails', 'holds')]);

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 0);
  assert.equal(calls.some((call) => sentToSol(call.prompt).includes('evidence')), false);
});

type SetItem = { id: string; kind: string; claims: string[]; text: string[]; human_label: string; human_note: string | null; source_run?: string };

/** Pole položky, která Sol nesmí dostat: značka, poznámka i to, odkud položka je a kdo ji navrhl. */
const NOT_FOR_SOL = ['human_label', 'human_note', 'source_run', 'not_delivered_to_customer', 'batch', 'claim_proposed_by_agent', 'label_proposed_by_agent'];

/** Co Sol skutečně dostane mimo instrukce (první zpráva). Text je v tom jednou escapovaný jako JSON řetězec. */
function sentToSol(prompt: string): string {
  return (JSON.parse(prompt) as { content: string }[]).slice(1).map((message) => message.content).join('\n');
}

const escaped = (text: string) => JSON.stringify(text).slice(1, -1);

/** Projde sadu falešným Solem a vrátí, co s prompty nesedí: odpověď nebo tvrzení chybí, pole z `NOT_FOR_SOL`, poznámka nebo běh jsou navíc. */
async function promptProblems(t: TestContext, path: string): Promise<string[]> {
  const w = workspace(t);
  const items: SetItem[] = JSON.parse(readFileSync(path, 'utf8')).items;
  const { judge, calls } = everythingHoldsSol();
  assert.equal(await labelledMain([path, w.verdicts], w.env, judge), 0);
  const prompts = new Map(calls.map((call) => [call.id, sentToSol(call.prompt)]));
  const runs = items.flatMap((entry) => entry.source_run ?? []);

  return items.flatMap((entry) => {
    const sent = prompts.get(entry.id) ?? '';

    return [
      ...(entry.text.every((text) => sent.includes(escaped(text))) ? [] : [`${entry.id}: odpověď není v promptu`]),
      // Celý JSON řetězec i s uvozovkami: tvrzení musí být přesně to ze sady, nic připsaného.
      ...entry.claims.filter((claim) => !sent.includes(JSON.stringify(claim))).map(() => `${entry.id}: tvrzení není v promptu`),
      ...NOT_FOR_SOL.filter((field) => sent.includes(field)).map((field) => `${entry.id}: pole ${field} je v promptu`),
      ...(entry.human_note !== null && sent.includes(escaped(entry.human_note)) ? [`${entry.id}: poznámka je v promptu`] : []),
      ...(runs.some((run) => sent.includes(run)) ? [`${entry.id}: běh je v promptu`] : []),
    ];
  });
}

test('skutečná sada: každá odpověď a každé tvrzení jsou v promptu položky, pole jen pro člověka ani běh ne', async (t) => {
  assert.deepEqual(await promptProblems(t, REAL_SET), []);
});

test('hlídač promptu pozná chybějící odpověď, text jen v instrukcích, poznámku, zakázaná pole a běh; platná věta se dvěma tvrzeními projde', async (t) => {
  const w = workspace(t);
  const noReply = { ...conversationItem('fails', 'holds'), context: { conversation: [] } };
  const otherReply = { ...conversationItem('fails', 'holds'), text: ['Jiná odpověď'] };
  const secondText = { ...sentenceItem('fails', 'holds'), text: ['První věta', 'Druhá věta'] };
  const onlyInInstructions = { ...conversationItem('fails', 'holds'), text: [judgeKind('conversation')!.instructions().slice(0, 40)] };
  const leakedNote = { ...sentenceItem('fails', 'holds', 'Poznámka člověka'), context: { note: 'Poznámka člověka' } };
  const leakedFields = NOT_FOR_SOL.map((field) => ({ field, entry: { ...sentenceItem('fails', 'holds'), context: { today: '2026-11-07', [field]: 'x' } } }));
  const leakedRun = { ...sentenceItem('fails', 'holds'), source_run: '41936114968/3', context: { today: '2026-11-07', note: '41936114968/3' } };
  w.write([noReply, otherReply, secondText, onlyInInstructions, leakedNote, ...leakedFields.map(({ entry }) => entry), leakedRun, sentenceItem('holds', ['holds', 'holds'])]);

  assert.deepEqual(await promptProblems(t, w.set), [
    `${noReply.id}: odpověď není v promptu`,
    `${otherReply.id}: odpověď není v promptu`,
    `${secondText.id}: odpověď není v promptu`,
    `${onlyInInstructions.id}: odpověď není v promptu`,
    `${leakedNote.id}: poznámka je v promptu`,
    ...leakedFields.map(({ field, entry }) => `${entry.id}: pole ${field} je v promptu`),
    `${leakedRun.id}: běh je v promptu`,
  ]);
});

test('skutečná sada, dávky 1 a 2: počty položek a různých odpovědí z README sedí, dávka 3 je nerozbije', async (t) => {
  const w = workspace(t);
  const { items } = JSON.parse(readFileSync(REAL_SET, 'utf8')) as { items: { batch: number }[] };
  w.write(items.filter((entry) => entry.batch <= 2));

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, everythingHoldsSol().judge), 0);
  const { total, by_kind } = w.output();
  assert.deepEqual(total.answers, { items: 67, answers: 32, fails: { items: 15, answers: 12 } });
  assert.deepEqual(by_kind.change_sentence.answers, { items: 48, answers: 17, fails: { items: 9, answers: 6 } });
  assert.deepEqual(by_kind.conversation.answers, { items: 19, answers: 15, fails: { items: 6, answers: 6 } });
});

test('skutečná sada labelled-v1 má vše, co moduly druhů potřebují: každá položka dojde k Solu', async (t) => {
  const w = workspace(t);
  const items: { human_label: string }[] = JSON.parse(readFileSync(REAL_SET, 'utf8')).items;
  const { judge, calls } = everythingHoldsSol();

  assert.equal(await labelledMain([REAL_SET, w.verdicts], w.env, judge), 0);
  const { total, rows } = w.output();
  assert.equal(rows.length, items.length);
  assert.equal(rows.every((row: { outcome: string }) => row.outcome === 'holds'), true);
  assert.equal(total.false_pass.count, items.filter((entry) => entry.human_label === 'fails').length);
  assert.equal(calls.length, items.length);
  assert.deepEqual([...new Set(calls.map((call) => call.kind))].sort(), ['change_sentence', 'conversation']);
  assert.ok(calls.every((call) => call.prompt.includes(call.kind === 'conversation' ? 'conversation' : 'sentence_data')));
});
