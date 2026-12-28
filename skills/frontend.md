# ÁTICA Calidad — frontend

*Read this file before touching any Twig template, Stimulus controller
(`assets/controllers/`), Live Component, or adding/editing an SVG icon or any
asset.*

No external bundler: native Symfony **Asset Mapper**. Stimulus via
`assets/controllers/*.js` + `assets/controllers.json`. Tailwind via
`symfonycasts/tailwind-bundle`. Interactive components with **Symfony UX Live
Components** (`src/Twig/Components/`), not a separate SPA.

## Asset Mapper: the `public/assets/` cache can go stale

In environments where the app is already running (e.g. a disposable database and
server spun up to verify something), `public/assets/` may hold a **stale,
precompiled** build. After adding or editing any asset (a Stimulus controller,
JS, etc.), run:

```bash
php bin/console asset-map:compile --memory-limit=1G
```

If you see an error about a half-rebuilt cache (e.g. messages about static
analysis library classes "not found"), don't read it as a missing dependency —
it's likely exactly this caching issue.

`composer install --no-dev` (or `composer run-script post-install-cmd --no-dev`)
also creates `public/assets/`: `App\Composer\ProductionAssets` compiles the CSS
and the assets after every production install, for Plesk-style deployments. A
plain `composer install` does not. If you run the production path to test it,
delete `public/assets/` afterwards, or the dev server keeps serving that build.

## Content Security Policy: no inline handlers, a nonce on every `<script>`

Every page goes out with `Content-Security-Policy-Report-Only` (`App\Security\ContentSecurityPolicy`, sent by
`ContentSecurityPolicySubscriber`; browsers report to `/csp-report`, logged on the `csp` channel). It is observed, not enforced
yet — keep it clean so it can be:

