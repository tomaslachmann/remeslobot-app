import { useRef, useState } from 'react';

/**
 * Text v liště rozhovoru a jeho odeslání. Neodeslaný text se vrátí do pole, další odeslání ho pošle
 * se stejným ID. Víc neodeslaných zpráv se vrátí v pořadí, v jakém je řemeslník napsal, a co mezitím
 * přibylo, zůstane za nimi.
 */
export function useComposer(send: (text: string) => Promise<boolean>, clearSendError: () => void) {
  const [text, setText] = useState('');
  const returned = useRef('');

  async function submit() {
    const message = text.trim();
    if (message === '') return;
    setText('');
    returned.current = '';
    if (await send(message)) return;
    const before = returned.current;
    const restored = before === '' ? message : `${before} ${message}`;
    returned.current = restored;
    setText((current) => {
      // Řemeslník vrácený text mezitím přepsal: nová zpráva jde před něj, nic se nezdvojí.
      if (!current.startsWith(before)) return `${message} ${current}`;
      const rest = current.slice(before.length).trim();

      return rest === '' ? restored : `${restored} ${rest}`;
    });
  }

  function onChangeText(value: string) {
    setText(value);
    if (value === '') clearSendError();
  }

  return { text, onChangeText, submit };
}
