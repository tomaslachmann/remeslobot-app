// Syntéza pro variantu B: text → proud PCM L16 16 kHz mono, kousky posílá, jak přicházejí.
export type SynthesisOptions = { voice: string | null; signal: AbortSignal };

export type Synthesizer = {
  stream(text: string, options: SynthesisOptions): AsyncIterable<Buffer>;
  prewarm?(): Promise<void>;
};
