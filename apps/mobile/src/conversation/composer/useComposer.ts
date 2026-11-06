import { useRef, useState } from 'react';

/**
 * Text v liště rozhovoru a jeho odeslání. Neodeslaný text se vrátí do pole, další odeslání ho pošle
 * se stejným ID. Víc neodeslaných zpráv se vrátí v pořadí, v jakém je řemeslník napsal, a co mezitím
 * přibylo, zůstane za nimi.
 */
export function useComposer(send: (text: string) => Promise<boolean>, clearSendError: () => void) {
  const [text, setText] = useState('');
  const latest = useRef('');
  const returned = useRef('');

  const update = (value: string) => {
    latest.current = value;
    setText(value);
  };

  function restore(message: string) {
    const current = latest.current;
    const before = returned.current;
    // Vrácený text řemeslník mohl přepsat: co už není celé na začátku, je jeho text a zůstane celý.
    const untouched = before !== '' && (current === before || current.startsWith(`${before} `));
    const head = untouched ? `${before} ${message}` : message;
    const rest = (untouched ? current.slice(before.length) : current).trim();
    returned.current = head;
    update(rest === '' ? head : `${head} ${rest}`);
  }

  async function submit() {
    const message = text.trim();
    if (message === '') return;
    update('');
    returned.current = '';
    if (!(await send(message))) restore(message);
  }

  function onChangeText(value: string) {
    update(value);
    if (value === '') clearSendError();
  }

  return { text, onChangeText, submit };
}
