// Generováno z OpenAPI. Neměnit ručně; spusť pnpm --filter @remeslobot/contracts generate:client.
import type { components } from './schema.ts';

export const unitCatalog = {
  "metre": {
    "label": "m"
  },
  "square_metre": {
    "label": "m²"
  },
  "cubic_metre": {
    "label": "m³"
  },
  "piece": {
    "label": "ks"
  },
  "package": {
    "label": "bal."
  },
  "hour": {
    "label": "h"
  },
  "day": {
    "label": "den"
  },
  "kilogram": {
    "label": "kg"
  },
  "tonne": {
    "label": "t"
  },
  "litre": {
    "label": "l"
  },
  "lump_sum": {
    "label": "paušál"
  },
  "kilometre": {
    "label": "km"
  },
  "set": {
    "label": "kpl"
  },
  "roll": {
    "label": "role"
  }
} as const satisfies Record<components['schemas']['Unit'], { label: string }>;
