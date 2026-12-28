# ÁTICA Calidad — Document model JSON format (`atica-modelo`)

Complete specification of the JSON file that **Modelos de documento → Exportar → JSON** produces and
**Importar** accepts. It is written so that a person *or an AI agent* can

- **read** an exported file and know exactly what the model asks of whoever fills it in, and
- **write** a valid file from scratch (for example, converting an existing paper form, Word document or
  spreadsheet into a model) that the application imports without errors.

Everything in this document was checked against the application's source (`FormDefinition`,
`FormDefinitionNormalizer`, `FormLayout`, `FormModelPorter`, `FormExpression`, `FormConditions`,
`FormResolver`) and the examples marked as *valid* are imported by an automated test
(`tests/Integration/Service/ModelJsonSpecExamplesTest.php`) every time the test suite runs, so they cannot
drift from the code.

> **Language of the content.** The application's users write in Spanish: labels, titles, help texts,
> options and messages inside the file should be in Spanish. The *structure* (property names, the values
> of `type`, `mode`, `fieldType`…) is fixed and in English, and the **tokens of the page header and footer**
> (`{centro}`, `{pagina}`…) are Spanish words, exactly as listed in §10.

---

## 1. The file

A UTF-8 JSON document. The application exports it pretty-printed with unescaped Unicode and slashes; any
valid JSON is accepted. Upload limits: the file name must end in `.json` and its size must be at most
**8,000,000 bytes**.

```json
{
  "format": "atica-modelo",
  "version": 1,
  "name": "Programación didáctica (FP)",
  "code": "MD850201",
  "definition": { }
}
```

| Property | Type | Required | Meaning |
|---|---|---|---|
| `format` | string | **yes** | Must be exactly `"atica-modelo"`. Anything else is rejected. |
| `version` | integer | no | Version of this envelope. Currently `1`. Ignored on import. |
| `name` | string | recommended | The model's name (the name of its document in the document tree). When missing, the model is called `Modelo`. The person importing may type another name, which wins. |
| `code` | string \| null | no | The document code printed in the PDF header (for example `MD850201`). Optional. |
| `definition` | object | **yes** | The model itself (§3). A file without it is rejected. |

An invalid file (wrong `format`, no `definition`, not JSON, not an object) is rejected with a generic
error. A *valid* file never fails halfway: whatever is wrong inside the definition is **cleaned silently**
(see §2.4) and what cannot work is reported afterwards as *problems* that prevent the draft from being
sent to review (§12).

### What an import does

- It creates a **new model with a new draft**; it never touches existing models.
- It is cleaned by the same code that cleans what the browser editor saves (§2.4).
- The model is **not published**: someone must open it, fix any problem listed and press *Guardar como
  nueva revisión* (and, if the folder demands it, have it approved).
- Things that belong to the centre, not to the model, do **not** travel (see §11).

---

## 2. Conventions used throughout

### 2.1 Keys

Every section, block, table column, fixed row, choice option, rule and approval step has a **`key`**: a
lowercase UUID in the canonical 8-4-4-4-12 form, e.g. `01a24be5-ba82-779f-8fb9-3df73435ce76`. Any UUID
version is fine; the application generates UUIDv7.

- Keys are **how things refer to each other**: formulas, conditions, repeated sections, relations, totals
  and the filled-in data all use keys, never titles or positions.
- A key that is **missing, malformed or repeated** inside the file is replaced by a new random one on
  import. That is harmless *unless something else refers to it*: a formula or condition that mentions a
  replaced key then points at nothing. **Always give every referenced element a valid, unique key.**
- Keys must be unique across the whole definition (sections, blocks, columns, options, rows and rules
  share one namespace).
- Generate keys yourself (any UUID generator). Use a **new** UUID for every element; do not reuse the
  ones of an exported file when creating a different model.

### 2.2 Internal names (`name`)

Fields, tables and table columns may have a **`name`**: a short identifier **other models** use to find
this data (a table of deliveries of another model reads a field of this one by its name, §5.5). It is
optional and has nothing to do with the label shown to people.

- Allowed characters: lowercase letters `a-z`, digits, `_` and `.`. Anything else becomes `_`; leading and
  trailing `_`/`.` are removed. Maximum **60** characters. Examples: `horas_previstas`, `temporalizacion`.
- A name must be **unique within the model** (a repeated name is a *problem*, §12).
- Give a name to every field, table or column that another model will have to read. An empty string means
  "no name".

### 2.3 Text

| Kind | Used by | What is kept |
|---|---|---|
| **Plain text** | `title`, `label`, `help`, option labels, rule messages, row labels, step names | All HTML tags are stripped, the text is trimmed, then cut to the maximum length. Do not put markup here. |
| **Rich text** | `html` of a text block (§5.1) | Sanitised HTML (§5.1.1). Maximum input 50,000 characters. |
| **Header/footer HTML** | `layout.header`, `layout.footer`, `layout.firstHeader` | Sanitised HTML with tables and inline styles (§10.3). Maximum input 100,000 characters. |

Plain texts may contain **references** `{{label|reference}}` that are replaced with data when the document
is displayed (§7). They are kept verbatim by the cleaning.

### 2.4 What "cleaning" does to your file

On import the definition passes through the normaliser, which is the reference for every rule below:

1. **Unknown properties are dropped.** Only the properties documented here survive.
2. **Wrong types are corrected**, not rejected: an unknown `fieldType` becomes `"short"`, an unknown table
   `mode` becomes `"free"`, an unknown text `mode` becomes `"fixed"`, a non-boolean flag becomes its default.
3. **Properties that make no sense for a type are emptied** (for example `min` on a text field becomes
   `null`, `formula` on a non-calculated field becomes `""`).
4. **Limits are enforced** by truncating or discarding the excess (table in §2.5).
5. Rich and layout HTML are sanitised; plain text has its tags stripped.
6. Missing/invalid/repeated keys are regenerated.
7. The approval chain (`approval`) is **discarded** (§11).

Because the cleaning is silent, a generator should produce a file that is *already* clean and then verify
the result by importing it (or by running the checks of §12 itself).

### 2.5 Limits

