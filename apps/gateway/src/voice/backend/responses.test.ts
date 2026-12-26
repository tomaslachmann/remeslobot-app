import { expect, it } from 'vitest';
import { callId, callToolResponse, openCallResponse, phoneError, recordedMessage, toolName } from './responses.ts';
import type { Shape } from './shape.ts';
import { definition, example, readContract } from './testing/contract.ts';

type Path = (string | number)[];
type Node = Record<string | number, unknown>;

const shapes: [file: string, name: string, shape: Shape<unknown>][] = [
  ['open-call', 'declined', openCallResponse],
  ['open-call', 'answered', openCallResponse],
  ['call-tool', 'response', callToolResponse],
  ['transcript', 'recorded', recordedMessage],
  ['error', 'unauthorized', phoneError],
  ['error', 'not_found', phoneError],
  ['error', 'unprocessable', phoneError],
];
const examples = shapes.flatMap(([file, name, shape]) =>
  definition(file, name).examples.map((value, index) => ({ at: `${file} ${name} ${index}`, value, shape })));

/** Kopie příkladu se změnou na dané cestě. */
function changed(value: unknown, path: Path, change: (parent: Node, key: string | number) => void): unknown {
  const copy = structuredClone(value) as Node;
  change(path.slice(0, -1).reduce<Node>((node, key) => node[key] as Node, copy), path.at(-1)!);

  return copy;
}
const set = (value: unknown, path: Path, next: unknown) => changed(value, path, (parent, key) => { parent[key] = next; });

/** Cesty všech hodnot příkladu; obsah JSON Schema nástroje kontrakt nechává volný. */
function paths(value: unknown, path: Path = []): Path[] {
  if (typeof value !== 'object' || value === null || path.at(-1) === 'parameters_schema') return [path];

  return [path, ...Object.entries(value).flatMap(([key, child]) => paths(child, [...path, Array.isArray(value) ? Number(key) : key]))];
}

it.each(examples)('příklad ze schématu projde: $at', ({ value, shape }) => {
  expect(shape(value)).toBe(true);
});

it.each(examples)('chybějící, cizí ani jinak typované pole neprojde: $at', ({ value, shape }) => {
  for (const path of paths(value).slice(1)) {
    const at = path.join('.');
    expect([at, 'typ', shape(set(value, path, [42.5]))]).toEqual([at, 'typ', false]);
    if (typeof path.at(-1) === 'number') continue;
    const missing = changed(value, path, (parent, key) => { delete parent[key]; });
    expect([at, 'chybí', shape(missing)]).toEqual([at, 'chybí', at === 'backend_ms']);
    expect([at, 'navíc', shape(set(value, [...path.slice(0, -1), 'extra'], 1))]).toEqual([at, 'navíc', false]);
  }
});

const answered = example('open-call', 'answered');
const withoutBrain = example('open-call', 'answered', 1);
const tool = ['session', 'tools', 0];

it.each<[string, unknown, boolean]>([
  ['hovor se zápisem bez slibů', set(answered, ['variant'], 'record_only'), true],
  ['neznámá varianta', set(answered, ['variant'], 'silent'), false],
  ['mozek bez relace', set(answered, ['session'], null), false],
  ['bez mozku, ale s relací', set(answered, ['variant'], 'no_brain'), false],
  ['relace bez nástrojů', set(answered, ['session', 'tools'], []), true],
  ['žádná přemosťovací fráze', set(answered, ['phrases', 'bridging'], []), false],
  ['prázdná úvodní věta', set(withoutBrain, ['phrases', 'opening'], ''), false],
  ['prázdný výsledek selhaného nástroje', set(answered, ['session', 'tool_failure'], ''), false],
  ['číslo řemeslníka není E.164', set(answered, ['tradesman_phone'], '603123456'), false],
  ['instrukce opravy bez důvodu', set(answered, ['session', 'repair', 'heard'], 'Oprav {sentence}.'), false],
  ['instrukce opravy bez věty', set(answered, ['session', 'repair', 'unheard'], 'Protože {reason}.'), false],
  ['nástroj řízení hovoru', set(answered, [...tool, 'executed_by'], 'voice'), true],
  ['nástroj neznámého vykonavatele', set(answered, [...tool, 'executed_by'], 'model'), false],
  ['název nástroje s lomítkem', set(answered, [...tool, 'name'], 'a/b'), false],
  ['argumenty nástroje nejsou objekt', set(answered, [...tool, 'parameters_schema', 'type'], 'array'), false],
  ['vlastnosti argumentů jako seznam z PHP', set(answered, [...tool, 'parameters_schema', 'properties'], []), false],
  ['argumenty bez vlastností', set(answered, [...tool, 'parameters_schema'], { type: 'object' }), true],
  ['záporná doba zpracování', { answer: false, backend_ms: -1 }, false],
  ['nepřevzatý hovor s relací', set(answered, ['answer'], false), false],
])('odpověď na začátek hovoru: %s', (_name, value, valid) => {
  expect(openCallResponse(value)).toBe(valid);
});

it('rozhodnutí brány a kódy chyb jsou právě ty ze schémat', () => {
  for (const decision of definition('call-tool', 'response').properties.decision!.enum) {
    expect(callToolResponse({ text: '', is_error: false, decision })).toBe(true);
  }
  expect(callToolResponse({ text: '', is_error: false, decision: 'execute' })).toBe(false);
  for (const code of definition('error', 'unprocessable').properties.code!.enum) {
    expect(phoneError({ code, message: '' })).toBe(true);
  }
  expect(phoneError({ code: 'server_error', message: '' })).toBe(false);
  expect(recordedMessage({ message_id: 'zpráva-1' })).toBe(false);
});

it('vzory jsou opsané ze schémat', () => {
  type Patterns = { $defs: { call_id: { pattern: string }; tool: { properties: { name: { pattern: string } } } } };
  const names = ['a', 'A', '1', '_', 'a-b', 'a_1', '..', 'a/b', 'a?b', 'á', '', 'a\n', 'a'.repeat(64), 'a'.repeat(65), 'a'.repeat(255), 'a'.repeat(256)];
  const id = new RegExp((readContract('phone/common.json') as Patterns).$defs.call_id.pattern);
  const name = new RegExp((readContract('phone/open-call.json') as Patterns).$defs.tool.properties.name.pattern);

  expect(names.filter(callId)).toEqual(names.filter((value) => id.test(value)));
  expect(names.filter(toolName)).toEqual(names.filter((value) => name.test(value)));
});
