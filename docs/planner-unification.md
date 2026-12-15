# Planner unification — phase 1

Baseline: Academy 1.1 release, a7f8eeca. Do not mix with the acceptance hotfix.

The existing domain tables remain authoritative. FocusDayService now attaches
a common, additive read contract (`planner`) to each authorized item. Existing
IDs, order, routes, fields, access checks, completion actions and storage stay
unchanged. No migration or UI change.

| Item | Source | Completion scope | Rule |
| --- | --- | --- | --- |
| Ordinary task | task | individual (Focus mark) | manual |
| Academy onboarding | task | individual | source |
| Shift plan | shift_plan | shared | source publication |
| Shift close | shift_close | individual | source submission |
| Recommendations | control_recommendations | individual | all_pending |

A global Task status of done still completes that task for all existing
assignees, independently of personal Focus marks. This read contract does not
change that rule. A recommendation group disappears when its source has no
pending drafts; this phase does not manufacture completed history for it.

Lifecycle and visibility are separate. A personal skip hides the active
reminder for that user; expiration archives an incomplete reminder. Neither
is completion. Overdue is a separate flag. Source-driven actions remain
authorized and performed by their existing domain services. Action flags
describe existing UI capabilities, not authorization grants.

Next phases:
1. Add source adapters and central command routing only after testing parity
   across app, Filament and widgets; review legacy room/manager permissions.
2. Consolidate daily-task configuration without changing shared plan vs
   per-author close semantics. Preserve Europe/Rome date boundaries.
3. Add group progress and durable history where the source lacks it.
4. Expose a common admin configuration surface and migrate clients gradually.

The app is for day-to-day execution; Filament is for configuration, global
oversight and exceptional administration. Overlapping actions should use the
same domain services. Do not expose unsupported configurable completion modes
until their domain rules exist.

Acceptance: new contract unit tests, existing FocusShiftPlanningTaskTest,
FocusTaskCompletionTest, onboarding, recommendations, JS and full regression.
No production deployment from this branch.
