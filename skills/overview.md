# ÁTICA Calidad — general orientation

*Read this file when starting any task in this repository, before touching code,
to understand where the change fits and which other `skills/` file to consult
depending on the kind of task.*

Web application (Symfony 8.2 / PHP 8.4+) for document management supporting a
school's **quality management system (QMS)**: documentation, deadlines and
responsible roles, at secondary school, high school, and vocational training
centres. It is **multi-tenant**: a single server hosts several centres with
completely separate data.

The application is mature. It was scaffolded from a sibling project (GestConv+, a school
coexistence-management app), whose generic infrastructure it still shares (auth, multi-tenant model, settings
engine, PDF rendering); the quality management features were built on top. Look for what already exists before
adding something new.

Depending on the area you're touching, also consult:

- Migrations, repositories, data model → [`database.md`](database.md)
- Tests, PHPStan, PHPUnit → [`testing.md`](testing.md)
- Stimulus, Live Components, Tom Select, icons, Tailwind → [`frontend.md`](frontend.md)
- Translations → [`i18n.md`](i18n.md)
- Commits, CHANGELOG, releases, documentation generation → [`release.md`](release.md)

## Stack

- **Backend**: Symfony 8.2, PHP 8.4+, Doctrine ORM (PostgreSQL / MySQL·MariaDB / SQLite),
  Symfony Messenger (async queues), Symfony Clock, Symfony Security (voters).
- **Frontend**: Symfony UX (Live Components, Autocomplete, Icons) + Stimulus, Tailwind CSS
  via `symfonycasts/tailwind-bundle`, native Asset Mapper (no external bundler).
- **PDF**: mPDF, with per-centre configurable header/footer templates (`PdfRenderer`): the reports of
  **Informes**, the audits, the management review and the document models use it.
- **Deployment**: FrankenPHP (Docker or self-contained native binary).
- PSR-4 autoload: `App\` → `src/`, `App\Tests\` → `tests/`.

## Multi-tenant model and academic year

- `App\Service\TenantContext` (`src/Service/TenantContext.php`) resolves the
  **currently selected educational centre** (stored in session) and the
  **academic year being viewed** (`getViewYear()`, which can differ from the
  centre's active year — a "historical lookup" mode). It memoizes the resolved
  centre per request; don't assume `getSelectedCentre()` hits the database every
  time.
- The `#[CurrentCentre]` attribute (`src/Attribute/CurrentCentre.php`) +
  `CurrentCentreResolver` (`src/ValueResolver/`) injects the current centre as a
  controller argument; throws `NoCentreSelectedException` if there's no centre in
  session.
- Almost the entire domain model hangs off `EducationalCentre` and, within it,
  `AcademicYear`. When writing a new query, explicitly decide whether it should
  filter by academic year or not (see `database.md`).
- Entity IDs are `Uuid` (v7), not auto-incrementing integers.

## Domain glossary

