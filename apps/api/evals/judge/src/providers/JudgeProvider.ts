import type { JudgeKind } from '../kinds/JudgeKind.ts';

/**
 * Dodavatel soudce (ADR 0045, dodatek 15. 11. 2026). Každý je modul ve vlastní složce a řádek v `registry.ts`;
 * jádro soudce (`Judge`, `main`, `summary`) se podle dodavatele nevětví. Modul nic nenačítá z promptfoo,
 * aby šel použít i v kroku bez instalace (`keyCheck.ts`).
 */
export type JudgeProvider = {
  /** Jméno ve workflow a v `JUDGE_PROVIDER`. */
  readonly name: string;
  /** Jméno dodavatele do textů pro člověka. */
  readonly label: string;
  /** Proměnná prostředí s klíčem, kterou čte promptfoo. */
  readonly keyVariable: string;
  readonly defaultModel: string;
  readonly defaultEffort: string;
  /** Id poskytovatele pro `loadApiProvider`. */
  promptfooId(model: string): string;
  /** Úprava promptu (JSON zpráv z `rubricPrompt`) do tvaru, který poskytovatel promptfoo přečte celý. */
  prompt(raw: string): string;
  /** Volba poskytovatele promptfoo pro druh položky: úsilí, strop výstupu a striktní schéma verdiktu. */
  options(kind: JudgeKind, effort: string): { config: Record<string, unknown> };
};

/** Strop výstupu na jeden verdikt, včetně úvah. */
export const MAX_OUTPUT_TOKENS = 8192;