| What | Limit |
|---|---|
| Section nesting depth | 6 levels (deeper sections are dropped) |
| Sections in total | 300 |
| Blocks in total (text + field + table, not counting derived foot totals) | 2,000 |
| Columns per table | 40 (extra ones dropped) |
| Options per choice field | 100 |
| Fixed rows per table | 200 |
| Consistency rules | 100 |
| Approval steps | 10 (never imported anyway) |
| `title`, `label`, `name` of a step, row label, option label | 255 characters (row labels 500) |
| `help` | 1,000 characters |
| Formula (`formula`, `totalFormula`, rule `expr`) | 1,000 characters |
| Rule `message` | 500 characters |
| Condition `value` | 255 characters |
| `unit` | 20 characters |
| `lowLabel`, `highLabel` of a scale | 60 characters |
| `name` (internal) | 60 characters |
| Rich text `html` | 50,000 characters |
| Layout HTML | 100,000 characters |

---

## 3. The definition object

```json
{
  "version": 1,
  "sections": [ ],
  "rules": [ ],
  "layout": { }
}
```

| Property | Type | Meaning |
|---|---|---|
| `version` | integer | Always `1`. |
| `sections` | array of Section | The content, in reading order (§4). An empty list is a *problem* (`empty`). |
| `rules` | array of Rule | Consistency rules that block (or warn about) delivery (§9). Default `[]`. |
| `layout` | object | Page layout: header, footer, first-page header, orientation, font scale, margins (§10). Default: all standard. |
| `approval` | — | **Never write it.** Approval steps name profiles of one centre; the importer drops it (§11). |

---

## 4. Sections

```json
{
  "key": "…uuid…",
  "title": "Datos del módulo",
  "numbered": true,
  "help": "",
  "repeat": null,
  "numberCopies": true,
  "visibleIf": null,
  "blocks": [ ],
  "children": [ ]
}
```

| Property | Type | Default | Meaning |
|---|---|---|---|
| `key` | uuid | generated | §2.1 |
| `title` | string ≤255 | `""` | Heading of the section. **Required in practice**: an empty title is a *problem* (`section_without_title`). May contain `{{…}}` references (§7). |
| `numbered` | boolean | `true` | The section is numbered hierarchically (1, 1.1, 1.2…) in screen and PDF. `false` also stops numbering its descendants. |
| `help` | string ≤1000 | `""` | Explanatory text shown under the title when filling in (not printed). |
| `repeat` | object \| null | `null` | Makes the section repeat (§4.1). |
| `numberCopies` | boolean | `true` | When repeating, number the copies (2.1, 2.2…). |
| `visibleIf` | Condition \| null | `null` | The section is shown only when the condition holds (§8). |
| `blocks` | array of Block | `[]` | The section's own content (§5), in order. |
| `children` | array of Section | `[]` | Sub-sections, shown after the blocks, up to depth 6. |

### 4.1 Repetition (`repeat`)

`repeat` is `null` (does not repeat) or an object whose `mode` picks one of four forms. Anything that does not
match one of them becomes `null`.

| `mode` | Extra properties | One copy… |
|---|---|---|
| `"manual"` | `min` (integer 0–100, default 0), `max` (integer 0–100; `0` means 100; always ≥ `min`) | …as the person filling in decides to add, between `min` and `max`. |
| `"field"` | `field`: key of a **number** field | …per unit of that number (a *problem* `repeat_field_invalid` if it is not a number field). |
| `"table"` | `table`: key of a table | …per row of that table. The title can use `{{…\|row:COLUMNKEY}}` to name the row (§7). `repeat_table_invalid` if the table does not exist; `repeat_inside_itself` if the table is inside the section. |
| `"list"` | `listPath`: array of strings (§5.3.2), `own`: boolean (default `true`) | …per active leaf item of a list of the centre's catalogue (for example one per subject). With `own: true` only the items associated with whoever delivers. A missing/unknown list is a *problem* (`repeat_list_invalid`). |

A table of deliveries (§5.5) can also drive a repeated section (`mode: "table"`); the table must then be
outside any repeating section.

---

## 5. Blocks

Every block has a `type`: `"text"`, `"field"` or `"table"`. An unknown `type` drops the block. All three
types share:

| Property | Type | Default | Meaning |
|---|---|---|---|
| `key` | uuid | generated | §2.1 |
| `type` | string | — | `text`, `field` or `table`. |
| `help` | string ≤1000 | `""` | Help text shown when filling in (not printed). |
| `visibleIf` | Condition \| null | `null` | §8. |

### 5.1 Text blocks (`type: "text"`)

```json
{ "key": "…", "type": "text", "mode": "fixed", "label": "", "html": "<p>Texto fijo.</p>", "required": false, "help": "", "visibleIf": null }
```

| Property | Type | Meaning |
|---|---|---|
| `mode` | `"fixed"` \| `"starter"` \| `"fill"` | `fixed`: printed as is, nobody edits it. `starter`: a starting text that whoever fills in adapts. `fill`: an empty rich-text box to write in (`html` is forced to `""`). Default `fixed`. |
| `label` | string ≤255 | Caption of the box. **Required when `mode` is `fill`** (`text_without_label` problem). |
| `html` | rich text | The content (§5.1.1). Empty for `fill`. |
| `required` | boolean | Only for `starter` and `fill`; forced `false` for `fixed`. |

#### 5.1.1 Rich text (`html` of a text block, and long-text answers)

Allowed elements: `p`, `br`, `strong`, `b`, `em`, `i`, `u`, `ol`, `ul`, `li`, `h2`, `h3`, `blockquote`, and
`a` with `href` only (schemes `http`, `https`, `mailto`; the application adds `rel="noopener noreferrer"`).
`style` is accepted only on `p`, `h2`, `h3`, `blockquote`, `li`, and only as `text-align: left|center|right|justify`.
`class` and `id` are removed. Everything else (scripts, images, tables, inline styles) is stripped.

### 5.2 Field blocks (`type: "field"`)

A **field** holds one value of the document.

```json
{
  "key": "…", "type": "field", "name": "horas_totales",
  "label": "Duración del módulo (horas)", "fieldType": "number",
  "required": true, "options": [], "list": "", "min": null, "max": null, "maxDecimals": 0, "unit": "h",
  "formula": "", "decimals": 0, "relTable": "", "relLabel": "", "multiple": false,
  "total": "", "totalDecimals": 2, "points": 0, "lowLabel": "", "highLabel": "",
  "maxFiles": 0, "printPages": false, "help": "", "visibleIf": null
}
```

You only need to write the properties that matter for the chosen `fieldType`; the rest take the defaults
shown. `name` (§2.2) and `help` apply to every field.

