import assert from 'node:assert/strict';
import { rmSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { comparisonMain } from '../../src/comparison/main.ts';
import { conversationCall, conversationItem, labelled, SOL_MODEL, sentenceCall, sentenceItem, solRow, workspace } from './fixtures.ts';

/* Srovnání nad exportem přes `comparisonMain`: soubory běhu, bez klíče a bez volání modelu. */

test('starý soudce se hlásí zvlášť za JudgeCheck a SentenceJudge, s důvody obou a skutečnou útratou', (t) => {
  const w = workspace(t);
  const talk = conversationItem();
  const sentence = sentenceItem({ current_verdict: { claims: [{ claim: 'Věta nezdraví.', verdict: 'holds', reason: '' }, { claim: 'Věta jmenuje Smith.', verdict: 'fails', reason: 'Důvod starého.' }], naturalness: 4 } });
  const calls = [conversationCall('x', [], { verdict: 'holds', reason: '' }), sentenceCall(['x'], 'y', {}, { holds: [0], others: [], naturalness: 3 })];
  const run = w.writeRun('42', [talk, sentence], [solRow(talk, ['holds']), solRow(sentence, ['holds', 'holds'])], calls);
  w.writeSet([labelled(conversationItem({ text: ['Jiná odpověď.'], context: { conversation: [{ from: 'assistant', body: 'Jiná odpověď.' }] } }), 'holds')]);

  assert.equal(comparisonMain([run, w.set], w.summary), 0);
  const text = w.summaryText();
  assert.ok(text.includes('běh 42'), text);
  assert.ok(text.includes('| JudgeCheck | claude-haiku-5-5 | 1 | 1 | **0** | 0 | 1 / 0 | 0.000200 USD, volání 1 |'), text);
  assert.ok(text.includes('| SentenceJudge | claude-opus-5-5 | 2 | 1 | **1** | 0 | 1 / 1 | 0.011000 USD, volání 1 |'), text);
  assert.ok(text.includes(`Sol: \`${SOL_MODEL}\``), 'model se bere z výstupu Solu');
  assert.ok(text.includes('OpenAI 0.009000 USD'), text);
  assert.ok(text.includes('Anthropic celý běh včetně Báry 0.050000 USD'), text);
  assert.ok(text.includes('`fails`: Důvod starého.'), text);
  assert.ok(text.includes('starý `fails`, Sol `holds`: 1'), text);
  assert.ok(text.includes('| veta | Věta jmenuje Smith. | Zítra máš u Smith pokládku. |'), text);
  assert.ok(text.includes('všechno je neurčeno'), 'značka je u jiné odpovědi');
  assert.doesNotMatch(text, /není úplné/);
});

test('Sol bez verdiktu a položka bez verdiktu starého nejsou shoda a běh skončí kódem 1', (t) => {
  const w = workspace(t);
  const talk = conversationItem();
  const noOld = conversationItem({ id: 'zitra:1:conversation::2', current_verdict: null });
  const noRow = sentenceItem();
  const run = w.writeRun('42', [talk, noOld, noRow], [solRow(talk, [], { status: 'not_judged', sol_pass: null, sol_reason: 'project_spend_limit_exceeded' }), solRow(noOld, ['holds'])]);
  w.writeSet([labelled(talk, 'holds')]);

  assert.equal(comparisonMain([run, w.set], w.summary), 1);
  const text = w.summaryText();
  assert.ok(text.includes('**Srovnání není úplné:**'), text);
  assert.ok(text.includes('| JudgeCheck | – | 0 | 0 | **0** | 2 | 0 / 0 | bez volání |'), text);
  assert.ok(text.includes('Sol neposoudil: project_spend_limit_exceeded (1)'), text);
  assert.ok(text.includes('JudgeCheck nemá verdikt (1)'), text);
  assert.ok(text.includes('Sol položku vůbec nemá (2)'), text);
});

for (const [name, status] of [['zastavený rozpočtem', 'budget_exhausted'], ['nedokončený', 'not_started'], ['spadlý', 'failed'], ['s větou, která nevznikla', 'incomplete']] as const) {
  test(`běh ${name} nikdy nevypadá jako celý, i když se všechno posouzené shoduje`, (t) => {
    const w = workspace(t);
    const talk = conversationItem();
    const run = w.writeRun('42', [talk], [solRow(talk, ['holds'])], [], {}, [{ case: 'zitra', run: 1, status: 'completed' }, { case: 'zitra', run: 2, status }]);
    w.writeSet([labelled(talk, 'holds')]);

    assert.equal(comparisonMain([run, w.set], w.summary), 1);
    assert.ok(w.summaryText().includes(`**Srovnání není úplné:** neúplné běhy evalu: ${status} 1`), w.summaryText());
  });
}

test('sada zastavená rozpočtem v reportu je neúplná', (t) => {
  const w = workspace(t);
  const talk = conversationItem();
  const run = w.writeRun('42', [talk], [solRow(talk, ['holds'])], [], { stopped: 'rozpočet' });
  w.writeSet([labelled(talk, 'holds')]);

  assert.equal(comparisonMain([run, w.set], w.summary), 1);
  assert.ok(w.summaryText().includes('sada se zastavila: rozpočet'), w.summaryText());
});

test('položka bez tvrzení ze srovnání nezmizí a verdikt nepokrývající tvrzení není shoda', (t) => {
  const w = workspace(t);
  const empty = conversationItem({ id: 'prazdna', claims: [], current_verdict: null });
  const partial = sentenceItem();
  const run = w.writeRun('42', [empty, partial], [solRow(partial, ['holds'], { sol_verdicts: [{ claim: 'Věta nezdraví.', verdict: 'holds', reason: '' }] })]);
  w.writeSet([labelled(partial, 'holds')]);

  assert.equal(comparisonMain([run, w.set], w.summary), 1);
  const text = w.summaryText();
  assert.ok(text.includes('| JudgeCheck | – | 0 | 0 | **0** | 1 |'), text);
  assert.ok(text.includes('verdikt Solu nepokrývá tvrzení (1)'), text);
});

test('verdikty z jiného běhu odmítne: cizí položka i jiný dnešní verdikt téhož id', (t) => {
  const w = workspace(t);
  const talk = conversationItem();
  w.writeSet([labelled(talk, 'holds')]);
  const foreign = w.writeRun('cizi', [talk], [solRow(talk, ['holds']), solRow(sentenceItem(), ['holds', 'holds'])]);
  assert.equal(comparisonMain([foreign, w.set], w.summary), 1);
  assert.ok(w.summaryText().includes('nejsou z tohoto exportu'), w.summaryText());

  const other = w.writeRun('jiny', [talk], [solRow(talk, ['holds'], { current_pass: false })]);
  const before = w.summaryText().length;
  assert.equal(comparisonMain([other, w.set], w.summary), 1);
  assert.ok(w.summaryText().slice(before).includes('má jiný dnešní verdikt'), w.summaryText());
});

test('chybějící verdikty Solu ani export nejsou prázdný výsledek', (t) => {
  const w = workspace(t);
  const talk = conversationItem();
  w.writeSet([labelled(talk, 'holds')]);
  const noSol = w.writeRun('bez-solu', [talk], []);
  rmSync(join(noSol, 'sol-verdicts'), { recursive: true });
  assert.equal(comparisonMain([noSol, w.set], w.summary), 1);
  assert.ok(w.summaryText().includes('chybí verdikty Solu'), w.summaryText());

  const noExport = w.writeRun('bez-exportu', [talk], []);
  rmSync(join(noExport, 'eval-report', 'r.judgments.json'));
  assert.equal(comparisonMain([noExport, w.set], w.summary), 1);
  assert.ok(w.summaryText().includes('právě jeden export'), w.summaryText());
  assert.equal(comparisonMain([], w.summary), 1);
});

test('kdo měl pravdu určí značka u stejného textu a tvrzení, jinak neurčeno; počítají se i různé odpovědi', (t) => {
  const w = workspace(t);
  const claim = 'Asistent řekl termín.';
  // Dvě položky téže odpovědi: jedna odpověď, dvě opakování.
  const first = conversationItem();
  const second = conversationItem({ id: 'zitra:2:conversation::1', run: 2 });
  const unknown = conversationItem({ id: 'jina', text: ['Nevím.'], context: { conversation: [{ from: 'assistant', body: 'Nevím.' }] }, current_verdict: { verdict: 'fails', reason: 'Neřekl.' } });
  const run = w.writeRun('42', [first, second, unknown], [solRow(first, ['fails']), solRow(second, ['holds']), solRow(unknown, ['holds'])]);
  // Položka sady má v `text` jen poslední odpověď, soudce čte celý rozhovor.
  w.writeSet([{ ...labelled(first, 'holds', claim), text: ['Část odpovědi.'] }]);

  assert.equal(comparisonMain([run, w.set], w.summary), 0);
  const text = w.summaryText();
  assert.ok(text.includes('Značka člověka: 2 tvrzení z 3 (různých odpovědí 1), zbytek je neurčeno.'), text);
  assert.ok(text.includes('Značka `holds` (2, odpovědí 1): starý odmítl 0, Sol odmítl 1.'), text);
  assert.ok(text.includes('Různé verdikty u téže dvojice text + tvrzení v tomto srovnání: starý 0, Sol 1.'), text);
  assert.match(text, /\| zitra \| Asistent řekl termín\. \| Nevím\. .*\| neurčeno \|/);
  assert.ok(text.includes('| `holds` |'), text);
  assert.doesNotMatch(text, /doporuč/i);
});

test('značka nad jinými daty pro soudce se ukáže a do kdo měl pravdu se nepočítá, u věty i u rozhovoru', (t) => {
  const w = workspace(t);
  const sentence = sentenceItem();
  const talk = conversationItem();
  const run = w.writeRun('42', [sentence, talk], [solRow(sentence, ['fails', 'holds']), solRow(talk, ['fails'])]);
  // Věta z jiného dne a rozhovor se stejnou odpovědí na jinou zprávu řemeslníka.
  const otherTalk = { conversation: [{ from: 'tradesman', channel: 'app', body: 'Co mám v pondělí?' }, { from: 'assistant', channel: 'app', body: 'Zítra v 9:00 obhlídka.' }] };
  w.writeSet([labelled({ ...sentence, context: { today: '2026-11-01' } }, 'fails'), labelled({ ...talk, context: otherTalk }, 'holds')]);

  assert.equal(comparisonMain([run, w.set], w.summary), 0);
  const text = w.summaryText();
  assert.ok(text.includes('`fails` (jiná data pro soudce)'), text);
  assert.ok(text.includes('`holds` (jiná data pro soudce)'), text);
  assert.equal(text.split('Značka nad jinými daty pro soudce: 1, nepočítá se.').length - 1, 2, text);
  assert.equal(text.split('u žádného z').length - 1, 2, 'žádná značka nad stejnými daty');
  assert.doesNotMatch(text, /Značka `fails` \(1/);
});

test('naturalness se hlásí zvlášť a jen u soudce, který ji dává: kolik stejně, o 1, o víc a průměry', (t) => {
  const w = workspace(t);
  const scored = (id: string, old: number) => sentenceItem({ id, text: [id], current_verdict: { claims: [{ claim: 'Věta nezdraví.', verdict: 'holds', reason: '' }, { claim: 'Věta jmenuje Smith.', verdict: 'holds', reason: '' }], naturalness: old } });
  const items = [scored('a', 4), scored('b', 4), scored('c', 1), scored('d', 3)];
  const rows = [solRow(items[0]!, ['holds', 'holds'], { naturalness: 4 }), solRow(items[1]!, ['holds', 'holds'], { naturalness: 3 }), solRow(items[2]!, ['holds', 'holds'], { naturalness: 5 }), solRow(items[3]!, ['holds', 'holds'])];
  const talk = conversationItem();
  const run = w.writeRun('42', [...items, talk], [...rows, solRow(talk, ['holds'])]);
  w.writeSet([labelled(talk, 'holds')]);

  assert.equal(comparisonMain([run, w.set], w.summary), 0);
  const text = w.summaryText();
  assert.ok(text.includes('`naturalness` (SentenceJudge, 1 až 5, není to verdikt): položek 3 (různých odpovědí 3), bez jedné ze známek 1. Stejně 1, o 1 1, o víc 1. Průměr starý 3,00, Sol 4,00, průměrný rozdíl 1,67.'), text);
  assert.doesNotMatch(text, /`naturalness` \(JudgeCheck/);
});

test('volání bez ceny udělá z útraty soudce „neznámá“, simulovaný zákazník se do ní nepočítá', (t) => {
  const w = workspace(t);
  const talk = conversationItem();
  const calls = [conversationCall('x', [], {}), conversationCall('y', [], {}, { cost_microusd: null, model: 'claude-sonnet-5-5' })];
  const run = w.writeRun('42', [talk], [solRow(talk, ['holds'])], calls);
  w.writeSet([labelled(talk, 'holds')]);

  assert.equal(comparisonMain([run, w.set], w.summary), 0);
  assert.ok(w.summaryText().includes('| JudgeCheck | claude-haiku-5-5, claude-sonnet-5-5 | 1 | 1 | **0** | 0 | 1 / 0 | neznámá, volání 2 |'), w.summaryText());
});
