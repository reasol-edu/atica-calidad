# ÁTICA Calidad — backend conventions (Symfony 8.2)

*Read this file before adding or moving a request listener (`src/EventSubscriber/`), a Twig function or filter (`src/Twig/`), a
Messenger message, handler or middleware, a scheduled job (`src/Schedule.php`), or before touching `config/packages/security.yaml`
or the framework configuration.*

It records how the application uses what Symfony 8.2 brought, and which of its novelties were looked at and **not** adopted, so
nobody has to work the reasons out again.

## Order of the `kernel.request` listeners

The application's request listeners form a chain; each one declares its place with
`#[AsEventListener(before: …, after: …)]` naming its **neighbour**, never with a numeric priority (the container works the numbers out
and fails to compile if the constraints contradict each other):

```
RestoreGuard::blockWhileRestoring   (before the DB connection and the session: it only looks at a file)
RestoreGuard::closeStaleSessions    (before the firewall)
security.firewall
InvalidRouteIdSubscriber → MaintenanceModeSubscriber → UploadTooLargeSubscriber → IdleSessionSubscriber
→ TenantContextSubscriber → ForcePasswordChangeSubscriber → (scheb) TwoFactorExpirationListener → RequireTwoFactorEnrolmentSubscriber
```

The first listener that sets a response stops the rest, so the order is what a request meets first (a bad id is a 404 even in
maintenance; the maintenance 503 beats a «file too large» redirect; the forced password change comes after the centre selection).

- **After adding or moving one**, run `php bin/console debug:event-dispatcher kernel.request` and update
  `tests/Integration/EventSubscriber/ListenerOrderTest.php`, which pins the chain.
