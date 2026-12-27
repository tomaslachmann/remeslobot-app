import { expect, it } from 'vitest';
import { callToolResponse, openCallResponse, PATTERNS, phoneError, recordedMessage } from './responses.ts';
import type { Shape } from './shape.ts';
import { definition, example } from './testing/contract.ts';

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
const tool = ['session', 'tools', 0];

it.each<[string, unknown, boolean]>([
  ['hovor se zápisem bez slibů', set(answered, ['variant'], 'record_only'), true],
  ['mozek bez relace', set(answered, ['session'], null), false],
  ['bez mozku, ale s relací', set(answered, ['variant'], 'no_brain'), false],
  ['argumenty nástroje nejsou objekt', set(answered, [...tool, 'parameters_schema', 'type'], 'array'), false],
  ['vlastnosti argumentů jako seznam z PHP', set(answered, [...tool, 'parameters_schema', 'properties'], []), false],
  ['argumenty bez vlastností', set(answered, [...tool, 'parameters_schema'], { type: 'object' }), true],
  ['nepřevzatý hovor s relací', set(answered, ['answer'], false), false],
])('odpověď na začátek hovoru: %s', (_name, value, valid) => {
  expect(openCallResponse(value)).toBe(valid);
});

it('ID zprávy musí být UUID', () => {
  expect(recordedMessage({ message_id: 'zpráva-1' })).toBe(false);
});

type Schema = {
  $ref?: string; type?: string; pattern?: string; minLength?: number; minItems?: number; minimum?: number; enum?: unknown[];
  properties?: Record<string, Schema>; items?: Schema; oneOf?: Schema[]; allOf?: Schema[]; else?: Schema;
};
/** Klíčová slova, která testy umějí; nové (třeba `maxLength`) musí spadnout, ne projít bez povšimnutí. */
const KEYWORDS = [
  '$ref', 'type', 'pattern', 'minLength', 'minItems', 'minimum', 'enum', 'const', 'format', 'properties', 'required',
  'additionalProperties', 'items', 'oneOf', 'allOf', 'if', 'then', 'else', 'description', 'examples',
];

/** Uzly schématu s cestou v příkladu. `then` (relace je `null`) hlídají případy výš. */
function nodes(file: string, schema: Schema, path: Path = []): [Path, Schema][] {
  expect(KEYWORDS).toEqual(expect.arrayContaining(Object.keys(schema)));
  const [, target = file, name] = /^(?:.*\/phone\/(.+)\.json)?#\/\$defs\/(.+)$/.exec(schema.$ref ?? '') ?? [];

  return [
    [path, schema],
    ...(name ? nodes(target, definition(target, name) as Schema, path) : []),
    ...Object.entries(schema.properties ?? {}).flatMap(([key, child]) => nodes(file, child, [...path, key])),
    ...(schema.items ? nodes(file, schema.items, [...path, 0]) : []),
    ...[...(schema.oneOf ?? []), ...(schema.allOf ?? []), ...(schema.else ? [schema.else] : [])].flatMap((child) => nodes(file, child, path)),
  ];
}

const PROBES = ['', 'a', 'Á b', '603123456', '+420603123456', '{sentence}', '{reason}', '{sentence} {reason}'];

it.each(shapes)('meze a výčty jsou ty ze schématu: %s %s', (file, name, shape) => {
  const value = example(file, name);
  const found = nodes(file, definition(file, name) as Schema);
  for (const [path, node] of found) {
    const at = path.join('.');
    const accepts = (next: unknown) => shape(set(value, path, next));
    if (node.type === 'array') expect([at, accepts([])]).toEqual([at, !node.minItems]);
    if (node.type === 'integer') {
      expect([at, accepts(node.minimum), accepts(node.minimum! - 1)]).toEqual([at, true, false]);
    }
    if (node.enum) {
      for (const allowed of node.enum) {
        // Bez mozku je relace `null`, jinak zůstává z příkladu.
        const base = allowed === 'no_brain' ? set(value, ['session'], null) : value;
        expect([at, allowed, shape(set(base, path, allowed))]).toEqual([at, allowed, true]);
      }
      expect([at, accepts('neznámé')]).toEqual([at, false]);
    }
    if (node.type === 'string' && !('format' in node)) {
      const limits = found.filter(([other]) => other.join('.') === at).map(([, limit]) => limit);
      for (const probe of PROBES) {
        const valid = limits.every(({ pattern = '', minLength = 0 }) => probe.length >= minLength && new RegExp(pattern, 'u').test(probe));
        expect([at, probe, accepts(probe)]).toEqual([at, probe, valid]);
      }
    }
  }
});

it('vzory jsou opsané ze schémat', () => {
  const pattern = (file: string, name: string) => (definition(file, name) as Schema).pattern;

  expect(PATTERNS.callId.source).toBe(pattern('common', 'call_id'));
  expect(PATTERNS.phone.source).toBe(pattern('common', 'phone'));
  expect(PATTERNS.toolName.source).toBe((definition('open-call', 'tool') as Schema).properties?.name?.pattern);
});
