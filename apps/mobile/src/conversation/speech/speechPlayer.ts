export type SpokenEntry = { id: string; seq: number };
export type Playback = 'loading' | 'playing' | 'failed' | 'idle';
export type AudioSource = { uri: string; headers: { Authorization: string } };

/** Vlastník jednoho přehrání. Zastavení platí i během čekání na nativní zvukový režim. */
export function speechPlayer(
  prepare: () => Promise<(source: AudioSource, status: (state: Playback) => void) => () => void>,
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

export async function prepareSpeech() {
  const { createAudioPlayer, setAudioModeAsync } = await import('expo-audio');
  await setAudioModeAsync({ playsInSilentMode: true, allowsRecording: false, shouldPlayInBackground: false, interruptionMode: 'doNotMix' });
  return (source: AudioSource, status: (state: Playback) => void) => {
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
