import assert from 'node:assert/strict';
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { readLabelledSet } from '../../src/labelled/labelledSet.ts';
import { setMain } from '../../src/comparison/set/main.ts';
import { freezeMain, instructionsSha, type StoredFile, type StoredVerdict } from '../../src/comparison/set/storedVerdicts.ts';
import { judgeKind } from '../../src/kinds/registry.ts';
import { conversationCall, conversationItem, labelled, sentenceCall, sentenceItem, solRow, workspace } from './fixtures.ts';

/* Uložené verdikty přes `freezeMain` a srovnání nad sadou přes `setMain`, bez klíče a bez modelu. */

const CLAIM = 'Věta jmenuje Smith.';

const stored = (verdict: string, run = '100', extra: Partial<StoredVerdict> = {}): StoredVerdict => ({ run, model: 'claude-opus-5-5', instructions_sha: 'abc', verdict: verdict as 'holds', reason: `Starý: ${verdict}.`, naturalness: null, cost_microusd: 1, ...extra });

const storedFile = (items: Record<string, StoredVerdict[]>) => ({ format_version: 1, description: '', frozen_at: '2026-11-07T00:00:00Z', scanned_runs: ['100'], items });

const sentenceSha = () => instructionsSha(judgeKind('change_sentence')!.instructions());

test('freeze páruje jen přesnou shodu tvrzení, textu a dat pro soudce a pamatuje model, otisk instrukcí a prohledané běhy', (t) => {
  const w = workspace(t);
  const sentence = sentenceItem({ claims: [CLAIM] });
  const talk = conversationItem();
  const never = conversationItem({ id: 'nikdy', claims: ['Tvrzení, které starý soudce neposuzoval.'] });
  const item = labelled(sentence, 'fails');
  const talkItem = labelled(talk, 'holds');
  const neverItem = labelled(never, 'fails');
  w.writeSet([item, talkItem, neverItem]);
  const writeCalls = (run: string, calls: unknown[]) => w.write(join(w.root, 'artifacts', run, 'eval-report', 'r.model-calls.json'), { runs: [{ case: 'c', run: 1, model_calls: calls }] });
  // Běh 99 je starší než 100: řazení podle čísla, ne podle textu.
  writeCalls('100', [
    sentenceCall(['Věta nezdraví.', CLAIM], sentence.text[0]!, sentence.context, { holds: [0], others: [{ claim: 1, verdict: 'fails', reason: 'Nejmenuje.' }], naturalness: 2 }),
    // Jiná věta, jiná data a jiné tvrzení se nepárují.
    sentenceCall([CLAIM], 'Jiná věta.', sentence.context, { holds: [0], others: [], naturalness: 5 }),
    sentenceCall([CLAIM], sentence.text[0]!, { today: '2026-11-01' }, { holds: [0], others: [], naturalness: 5 }),
    sentenceCall(['Jiné tvrzení.'], sentence.text[0]!, sentence.context, { holds: [0], others: [], naturalness: 5 }),
    conversationCall(talk.claims[0]!, (talk.context as { conversation: unknown }).conversation, { verdict: 'holds', reason: 'Řekl.' }, { request: { ...conversationCall('', [], {}).request, system: 'Starší instrukce.', messages: conversationCall(talk.claims[0]!, (talk.context as { conversation: unknown }).conversation, {}).request.messages } }),
  ]);
  writeCalls('99', [sentenceCall([CLAIM], sentence.text[0]!, sentence.context, { holds: [0], others: [], naturalness: 4 })]);
  const output = join(w.root, 'stored.json');

  assert.equal(freezeMain([join(w.root, 'artifacts'), w.set, output]), 0);
  const file = JSON.parse(readFileSync(output, 'utf8')) as StoredFile;
  assert.deepEqual(file.items[item.id]!.map(({ run, verdict, naturalness, instructions_sha, model, claims_in_call }) => ({ run, verdict, naturalness, instructions_sha, model, claims_in_call })), [
    { run: '99', verdict: 'holds', naturalness: 4, instructions_sha: sentenceSha(), model: 'claude-opus-5-5', claims_in_call: 1 },
    { run: '100', verdict: 'fails', naturalness: 2, instructions_sha: sentenceSha(), model: 'claude-opus-5-5', claims_in_call: 2 },
  ]);
  assert.equal(file.items[talkItem.id]![0]!.instructions_sha, instructionsSha('Starší instrukce.'));
  assert.equal(file.items[neverItem.id], undefined);
  assert.deepEqual(file.scanned_runs, ['99', '100']);
  assert.ok(!Number.isNaN(Date.parse(file.frozen_at)), file.frozen_at);
  assert.equal(freezeMain([]), 1);
});

