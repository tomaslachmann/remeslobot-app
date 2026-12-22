import { countForm, type CountForms } from '@/text/countForm';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';

const returning: CountForms = {
  zero: 'Žádná zpráva se nevrátí, místnost jen přestane patřit tomuhle člověku.',
  one: 'zpráva se vrátí mezi nepřiřazené.',
  few: 'zprávy se vrátí mezi nepřiřazené.',
  many: 'zpráv se vrátí mezi nepřiřazené.',
};

const returned: CountForms = {
  zero: 'Přiřazení je vrácené. Žádná zpráva se nepřesunula.',
  one: 'zpráva je zpátky mezi nepřiřazenými.',
  few: 'zprávy jsou zpátky mezi nepřiřazenými.',
  many: 'zpráv je zpátky mezi nepřiřazenými.',
};

/**
 * Texty vrácení chybného přiřazení (#479). Návrh obrazovku nemá: znění je volba agenta, schvaluje ho
 * zakladatel v PR. Co odešlo a co se zastaví, říká server; tady jsou jen nadpisy k jeho seznamům.
 * Server vidí jen odpovědi navázané na vracené zprávy, proto „nevím o“, a ne „nic neodešlo“, a „na ně nečeká“:
 * odpověď na jinou zprávu přiřazeného člověka se po vrácení zastavit může.
 */
export const unassignTexts = {
  open: 'Vrátit přiřazení',
  chooseTitle: 'Které přiřazení vrátit?',
  assignedAt: (time: string) => `Přiřazeno ${time}`,
  assignedLongAgo: 'Starší přiřazení',
  chooseHint: 'Ukáže, co vrácení udělá',
  confirmTitle: 'Vrátit přiřazení?',
  loading: 'Zjišťuju, co už odešlo',
  retry: 'Zkusit znovu',
  confirm: 'Vrátit přiřazení',
  cancel: 'Nechat, jak je',
  before: {
    lead: (count: number) => countForm(count, returning),
    sent: 'Tohle už odešlo a zpátky to nejde:',
    possiblySent: 'Tohle už možná odešlo, jistě to nevím:',
    nothingSent: 'Nevím o žádné odpovědi na tyhle zprávy, která by už odešla.',
    withdrawn: ({ forms }: Assistant) => `Tyhle ${forms.possessive_plural} odpovědi ještě čekají a zastaví se:`,
    nothingWithdrawn: ({ forms }: Assistant) => `Žádné ${forms.possessive_plural} odpovědi na ně nečekají.`,
    ownMessages: 'Zpráva, kterou píšeš sám a ještě čeká na odeslání, se nezastaví.',
  },
  doneTitle: 'Přiřazení je vrácené',
  after: {
    lead: (count: number) => countForm(count, returned),
    sent: 'Tohle odešlo a zpátky to nejde:',
    possiblySent: 'Tohle možná odešlo, jistě to nevím:',
    withdrawn: ({ forms }: Assistant) => `Tyhle ${forms.possessive_plural} odpovědi se zastavily a neodejdou:`,
  },
  gone: 'Tohle přiřazení už je vrácené, zprávy jsou zpátky mezi nepřiřazenými.',
  openReturned: 'Otevřít vrácenou místnost',
  dismiss: 'Rozumím',
} as const;
