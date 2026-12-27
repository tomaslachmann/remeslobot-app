import { useRef, useState } from 'react';
import { useOnline } from '@/connectivity/useOnline';
import type { PhonePhoto } from '@/photos/PhonePhotos';

/** Fotka přiložená k liště (`usePhotoAttachment`); po odeslání se odebere. */
type Attachment = { readonly photo: PhonePhoto | null; readonly remove: () => void };

/**
 * Text v liště rozhovoru a jeho odeslání. Neodeslaný text se vrátí do pole, další odeslání ho pošle
 * se stejným ID; co mezitím přibylo, zůstane za ním. Dokud zpráva odchází, další se neodešle a řekne
 * se proč (`explainBusy`): stejný text by jinak dostal nové ID a vznikly by dva záznamy. Psát jde dál,
 * pole nevypínáme, jinak by každá zpráva shodila klávesnici. Jen když na zprávu čeká opakování po
 * výpadku (`waiting`), je lišta vypnutá a zpráva v ní zůstane vidět. `send` vrátí `false`, když
 * zpráva bez signálu ani nezačala; text pak z pole vůbec neodejde. Přiložená fotka odejde s textem
 * z pole, i s prázdným, a nad lištou zůstane, dokud ji server nepřijme (`sendingPhoto`).
 */
export function useComposer(send: (text: string, photo: PhonePhoto | null) => Promise<boolean> | false, attachment: Attachment, clearSendError: () => void, explainBusy: () => void) {
  const [text, setText] = useState('');
  const [outgoing, setOutgoing] = useState<string | null>(null);
  const [sendingPhoto, setSendingPhoto] = useState(false);
  const latest = useRef('');
  const running = useRef(false);
  const online = useOnline();
  const waiting = outgoing !== null && !online;

  const update = (value: string) => {
    latest.current = value;
    setText(value);
  };

  /**
   * Odešle zprávu. Z pole (`fromField`) se text vyprázdní a po neúspěchu vrátí; zpráva odjinud
   * (rychlá odpověď, #1817) pole nechá být. `false`: neodešla, a nic se nezměnilo.
   */
  async function deliver(message: string, fromField: boolean): Promise<boolean> {
    if (running.current) {
      explainBusy();

      return false;
    }
    const photo = fromField ? attachment.photo : null;
    const delivery = send(message, photo);
    if (delivery === false) return false;
    running.current = true;
    setOutgoing(message);
    setSendingPhoto(photo !== null);
    if (fromField) update('');
    const delivered = await delivery;
    running.current = false;
    setOutgoing(null);
    setSendingPhoto(false);
    if (delivered && photo !== null) attachment.remove();
    if (!delivered && fromField) {
      const rest = latest.current.trim();
      update([message, rest].filter((part) => part !== '').join(' '));
    }

    return delivered;
  }

  async function submit() {
    const message = text.trim();
    if (message !== '' || attachment.photo !== null) await deliver(message, true);
  }

  /** Pošle hotový text jako zprávu řemeslníka stejnou cestou jako lišta; `true`, když odešla. */
  const sendText = (message: string) => deliver(message, false);

  function onChangeText(value: string) {
    update(value);
    if (value === '') clearSendError();
  }

  return { shownText: waiting ? outgoing : text, waiting, onChangeText, submit, sendText, sendingPhoto };
}
