# ÁTICA Calidad skills for code agents

Orientation documentation for any code agent (Claude Code, Codex, Cursor, Copilot,
etc.) that's about to modify this repository. Read it **before** touching code, not
only when something breaks.

Each file covers one specific area; start with `overview.md`, then check the one
that matches the kind of change you're making:

| File | When to consult it |
|---|---|
| [`overview.md`](overview.md) | Always, when starting any task: architecture, stack, multi-tenant model, directory map |
| [`backend.md`](backend.md) | Before adding or moving a request listener (`EventSubscriber/`), a Twig function or filter (`src/Twig/`), a Messenger message, handler or middleware, a scheduled job, or touching the security or framework configuration: the order of the listeners, what the schedule's config sets, what Symfony 8.2 already does by default, and the novelties looked at and not adopted |
| [`database.md`](database.md) | Before creating a migration (and to verify it on every engine with Docker), a repository, or any new query, or when touching Doctrine entities |
| [`testing.md`](testing.md) | Before writing or debugging a test, or before considering a task done |
| [`frontend.md`](frontend.md) | Before touching a Twig template, a Stimulus controller, a Live Component, or adding/editing an icon |
| [`forms.md`](forms.md) | Before touching document models (`FormModel*`, `FormSubmission*`, `src/Service/Form/`, `templates/form/`, the `form_*` Stimulus controllers) or an activity delivered by filling a model in |
| [`writing.md`](writing.md) | Before touching the documents written in the application, their guiones or «Revisado por» (`src/Service/Writing/`, `templates/writing/`, `document_editor.js`) |
| [`approval.md`](approval.md) | Before touching the approval circuit of any document: who reviews and approves, what is pending, or a screen that approves or rejects |
| [`i18n.md`](i18n.md) | Before adding any user-facing text |
| [`screenshots.md`](screenshots.md) | Before adding or regenerating a manual screenshot, or changing `app:load-demo-data`: the fixture catalogue, accounts, script → image → chapter matrix and the runbook |
| [`release.md`](release.md) | Before a commit, updating CHANGELOG.md, touching `.github/workflows/build.yml`, or generating the manual/slides |

This documentation complements, not replaces, the code: if something here and the
code disagree, the code wins — update this file.
