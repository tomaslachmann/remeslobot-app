import { useRef, useState } from 'react';
import { useOnline } from '@/connectivity/useOnline';

/**
 * Text v liště rozhovoru a jeho odeslání. Neodeslaný text se vrátí do pole, další odeslání ho pošle
 * se stejným ID; co mezitím přibylo, zůstane za ním. Dokud zpráva odchází, další odeslat nejde
 * (`sendDisabled`): stejný text by jinak dostal nové ID a vznikly by dva záznamy. Psát jde dál, pole
 * nevypínáme, jinak by každá zpráva shodila klávesnici. Jen když na zprávu čeká opakování po výpadku
 * (`waiting`), je lišta vypnutá a zpráva v ní zůstane vidět.
 */
export function useComposer(send: (text: string) => Promise<boolean>, clearSendError: () => void) {
  const [text, setText] = useState('');
  const [outgoing, setOutgoing] = useState<string | null>(null);
  const latest = useRef('');
  const running = useRef(false);
  const online = useOnline();
  const waiting = outgoing !== null && !online;

  const update = (value: string) => {
    latest.current = value;
    setText(value);
  };

  async function submit() {
    const message = text.trim();
    if (message === '' || running.current) return;
    running.current = true;
    setOutgoing(message);
    update('');
    const delivered = await send(message);
    running.current = false;
    setOutgoing(null);
    if (!delivered) {
      const rest = latest.current.trim();
      update(rest === '' ? message : `${message} ${rest}`);
    }
  }

  function onChangeText(value: string) {
    update(value);
    if (value === '') clearSendError();
  }

  return { shownText: waiting ? outgoing : text, waiting, sendDisabled: outgoing !== null, onChangeText, submit };
}
