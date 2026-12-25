# ÁTICA Calidad — tests and verification

*Read this file before writing or debugging any test, or before considering a task
that touches production code done.*

## Commands

```bash
php vendor/bin/phpstan analyse --memory-limit=1G   # max level over src/; must report 0 errors
php bin/phpunit                                     # or: make test
```

Run both before considering any task done. The project requires PHPStan level
`max` and the PHPUnit suite green **regardless of the day the tests happen to run
on** (see next section).

## Use Clock, never `new \DateTimeImmutable()` for "now"/"today"

Explicit project preference: inject `Symfony\Component\Clock\ClockInterface` (the
`clock` service, autowireable) into container-managed classes, and use
`$this->clock->now()`. In entities (not instantiated by the container), use the
free function `Symfony\Component\Clock\now()`.

- **Don't** use `new \DateTimeImmutable()`, `new \DateTimeImmutable('today')`, or
  relative modifiers (`'+1 hour'`, etc.) to represent the current instant. It's
  still fine to use `\DateTimeImmutable` to **parse user-supplied dates** (forms,
  imports) — that's not "now", it's an input value.
- In tests, mock time with
  `Symfony\Component\Clock\Test\ClockSensitiveTrait::mockTime('2024-01-10')`
  instead of depending on the real execution date. Any test helper that computes
  "today" must read from the same mocked clock (`Clock::get()->now()`), not
  `new \DateTimeImmutable()` — otherwise the helper and the code under test
  diverge as soon as one respects the mock and the other doesn't.
- In Unit tests that instantiate a service manually (`new XxxService(...)` instead
  of via the container), pass `new \Symfony\Component\Clock\MockClock()` as a
  constructor argument — there's no DI container to resolve it for you.

## Test structure

- `tests/Integration/` — tests that boot the kernel (`ControllerTestCase`,
  `WebTestCase`), hit the real database via Doctrine, and cover
  Controller/Command/Component/EventSubscriber/MessageHandler/Repository/Security.
- `tests/Unit/` — pure tests without a kernel, with manual stubs/mocks. Doesn't
  exist yet in this repo — create it under `tests/Unit/` the same way, mirroring
  `src/`, when the first pure unit test is needed.

There are no actual test cases in the repository yet, only the shared harness
(`ControllerTestCase`, `RepositoryTestCase`) inherited from the base scaffold —
this project is at an early stage.

### `ControllerTestCase` (`tests/Integration/ControllerTestCase.php`)

Common base for integration tests:

- `setUp()` creates the client and **disables kernel reboot**
  (`$this->client->disableReboot()`) — necessary because with SQLite `:memory:`
  every kernel reboot opens a fresh connection (and an empty database); without
  this the schema created in `setUp()` wouldn't survive across requests within a
  single test.
- Prepares the database with `App\Tests\Support\TestDatabase::create()` (and
  `drop()` in `tearDown()`), as `RepositoryTestCase` does — every test starts from
  a clean database. On SQLite `:memory:` that is the whole schema each time; on
  PostgreSQL/MySQL the schema is created once and only emptied between tests
  (rebuilt if a test changed the set of tables). Always use these base classes
  instead of building the schema by hand.

### The suite on PostgreSQL and MySQL

CI (`.github/workflows/tests.yml`, job `bases-de-datos`) also runs the whole suite
against PostgreSQL 16 and MySQL 8.4, and `MigrationsMatchMappingTest` compares
the schema the migrations build with the entity mapping (skipped without
`SCHEMA_DRIFT_DATABASE_URL`, and always on SQLite). To reproduce it locally, start
throwaway containers and run with `DATABASE_URL` (the test env appends `_test`
to the name) and `MIGRATIONS_PATH=migrations/<engine>`. What broke there and must
not come back:

- **Raw SQL written for SQLite**: binary UUID parameters (`toBinary()`), `1`/`0`
  for booleans, `DATETIME`. Persist entities instead, or pass the `Uuid` with the
  `'uuid'` DBAL type; compare ids with the type's database value.
- **Reserved words**: a column named like a MySQL keyword (`key`) needs quoting
  in the mapping (`name: '`key`'`).
- **Order without a full `ORDER BY`**: ties (all `position` 0 in a fixture, a
  collection without `#[ORM\OrderBy]`) come back in the insertion order on SQLite
  and in any order elsewhere. Break ties in the query, or give fixtures distinct
  positions.
- **Loading another engine's migration**: the migration classes of each engine
  share names; a test that needs the SQLite ones while the suite runs on another
  engine runs in a separate process (see `RestoreOlderSchemaTest`).