| Term | What it is |
|---|---|
| Centre | `EducationalCentre` — the top-level tenant; a school |
| Academic year | `AcademicYear` — a yearly period of a centre; always one **active** per centre |
| Course | `Course` — an educational level within an academic year (e.g. "1º ESO") |
| Group | `Group` — a class group within a course, with teachers (by subject) and tutors |
| Quality manager | Profile (`EducationalCentre::qualityManagers`) coordinating a centre's QMS |
| Internal auditor | Profile (`EducationalCentre::internalAuditors`) performing internal QMS audits |
| School event | `SchoolEvent` — a general or group-restricted event shown on the calendar |
| Non-working day | A declared holiday (`NonWorkingDay`) or weekend; see `NonWorkingDayChecker` |
| Setting | `SettingDefinition` + a value at global/centre/teacher scope, with lock inheritance |
| Catalogue list | `ListItem` tree; a root is a list. A root declares its **associated lists** (`ListItem::$linkedLists`, «Materia» → «Departamento», «Evaluación»); each item **links** to items of those lists (`ListItem::$links`; an intermediate node stands for its leaves) or, rarely, to a plain profile without a list (`ListItemProfile`). Associations accumulate down the branch (`getEffectiveAssociations()`). Who owes an item is NOT stored: `ListItemOwners` derives it from the folder's upload rows — a profile whose list holds a linked item owes it (two profiles on the same list both do). Teachers (`ListItemTeacher`) are separate. A name never holds « › » or « · » (`ListItem::SEPARATORS`, turned into « - » by `setName()`): paths and delivery names are split on them. An item in use (a profile's list, a teacher's assignment, an activity's dimension, element list or dated value, anything delivered for it) cannot be deleted, only deactivated: `ListItemUsage::blocking()` decides (also for the imports), `DeletionBlockers` says what is in the way, with links; the same service holds a profile's deletion |
| Table of deliveries | A table of a model with `mode: delivered`: one row per delivery of another activity (`Activity::getDeliverySource()`), cells read from the source's named fields (`sourceField`; `sourceValue` pins a value of a list the source splits by), own columns typed in. Read live while a draft (`FormDeliveredRows::read()`), re-read at delivery, frozen in the revision (`data.sources`); see `skills/forms.md` |
| Written document, guion | `DocumentDraft`/`WrittenRevision`: a document written in the application instead of uploaded; `DocumentOutline`: the text it starts from, copied. Not a document model. See [`writing.md`](writing.md) |
| Activity dimension | `ActivityDimension`: a list an activity multiplies its submissions by («una entrega por materia y evaluación»). Associated (the activity's list declares it) → each element its own values; free → all. One may be `dated`: its values carry the dates (`ActivityListItemDeadline` on the value) and each is its own obligation/occurrence. A slot then has a `combination` and a 5-part key (`ActivitySubmissionSlot::key()`); its dates come from `deadlineItem()` (never `nameListItem`, which stays the element); documents and completions store the combination (`Document::slotCombination`, `ActivityCompletion::combination`). `Activity::splitByElement` false gathers an owner's elements: one slot per owner and combination |

## Map of `src/`

| Directory | Contents |
|---|---|
| `Controller/` | One controller per functional area (calendar, reports, admin…) |
| `Entity/` | Doctrine model |
| `Repository/` | Repositories with named methods (see `database.md`, PHPStan rule) |
| `Service/` | Business logic not tied to HTTP (builders, settings resolution, PDF…) |
| `Twig/Components/` | Live Components (calendar, live-filtered listings, settings) |
| `Security/Voter/` | Per-entity authorization voters (EducationalCentre…) |
| `MessageHandler/` / `Message/` / `Messenger/` | Messenger handlers and messages (most of them are the worker's scheduled jobs, listed in `src/Schedule.php`) and the bus middleware. See [`backend.md`](backend.md) |
| `Search/` | Text search plumbing: `TextNormalizer` (the one definition of "same text": lower case, no accents, `fold()` keeps the length), `SnippetBuilder`, and `Extractor/` (one class per file kind, tagged `app.text_extractor`, read in the worker). The search itself lives in `Service/Search/` (`QualitySearcher`, `DocumentContentSearcher`, `AttachmentContentSearcher`, shared `DocumentSearchVisibility`); the index is the `document_file_text` table, written by `DocumentTextIndexer` (async `IndexDocumentFileMessage` on upload, a sweep in `Schedule`, `app:index-documents`). A result and its snippet are only produced after the same permission check as the screen they open. Optional OCR (`Search/Ocr/`: `OcrEngineInterface`, `TesseractOcrEngine` over Tesseract + poppler-utils run through `Process`) is driven by `DocumentOcrService`: setting `search.ocr` (off by default) AND tools installed; the indexer queues scans as `ocr_pending` and a `Schedule` tick (`ReadScannedDocumentFilesMessage`) reads pages for about a minute per turn, saving the page cursor (`document_file_text.ocr_page`) so a 500-page scan never holds the worker. Never run OCR in a single long message. |
| `Service/Form/` | Document models filled in online: definition/data normalizers, validator, resolver, PDF builder, model and submission services. See [`forms.md`](forms.md) |
| `Service/Writing/` | Documents written in the application, their images and PDF, guiones and «Revisado por». See [`writing.md`](writing.md) |
| `EventSubscriber/` | Request listeners (restore guard, maintenance, idle session, tenant context, forced password change…) in a fixed order, and the workflow and activity-log subscribers. See [`backend.md`](backend.md) |
| `Command/` | Console commands (`app:setup`, `app:create-admin`, `app:create-educational-centre`) |
| `Autocomplete/` | `symfony/ux-autocomplete` autocompleters |
| `Attribute/` + `ValueResolver/` | `#[CurrentCentre]` and its resolver |
| `Doctrine/` | DBAL middleware (SQLite pragmas) |
| `PHPStan/Rules/` | Project-specific PHPStan rules |

`templates/` is organized in parallel by area (`calendar/`, `admin/`, `email/`,
`pdf/`…). `config/packages/*.yaml` follows the standard Symfony Flex convention.
Note that the application's **UI text and translation files are in Spanish** —
that reflects the project's target audience and isn't something to change; see
`i18n.md`.

## Common commands

```bash
make test        # php bin/phpunit
make migrate      # doctrine:migrations:migrate
make setup        # app:setup (creates admin, default settings)
php vendor/bin/phpstan analyse --memory-limit=1G   # max level
```

**Volume check** (before a release that touches activities, the tree or the catalogue; never on a real database): on a throwaway
database with the demo (`app:load-demo-data`, plus the optional demo commands), `php -d memory_limit=2G bin/console
app:load-volume-data` adds a large centre — 150 teachers (`vol.NNN`, password `prueba`; `vol.001`… head departments), 12 departments
× 10 subjects, the activity «Programaciones (volumen)» (subject × evaluation: 360 deliveries, 70 % delivered) and 3000 documents in
folders of 100 (~2–3 min on SQLite). Serve it in **prod** mode (`APP_ENV=prod APP_DEBUG=0 php -d variables_order=EGPCS -S … -t
public`), log in with curl (the CSRF is stateless: send `_csrf_token=csrf-token` with an `Origin:` header) and time the heavy
screens: activities, «Seguimiento» of the activity, the folders, the catalogue, the reports. Reference (2026-11-28, SQLite, M-series
Mac): every screen under 0.3 s; the slowest, the master-list XLSX (~0.26 s). Something that grows with teachers × slots (a screen
asking every teacher's obligations) is what to look for: that is how «Seguimiento» took 0.87 s until `buildSlots()` was memoized.

`CONTRIBUTING.md` defines the commit message format (allowed types and scopes) —
see `release.md` before committing.