test('freeze nechá verdikty jednoho běhu v pořadí volání, i když je běh mezi dvěma jinými', (t) => {
  const w = workspace(t);
  const sentence = sentenceItem({ claims: [CLAIM] });
  const item = labelled(sentence, 'holds');
  w.writeSet([item]);
  const call = (verdict: 'holds' | 'unsure') => sentenceCall([CLAIM], sentence.text[0]!, sentence.context, verdict === 'holds' ? { holds: [0], others: [], naturalness: 4 } : { holds: [], others: [{ claim: 0, verdict, reason: 'Nevím.' }], naturalness: 4 });
  const writeRun = (run: string, rounds: ('holds' | 'unsure')[]) =>
    w.write(join(w.root, 'artifacts', run, 'eval-report', 'r.model-calls.json'), { runs: rounds.map((verdict, index) => ({ case: 'c', run: index + 1, model_calls: [call(verdict)] })) });
  writeRun('100', ['unsure']);
  writeRun('7', ['holds', 'holds', 'unsure']);
  const output = join(w.root, 'stored.json');

  assert.equal(freezeMain([join(w.root, 'artifacts'), w.set, output]), 0);
  const file = JSON.parse(readFileSync(output, 'utf8')) as StoredFile;
  assert.deepEqual(file.items[item.id]!.map(({ run, verdict }) => `${run}:${verdict}`), ['7:holds', '7:holds', '7:unsure', '100:unsure']);
});

test('freeze nad nulou běhů skončí chybou a výřez nepřepíše', (t) => {
  const w = workspace(t);
  w.writeSet([labelled(sentenceItem({ claims: [CLAIM] }), 'holds')]);
  const output = join(w.root, 'stored.json');
  writeFileSync(output, 'původní výřez');
  w.write(join(w.root, 'empty', 'nic', 'x.json'), {});

  assert.equal(freezeMain([join(w.root, 'empty'), w.set, output]), 1);
  assert.equal(readFileSync(output, 'utf8'), 'původní výřez');
});

test('starší volání soudce nad větou s `change_sentence` se s rozhovorem nepáruje', (t) => {
  const w = workspace(t);
  const talk = conversationItem();
  const item = labelled(talk, 'holds');
  w.writeSet([item]);
  const old = conversationCall('', [], {});
  old.request.messages = [{ role: 'user', content: [{ kind: 'text', text: JSON.stringify({ claim: talk.claims[0], conversation: (talk.context as { conversation: unknown }).conversation, change_sentence: 'x' }) }] }];
  w.write(join(w.root, 'artifacts', '1', 'eval-report', 'r.model-calls.json'), { runs: [{ model_calls: [old] }] });
  const output = join(w.root, 'stored.json');

  assert.equal(freezeMain([join(w.root, 'artifacts'), w.set, output]), 0);
  assert.deepEqual((JSON.parse(readFileSync(output, 'utf8')) as StoredFile).items, {});
});

