export type Playback = 'loading' | 'playing' | 'failed' | 'idle';
export type AudioSource = { uri: string; headers: { Authorization: string } };
/** Začne přehrávat a vrátí, čím se přehrávání zastaví a uvolní. */
export type StartAudio = (source: AudioSource, status: (state: Playback) => void) => () => void;
/** Odkud aplikace bere řeč; `url: null` znamená, že službu hlasu nemá a tlačítko neukáže. */
export type SpeechSource = { readonly url: string | null; readonly prepare: () => Promise<StartAudio> };

/** Vlastník jednoho přehrání. Zastavení platí i během čekání na nativní zvukový režim. */
export function speechPlayer(
  prepare: SpeechSource['prepare'],
  show: (state: Playback) => void,
) {
  let generation = 0;
  let release: (() => void) | undefined;
  let timer: ReturnType<typeof setTimeout> | undefined;
  function end(state: Playback) {
    generation++;
    clearTimeout(timer);
    release?.();
    release = undefined;
    show(state);
  }
  return {
    stop: () => end('idle'),
    async play(source: AudioSource) {
      end('loading');
      const current = generation;
      const status = (state: Playback) => {
        if (generation !== current) return;
        if (state === 'failed' || state === 'idle') end(state);
        else show(state);
      };
      timer = setTimeout(() => status('failed'), 140_000);
      try {
        const start = await prepare();
        if (current !== generation) return;
        const stop = start(source, status);
        if (current === generation) release = stop;
        else stop();
      } catch {
        status('failed');
      }
    },
  };
}

const voiceUrl = process.env.EXPO_PUBLIC_VOICE_URL?.replace(/\/$/, '');
// Token aplikace smí po HTTP jen na vývojový počítač v simulátoru.
const allowed = !!voiceUrl && (voiceUrl.startsWith('https://') || (__DEV__ && /^http:\/\/(localhost|127\.0\.0\.1|10\.0\.2\.2)(:\d+)?$/.test(voiceUrl)));

/** Modul zvuku se načte až při prvním čtení: starší sestavení bez něj nespadne, jen čtení selže. */
async function prepareNative(): Promise<StartAudio> {
  const { createAudioPlayer, setAudioModeAsync } = await import('expo-audio');
  await setAudioModeAsync({ playsInSilentMode: true, allowsRecording: false, shouldPlayInBackground: false, interruptionMode: 'doNotMix' });
  return (source, status) => {
    const player = createAudioPlayer(source);
    const subscription = player.addListener('playbackStatusUpdate', (event) => {
      if (event.error) status('failed');
      else if (event.didJustFinish) status('idle');
      else if (event.playing) status('playing');
    });
    const dispose = () => {
      subscription.remove();
      player.remove();
    };
    try {
      player.play();
      return dispose;
    } catch (error) {
      dispose();
      throw error;
    }
  };
}

export const nativeSpeech: SpeechSource = { url: allowed ? voiceUrl : null, prepare: prepareNative };