- A numeric priority is kept only where the neighbour is a group of framework listeners and not one: `ContentSecurityPolicySubscriber`
  (`-100`, before `ErrorListener::removeCspHeader` and the profiler's listeners). Say why next to it.
- `RequestEvent::setResponse()` stops propagation: do not write comments that say otherwise.

## Twig functions and filters (`src/Twig/`)

They are plain classes with `#[AsTwigFunction('name')]` / `#[AsTwigFilter('name', isSafe: ['html'])]` on a public method (no
`AbstractExtension`, no `getFunctions()`): Symfony creates the class, and the services it needs, only when a template calls it. A class
that needs a function of a service wraps it in a typed method (`maintenance_active` → `MaintenanceExtension::isActive()`).

A name mistyped in the attribute is only noticed when a template uses it: **add the new name to the lists of
`tests/Integration/Twig/AttributeExtensionsTest.php`**.

## Scheduled jobs (`src/Schedule.php`) and the worker

- The jobs are `RecurringMessage`s in `src/Schedule.php`; each message has a handler in `src/MessageHandler/`. `php bin/console debug:scheduler`
  lists them with their next run.
- What makes the schedule **stateful** (a restarted worker carries on where the previous one stopped) and **run a missed job only
  once** is configuration, in `config/packages/scheduler.yaml` (`schedules.default`), not code. `tests/Integration/ScheduleConfigurationTest.php`
  checks it.
- `scheduler.use_messenger_routing: true` (the default in Symfony 9): a scheduled message goes through `messenger.routing` like any other.
  None is routed, so the worker that consumes `scheduler_default` runs them itself. **Do not route a scheduled message** (to `async`, say)
  without meaning to move it to another worker.
- In Docker the **worker is another container that shares only `/app/var` with the web one**, not `/tmp`: anything the worker has to read,
  purge or write for the web belongs under `var/` (see `PendingImportStore`).

## Messenger

- The bus middleware is registered by its class, with `#[AsMessageMiddleware('messenger.bus.default')]` (`RestoreLockMiddleware`), not in
  `messenger.yaml`. `php bin/console debug:messenger --middleware` shows the stack.
- The failed messages of the «Estado del sistema» panel are read through `FailedMessageRepository` (`App\Service\FailedMessages`). Retrying puts the
  message back in `async` for the worker; it is never `redispatch()`ed from the web, because a message with no routing (a scheduled one) would run
  inside the HTTP request.

## Security configuration

- The security routes are loaded with `security.route_loader` (`config/routes/security.yaml`). `config/packages/csrf_protection.yaml` is the
  recipe's: the stateless token ids are `authenticate`, `logout` and `switch_user`.
- Symfony 8.2 already gives, in `framework.test` (the test environment), a mock session, cheap password hashers and no check of leaked
  passwords; and in production `router.strict_requirements: null` and `asset_mapper.missing_import_mode: warn`. **Do not set them again** in
  `when@test`/`when@prod`.
- **Logout and impersonation («Acceder como», and the way back) are POST forms with a stateless CSRF token**, never links:
  `logout.enable_csrf` and `switch_user.path: app_switch_user` + `enable_csrf` in `security.yaml`; the route `/acceder-como` is POST-only
  (`SecurityController`) and the firewall answers it. Templates build the form with `logout_form()`, `impersonation_form(username, target)`
  and `impersonation_exit_form(target)` and print the hidden fields with the `post_form.fields()` macro (`templates/security/_post_form.html.twig`).
  Before this, the token of the logout link was never checked (`enable_csrf` was off) and `?_switch_user=` worked on any URL with a GET.
  - A stateless token is the cookie name; what is verified is the `Origin`/`Referer`/`Sec-Fetch-Site` header, so a test must send one:
    use `ControllerTestCase::postToFirewall($uri, $tokenId, $fields, withToken: true)`.
  - `ActivityLogSubscriber::onSwitchUser` reads `_switch_user` from the POST body to tell the exit (`_exit`) from the start.
  - `scheb/2fa`'s own «cancel» link on the code page keeps its generated `logoutPath` (it carries the token and is checked the same).

## Looked at and not adopted

| Novelty | Why not |
|---|---|
| `#[RateLimit]` on controllers | Every limiter here consumes its token **after** the permission and CSRF checks (`$limiter->create($key)->consume()`), with a key that exists only then (the activity, the user, the client IP). The attribute consumes it before the action. |
| `#[IsCsrfTokenValid]` | Not a behaviour problem: an invalid token ends in a 403 in 71 of the 80 manual checks, as the attribute does. The id is the problem: it is a fixed string only in a few (`'reset_year'`); in most it is built from a route parameter, a loaded entity (`'form_fill_' . $submission->getId()`) or a variable passed to a helper (`requireCsrf($id, …)`). The attribute takes an `Expression` (works on PHP 8.4; a `\Closure` needs 8.5) over `args`, `request` and the mapped `subject`, so each of those would become an expression string with no type checking, replacing a line that PHPStan reads. Worth it only when a controller has a fixed or route-parameter id; do not convert the existing ones in bulk. |
| `#[AsWorkflow]` / `#[Place]` / `#[Transition]` | The two state machines (`finding`, `audit`) are declarative YAML read together with the enums; the transitions are used by name in some fifteen places and the listeners subscribe by event name. Moving them into classes would rewrite all of it for no clearer result. |
| `#[AsCronTask]` / `#[AsPeriodicTask]` | They turn the handler into the schedule and remove the message class; the schedule would no longer be readable in one file, and the handlers and their tests are built around the message classes. |
| `#[MapEntity]` with closures / `EntityExists` | Controllers take ids and look entities up in named repository methods that apply the centre and academic year (see `skills/database.md`). |

## Two people at the same time (`CentreLock`)

The next free code of a finding, an improvement action or an audit is worked out **and flushed** inside `CentreLock::during()`: whoever
comes second waits for the first. The lock is the first query of the transaction (MySQL reads the rest from a snapshot taken then).
Unlike `wrapInTransaction()`, an exception does not close the EntityManager, because a workflow step that cannot be taken is shown to
the user. Use it for any other «read the maximum, save the next one».

## Substitutions between teachers (`TeacherReplacement`)

Ported from gestconv-plus (1.51.0) and adapted: a `TeacherSubstitution` (open while `endedOn` is null) is one person at one **post**.
`replaced` is always the **holder** of the post, never the previous substitute, and `inherited` records what was given, as keys
(`assignment:<profile>:<item|->`, `list:<item>`, `indicator:`, `action:`, `finding:` and `audit:<id>`).

- **One stack per post** (`SubstitutionStacks`, no database): the open rows of a holder, sorted by id (UUID v7), from the first to the last
  to arrive. Whom somebody replaces *directly* is computed (`below()`), never read from `getReplaced()`. Ana ← Nico ← Quim is two rows of
  Ana, plus one of Nico if he had something of his own (`TeacherReplacement::byPost()` shares it out). When someone comes back,
  everything `above()` them ends, and nothing else.
- **Copied and undone**: `SpecificProfileAssignment` and `ListItemTeacher` of the replaced teacher in the year's centre. Neither
  depends on the academic year (see their docblocks), so the substitute would keep them after a change of year.
- **It ends with its year**: a year is made active only through `AcademicYearActivator::activate()` (the list of years and «Preparar el
  nuevo curso»), which ends the open ones, never with `setActiveAcademicYear()` alone. Open ones are looked up by **centre**, not by
  year, because 2.24 left them open on a change of year.
- **Handed over, and offered back**: the open responsibilities, with the same definition as `TeacherRepository::findConnectedIdsForYear()`
  (the two must stay in step: it is what keeps the import from removing someone who answers for something). They have a single holder, so
  they are moved with `handOver()`. Only «Terminar sustitución» offers them back, already checked (a decision of the centre's expert); the
  automatic endings (change of year, leaving it) leave them where they are.
- **Not inherited**: the centre-wide roles (admins, quality managers, internal auditors): they belong to the person. Whoever has one is
  never offered to leave the year.
- **Coming back** (`ending()` says what there is to decide, `end()` attends only to what `ending()` offers): what goes to whoever comes back,
  what they lose too, and who leaves the year. What was given in the meantime is known by comparing with `own`, what the substitute had at
  the start; **`own` is null in the substitutions from before 2027-01**: nothing can be told apart, so nothing is offered.
- `inherited` is what was given, not what is left: what was taken away since is `inherited` minus what they have now, and starting the
  substitution again does not give it back. `breakdown()` is what «Gestionar sustitución» shows.
- Whatever deletes a teacher must end their substitutions first (`TeacherController::endSubstitutionsOf()`): the row, with the record of what
  to take away, goes with the account. Lock the years **before** reading the substitutions, or what was read may be out of date.
- Whoever is being replaced cannot start replacing anyone. `finish()` closes all the rows before taking anything away, and `withdraw()` keeps
  what another open substitution of the same teacher still needs.
- `SubstitutionChainConverter` is used only by `Version20270101100000`, which turned the old chains into stacks: do not change it.
- The service never flushes and queries the database: **flush between two calls that depend on each other** (the import does). Controllers wrap it in a transaction with a pessimistic lock on the year (two people starting a
  substitution of the same teacher at once); starting one goes through `AcademicYearActivator::lockActive()`, which also checks, once
  locked, that the year is still the active one. The exception must not leave the transaction (it would close the EntityManager): return its
  message instead, as `CentreTeacherController::startReplacement()` does.
- Tests: `TeacherReplacementTest` (service, with the container service on SQLite), `CentreTeacherReplacementTest` (screens) and
  `SubstitutionChainConverterTest` (the migration's conversion).