test('false-pass obou soudců jen nad posouzenými položkami; bez fails to výstup řekne a nic nedopočítá', (t) => {
  const w = workspace(t);
  const sentence = (id: string) => sentenceItem({ id, claims: [CLAIM], text: [id], current_verdict: null });
  const pass = labelled(sentence('falesne-pustena'), 'fails');
  const caught = labelled(sentence('chycena'), 'fails');
  const good = labelled(sentence('dobra'), 'holds');
  const talkFails = labelled(conversationItem({ id: 'rozhovor-spatny', claims: ['Bez verdiktu starého.'], current_verdict: null }), 'fails');
  const talkGood = labelled(conversationItem({ id: 'rozhovor-dobry', current_verdict: null }), 'holds');
  const items = [pass, caught, good, talkFails, talkGood];
  w.writeSet(items);
  const storedPath = join(w.root, 'stored.json');
  w.write(storedPath, storedFile({ [pass.id]: [stored('holds')], [caught.id]: [stored('fails')], [good.id]: [stored('fails')], [talkGood.id]: [stored('holds')] }));
  const row = (item: typeof pass, verdict: string) => solRow({ ...conversationItem(), id: item.id, case: item.case, kind: item.kind, claims: item.claims, current_verdict: null }, [verdict]);
  const solPath = join(w.root, '555', 'sol-verdicts', 'sol-verdicts.json');
  w.write(solPath, { judge: 'gpt-6-sol', openai_cost_usd: 0.3, rows: [row(pass, 'fails'), row(caught, 'holds'), row(good, 'holds'), row(talkFails, 'fails'), row(talkGood, 'holds')] });

  assert.equal(setMain([w.set, storedPath, solPath], w.summary), 0);
  const text = w.summaryText();
  assert.ok(text.includes('Starý soudce má uložený verdikt u 3 z 3 položek: značka `fails` 2 z 2, `holds` 1 z 1.'), text);
  assert.ok(text.includes('| SentenceJudge (stored.json) | 1 z 2 | 1 z 1 | 0 |'), text);
  assert.ok(text.includes('| Sol `gpt-6-sol`, běh 555 | 1 z 2 | 0 z 1 | 0 |'), text);
  assert.ok(text.includes('**False-pass soudce JudgeCheck se z uložených verdiktů spočítat nedá:**'), text);
  assert.ok(text.includes('| JudgeCheck (stored.json) | nejde spočítat, jmenovatel 0 | 0 z 1 | 0 |'), text);
  assert.ok(text.includes('JudgeCheck nemá verdikt (1)'), text);
  assert.ok(text.includes('vybíraly i podle verdiktů starého soudce'), 'výběr položek se musí říct');
  // Výřez bez `claims_in_call` je ze starých artefaktů: věta o celé větě zůstává.
  assert.ok(text.includes('- `SentenceJudge` posuzoval celou větu se všemi tvrzeními jedním voláním'), text);
  assert.ok(text.includes('Sol `gpt-6-sol`: jeden běh, stabilita se nedá říct.'), text);
});

test('zdroj s jedním tvrzením na volání (běh B): výstup to řekne z dat a o celé větě nemluví', (t) => {
  const w = workspace(t);
  const sentence = sentenceItem({ claims: [CLAIM] });
  const talk = conversationItem();
  const items = [labelled(sentence, 'fails'), labelled(talk, 'holds')];
  w.writeSet(items);
  w.write(join(w.root, 'artifacts', '42999', 'eval-report', 'r.model-calls.json'), {
    runs: [
      { case: items[0]!.id, run: 1, model_calls: [sentenceCall([CLAIM], sentence.text[0]!, sentence.context, { holds: [0], others: [], naturalness: 4 })] },
      { case: items[1]!.id, run: 1, model_calls: [conversationCall(talk.claims[0]!, (talk.context as { conversation: unknown }).conversation, { verdict: 'holds', reason: 'Řekl.' })] },
    ],
  });
  const storedPath = join(w.root, 'old-judge-run-b.json');
  assert.equal(freezeMain([join(w.root, 'artifacts'), w.set, storedPath]), 0);
  const solPath = join(w.root, '3', 'sol-verdicts', 'sol-verdicts.json');
  w.write(solPath, { judge: 'gpt-6.1-sol', openai_cost_usd: 0.1, rows: items.map((item) => solRow({ ...(item.kind === 'conversation' ? talk : sentence), id: item.id, claims: item.claims, current_verdict: null }, ['fails'])) });

  assert.equal(setMain([w.set, storedPath, solPath], w.summary), 0);
  const text = w.summaryText();
  assert.ok(text.includes('- Víc tvrzení jedním voláním dostal `JudgeCheck` u 0 z 1 verdiktů, `SentenceJudge` u 0 z 1 verdiktů; Sol u položky sady vždy jen jedno.'), text);
  assert.ok(!text.includes('posuzoval celou větu'), text);
  assert.ok(text.includes('Dnešní instrukce má 1 z 1 verdiktů.'), text);
  assert.ok(text.includes('| SentenceJudge (old-judge-run-b.json) | 1 z 1 |'), text);
  assert.ok(!text.includes('(uložené)'), text);
  assert.ok(!(JSON.parse(readFileSync(storedPath, 'utf8')) as StoredFile).description.includes('celou větu'));
});

