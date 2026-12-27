/** Fotka v telefonu, kterou řemeslník vyfotil nebo vybral a ještě ji neposlal. */
export type PhonePhoto = { readonly uri: string };

/** Odkud fotka je: vyfotit, nebo vybrat z galerie. */
export type PhotoOrigin = 'camera' | 'library';

/** Jak výběr dopadl; `denied`: telefon nepovolil fotoaparát. */
export type PhotoOutcome = { readonly status: 'photo'; readonly photo: PhonePhoto } | { readonly status: 'cancelled' | 'denied' };

/** Největší fotka, kterou rozhovor přijme: `ContentPolicy::IMAGE_LIMIT` na serveru, MB je milion bajtů. Kontrakt limit jako hodnotu nenese. */
export const MAX_PHOTO_BYTES = 20_000_000;

/** Fotoaparát a galerie telefonu. Selhání systému vyhodí chybu. */
export type PhonePhotos = {
  /** Umí tohle sestavení aplikace fotit a vybírat? Bez nativního modulu (starší vývojový build) ne a foťák v liště není. */
  readonly available: () => boolean;
  readonly get: (origin: PhotoOrigin) => Promise<PhotoOutcome>;
  /** Fotka, kterou uživatel pořídil, než Android aplikaci v pozadí ukončil; jinde a jindy `null`. */
  readonly recover: () => Promise<PhonePhoto | null>;
  /** Kolik má fotka bajtů. */
  readonly size: (photo: PhonePhoto) => number;
  readonly read: (photo: PhonePhoto) => Promise<Uint8Array>;
};
