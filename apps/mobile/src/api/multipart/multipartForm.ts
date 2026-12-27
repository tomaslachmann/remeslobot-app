/** Oddělovač částí formuláře. Stálý, ať opakování téže akce nese stejné tělo; v obrázku se taková řada bajtů nevyskytne. */
const BOUNDARY = 'remeslobot-form-5d1c7e0a94b34f6e8a2b';

/** Soubor ve formuláři jako bajty. */
export type FormFile = { readonly name: string; readonly type: string; readonly bytes: Uint8Array };

const utf8 = (text: string) => new TextEncoder().encode(text);

const textField = (name: string, value: string) => `--${BOUNDARY}\r\nContent-Disposition: form-data; name="${name}"\r\n\r\n${value}\r\n`;

/**
 * Tělo `multipart/form-data` s textovými poli a jedním souborem v poli `file`, jak ho chce volání klienta API. Skládá se
 * ručně: `FormData` v React Native bere soubor jen jako adresu na disku a `fetch` z Expo ji neumí, kdežto bajty pošle
 * každý `fetch`.
 */
export function multipartForm(fields: Readonly<Record<string, string>>, file: FormFile) {
  const serialize = (): Uint8Array => {
    const head = utf8(
      Object.entries(fields)
        .map(([name, value]) => textField(name, value))
        .join('') + `--${BOUNDARY}\r\nContent-Disposition: form-data; name="file"; filename="${file.name}"\r\nContent-Type: ${file.type}\r\n\r\n`,
    );
    const tail = utf8(`\r\n--${BOUNDARY}--\r\n`);
    const body = new Uint8Array(head.length + file.bytes.length + tail.length);
    body.set(head, 0);
    body.set(file.bytes, head.length);
    body.set(tail, head.length + file.bytes.length);

    return body;
  };

  return { bodySerializer: serialize, headers: { 'Content-Type': `multipart/form-data; boundary=${BOUNDARY}` } };
}
