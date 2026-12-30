/** Tvar exportu `*.judgments.json` (#565, `format_version` 1), jen pole, která soudce čte. */

export type ExportItem = {
  id: string;
  case: string;
  run: number;
  kind: string;
  variant: string | null;
  status: string;
  claims: string[];
  text: string[];
  context: unknown;
  /** Důkazy z tahu (#583); `null`, když je export nedokázal načíst. */
  evidence?: unknown;
  /** `false` = tvrzení důkazy nepotřebuje a soudce je nedostane (#137). Bez pole platí, že je dostane. */
  evidence_needed?: boolean;
};

/** `status`: `completed`, `incomplete`, `failed`, `budget_exhausted` nebo `not_started`. */
export type ExportRun = { case: string; run: number; status: string };

export type ExportDocument = { format_version: number; runs: ExportRun[]; items: ExportItem[] };
