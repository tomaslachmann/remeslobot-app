import type { CallerProfile } from '../../../callers/profiles.ts';

export type ResponsePhase = 'greeting' | 'conversation' | 'repair';

export type ToolEvidence = {
  callId: string;
  name: string;
  arguments: Record<string, unknown>;
  result: unknown;
  recordedAt: number;
};

/** Evidence is captured at the boundary of each sentence, never after awaiting the judge. */
export type JudgeContext = {
  responseId: string;
  phase: ResponsePhase;
  instructions: string;
  profile: CallerProfile | null;
  callerTurns: string[];
  /** Generated text is NOT proof that audio was actually heard. */
  generatedAssistantTurns: string[];
  toolResults: ToolEvidence[];
};
