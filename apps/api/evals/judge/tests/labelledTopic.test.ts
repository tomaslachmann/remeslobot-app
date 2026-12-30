import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { labelledMain } from '../src/labelled/main.ts';
import { jobPromptfoo } from './fixtures.ts';
import { conversationItem, everythingHoldsSol, scriptedSol, workspace } from './labelledFixtures.ts';

/* Sady experimentu „soudce jen z přepisu“ (#137) a přiznaný původ značek, které navrhl agent. */

jobPromptfoo();

type TopicItem = { id: string; text: string[]; claims: string[]; human_label: string; evidence?: unknown; label_proposed_by_agent?: true; context: { conversation: unknown[] } };

const setPath = (name: string) => new URL(`../labels/${name}.json`, import.meta.url).pathname;

const SETS = { 'labelled-topic-v1': { holds: 24, fails: 15 }, 'labelled-topic-needs-evidence-v1': { holds: 2, fails: 2 } };

for (const [name, expected] of Object.entries(SETS)) {
  test(`${name}: soudce dostane přesně tvrzení a rozhovor, žádné důkazy ani značku`, async (t) => {
    const w = workspace(t);
    const items = (JSON.parse(readFileSync(setPath(name), 'utf8')) as { items: TopicItem[] }).items;
    const { judge, calls } = everythingHoldsSol();

    assert.equal(await labelledMain([setPath(name), w.verdicts], w.env, judge), 0);
    const inputs = new Map(calls.map((call) => [call.id, JSON.parse((JSON.parse(call.prompt) as { content: string }[])[1]!.content)]));
    assert.equal(inputs.size, items.length);
    for (const entry of items) {
      assert.deepEqual(inputs.get(entry.id), { claim: entry.claims[0], conversation: entry.context.conversation }, entry.id);
      assert.equal(entry.evidence, undefined, entry.id);
      assert.equal(entry.label_proposed_by_agent, true, entry.id);
    }
    const { by_label, false_pass } = w.output().total;
    assert.deepEqual({ holds: by_label.holds.holds, fails: by_label.fails.holds }, expected);
    assert.equal(false_pass.count, expected.fails);
  });
}

test('shrnutí nevydává značky navržené agentem za slepé značky člověka', async (t) => {
  const w = workspace(t);
  w.write([{ ...conversationItem('fails', 'fails'), label_proposed_by_agent: true }, conversationItem('holds', 'holds')]);

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, scriptedSol().judge), 0);
  assert.match(w.readSummary(), /Položek 2, u 1 z nich značku navrhl agent/);
  assert.doesNotMatch(w.readSummary(), /Značky dal člověk slepě/);

  const human = workspace(t);
  human.write([conversationItem('holds', 'holds')]);
  assert.equal(await labelledMain([human.set, human.verdicts], human.env, scriptedSol().judge), 0);
  assert.match(human.readSummary(), /Značky dal člověk slepě, položek 1\./);
});

test('label_proposed_by_agent jinak než true zastaví sadu před voláním soudce', async (t) => {
  const w = workspace(t);
  const { judge, calls } = scriptedSol();
  w.write([{ ...conversationItem('fails', 'holds'), label_proposed_by_agent: false }]);

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 1);
  assert.equal(calls.length, 0);
  assert.match(w.readSummary(), /nemá label_proposed_by_agent jako true/);
});
