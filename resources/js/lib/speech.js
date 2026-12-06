// Words as they are SAID — the browser's copy of App\Services\Agents\Speech::words(),
// so the page can say "14 / 18 words" while staff type. The server still decides.
export function spokenWords(text) {
    let t = ` ${text || ''} `;
    t = t.replace(/\$\s?(\d[\d,]*)(?:\.(\d{1,2}))?/g, (_, a, c) => (c && Number(c) > 0 ? ' w w w w ' : ' w w '));
    t = t.replace(/\b[\w-]+(?:\.[a-z]{2,})+(?:\/[\w/-]*)?/gi, (m) => ' ' + 'w '.repeat((m.split('.').length - 1) * 2 + (m.replace(/\/+$/, '').split('/').length - 1) * 2 + 1));
    t = t.replace(/\bblessluxe\b/gi, 'w w');
    t = t.replace(/[^\p{L}\p{N}'’\s-]+/gu, ' ');
    return t.trim() ? t.trim().split(/\s+/).length : 0;
}
