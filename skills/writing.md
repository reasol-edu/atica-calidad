# Documents written in the application, and guiones

Read this before touching `src/Service/Writing/`, `templates/writing/`, `document_editor.js` or `DocumentRevisionReviewer`. For the
user's view, see `docs/manual/07-arbol-documental.md` («Redactar un documento», «Revisado por», «Guiones»).

## Not document models

A **model** (`FormModel`, [`forms.md`](forms.md)) is a form: fields that others fill in, whose data are aggregated. A **written document**
is free text that ends up as a normal `DocumentRevision` with a PDF. A **guion** (`DocumentOutline`) is its starting text: it is
**copied** by `WrittenDocumentService::create()` and nothing links the two afterwards. Keep them apart in the interface too: guiones live in
«Documentos», never in «Modelos de documento».

## The pieces

| Entity | What it is |
|---|---|
| `DocumentDraft` | The text being written, 1:1 with `Document`; `version` is the optimistic lock of the autosave (409 when stale) |
| `WrittenRevision` | The frozen text of a published revision, 1:1. The PDF is made again from it, and the next edit starts from it |
| `WrittenImage` | An image of a document; its bytes are a `DocumentFile` (so the garbage collector and `deleteOrphans` count it) |
| `DocumentOutline` | A guion of a centre |
| `DocumentRevisionCheck` | «Revisado por»: the profile (or node of its list) that has to look at a revision before it goes on, who answered (`checkedBy`) and when it was confirmed |

- `WrittenDocumentAccess` says who may; **every route and every row asks it**. A document one may not edit answers 404, not 403.
- `WrittenContent` cleans the HTML (sanitizer `app.written_document`), and prepares it for mPDF: numbers of the titles, table widths, images.
  The numbers are never stored: the editor draws them with CSS counters and the PDF writes them. Images are `<img data-image>` without `src`,
  and `forPdf()` leaves no `<` or `>` inside an attribute: mPDF would read a tag there.
- mPDF looks for pictures and style sheets with regular expressions, even in plain text (`@import url(…)`). `PdfRenderer` gives it
  `NoAssetFetcher`, which never reads a file or an address: a picture of any PDF has to be inside the HTML (`data:`).
- Errors are `WritingException`: the reason is the key `error.*` of the domain `writing`.

## Rules that are easy to break

- **A document with only a draft has no revisions.** Whatever lists documents must leave it out: use the `PUBLISHED` condition of
  `DocumentRepository`, or `SectionWriting::withoutOthersDrafts()` in the tree.
- **The PDF is made again** (`refreshPdf()`) when a revision is checked or approved, for `{revisado_por}`, `{aprobado_por}` and the dates.
  It has to happen **in the same flush** that puts the revision in force: the integrity chain seals the file it finds then, and swapping
  it later is reported as tampering.
- **Nobody decides before the check is settled.** `DocumentRevisionReviewer::approve()` and `reject()` refuse with `awaiting_check`, whatever
  the screen; a new screen that approves must go through it and hide its buttons (`isAwaitingCheck()`). Sent back, the check stays
  unconfirmed, so that revision can never be approved. Everything done to a check goes through `RevisionCheckService`.
- **Who can check is never stored**: `RevisionCheckers` reads it each time (holds the profile, as in a folder's permissions; in the current
  course; sees the folder; did not send it). Ask it, not the entity. With nobody left, `check_state()` says so on the screens.
- **The first answer counts.** `DocumentRevisionCheckRepository::claim()`, `redirect()` and `withdraw()` are updates conditioned on nobody having
  answered, inside the transaction that does the rest: two people of the profile can press at once.
- `DeletionBlockers` keeps a profile or element with something to check from being deleted. A document in the trash does not count, so a check
  can come back without it (`isLost()`): it waits for another profile, never widened to the whole one (`limited`).
- The «Nadie» of the picker has the value `none`: Tom Select does not list an option with an empty one.
- With a check, a revision is **pending even in a folder without review**; confirming it calls `DocumentRevision::release()`, which leaves
  `reviewedBy` empty: nobody approved it.
- `DocumentReviewNotifier::recipientsOf()` answers whose turn it is (the people of the profile that checks, or the folder's reviewers); use it for the e-mails
  and the digest. `PendingReviewFinder` does the same for the bell and the queue.
- **Editing starts from the latest version when it was sent back**, even with an earlier one in force (`WrittenDocumentService::startingPoints()`),
  so that whoever corrects it keeps their work; `DocumentDraft::$source` remembers which, and `restartFromInForce()` changes it.
- While there is a draft, `FolderController::uploadRevision()` refuses a file; while a revision is pending, `startEdit()` refuses.

## The editor

`document_editor.js` mounts `rich_text_editor.js` with tables and images; `document_paste.js` cleans what comes from a word processor. A cell
holds text and lists only: the schema and `WrittenContent` both say so, and must be changed together. Small images are not enlarged, in the
editor or in the PDF. Editing styles: `.written-*` in `app.css`, and `.rich-*` in `dark.css`.
