// Base64 zvuk v událostech OpenAI (`input_audio_buffer.append`, `session.input_audio.append`,
// `*.output_audio.delta`…) nahradí `{ audio_bytes: N }`, ať log nebobtná. Pozná ho podle typu
// události se slovem `audio` a textového pole `audio` nebo `delta`; přepisy (`*_transcript.delta`) nechá.
const AUDIO_FIELDS = ['audio', 'delta'] as const;

const bytesOf = (base64: string) => Math.floor((base64.length * 3) / 4) - (base64.endsWith('==') ? 2 : base64.endsWith('=') ? 1 : 0);

export function withoutAudio(body: Record<string, unknown>): Record<string, unknown> {
  const type = String(body.type ?? '');
  if (!type.includes('audio') || type.includes('transcript')) return body;
  const copy = { ...body };
  for (const field of AUDIO_FIELDS) {
    const value = copy[field];
    if (typeof value === 'string') copy[field] = { audio_bytes: bytesOf(value) };
  }
  return copy;
}
