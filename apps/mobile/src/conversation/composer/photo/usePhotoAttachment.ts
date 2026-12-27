import { useEffect, useRef, useState } from 'react';
import type { PhonePhoto, PhonePhotos, PhotoOrigin } from '@/photos/PhonePhotos';

/** Proč se fotka nepřidala; hlásí to list s výběrem, který zůstane otevřený. */
export type PhotoProblem = 'denied' | 'failed';

/**
 * Fotka přiložená k liště rozhovoru (návrh 29j): foťák otevře list „Vyfotit / Vybrat z galerie“, vybraná fotka čeká nad
 * lištou na větu a na odeslání. Zrušený výběr nic nezmění. List zůstane otevřený, dokud telefon výběr neukončí: iOS
 * ukazuje fotoaparát nad ním a se zavřeným listem by zmizel i on.
 */
export function usePhotoAttachment(photos: PhonePhotos) {
  const [photo, setPhoto] = useState<PhonePhoto | null>(null);
  const [choosing, setChoosing] = useState(false);
  const [problem, setProblem] = useState<PhotoProblem | null>(null);
  const running = useRef(false);

  // Android smí aplikaci během focení ukončit; fotku pak vydá až po novém startu.
  useEffect(() => {
    void photos
      .recover()
      .then((recovered) => recovered && setPhoto((current) => current ?? recovered))
      .catch((error: unknown) => console.warn('Fotku z ukončené aplikace se nepodařilo obnovit', error));
  }, [photos]);

  const open = () => {
    setProblem(null);
    setChoosing(true);
  };
  const close = () => setChoosing(false);

  async function choose(origin: PhotoOrigin) {
    if (running.current) return;
    running.current = true;
    setProblem(null);
    try {
      const outcome = await photos.get(origin);
      if (outcome.status === 'photo') setPhoto(outcome.photo);
      if (outcome.status === 'denied') setProblem('denied');
      else close();
    } catch (error) {
      console.warn('Fotku se nepodařilo přidat', error);
      setProblem('failed');
    } finally {
      running.current = false;
    }
  }

  return { photo, available: photos.available(), choosing, problem, open, close, choose, remove: () => setPhoto(null) };
}