test('smíšený zdroj: věta o počtu tvrzení ve volání počítá jen rozhodující verdikty, jako tabulka', (t) => {
  const w = workspace(t);
  const sentence = (id: string) => sentenceItem({ id, claims: [CLAIM], text: [id], current_verdict: null });
  const items = [labelled(sentence('novy'), 'holds'), labelled(sentence('stary'), 'holds'), labelled(sentence('neznamy'), 'holds'), labelled(sentence('bez-verdiktu'), 'holds')];
  w.writeSet(items);
  const storedPath = join(w.root, 'stored.json');
  w.write(storedPath, storedFile({
    // Starý verdikt s víc tvrzeními, rozhoduje novější s jedním: do počtu nepatří.
    [items[0]!.id]: [stored('holds', '1', { claims_in_call: 3 }), stored('holds', '2', { claims_in_call: 1 })],
    [items[1]!.id]: [stored('holds', '1', { claims_in_call: 1 }), stored('holds', '2', { claims_in_call: 2 })],
    [items[2]!.id]: [stored('holds', '1')],
  }));
  const solPath = join(w.root, '3', 'sol-verdicts', 'sol-verdicts.json');
  w.write(solPath, { judge: 'gpt-6.1-sol', openai_cost_usd: 0.1, rows: items.map((item) => solRow({ ...sentenceItem(), id: item.id, claims: item.claims, current_verdict: null }, ['holds'])) });

  assert.equal(setMain([w.set, storedPath, solPath], w.summary), 0);
  const text = w.summaryText();
  assert.ok(text.includes('`SentenceJudge` u 1 z 3 verdiktů (u 1 výřez počet neříká); Sol u položky sady vždy jen jedno.'), text);
  assert.ok(!text.includes('posuzoval celou větu'), text);
});

test('stabilita: změna verdiktu mezi běhy téhož modelu se ukáže, jiný model se s ním nesrovnává', (t) => {
  const w = workspace(t);
  const first = labelled(sentenceItem({ id: 'a', claims: [CLAIM], text: ['a'], current_verdict: null }), 'holds');
  const second = labelled(sentenceItem({ id: 'b', claims: [CLAIM], text: ['b'], current_verdict: null }), 'fails');
  w.writeSet([first, second]);
  const storedPath = join(w.root, 'stored.json');
  w.write(storedPath, storedFile({ [first.id]: [stored('fails', '1'), stored('holds', '2')] }));
  const row = (item: typeof first, verdict: string) => solRow({ ...sentenceItem(), id: item.id, claims: item.claims, current_verdict: null }, [verdict]);
  const sol = (run: string, judge: string, verdicts: [string, string]) => {
    const path = join(w.root, run, 'sol-verdicts', 'sol-verdicts.json');
    w.write(path, { judge, openai_cost_usd: 0.1, rows: [row(first, verdicts[0]), row(second, verdicts[1])] });

    return path;
  };

  assert.equal(setMain([w.set, storedPath, sol('1', 'gpt-6-sol', ['holds', 'fails']), sol('2', 'gpt-6-sol', ['fails', 'fails']), sol('3', 'gpt-6.1-sol', ['holds', 'holds'])], w.summary), 0);
  const text = w.summaryText();
  assert.ok(text.includes(`Sol \`gpt-6-sol\` v 2 bězích: verdikt se změnil u 1 z 2 položek (${first.id}).`), text);
  assert.ok(text.includes('Sol `gpt-6.1-sol`: jeden běh, stabilita se nedá říct.'), text);
  assert.ok(text.includes('Víc uložených verdiktů má 1 položek, bere se poslední uložený (podle čísla běhu, v rámci běhu podle pořadí volání); různé uložené verdikty u téže položky: 1.'), text);
  assert.ok(text.includes('běh 3'), text);
});

