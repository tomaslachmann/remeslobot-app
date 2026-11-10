import { drawerTexts } from '../../../drawerTexts';

const statusWords: ReadonlyMap<string, string> = new Map(Object.entries(drawerTexts.jobs.status));

/** Slovo ke stavu zakázky; stav, který aplikace nezná (novější server), slovo nemá a řádek i detail zůstanou bez něj. */
export const jobStatusWord = (status: string) => statusWords.get(status);
