import { Node } from '@tiptap/core';
import { Table, TableCell, TableHeader, TableRow } from '@tiptap/extension-table';
import 'prosemirror-tables/style/tables.min.css';
import { icon, mountRichText } from './rich_text_editor.js';
import { pastedHtml } from './document_paste.js';

/**
 * The editor of the documents written in the application and of their outlines (guiones): the rich text editor of everywhere else
 * (rich_text_editor.js) with tables and images. It writes the HTML the `app.written_document` sanitizer allows. The numbers of the titles
 * are not text: `.written-content` in app.css counts them, and App\Service\Writing\WrittenContent does the same in the PDF.
 */

// A cell holds text and lists: no titles, images or other tables (WrittenContent takes them out as well).
const CELL_CONTENT = '(paragraph | bulletList | orderedList)+';
const Cell = TableCell.extend({ content: CELL_CONTENT });
const HeaderCell = TableHeader.extend({ content: CELL_CONTENT });

const WIDTHS = [25, 50, 75, 100];

/** An image: only its id is stored (`data-image`), and the page knows where to ask for it. */
const documentImage = (imageUrl) => Node.create({
    name: 'documentImage',
    group: 'block',
    atom: true,
    draggable: true,
    addAttributes() {
        return {
            id: { default: null, parseHTML: (el) => el.getAttribute('data-image'), renderHTML: (a) => ({ 'data-image': a.id }) },
            width: { default: 100, parseHTML: (el) => Number(el.getAttribute('data-width')) || 100, renderHTML: (a) => ({ 'data-width': a.width }) },
            alt: { default: '', parseHTML: (el) => el.getAttribute('alt') || '', renderHTML: (a) => ({ alt: a.alt }) },
        };
    },
    // Only our own: an image pasted from another page or program has no id, and is left out.
    parseHTML: () => [{ tag: 'img[data-image]' }],
    renderHTML: ({ HTMLAttributes }) => ['img', HTMLAttributes],
    addNodeView() {
        return ({ node }) => {
            const dom = document.createElement('figure');
            const img = document.createElement('img');
            dom.className = 'written-image';
            dom.append(img);
            // A small picture is not blown up, here or in the PDF (WrittenContent::forPdf).
            img.addEventListener('load', () => {
                img.style.maxWidth = `min(100%, ${img.naturalWidth}px)`;
            });
            const draw = (n) => {
                img.src = imageUrl(n.attrs.id);
                img.alt = n.attrs.alt;
                img.style.width = `${n.attrs.width}%`;
            };
            draw(node);

            return {
                dom,
                update: (n) => {
                    if (n.type.name !== 'documentImage') {
                        return false;
                    }
                    draw(n);

                    return true;
                },
            };
        };
    },
});

/**
 * @param {HTMLElement} el
 * @param {{html?: string, placeholder?: string, labels: object, onChange?: (html: string) => void,
 *          images?: {url: (id: string) => string, upload: (file: File) => Promise<string>, onError: (message: string) => void}}} options
 *   `labels` are the texts of the table and image buttons; without `images` the editor has no button for them (the outlines).
 */
