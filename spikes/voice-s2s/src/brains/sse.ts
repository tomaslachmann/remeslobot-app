// Server-sent events z HTTP streamu (Anthropic Messages i OpenAI Responses): každý blok `data:` jako JSON.
export async function* sseEvents(body: ReadableStream<any>): AsyncGenerator<Record<string, any>> {
  let buffer = '';
  for await (const chunk of body.pipeThrough(new TextDecoderStream() as any) as unknown as AsyncIterable<string>) {
    buffer += chunk;
    let boundary = buffer.indexOf('\n\n');
    while (boundary !== -1) {
      const block = buffer.slice(0, boundary);
      buffer = buffer.slice(boundary + 2);
      boundary = buffer.indexOf('\n\n');
      const data = block.split('\n').find((line) => line.startsWith('data:'));
      if (data !== undefined && data.slice(5).trim() !== '[DONE]') yield JSON.parse(data.slice(5)) as Record<string, any>;
    }
  }
}
