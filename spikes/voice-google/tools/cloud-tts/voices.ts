// Seznam hlasů Cloud TTS (`GET voices`, v1 a v1beta1) pro cs-CZ a bez filtru: typy, počty, jména, modelName.
// Použití: node tools/cloud-tts/voices.ts
import { accessToken, cloudProjectId } from '../../src/cloud-tts/auth.ts';

type Voice = { name: string; languageCodes: string[]; ssmlGender?: string; naturalSampleRateHertz?: number; [key: string]: unknown };
const headers = async () => ({ authorization: `Bearer ${await accessToken()}`, 'x-goog-user-project': cloudProjectId() });
const family = (name: string): string => name.split('-').slice(2).join('-').replace(/-[^-]+$/, '') || name;

for (const version of ['v1', 'v1beta1']) {
  for (const query of ['?languageCode=cs-CZ', '']) {
    const response = await fetch(`https://texttospeech.googleapis.com/${version}/voices${query}`, { headers: await headers() });
    if (!response.ok) {
      console.log(`${version}${query} HTTP ${response.status} ${(await response.text()).replace(/\s+/g, ' ').slice(0, 300)}`);
      continue;
    }
    const voices = ((await response.json()) as { voices?: Voice[] }).voices ?? [];
    const keys = [...new Set(voices.flatMap((voice) => Object.keys(voice)))];
    console.log(`\n${version}${query || ' (bez filtru)'}: ${voices.length} hlasů, pole ${keys.join(',')}`);
    if (query === '') {
      console.log(`  jazyků ${new Set(voices.flatMap((voice) => voice.languageCodes)).size}, rodiny: ${[...new Set(voices.map((voice) => family(voice.name)))].join(', ')}`);
      continue;
    }
    const groups = new Map<string, Voice[]>();
    for (const voice of voices) groups.set(family(voice.name), [...(groups.get(family(voice.name)) ?? []), voice]);
    for (const [group, list] of groups) console.log(`  ${group} (${list.length}): ${list.map((voice) => `${voice.name.split('-').pop()}${voice.ssmlGender === undefined ? '' : `/${voice.ssmlGender[0]}`}`).join(' ')}`);
  }
}