export function mountDocumentEditor(el, { html = '', placeholder = '', labels: L, onChange = () => {}, images = null }) {
    el.classList.add('written-editor');
    let editor = null;

    const insert = async (files, pos = null) => {
        for (const file of files) {
            try {
                const id = await images.upload(file);
                const node = { type: 'documentImage', attrs: { id } };
                const chain = editor.chain().focus();
                (pos === null ? chain.insertContent(node) : chain.insertContentAt(pos, node)).run();
            } catch (error) {
                images.onError(error.message);
            }
        }
    };
    const picturesIn = (transfer) => (images === null ? [] : [...(transfer?.files ?? [])].filter((f) => f.type.startsWith('image/')));

    const rich = mountRichText(el, {
        html, placeholder, onChange,
        contentClass: 'written-content',
        extensions: [
            Table.configure({ resizable: true }), TableRow, Cell, HeaderCell,
            ...(images === null ? [] : [documentImage(images.url)]),
        ],
        tools: ({ add, separator, chain, editor: e, head }) => {
            editor = e;
            separator();
            add(icon('table-cells'), L.table, () => chain().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run(), () => e.isActive('table'));
            tableBar(e, chain, head, L);
            if (images !== null) {
                const input = document.createElement('input');
                input.type = 'file';
                input.accept = 'image/png,image/jpeg';
                input.hidden = true;
                input.setAttribute('aria-label', L.image);
                input.addEventListener('change', () => {
                    insert([...input.files]);
                    input.value = '';
                });
                head.append(input);
                add(icon('photo'), L.image, () => input.click(), () => e.isActive('documentImage'));
                imageBar(e, head, L);
            }
        },
    });

    editor.setOptions({
        editorProps: {
            ...editor.options.editorProps,
            transformPastedHTML: pastedHtml,
            handlePaste: (view, event) => {
                // A word processor puts the text AND a picture of it: only a picture alone is one to upload.
                const files = event.clipboardData?.types.includes('text/html') ? [] : picturesIn(event.clipboardData);
                insert(files);

                return files.length > 0;
            },
            handleDrop: (view, event, slice, moved) => {
                const files = moved ? [] : picturesIn(event.dataTransfer);
                if (files.length === 0) {
                    return false;
                }
                event.preventDefault();
                insert(files, view.posAtCoords({ left: event.clientX, top: event.clientY })?.pos ?? null);

                return true;
            },
        },
    });

    return rich;
}

/** A row under the toolbar that shows only when `active()` says so. */
function bar(editor, head, label, active) {
    const row = document.createElement('div');
    row.className = 'rich-linkbar written-bar';
    row.setAttribute('role', 'toolbar');
    row.setAttribute('aria-label', label);
    head.append(row);
    const refresh = () => {
        row.hidden = !active();
    };
    editor.on('transaction', refresh);
    refresh();

    return row;
}

function tableBar(editor, chain, head, L) {
    const row = bar(editor, head, L.table_tools, () => editor.isActive('table'));
    const button = (text, run, can) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'rich-btn rich-btn-text';
        b.textContent = text;
        b.addEventListener('mousedown', (event) => event.preventDefault());
        b.addEventListener('click', run);
        row.append(b);
        if (can) {
            const refresh = () => {
                b.disabled = !can();
            };
            editor.on('transaction', refresh);
            refresh();
        }
    };
    button(L.row_above, () => chain().addRowBefore().run());
    button(L.row_below, () => chain().addRowAfter().run());
    button(L.column_left, () => chain().addColumnBefore().run());
    button(L.column_right, () => chain().addColumnAfter().run());
    button(L.row_delete, () => chain().deleteRow().run());
    button(L.column_delete, () => chain().deleteColumn().run());
    button(L.header_row, () => chain().toggleHeaderRow().run());
    button(L.merge, () => chain().mergeCells().run(), () => editor.can().mergeCells());
    button(L.split, () => chain().splitCell().run(), () => editor.can().splitCell());
    button(L.table_delete, () => chain().deleteTable().run());
}

function imageBar(editor, head, L) {
    const row = bar(editor, head, L.image_tools, () => editor.isActive('documentImage'));
    const alt = document.createElement('input');
    alt.type = 'text';
    alt.className = 'rich-url';
    alt.maxLength = 250;
    alt.placeholder = L.image_alt;
    alt.setAttribute('aria-label', L.image_alt);
    // Without focus(): the person is typing here, not in the text.
    alt.addEventListener('input', () => editor.commands.updateAttributes('documentImage', { alt: alt.value }));
    alt.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
        }
    });
    const width = document.createElement('select');
    width.className = 'rich-url written-width';
    width.setAttribute('aria-label', L.image_width);
    for (const value of WIDTHS) {
        width.append(new Option(`${value} %`, String(value)));
    }
    width.addEventListener('change', () => editor.commands.updateAttributes('documentImage', { width: Number(width.value) }));
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'rich-btn rich-btn-text';
    remove.textContent = L.image_delete;
    remove.addEventListener('click', () => editor.chain().focus().deleteSelection().run());
    row.append(alt, width, remove);

    editor.on('transaction', () => {
        const attrs = editor.getAttributes('documentImage');
        if (document.activeElement !== alt) {
            alt.value = attrs.alt ?? '';
        }
        width.value = String(attrs.width ?? 100);
    });
}