test('neposouzená položka Solu není v tabulce schovaná, běh skončí kódem 1 a chybějící položky se taky řeknou', (t) => {
  const w = workspace(t);
  const sentence = (id: string) => sentenceItem({ id, claims: [CLAIM], text: [id], current_verdict: null });
  const bad = labelled(sentence('spatna'), 'fails');
  const skipped = labelled(sentence('bez-solu'), 'fails');
  const absent = labelled(sentence('v-behu-neni'), 'holds');
  w.writeSet([bad, skipped, absent]);
  const storedPath = join(w.root, 'stored.json');
  w.write(storedPath, storedFile({ [bad.id]: [stored('fails')], [skipped.id]: [stored('holds')], [absent.id]: [stored('holds')] }));
  const row = (item: typeof bad, verdict: string[], extra = {}) => solRow({ ...sentenceItem(), id: item.id, claims: item.claims, current_verdict: null }, verdict, extra);
  const solPath = join(w.root, '7', 'sol-verdicts', 'sol-verdicts.json');
  w.write(solPath, { judge: 'gpt-6-sol', openai_cost_usd: null, rows: [row(bad, ['fails']), row(skipped, [], { status: 'not_judged', sol_pass: null, sol_reason: 'limit' })] });

  assert.equal(setMain([w.set, storedPath, solPath], w.summary), 1);
  const text = w.summaryText();
  assert.ok(text.includes('**Srovnání není úplné:** neposouzené položky Solu: 1; běh 7 nemá 1 položek sady.'), text);
  assert.ok(text.includes('| Sol `gpt-6-sol`, běh 7 | 0 z 1, **neposouzeno 1** | nejde spočítat, jmenovatel 0, **chybí 1** |'), text);
});

test('neúplný starší běh Solu se nezúží tiše na podmnožinu: chybějící položky jsou v buňce i v důvodu a kód je 1', (t) => {
  const w = workspace(t);
  const sentence = (id: string) => sentenceItem({ id, claims: [CLAIM], text: [id], current_verdict: null });
  const items = [labelled(sentence('a'), 'fails'), labelled(sentence('b'), 'fails'), labelled(sentence('c'), 'holds')];
  w.writeSet(items);
  const storedPath = join(w.root, 'stored.json');
  w.write(storedPath, storedFile(Object.fromEntries(items.map((item) => [item.id, [stored('fails')]]))));
  const row = (item: (typeof items)[number], verdict: string) => solRow({ ...sentenceItem(), id: item.id, claims: item.claims, current_verdict: null }, [verdict]);
  const sol = (run: string, list: typeof items) => {
    const path = join(w.root, run, 'sol-verdicts', 'sol-verdicts.json');
    w.write(path, { judge: 'gpt-6.1-sol', openai_cost_usd: 0.1, rows: list.map((item) => row(item, 'holds')) });

    return path;
  };

  assert.equal(setMain([w.set, storedPath, sol('1', [items[0]!]), sol('2', items)], w.summary), 1);
  const text = w.summaryText();
  assert.ok(text.includes('**Srovnání není úplné:** běh 1 nemá 2 položek sady.'), text);
  assert.ok(text.includes('| Sol `gpt-6.1-sol`, běh 1 | 1 z 1, **chybí 1** | nejde spočítat, jmenovatel 0, **chybí 1** |'), text);
  assert.ok(text.includes('| Sol `gpt-6.1-sol`, běh 2 | 2 z 2 | 0 z 1 |'), text);
});

