// Generováno z OpenAPI. Neměnit ručně; spusť pnpm --filter @remeslobot/contracts generate:client.
import type { components } from './schema.ts';

export const unitCatalog = {
  "metre": {
    "label": "m",
    "documentCode": "MTR"
  },
  "square_metre": {
    "label": "m²",
    "documentCode": "MTK"
  },
  "cubic_metre": {
    "label": "m³",
    "documentCode": "MTQ"
  },
  "piece": {
    "label": "ks",
    "documentCode": "H87"
  },
  "package": {
    "label": "bal.",
    "documentCode": "XPK"
  },
  "hour": {
    "label": "h",
    "documentCode": "HUR"
  },
  "day": {
    "label": "den",
    "documentCode": "DAY"
  },
  "kilogram": {
    "label": "kg",
    "documentCode": "KGM"
  },
  "tonne": {
    "label": "t",
    "documentCode": "TNE"
  },
  "litre": {
    "label": "l",
    "documentCode": "LTR"
  },
  "lump_sum": {
    "label": "paušál",
    "documentCode": "LS"
  },
  "kilometre": {
    "label": "km",
    "documentCode": "KMT"
  },
  "set": {
    "label": "kpl",
    "documentCode": "SET"
  },
  "roll": {
    "label": "role",
    "documentCode": "XRO"
  }
} as const satisfies Record<components['schemas']['Unit'], { label: string; documentCode: string }>;