| Property | Type | Default | Applies to | Meaning |
|---|---|---|---|---|
| `fieldType` | string | `"short"` | all | One of the types of §5.2.1. |
| `label` | string ≤255 | `""` | all | The question or caption. **Required** (`field_without_label`). |
| `required` | boolean | `false` | all but `calculated` | Must be filled in to deliver. Always `false` for calculated fields. |
| `options` | array of `{key, label}` | `[]` | `choice`, `multichoice` | The options typed in (up to 100). Each has a unique `key` (uuid) and a `label` ≤255. Ignored when the field takes its options from a list. |
| `list` / `listPath` | uuid / array | `""` | `choice`, `multichoice` | Takes the options from a list of the centre (§5.3.2). **In files, write `listPath`**, never `list`. |
| `min`, `max` | number \| null | `null` | `number` | Allowed range. |
| `maxDecimals` | integer 0–6 \| null | `null` | `number` | `null`: any number of decimals; `0`: whole numbers only; `1`–`6`: at most that many. |
| `unit` | string ≤20 | `""` | `number`, `calculated` | Unit shown after the value (`%`, `h`, `€`…). |
| `formula` | string ≤1000 | `""` | `calculated` | The expression (§6). Required for calculated fields (`formula_missing`). |
| `decimals` | integer 0–6 | `2` | `calculated` | Decimals shown for the result. |
| `relTable`, `relLabel` | uuid | `""` | `relation` (columns only) | Key of the table whose rows can be picked and key of its column that names them. |
| `multiple` | boolean | `false` | `relation` | Several rows can be picked. |
| `points` | integer 3–10 | `5` | `scale` | Number of points. |
| `lowLabel`, `highLabel` | string ≤60 | `""` | `scale` | Words for the two ends (for example `Nada` … `Mucho`). |
| `maxFiles` | integer 1–10 | `5` | `attachment` | Files the field accepts. |
| `printPages` | boolean | `false` | `attachment` | Also append the pages of attached PDFs to the delivered PDF. |
| `total`, `totalDecimals` | — | `""`, `2` | table columns | See §5.4.3 (they are meaningful in columns, not in free fields). |

#### 5.2.1 Field types

| `fieldType` | Value | Notes |
|---|---|---|
| `short` | single-line text | |
| `long` | rich text (bold, italic, lists, links) | In a table cell it is plain text. |
| `number` | number | Range, decimals, unit. Usable in sums, formulas, repetition counts. |
| `date` | date | |
| `time` | time | |
| `bool` | yes / no | |
| `choice` | one option | Options typed in or from a list. At least one option or a list is required (`choice_without_options`). |
| `multichoice` | several options | Same. |
| `calculated` | computed from a formula (§6) | Never typed in. |
| `relation` | picks rows of another table | **Table columns only** (§5.4.2). |
| `scale` | a rating from 1 to `points` | Counts as a number in formulas and totals (its average is meaningful). |
| `attachment` | files | **Blocks only**, never a table cell (becomes `short` in a column). |

Numeric types (usable in `sum`, `avg`, totals and `[f:…]` arithmetic): `number`, `calculated`, `scale`.

### 5.3 Options and lists

#### 5.3.1 Typed options

```json
"options": [
  { "key": "7e0c9b1a-3a1f-4c6e-8b52-9d7d1c5a1001", "label": "Suficiente" },
  { "key": "7e0c9b1a-3a1f-4c6e-8b52-9d7d1c5a1002", "label": "Insuficiente" }
]
```

The **stored answer is the option's `key`**, not its label. Conditions (§8) and formulas that compare a
choice must therefore use the option `key`.

#### 5.3.2 Options from a list of the centre (`listPath`)

The centre's catalogue (Responsabilidades) holds lists: trees of named items (`Departamento › Informática`,
`Enseñanza › Formación Profesional › DAM › 1º DAM`). A choice field, a fixed table's rows or a repeated
section can take their entries **from the leaf items under a list item**, always up to date.

In the file the item is identified **not by id (ids belong to one centre) but by the names that lead to it
from the list's root**:

```json
"listPath": ["Departamento"]
```
```json
"listPath": ["Enseñanza", "Formación Profesional"]
```

- On import each path is looked up by name in the destination centre. If found, the field uses that list
  and its `options` are emptied. If **not** found, the field is left **without options and without list**
  and its label is reported to the person importing as "unlinked": it cannot be delivered until someone
  picks a list or types options.
- Because the destination catalogue is unknown to you, **either** use `listPath` only when you know the
  list exists in the target centre **or** type the options explicitly in `options` and omit `listPath`.
- Never write `list` or `items` in a file; they are ids of another centre and are discarded.

### 5.4 Table blocks (`type: "table"`)

A **table** is a grid of cells; each column is typed like a field.

```json
{
  "key": "…", "type": "table", "name": "temporalizacion", "label": "Relación de unidades didácticas",
  "mode": "free", "rowHeader": "", "columns": [ ], "rows": [ ],
  "minRows": 1, "maxRows": 0, "help": "", "visibleIf": null
}
```

| Property | Type | Default | Meaning |
|---|---|---|---|
| `name` | string | `""` | Internal name (§2.2). Needed if a table of deliveries of another model is to read this table's rows (§5.5.2). |
| `label` | string ≤255 | `""` | Title of the table. |
| `mode` | string | `"free"` | `free`, `fixed`, `counted`, `matrix`, `delivered` (below). Unknown → `free`. |
| `rowHeader` | string ≤255 | `""` | Heading of the first column when rows have names (fixed / counted / delivered tables). |
| `columns` | array of Column | `[]` | §5.4.1. A table with no columns is a *problem* (except `matrix` and `delivered`). |
| `rows` | array | `[]` | Only for `fixed` tables with typed rows (below). Always `[]` otherwise. |
| `minRows`, `maxRows` | integer | `0`, `0` | `free`: minimum / maximum number of rows (`maxRows: 0` = no limit). `counted`: `maxRows` caps the rows (default and ceiling 100). Other modes: ignored (`0`). |

#### Modes

**`free`** — the person adds and removes rows. Use for lists of variable length (units, meetings, actions).

**`fixed`** — the rows are given. Either:
- typed in the model: `"rows": [ { "key": "…uuid…", "label": "Texto de la fila" } ]` (up to 200, `label` ≤500), or
- one row per leaf item of a catalogue list: write **`rowsListPath`** (array of names, §5.3.2) and optionally
  `"rowsOwn": true|false` (default `true`: only the items associated with whoever delivers). In a file write
  `rowsListPath`, never `rowsList`.

A fixed table with neither is a *problem* (`fixed_table_without_rows`). The first column shows the row label
under `rowHeader`.

