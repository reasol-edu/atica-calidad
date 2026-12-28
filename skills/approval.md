# Approval circuit

Read this before touching `src/Service/Approval/`, `DocumentRevisionReviewer`, `ApprovalStep`, or a screen that approves, rejects or lists
what is pending. For the user's view, see `docs/manual/07-arbol-documental.md` («Circuito de aprobación») and `25-ciclo-de-vida.md`.

One circuit for every document: uploaded, written here, model, filled or uploaded delivery. It is an ordered list of steps; each reviews
or approves (the last always approves) and one of its people decides it.

| Piece | What it is |
|---|---|
| `FolderApprovalStep`, `FolderApprover` | The circuit of a folder and the profiles of each step. No step → what comes in is in force at once |
| `definition.approval` of a model | Replaces the folder's for what is filled in with it |
| `ApprovalStepPlan` | A step still to be created: what the folder, the model or «Revisado por» hand to `new DocumentRevision(…, circuit:)` |
| `ApprovalStep`, `ApprovalStepProfile` | The steps of ONE revision, copied when it is sent: editing the folder or the model changes nothing under way |
| `ApprovalCircuit` | Who decides a step (`canDecide`, `holdsStep`, `teachersOf`), what is wrong with it (`stateOf`: `nobody`, `lost`) |
| `PriorReviewers` | Which profiles may be asked for «Revisado por»; none in the folder of an activity |

## Rules that are easy to break

- **`DocumentRevisionReviewer` is the only entry point** (tree, queue, bulk, page of a form, models). It decides the CURRENT step and refuses
  with `AccessDeniedException` whoever may not. A new screen asks `ApprovalCircuit::canDecide()` for its buttons; no screen skips a step.
- **A pending revision always has a pending step.** With no circuit to copy, the constructor adds an approval without profiles, which whoever
  manages the folder decides. Never leave one pending without steps: nobody could decide it.
- **Who decides is never stored**: it is read each time from who holds the profile. Whoever manages the folder may unblock any step, except
  «Revisado por» (`isAdded()`), which they change or remove instead, and what they prepared when `preparerDecides` is off.
- A profile or element deleted under a step does not widen it (`ApprovalStepProfile::isLimited()`); `DeletionBlockers` refuses to delete them
  while something waits, but a document in the trash does not count, so it can come back without them.
- **The first answer counts.** `ApprovalStepRepository::claim()` is an update conditioned on the `turn` read, inside the transaction that does
  the rest; anything that changes who a step is for adds one to `turn`. The loser gets `WritingException` `check_settled`.
- **Step limited to the element** (`isElementScoped()`): the element is that of the slot of the delivery, or the subprofile the document was
  uploaded as; it is for whoever holds the step's profile with a subprofile associated with it (`ListItemOwners::linkedUnder()`). With
  nothing to limit it to, anyone with the profile, and the page says so (`isLimitedWithoutElement()`).
- Returned at any step, the revision is rejected and the rest of the steps are cancelled; the next one starts from the first.
- **The PDF is made again in the same flush** that puts it in force (see [`writing.md`](writing.md)); that of a delivery only if its header or
  footer names who decided (`FormLayoutResolver::namesDeciders()`). What was approved before is never made again.
- Revisions decided before v2.28.0 have no steps: who and when is in `reviewedBy` and `approvedAt`. Do not read the steps alone.
- `DocumentReviewNotifier` is the only one that writes to the people of a step: after sending, and whenever the turn passes on. Managers who do
  not hold the profile are not told. It reuses `notifications.pending_review_notification_mode`.
- In the settings of a folder and of an activity (`CircuitEditing`, `_circuit.html.twig`), each picker sits inside an element whose id has its
  place and its keys: Live never removes a `data-live-ignore` element by itself, and it would end up in another step.
