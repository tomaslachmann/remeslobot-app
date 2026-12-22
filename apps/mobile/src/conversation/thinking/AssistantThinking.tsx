import { conversationTexts } from '@/conversation/conversationTexts';
import { ThinkingStage } from '@/ui/conversation/thinking/ThinkingStage';
import { ThinkingTrace } from '@/ui/conversation/thinking/ThinkingTrace';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import type { ThinkingStageRow, ThinkingTraceRow } from './placeThinking';

const { thinking: texts } = conversationTexts;

/** Parťák právě přemýšlí: popisek s jeho jménem (#457). */
export function ThinkingNow({ thought, words }: Pick<ThinkingStageRow, 'thought' | 'words'>) {
  return <ThinkingStage label={texts.now(useAssistant())} thought={thought} words={words} />;
}

/** Sbalené přemýšlení nad odpovědí: sloveso v rodě parťáka („Přemýšlela 6 s“, „Přemýšlel 6 s“, #457). */
export function ThinkingTook({ thought, arriving }: Pick<ThinkingTraceRow, 'thought'> & { readonly arriving: boolean }) {
  const assistant = useAssistant();

  return <ThinkingTrace label={texts.took(thought.durationMs, assistant)} showHint={texts.showHint(assistant)} thought={thought.text} arriving={arriving} />;
}