- **No `onclick=`/`onchange=`/`onsubmit=`, no `javascript:` URLs.** Use a Stimulus controller: `file-name` (show the chosen
  file's name), `form-auto` (`#submit` a filter on change, `#enable` a button from a checkbox), the layout's `confirm`
  (`.js-confirm-form` + `data-confirm` + `.js-confirm-trigger`). `grep -rnE ' on[a-z]+="' templates` must find nothing.
- **Every inline `<script>` carries `nonce="{{ csp_nonce() }}"`**, and the importmap is `importmap('app', {nonce: csp_nonce()})`.
- `script-src` has `'strict-dynamic'`: what a nonced script loads is trusted — needed because AssetMapper turns a JS `import` of
  a CSS file into a `data:` module, which Chrome checks without the nonce.
- Inline `style` is allowed (`'unsafe-inline'` in `style-src`): the editor, Tom Select and the Live Components set it.
- In **dev** the profiler adds `'unsafe-inline'` and its own nonce to the header, and Symfony's own error pages have inline
  scripts: test the policy with a real page (Playwright listening to `securitypolicyviolation`), not with the dev error pages.

## Autocomplete dropdowns (Tom Select / `symfony/ux-autocomplete`)

Always use `dropdownParent: "body"` in the Tom Select configuration — otherwise
the dropdown gets visually clipped inside cards with `overflow-hidden`. Search
requires a minimum of 2 characters. The autocompleters under `src/Autocomplete/`
(`TeacherAutocompleter`, `TeacherCentreAutocompleter`) need a centre selected in
session (`TenantContext`) to resolve meaningful results.

### Tom Select inside a re-rendering Live Component: key the WRAPPER, not the ignored element

A Tom Select picker sits in a `data-live-ignore` wrapper (the re-render would strip its `.ts-wrapper`). Two traps, both seen in
`ListItemTreeComponent`:

- **An ignored element whose `id` changes is never removed.** Keying the picker to what it depends on (`id="bulk-move-picker-{{ ids }}"`)
  on the ignored element itself piles up one picker per change. Put the keyed `id` on a plain wrapper and `data-live-ignore` on a
  child: `<div id="bulk-move-picker-{{ ids }}"><div data-live-ignore>…</div></div>`.
- **Sections that come and go shift the morph.** When a panel shows an optional section before others (the list's «Listas asociadas»
  card), the morph matches the remaining sections by position and moves an ignored picker into the wrong one. Give every section an
  `id` keyed to the selected entity (`associations-panel-{{ sel.id }}`, `teachers-panel-{{ sel.id }}`) so each is replaced whole.

## Live Components: big browsers are split into traits

`SectionBrowserComponent` (document tree) and `ActivityBrowserComponent` (activities) keep the
class, constructor, `mount()`, shared props and permission helpers; the rest lives in traits under
`src/Twig/Components/Concerns/`, one per responsibility (`Section{Navigation,Folders,
ReadAcknowledgement,Documents,Revisions,Search}`, `Activity{CategoryNavigation,FormOptions,
FormActions,Submissions,Completion,Revisions,Search}`, and `ActivityFormDimensions`, which `ActivityFormOptions` uses). `ListItemTreeComponent`
does the same with `ListItemTree{LinkedLists,Teachers}`. A trait carries its own `#[LiveProp]`s and
`#[LiveAction]`s (Live reads them by reflection, so the template contract is unchanged) and uses the
component's private services (`$this->em`, `$this->access`…) directly. Put new code in the trait
that owns that area, not back in the class; a trait over ~600 lines is a signal to split it.

## Live Components: a child component with its own state (the catalogue's bulk bar)

When a part of a screen has a lot of state of its own, it is a **child component**, not more props on
the parent: the catalogue's bulk-selection bar is `ListItemBulkBarComponent`, rendered by
`ListItemTreeComponent` only in bulk mode. The rules it follows:

- **Who owns what.** What the parent's own markup writes stays in the parent: the checkboxes are in
  the tree's nodes, so `bulkSelectedIds` is the tree's. The child receives it as a prop with
  `#[LiveProp(updateFromParent: true)]` (never writable from the browser) and is re-rendered by
  every parent render.
- **Child → parent: events.** The child `emitUp()`s (`EVENT_SELECT` with the new ids, `EVENT_DONE`
  after an action that changed the items) and the parent has a `#[LiveListener]` for each — the
  listener's arguments are `#[LiveArg]`s, so filter them (`array_filter($ids, 'is_string')`).
- **Shared logic goes to a service** (`ListItemEditor`), never duplicated in both components.
- **Each component authorizes itself** (`AuthorizedOnEveryRequest`): a child is reached by its own
  requests.
- **Tests:** create the child directly with its props; check its events with
  `assertComponentEmitEvent()`, and call the parent's listener as an action.

## Live Components: `checked` state on radios/checkboxes

On selection radios or checkboxes inside a Live Component, always use
`data-model` on the input. **Don't** rely on the
`data-action="live#action" data-live-id-param="..."` pattern alone to keep the
checked state in sync — it desyncs (the visual `checked` doesn't always reflect
the component's real state). `data-model` is the only reliable pattern here.

## Forms with `submit`: watch out for microtasks

If a `submit` event listener uses `queueMicrotask()`, that microtask can fire
**before** another listener on the same `submit` event gets a chance to run
(microtasks interleave between listeners, not just at the end of the event cycle).
If you need to guarantee your code runs after all `submit` listeners have
finished, use `setTimeout(0)`, not `queueMicrotask()`.

## Icons

SVGs under `assets/icons/heroicons/` are **not copied by hand**. Before committing
a new or modified icon, regenerate it with:

```bash
php bin/console ux:icons:import
```

Manually copying the SVG without going through this command produces
inconsistencies with the rest of the set (names, registered paths).

## Radio vs. checkbox for a binary scope choice

For a binary choice that has its own "name" on each side (e.g. general vs.
group-restricted school event), use a pair of radio cards (see the school event
form, `templates/school_event/new.html.twig`) rather than a plain checkbox — it
reads more clearly when both states carry explicit meaning, instead of one state
simply being "switch an option on".

## Mobile: buttons must be reachable and touch-sized

The application is used from phones. For every new or changed screen, check it at **320, 390 and 768 px** — buttons are
where it usually breaks:

- **Rows of action buttons** (page headers with PDF / Edit / Delete, list-row actions) must be allowed to wrap:
  `flex flex-wrap items-center gap-2`, and `sm:shrink-0` instead of a bare `shrink-0` (a non-wrapping `shrink-0` row pushes the
  buttons off the screen and the page scrolls sideways). The same for a header `flex … justify-between` with a button on the
  right: add `flex-wrap`.
- **List rows** (name on the left, buttons on the right): on narrow screens give the name the whole row and put the buttons
  below (`basis-full sm:flex-1 sm:basis-0` on the text, a `grid grid-flow-col auto-cols-fr gap-2 sm:flex` for the buttons), and
  let long names break with `break-words`. A long path or identifier printed in a paragraph also needs `break-words`.
- **Primary actions in a form/card footer**: full width on mobile (`w-full sm:w-auto`), stacked, with the dangerous one on top
  (`flex-col-reverse sm:flex-row`).
- **A `grid` without `grid-cols-*`** has an implicit `auto` column that grows to its widest child (a long document title, a
  password input). Give it `grid-cols-1` (and `sm:grid-cols-2`…).
- **Tables** wider than the screen go inside `<div class="overflow-x-auto">`; a card with `overflow-hidden` and a bare table
  *clips* the last column with no way to reach it. Every `.overflow-x-auto` is also made `position: relative` (app.css), because
  an `sr-only` label (absolute) inside a table header otherwise escapes the clipping and widens the whole page.
- **Selects/inputs next to icons** inside `shrink-0` groups need `min-w-0 max-w-full` (and the wrapper `min-w-0`), or they
  overflow at 320 px.
- **Don't push things past the screen edge**: an absolutely positioned child sticking out a few pixels widens the whole page.

Touch target size is handled globally in `assets/styles/app.css` (section «Touch targets», `@media (pointer: coarse)`):
buttons/links with compact padding (`py-1`…`py-2.5`) get `min-height: 2.5rem`; icon buttons and pills (`p-0.5/1/1.5/2`,
`py-0.5`, `h-6…h-9`, header sort buttons, icon-only buttons, and the toolbar buttons of the formula and rich-text editors,
`.fx-tool` and `.rich-btn`, which are sized by their own CSS) get an invisible vertical `::after` hit area. So write compact
buttons normally. The sidebar's entries are 44 px, and a **text link that stands on its own** (no padding class, not inside a `<p>` or
rich text: «Ver todas mis actividades →», a name in a table, a breadcrumb step) gets a 44 px invisible area centred on it. So a row
made of an icon and a link is a `div`, not a `p` (inside a `p` it counts as a link in a sentence and gets nothing). «Has padding» is a
whole `p-`/`px-`/`py-` class: match it with `[class^="p-"], [class*=" p-"]…`, never `[class*="p-"]`, which also catches `gap-3`. A text-only button with no padding at all (`text-xs font-medium text-forest-700`) is not covered: give it
`py-1.5`/`py-2` (`py-2 sm:py-0` when desktop must keep its height). Never set `display` in that section (it would un-hide
`hidden sm:inline-flex` buttons).

**Verify with the audit**, not by eye: `scripts/audit-touch-targets.mjs [width]` visits ~350 screens as admin / management /
quality / teachers in an emulated phone and reports page overflow, controls past the screen edge, and controls under 40 px
grouped by class signature (needs the disposable demo database of `skills/screenshots.md`; it only does GETs). It must report
0 overflows and no signatures at 320, 360, 390 and 768 px. It also counts the sidebar's entries and the text links that stand
alone; run it with `MIN_HEIGHT=44` to check those (the buttons' own minimum stays 40).

## Empty screens: say what to do or what to expect

A list or a screen with nothing in it uses `components/_empty_state.html.twig` (title, hint, optional action), never a bare «No hay…». Word
the hint for who is looking: whoever can create the content gets the way to do it (a link, or a live action); whoever only receives it, what
will appear there and that they have nothing to do. Tell «nothing yet» from «your filter hides it» (and offer to clear the filter).
`tests/Integration/Controller/EmptyScreensTest.php` walks them for each profile, and opens the links they offer.

## «Ayuda»: every screen has its chapter

The header's help link opens the chapter of the manual that explains the current route. The map is `App\Service\ManualLocator::CHAPTERS`
(route or prefix → `chapter#anchor`), the only place to touch: a new screen under an existing prefix inherits its chapter; anything else
needs an entry. `ManualLocatorTest` fails for a screen without a chapter and for a heading renamed in `docs/manual/`. The address is
`APP_MANUAL_URL` (by default the website each release publishes; empty hides the link).

## Dark theme and contrast

`assets/styles/dark.css` (imported from `app.css`) implements the dark theme **without touching the templates**: it inverts the warm
`gray` scale through variables and overrides, class by class, what cannot be inverted (`bg-white`, the light tints `bg-red-50` /
`border-amber-200`…, the dark text on them, and their `hover:` / `focus:` / `has-[:checked]:` variants). It is keyed on
`data-theme-applied="dark"` on `<html>`, which `public/static/theme.js` writes from the `data-theme` (`system|light|dark`) that
`ThemeExtension::ui_theme()` renders from the setting `display.theme` (teacher's own, else the platform's; a locked platform value wins).
Rules to follow:

- **Write templates with the usual Tailwind classes** (`bg-white`, `text-gray-900`, `bg-red-50 text-red-700`…): the dark theme already
  covers them. A **new light-tint class or state variant** (say `hover:bg-sky-50`) needs its dark counterpart in `dark.css`; an element
  with a colour fixed by hand (an inline `style`, an SVG attribute, a `<style>` block, a hex in `app.css`) needs its own override there.
  The sidebar and the standalone pages (login panel, error and maintenance pages) are dark in both themes and are not touched.
- **Specificity:** the overrides live in `@layer utilities` with `:where(...)`, so variants like `hover:bg-gray-50` still beat `bg-white`.
  Tom Select's rules in `app.css` use plain `.ts-…` selectors (and some pages add `!important` in a `<style>`): beat those with
  `html:root[...]` (repeating `:root` does not work: the minifier deduplicates it).
- **The `dark:` variant** (`@custom-variant dark` in `app.css`) follows `data-theme-applied`, not `prefers-color-scheme`: a person who
  chose «Claro» keeps it on a dark device. Prefer the generic classes above; use `dark:` only for something that has no light-theme class.
- **The script is in the head, as a file of its own and with the request's nonce** (`base.html.twig`): the CSP uses `'strict-dynamic'`, which
  ignores `'self'`, so a `<script src>` without a nonce would be reported. It runs before the first paint, so there is no flash of the light theme.
- **Contrast (WCAG 2.1 AA: 4.5:1 for text, 3:1 for large text and for the border of a field).** The palette variables of `app.css`
  (`gray-400…600`, `forest-600`) and the `--dk-*` ones of `dark.css` are chosen to pass; do not lighten the former or darken the latter.
  **Verify with the audit, not by eye:** `THEME=light|dark node scripts/audit-accessibility.mjs` (same setup as the touch audit: a
  disposable demo database, a server at `SHOTS_BASE_URL`, Playwright outside the repo) computes the contrast of every text from the styles
  the browser really applies, and checks accessible names and the structure of each screen. It must report nothing in **both** themes.

## Accessible names: write them in the template

Every control needs a name a screen reader announces. `assets/utils/a11y.js` patches missing ones at run time (a `title` or
`placeholder` becomes the `aria-label`, `<th>` gets `scope`), but it is a safety net for markup generated in many places, not
the way to write a template:

- **Icon-only button or link** (no text inside): `aria-label="{{ KEY|trans(...) }}"` next to the same `title`, never `title` alone
  (touch screens do not show it and screen readers treat it unevenly). On a phone, prefer a short visible word beside the icon.
- **Field with a visible label:** `<label for="x">` and `id="x"` on the control. A label sitting next to a field is not
  associated until it has `for`. Tom Select moves the label's `for` to its own visible input, so the original `<select>` looks
  unlabelled to an audit while the control a person uses is named: judge by the visible one.
- **Field with no room for a label** (a search box, an inline add/rename box): `aria-label`, with a text that says what it is
  («Nombre de la carpeta…»), not an example («ej: Grupo»).
- **Table header:** `<th scope="col">` (or `row`); an empty one gets an `sr-only` text.
- **Hidden file input behind a dropzone:** `aria-label` with the dropzone's hint.
- **Audit:** crawl the demo with `assets/utils/a11y.js` blocked (Playwright `route` that answers an empty module) and list what
  is still unnamed; the Symfony debug toolbar's tables and `aria-hidden` overlays are expected noise.

## Charts: lines in SVG, text and points in HTML

The indicator chart (`quality/indicator.html.twig`, geometry in `IndicatorBoardBuilder::chart()`) is an SVG of **lines only**
(`preserveAspectRatio="none"`, `vector-effect="non-scaling-stroke"`) with the axis, points, values and period names laid over
it as HTML positioned by percentage. Text inside a stretched SVG would be squashed or blown up with the width. Colour never
carries a meaning alone: the status is also in the periods list and in the point's `title`. On a narrow screen the chart gets
a minimum width proportional to its number of periods inside an `overflow-x-auto` wrapper (the grid cell needs `min-w-0`, or the
whole page scrolls instead).

## Non-working days in date pickers

There's no date-picker library: everything is a native `<input type="date">`,
which doesn't allow disabling individual days in the browser's native dropdown.
The adopted pattern: when a non-working date is picked (weekend or a holiday
declared in `NonWorkingDay`), the Stimulus controller reverts to the last valid
value with a warning, and the server **always** validates authoritatively on
submit (via `NonWorkingDayChecker`) — never rely on client-side validation alone
for this. Shared logic lives in `assets/utils/non_working_days.js`
(`isNonWorkingDate`/`countSchoolDays`/`addSchoolDays`), consumed by
`non_working_day_controller.js`.
