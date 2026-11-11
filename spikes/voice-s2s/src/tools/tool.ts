// Mockovaný nástroj Báry ve spiku: popis pro model (JSON Schema) a obsluha na našem serveru.
// Tvar pro konkrétního providera dělají jen překladače (anthropic-format.ts, openai-format.ts).
export type ToolContext = {
  call: string;
  /** Ukončí hovor, až Bára domluví. */
  hangUp(reason: string): void;
};

export type ToolResult = Record<string, unknown>;

export type Tool = {
  readonly name: string;
  readonly description: string;
  readonly parameters: { type: 'object'; properties: Record<string, unknown>; required?: string[] };
  run(input: Record<string, unknown>, context: ToolContext): ToolResult;
};
