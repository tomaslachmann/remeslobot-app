/** Texty k fotce v liště rozhovoru (#325). */
export const photoTexts = {
  sheet: {
    title: 'Přidat fotku',
    camera: 'Vyfotit',
    library: 'Vybrat z galerie',
    denied: 'Telefon fotoaparát nepovolil. Povolit ho můžeš v nastavení telefonu, nebo vyber fotku z galerie.',
    settings: 'Otevřít nastavení',
    failed: 'Fotku se nepodařilo přidat. Zkus to znovu.',
  },
  attached: {
    ready: 'K fotce můžeš napsat, co na ní je.',
    sending: 'Posílám fotku…',
    remove: 'Odebrat fotku',
    /** Ťuknutí na kartu návrhu, když je přiložená fotka: odpověď na kartu fotku nést neumí. */
    beforeCard: 'K téhle odpovědi fotku přidat nejde. Pošli ji zvlášť, nebo ji odeber.',
  },
  unreadable: 'Fotku se nepodařilo načíst. Odeber ji a přidej znovu.',
  tooLarge: 'Fotka je větší než 20 MB. Odeber ji a vyber menší.',
  /** Poslaná fotka v rozhovoru: obrázek server zpátky neposílá, jen větu k němu. */
  sent: (text: string | null) => (text === null ? 'Fotka' : `Fotka: ${text}`),
};