- Calls `seedDefaultSettings()`, currently a **no-op**: unlike the sibling
  project this harness was adapted from, ÁTICA Calidad has no fixed catalog of
  `SettingDefinition` rows that pages depend on to render (nothing outside the
  PDF-template/settings-admin screens reads `AppSettingsInterface`
  unconditionally). The hook is kept for when that changes — seed exactly the
  definitions a given test needs inside that test itself until then, don't
  revive a project-wide default list speculatively.

## Known gotchas

- **`EXTRA_LAZY` + `contains()` after `$em->clear()`**: on a Doctrine `EXTRA_LAZY`
  collection, calling `contains()` after `$em->clear()` may not reflect the
  expected state, because the collection doesn't reinitialize the same way a
  regular collection does — if a test fails unintuitively after a `clear()`
  followed by a `contains()`, suspect this before assuming a business-logic bug.
- **Double `MessageEvent` (queued + sent) when testing the async mailer**: Symfony
  Messenger dispatches email asynchronously; tests that capture mailer events may
  see the event both in "queued" and "sent" state for the same send. If your
  assertion counts events, account for both, don't assume just one.
- **E-mails accumulate across the requests of a test**: since Symfony 8.2,
  `getMailerMessages()` and `assertEmailCount()` see the e-mails of every request
  the client has made so far, not only of the last one. Don't add them up request
  by request, and count the earlier e-mails when you assert that a request sent none.
- **Unit tests that instantiate services with `new`**: if you add a new parameter
  to a service's constructor (e.g. `ClockInterface $clock`), grep for every
  `new ServiceName(` under `tests/Unit/` — there's no DI to catch the mismatch for
  you, and PHPStan doesn't always flag it obviously; the failure shows up at
  PHPUnit runtime.

## Two-step verification (optional, scheb/2fa-bundle)

- `loginUser()` skips the authenticator **and** the second step: test 2FA through the real `/login` form
  (`TwoFactorLoginTest`). The login answers with its usual redirect to `/`; the next request lands on `/2fa`, and after the
  code scheb returns to the last page asked for.
- Clear `cache.rate_limiter` (the `two_factor` limiter: 5 codes / 15 min) **and `cache.app`** (scheb's `code_reuse_cache`) in
  `setUp`: both are on disk and outlive the test, and the TOTP code of the current 30 s used by a previous test reads as reused.
- The setting `security.two_factor` is seeded by a migration only; in tests create its `SettingDefinition` (choices
  `off,optional,required_admins`). `AppSettingsInvalidationListener` makes a flushed setting visible at once.
- Request subscribers that read `getUser()` must ignore a `TwoFactorTokenInterface` token (the user is known, but has no role
  yet): ForcePasswordChange, TenantContext and RequireTwoFactorEnrolment already do.

## Coverage and mutation testing (conclusions of 2026-12)

- **Measure coverage** with pcov (no Xdebug needed):
  `php -d memory_limit=2G -d pcov.enabled=1 -d pcov.directory=src bin/phpunit --coverage-text` (or `--coverage-clover=<file>` to list
  the uncovered lines). Last overall figure: ~88 % of lines. Covered is not verified: a line can run without any assertion on it.
- **Infection** (mutation testing) is **not a project dependency**; install it outside the repo (`composer require infection/infection`
  in a scratch directory) and point its config at `src/` and this `phpunit.dist.xml`. It is worth running only on classes where a silent
  bug costs data or security: `TrustedTimestamper`, `RevisionIntegrity`, `QualityVoter`, the `TwoFactor*` classes. Last result:
  Covered MSI 90 % (QualityVoter and TwoFactor with no escaped mutants); what remains is mostly equivalent mutants (`LIMIT 2`, casts under
  loose typing, sentinel values, DER offsets that don't change the output). Don't chase them. Re-run it after changing those classes.
- **Infection runs the suite in random order** and fails if anything is deprecated. That exposed `UuidTypeTest`, which only passed in the
  default order because DBAL deprecations are reported once per process. Never use `Type::hasType()` / `Type::addType()` (deprecated in
  DBAL 4.6): build `new UuidType()` directly. Any test that triggers a deprecation only once per process is latently flaky.
- Not worth covering: Live Components' defensive branches and `catch` blocks that cannot be reached from a request. Do cover controllers
  that take ids/dates from a form: tampered input must give a message (422/flash), never a 500 (two such bugs were found this way in the
  audit form).
- Wire formats and sealed payloads are pinned with golden values (exact DER bytes of the RFC 3161 request, canonical JSON, a known hash),
  because a mutated byte or key order would otherwise still pass a round-trip test.
