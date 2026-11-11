// Režim model (přepínač): odpověď Báry od Claude Haiku 5.5 přes Anthropic API, věty jdou do syntézy průběžně.
import type { ReplyStrategy, ReplyUsage } from '../reply.ts';
import { streamMessage } from './anthropic-stream.ts';
import { systemPrompt } from './prompt.ts';
import { SentenceChunker } from './sentences.ts';

export const modelReply: ReplyStrategy = {
  name: 'model',
  async respond(history, sink) {
    const chunker = new SentenceChunker();
    let text = '';
    let usage: ReplyUsage | null = null;
    let started = false;
    for await (const event of streamMessage(systemPrompt, history)) {
      if (event.kind === 'usage') {
        usage = event.usage;
        continue;
      }
      if (!started) {
        started = true;
        sink.firstToken(Date.now());
      }
      text += event.text;
      for (const sentence of chunker.push(event.text)) sink.sentence(sentence, Date.now());
    }
    const rest = chunker.flush();
    if (rest !== null) sink.sentence(rest, Date.now());
    return { text: text.trim(), usage };
  },
};
