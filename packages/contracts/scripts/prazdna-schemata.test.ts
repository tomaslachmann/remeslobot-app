import { describe, expect, it } from 'vitest';
import { findUnspecifiedSchemas } from './prazdna-schemata.ts';

const json = (schema: unknown) => ({ description: '', content: { 'application/json': { schema } } });

describe('findUnspecifiedSchemas', () => {
  it('projde kontrakt bez prázdných schémat', () => {
    expect(
      findUnspecifiedSchemas({
        paths: {
          '/health': {
            get: { responses: { '200': json({ type: 'object', properties: { status: { type: 'string' } } }) } },
          },
          '/jobs/{job}': { delete: { responses: { '204': { description: 'Smazáno' } } } },
        },
      }),
    ).toEqual([]);
  });

  it('ukáže přesné místo prázdné vlastnosti, prvku pole i odpovědi', () => {
    expect(
      findUnspecifiedSchemas({
        paths: {
          '/jobs/{job}': {
            get: {
              responses: {
                '200': json({
                  type: 'object',
                  properties: {
                    data: {},
                    stitky: { type: 'array', items: {} },
                    adresa: { allOf: [{ type: 'object', properties: { mesto: {} } }] },
                  },
                }),
                '500': json({}),
              },
            },
          },
        },
        components: {
          schemas: { Zakazka: { type: 'object', properties: { meta: {} } } },
          responses: { Chyba: json({}) },
        },
      }),
    ).toEqual([
      '#/components/schemas/Zakazka/properties/meta',
      '#/components/responses/Chyba/content/application~1json/schema',
      '#/paths/~1jobs~1{job}/get/responses/200/content/application~1json/schema/properties/data',
      '#/paths/~1jobs~1{job}/get/responses/200/content/application~1json/schema/properties/stitky/items',
      '#/paths/~1jobs~1{job}/get/responses/200/content/application~1json/schema/properties/adresa/allOf/0/properties/mesto',
      '#/paths/~1jobs~1{job}/get/responses/500/content/application~1json/schema',
    ]);
  });
});

describe('neomezená schémata', () => {
  const annotation = { description: 'Text', title: 'Název', default: 1, example: 1, examples: [1], deprecated: true, readOnly: true, writeOnly: true, 'x-note': 'bez omezení' };
  it.each([
    ['properties', { type: 'object', properties: { value: annotation } }, '/properties/value'],
    ['items', { type: 'array', items: annotation }, '/items'],
    ['additionalProperties', { type: 'object', additionalProperties: annotation }, '/additionalProperties'],
    ['allOf', { allOf: [annotation] }, '/allOf/0'],
    ['anyOf', { anyOf: [annotation] }, '/anyOf/0'],
    ['oneOf', { oneOf: [annotation] }, '/oneOf/0'],
    ['prefixItems', { type: 'array', prefixItems: [annotation] }, '/prefixItems/0'],
  ])('najde %s', (_name, schema, suffix) => {
    const contract = { components: { schemas: { Test: schema } } };
    expect(findUnspecifiedSchemas(contract)).toContain('#/components/schemas/Test' + suffix);
  });

  it('najde kořen, request body a parametry operace, cesty i komponent', () => {
    const contract = {
      components: {
        schemas: { Empty: annotation, Open: { type: 'object', description: 'mapa' } },
        requestBodies: { Input: json(annotation) },
        parameters: { Filter: { schema: annotation } },
      },
      paths: { '/test': {
        parameters: [{ name: 'common', in: 'query', schema: annotation }],
        post: { parameters: [{ name: 'filter', in: 'query', schema: annotation }], requestBody: json(annotation) },
      } },
    };
    expect(findUnspecifiedSchemas(contract)).toEqual([
      '#/components/schemas/Empty', '#/components/schemas/Open',
      '#/components/requestBodies/Input/content/application~1json/schema', '#/components/parameters/Filter/schema',
      '#/paths/~1test/parameters/0/schema', '#/paths/~1test/post/parameters/0/schema',
      '#/paths/~1test/post/requestBody/content/application~1json/schema',
    ]);
  });

  it('zachytí i neomezená boolean schémata a objekt v typu unie', () => {
    expect(findUnspecifiedSchemas({ components: { schemas: { Any: true, Union: { type: ['object', 'null'] }, Never: false } } })).toEqual([
      '#/components/schemas/Any', '#/components/schemas/Union',
    ]);
  });

  it('nezamění definovaný typ nebo mapu za neomezené schéma', () => {
    const schemas = {
      String: { type: 'string', description: 'text' },
      Ref: { $ref: '#/components/schemas/String' },
      Enum: { enum: ['a', 'b'] },
      Map: { type: 'object', additionalProperties: { type: 'integer' } },
      Record: { type: 'object', properties: { title: { type: 'string' } } },
    };
    expect(findUnspecifiedSchemas({ components: { schemas } })).toEqual([]);
  });
});

describe('omezení bez výsledného typu', () => {
  it.each([
    { format: 'date-time' },
    { required: ['a'] },
    { minLength: 1 },
    { minimum: 0 },
    { type: 'object', anyOf: [{ required: ['a'] }] },
  ])('zachytí schéma, které samo neurčuje typ', (schema) => {
    expect(findUnspecifiedSchemas({ components: { schemas: { Test: schema } } }).length).toBeGreaterThan(0);
  });

  it('nehlásí prázdná schémata v pozicích bez vlivu na výsledný typ', () => {
    const schemas = {
      String: { type: 'string', not: {}, if: {}, then: {}, else: {} },
      Array: { type: 'array', items: { type: 'string' }, contains: {} },
      Map: { type: 'object', additionalProperties: { type: 'string' }, propertyNames: {} },
    };
    expect(findUnspecifiedSchemas({ components: { schemas } })).toEqual([]);
  });

  it('projde vnořené vlastnosti i v pozicích, které samy typ neurčují', () => {
    const schemas = { String: { type: 'string', not: { properties: { a: {} } } } };
    expect(findUnspecifiedSchemas({ components: { schemas } })).toEqual([
      '#/components/schemas/String/not/properties/a',
    ]);
  });
});

it('nahlásí neomezené schéma v $defs, na které míří $ref', () => {
  const contract = {
    components: {
      schemas: {
        Test: { $defs: { Loose: {} }, $ref: '#/components/schemas/Test/$defs/Loose' },
      },
    },
  };

  expect(findUnspecifiedSchemas(contract)).toEqual(['#/components/schemas/Test/$defs/Loose']);
});
