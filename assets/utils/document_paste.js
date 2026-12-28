/**
 * What is pasted from a word processor into a document written in the application: its titles, which here have two levels and are
 * numbered on their own. Plain DOM, without the editor, so it can be tested (tests/js/document-paste.test.mjs).
 */

/** The text of a title without the number typed at its start («1. Objeto», «4.2 Desarrollo»), which would show twice. */
export function withoutNumber(text) {
    return text.replace(/^\s*(?:\d{1,2}(?:\.\d{1,2})*[.)](?!\d)\s*|\d{1,2}(?:\.\d{1,2})+\s+)(?=[^\sºª])/, '');
}

/**
 * How the levels of the titles found map onto the two there are: the highest one becomes the first level and any other the second.
 *
 * @param {number[]} levels the levels present (1 for h1…)
 * @returns {(level: number) => 2 | 3}
 */
export function levelMap(levels) {
    const top = Math.min(...levels);

    return (level) => (level === top ? 2 : 3);
}

/** HTML pasted into the editor, with its titles turned into the editor's. */
export function pastedHtml(html) {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const titles = [...doc.querySelectorAll('h1, h2, h3, h4, h5, h6')];
    if (titles.length === 0) {
        return html;
    }
    const map = levelMap(titles.map((title) => Number(title.tagName[1])));
    for (const title of titles) {
        const own = doc.createElement(`h${map(Number(title.tagName[1]))}`);
        own.append(...title.childNodes);
        // The number may be alone in a piece of its own, or at the start of the first one.
        const first = doc.createTreeWalker(own, 4 /* text */).nextNode();
        if (first !== null) {
            first.data = /^\s*\d{1,2}(\.\d{1,2})*[.)]?\s*$/.test(first.data) && own.textContent.trim() !== first.data.trim() ? '' : withoutNumber(first.data);
        }
        title.replaceWith(own);
    }

    return doc.body.innerHTML;
}
