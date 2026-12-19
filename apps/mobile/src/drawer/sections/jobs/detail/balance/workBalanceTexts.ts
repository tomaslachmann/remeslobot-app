/** Věta podle počtu: jeden, dva až čtyři, pět a víc (tvary dává tabulka, kód nic neskloňuje). */
type Counted = (count: number) => string;

const byCount =
  (one: string, few: string, many: string): Counted =>
  (count) =>
    `${count} ${count === 1 ? one : count >= 2 && count <= 4 ? few : many}`;

/** Co v podkladech chybí (`gaps[].kind` z kontraktu); druh, který aplikace nezná (novější server), řekne obecnou větu. */
const gaps: Readonly<Record<string, Counted>> = {
  unclear_costs: byCount('náklad nemá jistou částku a do výpočtu nevešel', 'náklady nemají jistou částku a do výpočtu nevešly', 'nákladů nemá jistou částku a do výpočtu nevešlo'),
  costs_without_vat_base: byCount('účtenka nemá zapsané DPH a vešla se celou částkou', 'účtenky nemají zapsané DPH a vešly se celou částkou', 'účtenek nemá zapsané DPH a vešlo se celou částkou'),
};

/**
 * Texty dlaždice „Zbývá na práci“ v detailu zakázky (#1548, story #65). Částky a jejich neúplnost jsou ze serveru
 * (`work_balance`, #1547), aplikace nic nepočítá. Znění je volba agenta, schvaluje zakladatel; věta „Přehled je
 * pro řemeslníka, ne pro daně“ je z popisu pole `work_balance` v kontraktu a z `use` nástroje `job_work_balance`.
 */
export const workBalanceTexts = {
  title: 'Zbývá na práci',
  invoiced: 'Vyfakturováno',
  costs: 'Náklady',
  /** Základ, z jakého server počítal (`basis`); neznámý základ větu o základu nemá. */
  basis: { without_vat: 'Částky jsou bez DPH.', with_vat: 'Částky jsou s DPH.' } as Readonly<Record<string, string>>,
  nothingInvoiced: 'Zatím nic nevyfakturováno, proto je vidět jen mínus nákladů.',
  negative: 'Náklady jsou vyšší než vyfakturované.',
  noCosts: 'Zatím žádné náklady.',
  incomplete: 'Výsledek je neúplný',
  gap: (kind: string, count: number) => (gaps[kind] ?? ((n: number) => `${n}× v podkladech něco chybí`))(count),
  /** Náklady v jiné měně než koruny: do rozdílu nevstoupily, jsou zvlášť. */
  otherCurrency: { title: (currency: string) => `Náklady v ${currency}`, note: 'Nejsou v rozdílu výše' },
  disclaimer: 'Přehled je pro řemeslníka, ne pro daně; daně řeší účetní.',
  /** Seznam nákladů zakázky pod dlaždicí. */
  list: {
    title: 'Náklady zakázky',
    loading: 'Načítám náklady',
    moreFailed: 'Další náklady se mi teď nepovedlo načíst. Ty, co vidíš, tu zůstávají.',
    outsideBalance: 'není v rozdílu',
    unclearAmount: 'částka k upřesnění',
    state: { needs_clarification: 'K upřesnění', missing_receipt: 'Bez dokladu' } as Readonly<Record<string, string>>,
  },
};