**`counted`** — as many rows as a number field says: `"rowsField": "<key of a number field>"`, capped by
`maxRows` (≤100). The field must exist and be of type `number` (`counted_table_invalid`).

**`matrix`** — a double-entry table: rows are the rows of one table, columns the rows of another. Properties:
`rowTable`, `rowLabel`, `colTable`, `colLabel` (keys: the two tables and, in each, the column that names its
rows), and `cell` (a field description such as `{ "label": "", "fieldType": "number" }`; cells can only be
`number`, `short`, `long`, `date`, `time`, `bool`). `columns` is forced `[]`. The two tables must differ from
each other and from this table (`matrix_invalid`).

**`delivered`** — one row per delivery of another activity; §5.5.

#### 5.4.1 Columns

A column is typed like a field. Its keys:

```json
{
  "key": "…", "name": "horas", "label": "Horas", "fieldType": "number",
  "required": false, "options": [], "listPath": null, "min": null, "max": null, "maxDecimals": 0, "unit": "",
  "formula": "", "decimals": 0, "relTable": "", "relLabel": "", "multiple": false,
  "total": "sum", "totalName": "horas_previstas", "totalFormula": "", "totalDecimals": 2, "totalKey": "…uuid…",
  "points": 0, "lowLabel": "", "highLabel": "", "maxFiles": 0, "printPages": false
}
```

- `key`, `name`, `label` (≤255, **required**: `column_without_label`), `fieldType` and the type-specific
  properties of §5.2 behave exactly as for fields. `attachment` is not allowed in a column (becomes `short`).
