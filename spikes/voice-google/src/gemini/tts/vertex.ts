// Gemini TTS přes Agent Platform (Vertex AI): stejné streamGenerateContent jako Gemini API (generate.ts), liší se
// host (regionální `eu` pro data v EU, nebo `global`), Bearer token servisního účtu (cloud-tts/auth.ts) a tvar
// `voiceConfig` (`{ voice }` místo `prebuiltVoiceConfig`).
import { accessToken, cloudProjectId } from '../../cloud-tts/auth.ts';
import { streamGenerate } from './generate.ts';
import type { TtsStream } from './tts-api.ts';

const HOSTS: Record<string, string> = { eu: 'aiplatform.eu.rep.googleapis.com', global: 'aiplatform.googleapis.com' };
export const DEFAULT_REGION = 'eu';

const target = async (region: string, model: string) => {
  const host = HOSTS[region];
  if (host === undefined) throw new Error(`Neznámý region ${region} (${Object.keys(HOSTS).join(', ')})`);
  return {
    url: `https://${host}/v1/projects/${cloudProjectId()}/locations/${region}/publishers/google/models/${model}:streamGenerateContent?alt=sse`,
    headers: { authorization: `Bearer ${await accessToken()}` },
  };
};

export const vertexStream: TtsStream = async function* ({ model, voice, text, style, region }, signal) {
  const { url, headers } = await target(region ?? DEFAULT_REGION, model);
  return yield* streamGenerate({ url, headers, voiceConfig: { voice }, ...(style === null ? {} : { partExtras: { speechMetadata: { style } } }) }, text, signal);
};

/** Zahřátí spojení a tokenu mimo první větu: token + HEAD na host regionu. */
export async function vertexPrewarm(region: string = DEFAULT_REGION): Promise<void> {
  await accessToken();
  await fetch(`https://${HOSTS[region] ?? HOSTS[DEFAULT_REGION]}/`, { method: 'HEAD' }).then((response) => response.arrayBuffer());
}
