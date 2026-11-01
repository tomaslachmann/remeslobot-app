import { describe, expect, it } from 'vitest';
import { prazdnaSchemata } from './prazdna-schemata.ts';

const json = (schema: unknown) => ({ description: '', content: { 'application/json': { schema } } });

describe('prazdnaSchemata', () => {
  it('projde kontrakt bez prázdných schémat', () => {
    expect(
      prazdnaSchemata({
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
      prazdnaSchemata({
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