- A `calculated` column's `formula` uses `[r:COLUMNKEY]` for cells of the same row (§6).
- A `relation` column picks rows of another table: `relTable` (table key) and `relLabel` (key of the column
  of that table that gives the row's name); the target must exist and not be a `matrix` (`relation_invalid`).
- In a `matrix` table, `columns` is ignored.

#### 5.4.2 Relation columns

Example: table *Reuniones* with a column «Departamentos implicados» of type `relation`, `relTable` = key of
the table *Departamentos*, `relLabel` = key of its column «Nombre». The answer is the chosen row(s).

#### 5.4.3 Totals at the foot of a column

A numeric column (`number`, `calculated`, `scale`) can show a total under it:

| Property | Meaning |
|---|---|
| `total` | `""` (none), `sum`, `avg`, `min`, `max`, `count` (counts **filled** cells, not rows), or `custom`. Ignored on non-numeric columns. |
| `totalDecimals` | 0–6; decimals of an `avg`. Default 2 (or the column's own `decimals` when calculated). |
| `totalName` | ≤255 chars. If non-empty, the total is also **a field of the whole document** with this label (see below). |
| `totalFormula` | For `total: "custom"`: an expression over the whole table (§6), e.g. `sum([t:TABLE.PASSED]) / sum([t:TABLE.EVALUATED]) * 100`. A custom total is always a field. |
| `totalKey` | uuid. **Required whenever `totalName` is set or `total` is `custom`**, so that formulas elsewhere can refer to the total as `[f:TOTALKEY]`. Otherwise `""`. |

**Derived "foot" fields.** When a column has a named (or custom) total, the application derives a hidden
calculated field with key `totalKey` and the formula `fn([t:TABLE.COLUMN])` (or `totalFormula`). In the
**exported** file you will see it as an extra block `{ "type": "field", "foot": true, … }` right after the
table. **When writing a file, do not write `foot` blocks**: they are discarded on import and regenerated from
the column. Just give the column `totalName`/`totalFormula` and a `totalKey`, and refer to `[f:totalKey]`.

### 5.5 Tables of deliveries (`mode: "delivered"`)

A table whose rows come **from the filled-in documents of another model**, read by the server when the
document is opened and frozen when it is delivered. This is how a *revision* reads the units of a
*programming*, or a *department report* reads the *revisions* of its subjects.

```json
{
  "key": "…", "type": "table", "name": "", "label": "Revisión de las materias", "mode": "delivered",
  "rowHeader": "Módulo y grupo",
  "sourceModel": "Revisión de la programación didáctica (FP)",
  "sourceScope": "own", "sourceTable": "", "showStatus": true, "onlySections": false,
  "columns": [
    { "key": "…", "label": "Desarrollo (%)", "fieldType": "number", "sourceField": "pct_desarrollo",
      "displayDecimals": 1, "total": "avg", "totalName": "media_desarrollo", "totalKey": "…" },
    { "key": "…", "label": "Valoración", "fieldType": "long", "sourceField": "" }
  ]
}
```

| Property | Meaning |
|---|---|
| `sourceModel` | The model whose deliveries are read. **In a file: the model's *title* (its `name`)**, a string. The importer looks the title up (case-insensitive, trimmed) among the destination centre's models, **whatever their state**; if none matches, the table is left without a model, reported to the person importing and flagged `delivered_without_model` until someone picks one. A match is not enough to be sendable: the source model must also have a **revision in force** (`delivered_model_gone` otherwise). |
| `sourceScope` | Which deliveries: `own` (those of the elements associated with whoever delivers, e.g. the head of a department sees her department's subjects; default), `all` (every delivery of the source activity), `same` (only the delivery of the *same element* as this document: a review of "1º DAM › Programación" reads the programming of "1º DAM › Programación"). |
| `sourceTable` | Optional. The **internal name** (`name`) of a table of the source model: the table then has **one row per row of that table in each delivery** (a column "Unidad" for each unit of each subject), the first column naming the delivery it came from. Empty: **one row per delivery**. A named table that does not exist in the source model is a problem (`delivered_table_gone`). |
| `showStatus` | `true` (default): an extra column with each delivery's state (delivered / draft / not started, approved / pending / rejected). |
| `onlySections` | `false` (default). `true`: the table is not drawn, only the sections that repeat by it (§4.1) are. |
| `rowHeader` | Heading of the first column (the delivery's name). |
| `rows` | Always `[]`: the rows come from each document's data, never from the model. |
| `columns` | Mixed: **columns that read** (`sourceField` set) and **own columns** (`sourceField` empty, typed in by whoever fills the document, e.g. an assessment). |

A **reading column** (`sourceField` non-empty) is read-only. Its `sourceField` is:
- with `sourceTable` empty: the **internal name of a document-level field** of the source model (not inside a
  table or a repeating section; named foot totals count); `fieldType` must be one of `number`, `short`, `long`,
  `date`, `time`, `bool` (anything else becomes `short`, and choices arrive as their label text);
- with `sourceTable`: the **internal name of a column** of that source table.

A reading column ignores `required`, `options`, `list`, `min`, `max`, `maxDecimals`; keeps `label`, `unit`,
`total*` and may set `displayDecimals` (0–6 or `null`: numbers read are shown with that many decimals).
`sourceValue` (optional, only with `sourceTable` empty): makes the column read the delivery **of one value
of a list the source splits by** (for example `Evaluación › 1ª`): the table then has one row per delivery
*without* that list and one column per value. In a file write it as the **path string** of the value, items
joined by ` › ` (space, U+203A, space), e.g. `"Evaluación › 1ª"`; the importer resolves it in the destination
catalogue (an unknown path leaves the column reading "each row" and is reported). If any column has
`sourceValue`, **all** reading columns must (`delivered_values_mixed`), and all from the same list
(`delivered_values_lists`).

Rules: a table of deliveries cannot be inside a repeating section (`delivered_in_repeat`); two models cannot
read each other's deliveries, directly or through others (`delivered_cycle`); the source model needs a revision
in force *in the destination centre* for the checks of §12 to pass, which usually means importing the
source model first, publishing it, then importing this one (importing in the other order leaves the table
unlinked: pick the model in the editor afterwards).

---

## 6. Formulas

Used in `calculated` fields and columns (`formula`), custom totals (`totalFormula`) and consistency rules
(`expr`). A small closed language: **no variables, loops or scripting**.

```
expr    := or;     or  := and ('||' and)*;     and := cmp ('&&' cmp)*
cmp     := add (('=' | '!=' | '<' | '<=' | '>' | '>=') add)?
add     := mul (('+' | '-') mul)*;   mul := unary (('*' | '/') unary)*
unary   := ('-' | '!') unary | primary
primary := number | "text" | true | false | [reference] | name '(' [expr (';' expr)*] ')' | '(' expr ')'
```

- Numbers use `.` as decimal separator; texts use **double quotes**; function arguments are separated by
  **semicolons** (`;`), not commas.
- Operators: `+ - * /`, comparison `= != < <= > >=` (a single `=` compares), logic `&& || !`.

### 6.1 References `[kind:path]` — always by key

| Reference | Value |
|---|---|
| `[f:FIELDKEY]` | A field of the document (including derived foot totals by their `totalKey`). |
| `[t:TABLEKEY.COLUMNKEY]` | **The list** of the values of a column of a table (all rows). |
| `[r:COLUMNKEY]` | The cell of that column **in the row being calculated** (only inside a calculated column of the same table). |
| `[o:COLUMNKEY]` | A column of the row a repeated section's copy comes from (copies of a section repeated by a table). |
| `[c:SECTIONKEY.f:FIELDKEY]` | The list of values of a field across **every copy** of a repeating section. |
| `[c:SECTIONKEY.t:TABLEKEY.COLUMNKEY]` | Likewise for a table column across the copies. |
| `[m:MATRIXKEY]`, `[m:MATRIXKEY.rows]`, `[m:MATRIXKEY.cols]` | The cells of a double-entry table, or the row sums / column sums. |

A reference to something that does not exist is a *problem* (`formula_ref_missing`); a calculated value that
depends on itself, however indirectly, is `formula_cycle`.

### 6.2 Functions

| Function | Meaning |
|---|---|
| `sum(list)`, `avg(list)`, `min(list)`, `max(list)` | Over a list (`[t:…]`, `[c:…]`); empty cells are ignored. `sum` of nothing is `0`; `avg`/`min`/`max` of nothing is empty. |
| `count(list)` | How many **filled** (non-empty) items. |
| `count_if(list; "op"; value)` | How many items satisfy `op` (`"="`, `"!="`, `"<"`, `"<="`, `">"`, `">="`) against `value`. |
| `pct_if(list; "op"; value)` | Percentage (0–100) of the items that satisfy it; empty if the list is empty. |
| `if(cond; a; b)` | `a` if `cond` is true, else `b` (an empty condition is false). |
| `round(x; decimals)` | Rounds half away from zero. |
| `abs(x)` | Absolute value. |
| `empty(x)` | `true` if `x` has no value. |

### 6.3 Empty values

*Empty is contagious in arithmetic*: `a + b` with an empty `a` has no value (and an empty result shows as
nothing, never as `0`). **Division by zero has no value.** In a comparison an empty operand makes it **false**.
A value that is a number, text, boolean, list or nothing is the result.

Percent example: `[f:ABC] / [f:DEF] * 100`. Hours left: `[f:HOURS] - [f:TOTALKEY]`. A weighted pass rate:
`sum([t:TABLE.PASSED]) / sum([t:TABLE.EVALUATED]) * 100`.

---

## 7. References in text: `{{label|reference}}`

Section `title`, block `label` and rich-text `html` may contain `{{ … }}` placeholders replaced by data when
the document is shown. **Only what follows the last `|` counts**; the text before it is a human-readable
label (the editor writes `{{Unidad|row:COLUMNKEY}}`). The reference is one of:

| Reference | Value |
|---|---|
| `copy.number` | The copy's number (1, 2, 3…) in a repeating section. |
| `copy.total` | How many copies there are. |
| `copy.label` | The name of the item/delivery the copy is for (sections repeated by a list or by a table of deliveries). |
| `row:COLUMNKEY` | The value of that column in the table row the copy comes from (section repeated by a table). |
| `f:FIELDKEY` | A field of the document. |
| `ctx:centre`, `ctx:year`, `ctx:activity`, `ctx:slot`, `ctx:date` | The centre's name, the academic year, the activity's title, the element being delivered, today's date. |

Example title: `"Unidad {{Nº|row:6f2c…}}. {{Unidad|row:9d41…}}"`. An unresolved reference renders empty.

---

## 8. Conditions (`visibleIf`)

Show a section or block only when another field has a given state.

```json
"visibleIf": { "field": "…key of a field…", "op": "eq", "value": "…" }
```

| `op` | True when the field… | `value` |
|---|---|---|
| `filled` | has any value | ignored |
| `empty` | has no value | ignored |
| `true` / `false` | is a boolean `true` / `false` | ignored |
| `eq` / `neq` | equals / differs from `value` (compared as text; for a multiple-choice field, `eq` means "includes") | text ≤255. **For a choice field use the option's `key`**. |

`field` must be the key of a **field block**. An unknown `op` or a malformed `field` makes the condition
`null` (always visible). A condition on a field that does not exist is a *problem* (`condition_field_missing`).

---

## 9. Consistency rules (`rules`)

```json
{ "key": "…", "expr": "[f:HORAS] >= [f:TOTAL]", "message": "Las horas de las unidades no pueden superar la duración del módulo.", "severity": "block" }
```

| Property | Meaning |
|---|---|
| `expr` | A formula (§6) that must be **true** for the document to be considered coherent. |
| `message` | The notice shown when it is false. **Required** (`rule_without_message`). Plain text ≤500, in Spanish. |
| `severity` | `"block"`: the document cannot be delivered while it is false. `"warning"` (default for anything else): shown but does not block. |

Up to 100 rules.

---

## 10. Page layout (`layout`)

The layout belongs to the **model**, is versioned with each revision, and is exported and imported with it.

```json
"layout": {
  "header": null,
  "footer": null,
  "firstHeader": null,
  "orientation": "portrait",
  "fontScale": 100,
  "margins": null
}
```

| Property | Type | Default | Meaning |
|---|---|---|---|
| `header` | HTML \| null | `null` | Running header of every page. **`null` = use the centre's (or the platform's) default header**, which is what most models want. |
| `footer` | HTML \| null | `null` | Running footer. `null` = the centre's default. |
| `firstHeader` | HTML \| null | `null` | A different header for the first page only. `null` = same as `header`. |
| `orientation` | `"portrait"` \| `"landscape"` | `"portrait"` | Page orientation of the generated PDF/Word/ODT: vertical (default) or apaisado. Anything else → `portrait`. |
| `fontScale` | integer 50–150 | `100` | Size of the document body in percent (header and footer do not scale). |
| `margins` | object \| null | `null` | `{ "top": mm, "right": mm, "bottom": mm, "left": mm }`, each 5–40 (clamped). **All four must be present numbers, otherwise the whole object becomes `null`** (the centre's margins apply). |

A header, footer or first header that has no visible text and no table is stored as `null`. **To keep the
defaults, leave `null`** (do not write an empty string or empty paragraph).

### 10.1 Tokens

Inside header/footer HTML, `{token}` stands for data known when the file is generated:

| Token | Value |
|---|---|
| `{centro}` | The centre's name |
| `{localidad}` | The centre's town |
| `{logo}` | The centre's logo (an image; empty if none) |
| `{logo2}` | The education authority's logo (an image; empty if none) |
| `{pagina}`, `{paginas}` | Current page number and total pages |
| `{codigo}` | The model's code (the file's `code`) |
| `{titulo}` | The model's title |
| `{revision}` | Revision number |
| `{fecha_revision}` | Date of the revision |
| `{fecha_aprobacion}` | Date of approval |
| `{preparado_por}` | Who sent the revision |
| `{revisado_por}` | Who checked the revision before it was approved (only documents written in the application; empty if nobody was asked, or until they confirm it) |
| `{fecha_revisado}` | When they confirmed it |
| `{aprobado_por}` | Who approved the revision (empty while it is pending, or if nobody has to) |

### 10.2 The default header and footer

When `header`/`footer` are `null` the application uses its own, a bordered table: left logo, centre name and
town, authority logo; below it the title; and in the last row the code, `REV: {revision}` and
`Página {pagina} de {paginas}`. The default footer shows the code on the left and `Fecha: {fecha_revision}` on
the right. Only write your own header/footer if the model needs a different one.

### 10.3 Header/footer HTML

Allowed elements: `table` (with `style`), `colgroup`, `col`, `thead`, `tbody`, `tfoot`, `tr`, `td`/`th`
(with `style`, `colspan`, `rowspan`, `data-colwidth`), `p`, `br`, `strong`, `b`, `em`, `i`, `u`, `s`,
`span` (with `style`). `data-colwidth` is the width of a column in pixels (a comma-separated list on a merged
cell). `style` keeps only these declarations: `text-align`, `vertical-align`, `color`, `background-color`,
`font-size`, `font-weight`, `font-style`, `width`, `min-width`, `height`, `padding`, `border`,
`border-top/bottom/left/right`, `border-collapse`. Anything else is removed.

A minimal custom footer:

```json
"footer": "<table style=\"width: 100%; border-collapse: collapse\"><tbody><tr><td style=\"border: none; padding: 2px\"><p>{codigo}</p></td><td style=\"border: none; padding: 2px; text-align: right\"><p style=\"text-align: right\">Página {pagina} de {paginas}</p></td></tr></tbody></table>"
```

---

## 11. What travels and what does not

| Travels in the file | Does **not** travel |
|---|---|
| Sections, blocks, tables, columns, options, formulas, rules, conditions, repetitions | `approval` (the approval chain: it names profiles of one centre) |
| The **layout**: header, footer, first-page header, orientation, font scale, margins | Revision history, drafts or filled-in documents |
| Catalogue lists, as **names** (`listPath`, `rowsListPath`, `repeat.listPath`) | Ids of the centre's lists (`list`, `rowsList`, `repeat.list`) |
| The source model of a table of deliveries, as the model's **title** (`sourceModel`) | The id of that model |
| A value a column reads, as a **path string** (`sourceValue`) | The id of that list value |

The importer re-links names, titles and paths in the destination centre and reports what it could not link.

---

## 12. Problems that block sending to review

An imported draft can be saved with problems; it cannot be sent to review until they are fixed. A generator
should aim for **none**. Codes (and what triggers them):

| Code | Trigger |
|---|---|
| `empty` | No sections. |
| `section_without_title` | A section with an empty title. |
| `text_without_label` | A `fill` text block without `label`. |
| `field_without_label` | A field without `label`. |
| `choice_without_options` | A `choice`/`multichoice` with neither `options` nor a list. |
| `choice_list_empty` | The linked list has no active items. |
| `table_without_columns` | A table (not `matrix`/`delivered`) with no columns. |
| `column_without_label` | A column without `label`. |
| `fixed_table_without_rows` | A `fixed` table with no `rows` and no list. |
| `counted_table_invalid` | `rowsField` missing or not a `number` field. |
| `name_repeated` | Two fields/tables share an internal `name`. |
| `repeat_field_invalid`, `repeat_table_invalid`, `repeat_list_invalid`, `repeat_inside_itself` | A repetition pointing at a non-number field, a missing table, no list, or something inside itself. |
| `formula_missing`, `formula_invalid`, `formula_ref_missing`, `formula_cycle` | A calculated field/column without formula; unparsable formula; reference to a missing key; circular dependency. |
| `relation_invalid`, `matrix_invalid` | A relation/matrix pointing at tables or columns that do not exist (or equal tables in a matrix). |
| `rule_without_message` | A rule with no `message`. |
| `condition_field_missing` | A `visibleIf` on a field that does not exist. |
| `delivered_without_model`, `delivered_model_gone`, `delivered_without_columns`, `delivered_values_mixed`, `delivered_values_lists`, `delivered_value_gone`, `delivered_field_gone`, `delivered_table_gone`, `delivered_cycle`, `delivered_in_repeat`, `repeat_delivered_nested` | Tables of deliveries (§5.5). |
| `approval_step_without_name`, `approval_step_without_profile`, `approval_profile_missing` | Approval steps (never present in an imported file). |

---

## 13. How to generate a file (procedure for agents)

1. **Understand the source.** List the document's sections and, for each, what is *fixed text*, what is a
   *single answer* (field) and what is a *repeating list or grid* (table). Decide the type of every answer
   (number, date, one option, free text…) from how it is used.
2. **Make the skeleton**: `format`, `name`, `code`, `definition` with `version: 1` and `sections`.
3. **Assign keys**: a fresh UUID for every section, block, column, option, fixed row and rule. Keep a map of
   *what each key stands for* — you will need it for formulas, conditions and repetitions.
4. **Write sections** with `title` always set; numbering `true` unless the source is unnumbered.
5. **Write blocks** with every `label` set. Use `required: true` only for data the document is invalid
   without. Give each choice at least one option (typed) unless you know the list exists in the target centre.
6. **Names**: give an internal `name` to anything another model has to read (typically totals, percentages
   and tables of units). Keep them unique.
7. **Formulas**: write them with the keys of step 3. Remember `;` separators, double-quoted texts and the
   empty-value rules of §6.3. Add `totalKey` to every column with a named or custom total.
8. **Repetition**: if a section must appear once per row of a table, set `repeat: {"mode":"table","table":TABLEKEY}`
   and use `{{…|row:COLUMNKEY}}` in its title.
9. **Layout**: leave `header`, `footer`, `firstHeader` and `margins` as `null` unless the source has its own
   layout; set `orientation` to `"landscape"` for wide tables.
10. **Validate**: import the file (or check it against §12). Fix every reported problem; the importer also
    lists unlinked lists and unsourced tables.

### Common mistakes

- Using a **label** where a **key** is required (formulas, conditions, repetitions) or the **label of a
  choice** where its **option key** is required.
- Writing `foot` blocks, `approval`, `list`, `rowsList`, `items` or any id of another centre.
- Using commas in functions (`sum(a, b)`) instead of semicolons, or single quotes for texts.
- Referencing `[t:…]` with a table key but a *name* for the column (both must be keys).
- Forgetting `totalKey` when naming a total, so `[f:totalKey]` points at nothing.
- Empty `header`/`footer` strings instead of `null`.
- A `delivered` table whose `sourceModel` title does not exist in the destination centre (import the source
  first, publish it, then import this model).

---

## 14. Examples

### 14.1 Minimal valid model

<!-- spec-example: valid -->
```json
{
  "format": "atica-modelo",
  "version": 1,
  "name": "Acta de reunión",
  "code": "MD000001",
  "definition": {
    "version": 1,
    "sections": [
      {
        "key": "00000000-0000-4000-8000-000000000001",
        "title": "Datos de la reunión",
        "numbered": true,
        "help": "",
        "blocks": [
          { "key": "00000000-0000-4000-8000-000000000002", "type": "field", "fieldType": "date", "label": "Fecha de la reunión", "required": true },
          { "key": "00000000-0000-4000-8000-000000000003", "type": "field", "fieldType": "long", "label": "Asuntos tratados", "required": true }
        ]
      }
    ],
    "layout": { "header": null, "footer": null, "firstHeader": null, "orientation": "portrait", "fontScale": 100, "margins": null }
  }
}
```

### 14.2 A fuller model

A programming-style model: choices, a numeric field, a free table with a named total, a calculated field
using that total, a rating scale, a conditional block, a section repeated per table row, a consistency rule
and a landscape layout.

<!-- spec-example: valid -->
```json
{
  "format": "atica-modelo",
  "version": 1,
  "name": "Programación didáctica (ejemplo)",
  "code": "MD850201",
  "definition": {
    "version": 1,
    "sections": [
      {
        "key": "10000000-0000-4000-8000-000000000001",
        "title": "Datos del módulo",
        "numbered": true,
        "help": "Rellena los datos generales.",
        "blocks": [
          { "key": "10000000-0000-4000-8000-000000000011", "type": "field", "name": "modulo", "fieldType": "short", "label": "Módulo", "required": true },
          {
            "key": "10000000-0000-4000-8000-000000000012", "type": "field", "name": "curso", "fieldType": "choice", "label": "Curso", "required": true,
            "options": [
              { "key": "10000000-0000-4000-8000-0000000000a1", "label": "1º" },
              { "key": "10000000-0000-4000-8000-0000000000a2", "label": "2º" }
            ]
          },
          { "key": "10000000-0000-4000-8000-000000000013", "type": "field", "name": "horas_totales", "fieldType": "number", "label": "Duración del módulo (horas)", "required": true, "min": 1, "maxDecimals": 0, "unit": "h" },
          { "key": "10000000-0000-4000-8000-000000000014", "type": "field", "fieldType": "bool", "label": "¿Lleva fase de formación en empresa?" },
          {
            "key": "10000000-0000-4000-8000-000000000015", "type": "field", "fieldType": "long", "label": "Organización de la fase en empresa",
            "visibleIf": { "field": "10000000-0000-4000-8000-000000000014", "op": "true", "value": "" }
          },
          { "key": "10000000-0000-4000-8000-000000000016", "type": "field", "fieldType": "scale", "label": "Dificultad prevista", "points": 5, "lowLabel": "Baja", "highLabel": "Alta" }
        ]
      },
      {
        "key": "10000000-0000-4000-8000-000000000002",
        "title": "Temporalización",
        "numbered": true,
        "blocks": [
          {
            "key": "10000000-0000-4000-8000-000000000021", "type": "table", "name": "temporalizacion", "label": "Relación de unidades didácticas",
            "mode": "free", "minRows": 1, "maxRows": 0, "help": "Una fila por unidad, en el orden en que se imparten.",
            "columns": [
              { "key": "10000000-0000-4000-8000-0000000000b1", "name": "numero", "label": "Nº", "fieldType": "number", "maxDecimals": 0 },
              { "key": "10000000-0000-4000-8000-0000000000b2", "name": "unidad", "label": "Unidad didáctica", "fieldType": "short" },
              {
                "key": "10000000-0000-4000-8000-0000000000b3", "name": "horas", "label": "Horas", "fieldType": "number", "maxDecimals": 0,
                "total": "sum", "totalName": "horas_previstas", "totalKey": "10000000-0000-4000-8000-0000000000c1"
              }
            ]
          },
          {
            "key": "10000000-0000-4000-8000-000000000022", "type": "field", "name": "horas_sin_asignar", "fieldType": "calculated",
            "label": "Horas del módulo sin asignar a ninguna unidad",
            "formula": "[f:10000000-0000-4000-8000-000000000013] - [f:10000000-0000-4000-8000-0000000000c1]", "decimals": 0, "unit": "h"
          }
        ]
      },
      {
        "key": "10000000-0000-4000-8000-000000000003",
        "title": "Unidad {{Nº|row:10000000-0000-4000-8000-0000000000b1}}. {{Unidad|row:10000000-0000-4000-8000-0000000000b2}}",
        "numbered": false,
        "repeat": { "mode": "table", "table": "10000000-0000-4000-8000-000000000021" },
        "blocks": [
          { "key": "10000000-0000-4000-8000-000000000031", "type": "field", "fieldType": "long", "label": "Contenidos" },
          { "key": "10000000-0000-4000-8000-000000000032", "type": "field", "fieldType": "long", "label": "Instrumentos de evaluación" }
        ]
      }
    ],
    "rules": [
      {
        "key": "10000000-0000-4000-8000-0000000000d1",
        "expr": "[f:10000000-0000-4000-8000-0000000000c1] <= [f:10000000-0000-4000-8000-000000000013]",
        "message": "Las horas de las unidades no pueden superar la duración del módulo.",
        "severity": "block"
      }
    ],
    "layout": {
      "header": null,
      "footer": null,
      "firstHeader": null,
      "orientation": "landscape",
      "fontScale": 100,
      "margins": null
    }
  }
}
```

### 14.3 A table of deliveries (importable, needs its source model)

A *revision* whose table reads the rows of the table `temporalizacion` of the model above, for the same
element, with two columns of its own. This file imports, but the table stays without a source until a model
titled exactly like `sourceModel` exists in the destination centre (and, to be sent to review, has a revision in force).

<!-- spec-example: importable -->
```json
{
  "format": "atica-modelo",
  "version": 1,
  "name": "Revisión de la programación (ejemplo)",
  "code": "MD850206",
  "definition": {
    "version": 1,
    "sections": [
      {
        "key": "20000000-0000-4000-8000-000000000001",
        "title": "Cumplimiento de la programación",
        "numbered": true,
        "blocks": [
          {
            "key": "20000000-0000-4000-8000-000000000011", "type": "table", "label": "Unidades didácticas del grupo", "mode": "delivered",
            "rowHeader": "Programación", "sourceModel": "Programación didáctica (ejemplo)", "sourceScope": "same",
            "sourceTable": "temporalizacion", "showStatus": false,
            "columns": [
              { "key": "20000000-0000-4000-8000-0000000000b1", "label": "Unidad didáctica", "fieldType": "short", "sourceField": "unidad" },
              {
                "key": "20000000-0000-4000-8000-0000000000b2", "label": "Horas programadas", "fieldType": "number", "sourceField": "horas",
                "total": "sum", "totalName": "horas_programadas", "totalKey": "20000000-0000-4000-8000-0000000000c1"
              },
              {
                "key": "20000000-0000-4000-8000-0000000000b3", "label": "Horas impartidas", "fieldType": "number", "maxDecimals": 0,
                "total": "sum", "totalName": "horas_impartidas", "totalKey": "20000000-0000-4000-8000-0000000000c2"
              },
              {
                "key": "20000000-0000-4000-8000-0000000000b4", "label": "Temporalización", "fieldType": "choice",
                "options": [
                  { "key": "20000000-0000-4000-8000-0000000000a1", "label": "Excesiva" },
                  { "key": "20000000-0000-4000-8000-0000000000a2", "label": "Suficiente" },
                  { "key": "20000000-0000-4000-8000-0000000000a3", "label": "Insuficiente" }
                ]
              }
            ]
          },
          {
            "key": "20000000-0000-4000-8000-000000000012", "type": "field", "name": "pct_horas", "fieldType": "calculated",
            "label": "Horas impartidas (%)",
            "formula": "[f:20000000-0000-4000-8000-0000000000c2] / [f:20000000-0000-4000-8000-0000000000c1] * 100", "decimals": 1, "unit": "%"
          }
        ]
      }
    ],
    "layout": { "header": null, "footer": null, "firstHeader": null, "orientation": "portrait", "fontScale": 100, "margins": null }
  }
}
```

### 14.4 Own header, footer and margins

The `layout` of a model that brings its own header and footer, a different first-page header, landscape
orientation, a body at 90 % and 15 mm margins (the HTML is escaped as JSON; line breaks are for reading):

<!-- spec-example: layout -->
```json
{
  "header": "<table style=\"width: 100%; border-collapse: collapse\"><tbody><tr><td style=\"border: 1px solid #555555; padding: 4px; text-align: center\"><p style=\"text-align: center\"><strong>{centro} - {localidad}</strong></p></td><td style=\"border: 1px solid #555555; padding: 4px; text-align: center\"><p style=\"text-align: center\">{codigo} · REV {revision}</p></td></tr></tbody></table>",
  "footer": "<table style=\"width: 100%; border-collapse: collapse\"><tbody><tr><td style=\"border: none; padding: 2px\"><p>{titulo}</p></td><td style=\"border: none; padding: 2px; text-align: right\"><p style=\"text-align: right\">Página {pagina} de {paginas}</p></td></tr></tbody></table>",
  "firstHeader": "<table style=\"width: 100%; border-collapse: collapse\"><tbody><tr><td style=\"border: none; padding: 4px; text-align: center\"><p style=\"text-align: center\">{logo}</p></td><td style=\"border: none; padding: 4px; text-align: center\"><p style=\"text-align: center\"><strong>{titulo}</strong></p></td></tr></tbody></table>",
  "orientation": "landscape",
  "fontScale": 90,
  "margins": { "top": 15, "right": 15, "bottom": 15, "left": 15 }
}
```
