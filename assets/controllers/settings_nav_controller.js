import { Controller } from '@hotwired/stimulus';

/**
 * Search and navigation of the settings screen (brought from GestConv+). Everything happens in the browser, on the HTML the
 * component already renders: typing filters the settings (every word must appear — case and accents ignored — in the name, the
 * description, the category or the key), «only the modified ones» keeps those that differ from their default, the categories are
 * shortcuts with their count and the one being read is highlighted.
 *
 * The component re-renders when a setting is saved, and that undoes the classes added here: the filter is applied again on every
 * «live:render». The search bar has data-live-ignore and is not re-rendered.
 */
export default class extends Controller {
    static targets = ['input', 'clear', 'hint', 'modified', 'modifiedLabel', 'modifiedCount', 'chip', 'section', 'item', 'empty', 'status'];
    static values  = { countAll: String, countFiltered: String, empty: String };

    #root = null;
    #frame = 0;

    connect() {
        this.#root = this.element.parentElement;
        this.#root?.addEventListener('live:render', this.#onRender);
        document.addEventListener('keydown', this.#onKey);
        window.addEventListener('scroll', this.#onScroll, { passive: true });

        this.apply();
        this.#scrollToHash();
        this.#updateActive();
    }

    disconnect() {
        this.#root?.removeEventListener('live:render', this.#onRender);
        document.removeEventListener('keydown', this.#onKey);
        window.removeEventListener('scroll', this.#onScroll);
        cancelAnimationFrame(this.#frame);
    }

    filter() {
        this.apply();
    }

    clear() {
        this.inputTarget.value = '';
        if (this.hasModifiedTarget) {
            this.modifiedTarget.checked = false;
        }
        this.apply();
        this.inputTarget.focus();
    }

    inputKey(event) {
        if (event.key === 'Escape' && this.inputTarget.value !== '') {
            event.preventDefault();
            event.stopPropagation();
            this.clear();
        }
    }

    /** A category chip takes to its section; if the filter hides it, the filter is cleared first. */
    go(event) {
        event.preventDefault();
        const slug = event.currentTarget.dataset.category;
        const section = this.sectionTargets.find((s) => s.dataset.category === slug);
        if (!section) {
            return;
        }
        if (section.classList.contains('hidden')) {
            this.clear();
        }
        section.scrollIntoView({ behavior: 'smooth', block: 'start' });
        history.replaceState(null, '', `#${section.id}`);
        this.#markActive(slug);
    }

    apply() {
        // «Only the modified ones» only makes sense when there is some (the number changes on saving).
        const modifiedCount = this.itemTargets.filter((item) => item.dataset.modified === '1').length;
        if (this.hasModifiedTarget) {
            if (modifiedCount === 0) {
                this.modifiedTarget.checked = false;
            }
            this.modifiedLabelTarget.classList.toggle('hidden', modifiedCount === 0);
            this.modifiedLabelTarget.classList.toggle('flex', modifiedCount > 0);
        }

        const terms    = this.#normalize(this.inputTarget.value).split(/\s+/).filter(Boolean);
        const onlyMod  = this.hasModifiedTarget && this.modifiedTarget.checked;
        const filtered = terms.length > 0 || onlyMod;
        const shown    = {};
        let total      = 0;
        let matches    = 0;

        this.itemTargets.forEach((item) => {
            total++;
            const haystack = this.#normalize(item.dataset.search ?? item.textContent ?? '');
            const match    = terms.every((term) => haystack.includes(term)) && (!onlyMod || item.dataset.modified === '1');
            item.classList.toggle('hidden', !match);
            if (match) {
                matches++;
                shown[item.dataset.category] = (shown[item.dataset.category] ?? 0) + 1;
            }
        });

        this.sectionTargets.forEach((section) => section.classList.toggle('hidden', (shown[section.dataset.category] ?? 0) === 0));

        this.chipTargets.forEach((chip) => {
            const count = shown[chip.dataset.category] ?? 0;
            const badge = chip.querySelector('[data-role="count"]');
            if (badge) {
                badge.textContent = filtered ? String(count) : chip.dataset.total;
            }
            chip.classList.toggle('opacity-40', filtered && count === 0);
        });

        if (this.hasModifiedCountTarget) {
            this.modifiedCountTarget.textContent = String(modifiedCount);
        }
        this.clearTarget.classList.toggle('hidden', this.inputTarget.value === '');
        this.hintTarget.classList.toggle('sm:inline-block', this.inputTarget.value === '');
        this.statusTarget.textContent = filtered
            ? this.countFilteredValue.replace('%shown%', String(matches)).replace('%total%', String(total))
            : this.countAllValue.replace('%count%', String(total));

        this.emptyTarget.classList.toggle('hidden', matches > 0);
        this.emptyTarget.textContent = this.emptyValue.replace('%query%', this.inputTarget.value.trim());

        this.#updateActive();
    }

    #onRender = () => {
        // The re-render may bring new sections and settings: the current filter is applied again.
        queueMicrotask(() => {
            this.apply();
            this.#updateActive();
        });
    };

    /** «/» focuses the search, as in so many applications, unless one is already typing in a field. */
    #onKey = (event) => {
        if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        const target = event.target;
        if (target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) {
            return;
        }
        // With several settings panels on the page, only the visible one answers.
        if (this.inputTarget.offsetParent === null) {
            return;
        }
        event.preventDefault();
        this.inputTarget.focus();
        this.inputTarget.select();
    };

    #onScroll = () => {
        cancelAnimationFrame(this.#frame);
        this.#frame = requestAnimationFrame(() => this.#updateActive());
    };

    /**
     * The active category is the last one whose start has gone under the sticky bar; at the end of the page, the last one (it
     * could never rise to the top).
     */
    #updateActive() {
        const sections = this.sectionTargets.filter((section) => !section.classList.contains('hidden'));
        if (sections.length === 0) {
            return;
        }

        const atBottom = window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 4;
        let current    = sections[0];
        if (atBottom) {
            current = sections[sections.length - 1];
        } else {
            for (const section of sections) {
                if (section.getBoundingClientRect().top <= 230) {
                    current = section;
                }
            }
        }

        this.#markActive(current.dataset.category);
    }

    #markActive(slug) {
        this.chipTargets.forEach((chip) => {
            const active = chip.dataset.category === slug;
            chip.classList.toggle('bg-forest-600', active);
            chip.classList.toggle('border-forest-600', active);
            chip.classList.toggle('text-white', active);
            chip.classList.toggle('bg-white', !active);
            chip.classList.toggle('text-gray-600', !active);
            if (active) {
                chip.setAttribute('aria-current', 'true');
                chip.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            } else {
                chip.removeAttribute('aria-current');
            }
        });
    }

    #scrollToHash() {
        if (!location.hash.startsWith('#settings-cat-')) {
            return;
        }
        const section = this.sectionTargets.find((s) => `#${s.id}` === location.hash);
        if (section) {
            requestAnimationFrame(() => section.scrollIntoView({ block: 'start' }));
        }
    }

    #normalize(text) {
        return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    }
}
