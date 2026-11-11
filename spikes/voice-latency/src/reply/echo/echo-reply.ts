// Režim echo (výchozí): Bára zopakuje, co slyšela. Měří Deepgram a syntézu bez modelu
// a zakladatel hned v hovoru slyší kvalitu přepisu.
import type { ReplyStrategy } from '../reply.ts';

export const echoReply: ReplyStrategy = {
  name: 'echo',
  async respond(history, sink) {
    const heard = history.at(-1)?.content ?? '';
    const text = `Slyšela jsem: ${heard}`;
    const at = Date.now();
    sink.firstToken(at);
    sink.sentence(text, at);
    return { text, usage: null };
  },
};