test('poslední uložený verdikt rozhoduje, falešně odmítnuto má jmenovatel holds + fails a dnešní instrukce se poznají podle otisku', (t) => {
  const w = workspace(t);
  const sentence = (id: string) => sentenceItem({ id, claims: [CLAIM], text: [id], current_verdict: null });
  const leaked = labelled(sentence('pustena'), 'fails');
  const goods = ['d1', 'd2', 'd3'].map((id) => labelled(sentence(id), 'holds'));
  w.writeSet([leaked, ...goods]);
  const storedPath = join(w.root, 'stored.json');
  // První uložený verdikt `fails`, poslední `holds`: záměna za první by položku chytila.
  w.write(storedPath, storedFile({ [leaked.id]: [stored('fails', '1'), stored('holds', '2', { instructions_sha: sentenceSha() })], [goods[0]!.id]: [stored('fails')], [goods[1]!.id]: [stored('holds')], [goods[2]!.id]: [stored('unsure')] }));
  const solPath = join(w.root, '3', 'sol-verdicts', 'sol-verdicts.json');
  w.write(solPath, { judge: 'gpt-6.1-sol', openai_cost_usd: 0.1, rows: [leaked, ...goods].map((item) => solRow({ ...sentenceItem(), id: item.id, claims: item.claims, current_verdict: null }, ['holds'])) });

  assert.equal(setMain([w.set, storedPath, solPath], w.summary), 0);
  const text = w.summaryText();
  assert.ok(text.includes('| SentenceJudge (stored.json) | 1 z 1 | 1 z 2 | 1 |'), text);
  assert.ok(text.includes('Dnešní instrukce má 1 z 5 verdiktů.'), text);
});

test('naturalness nad sadou: poslední uložená známka starého proti známce Solu', (t) => {
  const w = workspace(t);
  const sentence = (id: string) => sentenceItem({ id, claims: [CLAIM], text: [id], current_verdict: null });
  const items = [labelled(sentence('n1'), 'holds'), labelled(sentence('n2'), 'holds')];
  w.writeSet(items);
  const storedPath = join(w.root, 'stored.json');
  w.write(storedPath, storedFile({ [items[0]!.id]: [stored('holds', '1', { naturalness: 1 }), stored('holds', '2', { naturalness: 2 })], [items[1]!.id]: [stored('holds', '1', { naturalness: 5 })] }));
  const solPath = join(w.root, '3', 'sol-verdicts', 'sol-verdicts.json');
  w.write(solPath, { judge: 'gpt-6.1-sol', openai_cost_usd: 0.1, rows: items.map((item, index) => solRow({ ...sentenceItem(), id: item.id, claims: item.claims, current_verdict: null }, ['holds'], { naturalness: [4, 5][index]! })) });

  assert.equal(setMain([w.set, storedPath, solPath], w.summary), 0);
  assert.ok(w.summaryText().includes('položek 2 (různých odpovědí 2), bez jedné ze známek 0. Stejně 1, o 1 0, o víc 1. Průměr starý 3,50, Sol 4,50, průměrný rozdíl 1,00.'), w.summaryText());
});

test('verdikty Solu z jiné sady odmítne a bez nich srovnání není', (t) => {
  const w = workspace(t);
  const item = labelled(sentenceItem({ claims: [CLAIM] }), 'holds');
  w.writeSet([item]);
  const storedPath = join(w.root, 'stored.json');
  w.write(storedPath, storedFile({}));
  const solPath = join(w.root, '1', 'sol-verdicts', 'sol-verdicts.json');
  w.write(solPath, { judge: 'gpt-6-sol', openai_cost_usd: 0, rows: [solRow(conversationItem({ id: 'cizi', current_verdict: null }), ['holds'])] });

  assert.equal(setMain([w.set, storedPath, solPath], w.summary), 1);
  assert.ok(w.summaryText().includes('nejsou z tohoto exportu'), w.summaryText());
  assert.equal(setMain([w.set, storedPath], w.summary), 1);
  assert.ok(w.summaryText().includes('chybí verdikty Solu'), w.summaryText());
});

test('uložené verdikty v repu patří k položkám sady a mají čitelný verdikt', () => {
  const judge = new URL('../../', import.meta.url);
  const items = readLabelledSet(new URL('labels/labelled-v1.json', judge).pathname);
  const file = JSON.parse(readFileSync(new URL('labels/old-judge-stored-v1.json', judge), 'utf8')) as StoredFile;
  const ids = new Set(items.map((item) => item.id));

  assert.ok(Object.keys(file.items).length > 0);
  for (const [id, verdicts] of Object.entries(file.items)) {
    assert.ok(ids.has(id), id);
    for (const { verdict, model } of verdicts) {
      assert.ok(['holds', 'fails', 'unsure'].includes(verdict), id);
      assert.ok(model.length > 0, id);
    }
  }
});
