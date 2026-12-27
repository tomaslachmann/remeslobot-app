import type { callJournal } from '../calls/journal.ts';
import type { Brain, BrainHandlers, BrainSession } from './brain.ts';

/**
 * Relace mozku pro jádro hovoru, stejná nad každým poskytovatelem. Odpovědi drží podle id: zdvojený začátek
 * nebo konec, text po konci odpovědi ani opakované volání nástroje dál neprojdou (PoC `a37c696f`).
 * Po zavření nebo pádu relace mlčí. Konec každé odpovědi zapíše s útratou do deníku.
 */
export function openBrain(
  brain: Brain,
  config: Parameters<Brain>[0],
  journal: Pick<ReturnType<typeof callJournal>, 'brainResponse' | 'brainFailed'>,
  handlers: BrainHandlers,
): BrainSession {
  const started = new Set<string>();
  const running = new Set<string>();
  const called = new Set<string>();
  let ended = false;

  const whileOpen = <E>(handle: (event: E) => void) => (event: E) => { if (!ended) handle(event); };
  const whileRunning = <E extends { responseId: string }>(handle: (event: E) => void) =>
    whileOpen<E>((event) => { if (running.has(event.responseId)) handle(event); });

  const session = brain(config, {
    speechStarted: whileOpen((event) => handlers.speechStarted(event)),
    speechStopped: whileOpen((event) => handlers.speechStopped(event)),
    callerTranscribed: whileOpen((event) => handlers.callerTranscribed(event)),
    responseStarted: whileOpen((event) => {
      if (started.has(event.responseId)) return;
      started.add(event.responseId);
      running.add(event.responseId);
      handlers.responseStarted(event);
    }),
    textDelta: whileRunning((event) => handlers.textDelta(event)),
    textFinished: whileRunning((event) => handlers.textFinished(event)),
    responseFinished: whileRunning((event) => {
      running.delete(event.responseId);
      journal.brainResponse(event.status, event.spend);
      if (event.status !== 'completed') return handlers.responseFinished(event);
      const toolCalls = event.toolCalls.filter(({ toolCallId }) => !called.has(toolCallId) && called.add(toolCallId));
      handlers.responseFinished({ ...event, toolCalls });
    }),
    failed: () => {
      if (ended) return;
      ended = true;
      journal.brainFailed();
      handlers.failed();
    },
  });

  return {
    audio(pcm) { if (!ended) session.audio(pcm); },
    createResponse(instructions) { if (!ended) session.createResponse(instructions); },
    // Odpověď mohla mezitím doběhnout; poskytovatel by zrušení odmítl jako chybu.
    cancelResponse(responseId) { if (!ended && running.has(responseId)) session.cancelResponse(responseId); },
    returnToolResult(toolCallId, text) { if (!ended) session.returnToolResult(toolCallId, text); },
    deleteItem(itemId) { if (!ended) session.deleteItem(itemId); },
    truncateItem(itemId, text) { if (!ended) session.truncateItem(itemId, text); },
    close() {
      if (ended) return;
      ended = true;
      session.close();
    },
  };
}
