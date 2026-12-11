# e-Memo module: implementation plan

Status: **draft for review**. No migrations or application code have been written yet.
Date: 9 December 2026.

This plan adds the e-Memo module to the Appointment Tracking System (ATS). The functional spec is the clickable prototype `ememo/ATS-eMemo-Prototype.html` (epics E1–E12, FR-x.x, BR-xx). The plan builds the module inside the existing ATS architecture and reuses its organisation structure, delegation, tasks, notifications, audit, search, settings and reporting code.

---

## 1. What the investigation found

These findings shape the design. Several of them differ from what the brief assumed.

| Area                 | Finding                                                                                                                                                                                                                                                                                                      | Consequence for e-Memo                                                                                                                                                                                                                                                        |
| -------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Offices              | `positions` are **shared designations**. One position, such as "Principal Education Officer" in a unit, can have several current holders through `user_positions`.                                                                                                                                           | A memo addressed to an office goes to every current holder of that position. Any holder can act, and the memo records who did. Minutes can also go to named officers.                                                                                                         |
| Reporting lines      | `ApprovedMinistryStructureSeeder` deliberately sets `supervisor_position_id = null`: positions "never create an automatic reporting line".                                                                                                                                                                   | The Thru suggestion and the red escalation cannot rely only on `supervisor_position_id`. Section 5.4 adds a fallback that climbs the organisational unit tree. Administrators should still fill in supervisor positions.                                                      |
| Office abbreviations | Labels such as `C/LEIT` come from the shared title directory (`annotation_titles` and `recipient_aliases`, through `RecipientSearchService::titleShorthand`).                                                                                                                                                | Memo office labels reuse this directory. A position with no alias shows its full title. Labels are snapshotted on every party row so later renames do not rewrite history.                                                                                                    |
| Acting appointments  | `user_positions` already has `is_acting`, `acting_for_user_id`, `starts_at` and `ends_at`, and the hierarchy admin already manages acting appointments.                                                                                                                                                      | E7 reuses `user_positions`. Only the reason, the appointing officer and the source (manual or ISACS) are new, as additive columns.                                                                                                                                            |
| Delegation           | `PrincipalDelegate` plus `DelegatedRecordingService` is an "acting for" **session**. While it is active, the authenticated user _is_ the principal, and the delegate is stamped on every action and audit entry. `AuditLogger` already writes `on_behalf_of_user_id`.                                        | "By X on behalf of Y" comes for free. BR-07 becomes one check: if `DelegatedRecordingService::delegate()` is not null, the actor cannot record a decision. Memo scopes (view, draft, dispatch "for", manage gateway, confidential) are a new column on `principal_delegates`. |
| PS Office            | The Office of the PS is the organisational unit with code `OPS` (`PsOfficeCrossDepartmentAccess::psOffice()`). PAs are secretaries with a `SecretaryOfficeAttachment` to that unit.                                                                                                                          | The gateway queue belongs to the OPS unit. Secretaries attached to a gateway unit work its queue as themselves, and the action is logged "by PA on behalf of PS".                                                                                                             |
| Reference numbers    | `docs/mail-reference-number.md` describes an optional free-text field, not a numbering scheme. The mail register number (`IM-2026-00001`) is issued with `MAX()` and `lockForUpdate()`, which does not protect against two inserts at once.                                                                  | e-Memo needs its own **counter-row** series table, locked row by row, to guarantee no gaps and no duplicates (section 2.2).                                                                                                                                                   |
| Subject files        | Mail has only a free-text `registry_file_number`. There is no file plan, folio or retention model.                                                                                                                                                                                                           | E8 adds `subject_files` and `retention_classes`. They are generic tables, so the mail registry can adopt them later.                                                                                                                                                          |
| Settings             | `CorrespondenceFeatureSettings` does not exist. The pattern is `App\Services\Mail\MailFeatureSettings`, a definitions list on top of the key–value `Setting` model, with a cache version.                                                                                                                    | A new `App\Services\EMemo\EMemoSettings` follows the same pattern with typed getters.                                                                                                                                                                                         |
| Audit                | `AuditLog` has no guard against updates or deletes.                                                                                                                                                                                                                                                          | Memo history goes in its own append-only table, `memo_events`, with model guards and a hash chain (section 2.5). Security-relevant events are also written to `AuditLog`.                                                                                                     |
| Notifications        | `NotificationService::notify()` relates a notification only to a task or a mail record, and sends email synchronously. `EmailNotificationService` already swaps in a generic text when `sensitive` is set.                                                                                                   | Add `related_memo_id`, a memo `view` check like the one for mail, and two preference columns (`memo_updates`, `memo_digest`). Large fan-outs, such as circulars, are queued.                                                                                                  |
| Tests                | `tests/Pest.php` exists, but Pest is **not installed** (`vendor/bin` has only `phpunit`). Every existing test is a PHPUnit class.                                                                                                                                                                            | New tests follow the existing PHPUnit class style and run with `php artisan test`.                                                                                                                                                                                            |
| Rich text            | No rich-text editor in `package.json` and no HTML sanitiser in `composer.json`.                                                                                                                                                                                                                              | Two new dependencies are proposed (question Q1).                                                                                                                                                                                                                              |
| PDF and Excel        | `dompdf/dompdf`, `openspout/openspout` and `phpoffice/phpspreadsheet` are installed.                                                                                                                                                                                                                         | Use them for the official memo PDF, the history PDF and report exports. No new dependency is needed.                                                                                                                                                                          |
| Re-authentication    | Fortify password confirmation and TOTP two-factor authentication are enabled. There is no SMS gateway.                                                                                                                                                                                                       | Signing accepts the password, or a TOTP code for users who have two-factor authentication set up. SMS one-time codes wait for phase 3.                                                                                                                                        |
| Placeholders         | `EMemoController` and `ememo/coming-soon.tsx` serve `ememo.create`, `ememo.dashboard` (where home "Search memos" lands, with `?q=`) and `ememo.inbox`. `BasicHomeSummary` returns `memos => null`. The Basic header offers Create Memo and Memo Dashboard. Full-mode `NavigationService` has no e-Memo item. | The three route names keep their URLs. Section 8 lists the replacements.                                                                                                                                                                                                      |

---

## 2. Data model

All migrations are **additive and reversible**. No existing mail, correspondence or task row is changed. The new tables use the `memo_` prefix, except the generic registry and calendar tables (`subject_files`, `retention_classes`, `public_holidays`).

### 2.1 New enums (`app/Enums/EMemo/`)

| Enum                  | Values                                                                                                                                                 |
| --------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `MemoType`            | `internal_memo`, `loose_minute`, `circular`, `submission`                                                                                              |
| `MemoPriority`        | `normal`, `urgent`, `very_urgent`. Each maps to its turnaround-time setting (5 / 2 / 1 working days, D3). The existing `Priority` enum is not touched. |
| `MemoAction`          | `for_information`, `for_action`, `for_approval`, `for_comment`                                                                                         |
| `MemoStatus`          | See section 3.                                                                                                                                         |
| `MemoPartyRole`       | `from`, `to`, `thru`, `cc`, `minutee`, `forwardee`, `adviser`                                                                                          |
| `MemoPartyState`      | `pending`, `current`, `done`, `skipped`, `returned`                                                                                                    |
| `MemoClockKind`       | `holder`, `thru`, `gateway`, `assignee`, `queried`, `adviser`, `review`                                                                                |
| `MemoTag`             | `grey` (draft or no clock), `green` (on track), `orange` (due soon), `red` (overdue)                                                                   |
| `MemoMessageKind`     | `reply`, `query`, `response`, `feedback`, `comment`, `correction`, `minute`, `advice_brief`                                                            |
| `MemoDecisionOutcome` | `approved`, `approved_with_conditions`, `not_approved`, `deferred`                                                                                     |
| `MemoEventType`       | Every history event in FR-11.2 (section 2.5). The history model is `MemoHistoryEntry` (table `memo_events`).                                           |

### 2.2 New tables

**`memos`**: one row per memo.

| Column                                                                                                       | Notes                                                                                                                         |
| ------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------- |
| `id`, `uuid`                                                                                                 | `uuid` is the route key, so URLs cannot be enumerated.                                                                        |
| `type`, `category_id`, `action_required`, `priority`                                                         | Enums and a FK to `memo_categories`.                                                                                          |
| `confidential`, `allow_cc_comment`, `require_acknowledgement`, `routing_mode`                                | `routing_mode` is `parallel` or `sequential` and applies to the To list.                                                      |
| `subject`                                                                                                    | varchar(250). Stored as typed, printed in capitals.                                                                           |
| `body_html`, `body_text`                                                                                     | `body_html` is sanitised on every write. `body_text` is plain text for search and for snippets.                               |
| `status`, `lock_version`                                                                                     | Lifecycle (section 3) and an optimistic lock checked on every transition.                                                     |
| `origin_position_id`, `origin_unit_id`, `origin_department_id`, `origin_label`                               | The office that sends the memo (the From office), plus snapshots for reports.                                                 |
| `letterhead_id`, `template_id`                                                                               | Nullable FKs.                                                                                                                 |
| `created_by_user_id`, `created_on_behalf_of_user_id`                                                         | The drafter, and the principal when a delegate drafts.                                                                        |
| `signatory_position_id`                                                                                      | The office that signs. A drafter may prepare a memo for a senior office (FR-1.4).                                             |
| `signed_by_user_id`, `signed_for_user_id`, `signature_id`, `signature_mode`, `signed_at`, `signature_method` | `signature_mode` is `own` or `for` (FR-2.3). `signature_method` is `image_reauth` now and leaves a seam for `pki` in phase 3. |
| `reference_series_id`, `reference`, `reference_number`, `dispatched_at`                                      | `reference` is unique and nullable until dispatch.                                                                            |
| `due_at`, `current_tag`, `tag_changed_at`                                                                    | `current_tag` is the worst open clock (BR-14).                                                                                |
| `subject_file_id`, `folio_number`, `filed_at`, `filed_by_user_id`                                            | E8. A unique index on `(subject_file_id, folio_number)`.                                                                      |
| `closed_at`, `closed_by_user_id`, `closed_by_position_id`, `closing_note`, `reopened_at`, `reopen_count`     | E11 and BR-10.                                                                                                                |
| `paper_origin`, `original_reference`, `original_date`, `original_from_label`                                 | Scan-in (FR-8.5).                                                                                                             |
| `parent_memo_id`, `source_mail_record_id`                                                                    | Forward chain, and a seam for the phase-2 hand-off from the Mail Management System.                                           |
| `retention_class_id`, `disposal_list_id`, `disposed_at`                                                      | BR-18. Content is never hard-deleted.                                                                                         |
| `search_text`                                                                                                | Denormalised subject, reference, body, minutes and attachment names. Indexed FULLTEXT on MySQL and MariaDB.                   |
| `deleted_at`                                                                                                 | Soft delete, used **only** to discard drafts that were never dispatched.                                                      |

Indexes: `(status, current_tag)`, `(origin_position_id, status, dispatched_at)`, `(confidential, status)`, `(subject_file_id)`, `(dispatched_at, id)` for cursor pages, and `reference` unique.

**`memo_parties`**: offices and officers on a memo, and their place in the route.

`memo_id`, `role`, `sequence`, `position_id` (nullable), `user_id` (nullable: minutes to named officers), `state`, `label_snapshot`, `unit_snapshot`, `added_by_event_id`, `skip_reason`, `skipped_by_user_id`, `first_opened_at`, `first_opened_by_user_id`, `acknowledged_at`, `acknowledged_by_user_id`, `acknowledged_on_behalf_of_user_id`.
Indexes: `(position_id, role, state)`, `(user_id, role, state)`, `(memo_id, role, sequence)`.

**`memo_clocks`**: one row per open or closed step. This is the clock model (section 4).

`memo_id`, `party_id`, `kind`, `position_id`, `user_id`, `task_id`, `started_at`, `budget_minutes`, `due_at`, `paused_at`, `paused_minutes`, `pause_reason`, `completed_at`, `outcome`, `tag`, `orange_at`, `red_at`, `escalated_at`, `escalated_to_position_id`, `second_escalated_at`, `last_reminded_at`, plus `organizational_unit_id` for a gateway clock (the gateway unit).
Indexes: `(completed_at, due_at)` for the scheduled job, `(position_id, completed_at)`, `(user_id, completed_at)`, `(memo_id)`.

**`memo_clock_pauses`**: `clock_id`, `paused_at`, `resumed_at`, `reason` (`query`, `bring_up`, `external_input`), `message_id`, `bring_up_id`.

**`memo_messages`**: the thread. Immutable once written (section 2.5).

`memo_id`, `kind`, `audience` (`all` or `direct`), `direct_position_id`, `author_user_id`, `on_behalf_of_user_id`, `author_position_id`, `acting_label`, `body` (sanitised), `quoted_message_id`, `quoted_text`, `corrects_message_id`, `answers_message_id` (a Response to a Query), `created_at`.
Index: `(memo_id, id)`.

**`memo_minutes`** and **`memo_minute_targets`**: a minute is a message with structure.
Minutes: `message_id`, `memo_id`, `phrase_id`, `action_type`, `due_at`, `requested_due_at`, `create_task`.
Targets: `minute_id`, `position_id` or `user_id`, `clock_id`, `task_id`.

**`memo_task_links`**: the two-way link between a memo and an ATS assignment (FR-5.3).
`memo_id`, `task_id` (unique), `minute_id`, `created_by_user_id`, `last_synced_history_id`.
This is a pivot table, so the `tasks` table is not altered.

**`memo_attachments`**: `memo_id`, `message_id`, `uploaded_by_user_id`, `on_behalf_of_user_id`, `kind` (`attachment`, `advice_brief`, `scan`, `decision`), `original_name`, `disk`, `path`, `mime`, `size_bytes`, `sha256`, `forwarded_from_attachment_id`, `created_at`.
Files live on the private disk. They can be removed only from an undispatched draft.

**`memo_events`**: append-only memo history (section 2.5).
`memo_id`, `sequence` (1, 2, 3… per memo), `event`, `actor_user_id`, `actor_name_snapshot`, `on_behalf_of_user_id`, `on_behalf_of_name_snapshot`, `acting_position_id`, `acting_label`, `position_id`, `metadata` (JSON), `ip_address`, `created_at`, `prev_hash`, `hash`.
Unique: `(memo_id, sequence)`. `memos.history_count` is incremented in the same transaction before each entry is written; that row lock serialises writers and lets `ememo:verify-history` spot a removed final entry.

**`memo_reads`**: read receipts and unread state. `memo_id`, `user_id` (unique pair), `first_read_at`, `last_read_at`, `flagged_at`.

**`memo_bring_ups`**: `memo_id`, `user_id`, `position_id`, `bring_up_on`, `reason`, `pauses_clock`, `note`, `clock_id`, `fired_at`, `cancelled_at`.
Index: `(bring_up_on, fired_at)`.

**`memo_decisions`**: immutable once written.
`memo_id`, `decision_for` (`addressee` or `minister`), `outcome`, `note`, `decided_by_user_id`, `decided_by_position_id`, `recorded_by_user_id` (the Office of the PS for a Minister's decision), `recorded_at`.
Unique: `(memo_id, decision_for)`.

**`memo_reference_series`**: `scope_key` (unique, such as `LEIT|internal_memo|2026`), `office_code`, `memo_type`, `year`, `pattern`, `last_number`, `last_issued_at`.
Issuing a number happens inside the dispatch transaction:

1. `insertOrIgnore` the series row.
2. `SELECT … FOR UPDATE` on that row.
3. Increment `last_number` and stamp the memo.

A rolled-back dispatch rolls back the increment as well, so there are no gaps.

**Configuration tables (E12)**

- `memo_categories`: `name`, `extra_thru_position_ids` (JSON), `funds_check`, `funds_check_position_id`, `default_action`, `active`, `sort_order`.
- `memo_templates`: `name`, `type`, `category_id`, `body_html`, `owner_position_id` (null means ministry-wide), `active`.
- `memo_letterheads`: `organizational_unit_id`, `line_1`, `line_2`, `address`, `active`.
- `memo_signatures`: `user_id`, `disk`, `path`, `uploaded_by_user_id`, `active`, `revoked_at`.
- `memo_signature_delegates`: `signature_id`, `delegate_user_id`, `starts_on`, `ends_on`.
- `memo_minute_phrases`: `text`, `sort_order`, `active`.
- `memo_gateways`: `principal_position_id` (for example the PS), `gateway_unit_id` (for example OPS), `active`.
- `memo_saved_filters`: `user_id`, `name`, `folder`, `filters` (JSON).

**Calendar and registry tables (generic)**

- `public_holidays`: `date` (unique), `name`, `created_by_user_id`.
- `retention_classes`: `name`, `retention_years` (nullable), `disposal_action` (`destroy`, `review`, `permanent` or `transfer_to_archives`), `description`.
- `subject_files`: `code` (unique), `title`, `organizational_unit_id`, `retention_class_id`, `next_folio`, `confidential`, `status`, `parent_id`.
- `memo_disposal_lists` and `memo_disposal_list_items`: `status` (`draft` or `approved`), `approved_by_user_id`, `approved_at`, `authority_reference`. Disposal marks memos. It never deletes rows (BR-18).

### 2.3 Existing tables extended (additive columns only)

| Table                      | Columns                                                                                                         | Why                                                            |
| -------------------------- | --------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------- |
| `notifications`            | `related_memo_id` (nullable FK, indexed)                                                                        | Open a memo from the bell, and check access before showing it. |
| `notification_preferences` | `memo_updates` (default true), `memo_digest` (default false)                                                    | Per-user memo alerts and daily digest.                         |
| `user_positions`           | `acting_reason`, `appointed_by_user_id`, `source` (`manual` or `isacs`, default `manual`), `external_reference` | E7 acting appointments, and the ISACS seam.                    |
| `principal_delegates`      | `memo_scopes` (JSON, nullable: no e-Memo scope)                                                                 | FR-7.3 inbox delegation scopes.                                |

### 2.4 Existing code reused

- **Organisation:** `Position`, `UserPosition::current()`, `OrganizationalUnit`, `OrganizationalScopeService`, `UserPositionService` (acting appointments are written through it so they are audited).
- **Delegation:** `DelegatedRecordingService`, `PrincipalDelegate`, `SecretaryOfficeAttachment` and `SecretaryAuthorityService`, with the SEC-05 rule that ended appointments carry no authority.
- **Tasks:** `TaskService::createWithLink()` creates the linked assignment. A `TaskHistory` observer posts progress and completion to the memo thread as Feedback.
- **Notifications:** `NotificationService`, extended with a memo argument. Email and push delivery are reused.
- **Audit:** `AuditLogger` for sign, decision, download, print, settings and access-denied events.
- **Search:** follows the `MailSearchIndexer` and `MailIndexedSearch` pattern (a maintained search column, FULLTEXT on MySQL, `LIKE` on SQLite) and plugs a `memos` category into `SearchService`.
- **Settings:** `Setting`, through a new `EMemoSettings` service modelled on `MailFeatureSettings`.
- **Reports and dashboards:** a new `EMemoReportService` follows `ReportService` conventions. Exports use openspout and dompdf.

### 2.5 History integrity (FR-11.2)

`MemoHistoryEntry`, `MemoMessage`, `MemoMinute` and `MemoDecision` throw `ImmutableRecordException` on `updating` and `deleting`, and their query builders refuse bulk `update`, `delete`, `upsert`, `increment` and `decrement`. None has an update or delete route, and `MemoHistoryEntryPolicy` denies every ability to everyone, administrators included. Each event stores `hash = sha256(prev_hash || canonical JSON of the row)`. A `ememo:verify-history` command reports any break in the chain. **Decision (Q7): no database triggers.** The guards above, the hash chain and the verify command cover the application; anyone with direct database write access can bypass triggers too (by dropping them), and the hash chain makes such edits detectable either way. Scheduling `ememo:verify-history` nightly is on the go-live checklist.

---

## 3. State machine

`MemoStatus` is the lifecycle. The colour tag is separate (section 4).

```
draft ──send for review──▶ under_review ──return──▶ draft
  │                             │
  └──────────sign & dispatch────┘
                 │
                 ▼  (reference issued, signature applied, body locked)
   ┌─ at_thru ──endorse (last Thru)──┐
   │    │ return for correction        ▼
   │    ▼                        at_gateway ──place before principal──▶ with_holder
   │  returned ◀───── return ──────┘    │ route for advice (stays at_gateway; adviser clock)
   │    │ (sender edits a correction    │
   │    │  copy and re-dispatches)      │ flag urgent (metadata only)
   │                                    ▼
   └──────────── (no Thru, no gateway) ──▶ with_holder
                                             │ minute ──▶ minuted (holder still owns it)
                                             │ For approval ──▶ for_decision
                                             │ circular ──▶ acknowledging
                                             ▼
                                          closed ──reopen (reason)──▶ with_holder
   dispatched, nobody has opened it ──recall──▶ recalled (terminal, the sender may copy it to a new draft)
```

| From                                       | Action                 | To                                             | Guard (enforced in policy and service)                                                                                                                                                                                                                                                |
| ------------------------------------------ | ---------------------- | ---------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `draft`                                    | Send for review        | `under_review`                                 | The drafter is not the signatory. A `review` clock starts for the signatory office.                                                                                                                                                                                                   |
| `under_review`                             | Return to drafter      | `draft`                                        | Signatory office holder.                                                                                                                                                                                                                                                              |
| `draft` or `under_review`                  | Sign and dispatch      | `at_thru`, `at_gateway` or `with_holder`       | Re-authentication succeeded. The actor holds the signatory position, or holds a "dispatch for" delegate scope (FR-2.3). The signature is the actor's own or a named delegate's. The To list is not empty. Category extra-Thru stops are present. A submission includes PS/ES as Thru. |
| `at_thru`                                  | Endorse                | next Thru, `at_gateway` or `with_holder`       | The actor holds the current Thru position. Sequential order.                                                                                                                                                                                                                          |
| `draft` or `under_review`                  | Remove a Thru level    | (same)                                         | A reason is required. It is logged and visible to that office (BR-02).                                                                                                                                                                                                                |
| `at_thru`, `at_gateway` or `with_holder`   | Return for correction  | `returned`                                     | The current holder or Thru office. The thread stays. The sender issues a correction memo that links back to it.                                                                                                                                                                       |
| `at_gateway`                               | Place before principal | `with_holder` (`for_decision` if For approval) | A gateway handler. Logged "by PA on behalf of PS". Advice briefs are attached.                                                                                                                                                                                                        |
| `at_gateway`                               | Route for advice       | `at_gateway`                                   | Starts an `adviser` clock. The brief comes back as an `advice_brief` attachment.                                                                                                                                                                                                      |
| `at_gateway`                               | Return to sender       | `returned`                                     | A gateway handler.                                                                                                                                                                                                                                                                    |
| `with_holder`, `minuted` or `for_decision` | Record decision        | (same)                                         | For approval only. A To-office holder who is **not** in a delegate session and is not a gateway secretary (BR-07). One decision; it locks.                                                                                                                                            |
| any open status                            | Close                  | `closed`                                       | For approval needs a decision (FR-6.1). Linked tasks are complete or acknowledged. Unfiled: warn, or block when `ememo.filing.block_close_unfiled` is on (BR-17). The thread locks.                                                                                                   |
| `closed`                                   | Reopen                 | `with_holder`                                  | A reason is required. The closing office may reopen within `ememo.reopen_window_days` (90). After that, only Records (BR-10).                                                                                                                                                         |
| `at_thru`, `at_gateway` or `with_holder`   | Recall                 | `recalled`                                     | The sender office. No recipient party has `first_opened_at` (FR-3.6).                                                                                                                                                                                                                 |
| any open status                            | Forward                | (same)                                         | Adds a `forwardee` party with a holder clock. Attachments are copied by reference.                                                                                                                                                                                                    |

Confidential memos skip the gateway (BR-15). The dispatcher routes them straight to `with_holder` for the principal. Confidential memos cannot have Cc offices, and the compose form says so.

---

## 4. Clock model (E9)

**`WorkingCalendar` service.** It works in Africa/Kampala time. Office hours (08:00–17:00) and working days (Monday–Friday) are settings. Dates in `public_holidays` are excluded.

- `addWorkingMinutes(CarbonImmutable $start, int $minutes): CarbonImmutable`
- `workingMinutesBetween(CarbonImmutable $from, CarbonImmutable $to): int`
- Starts outside office hours roll forward to the next working start. One working day equals the length of the configured office day (540 minutes by default).

**Clock arithmetic.**

- `budget_minutes = TAT working days × office-day minutes`. The TAT comes from `MemoPriority` (5 / 2 / 1 days, D3) or from the gateway setting.
- `elapsed = workingMinutesBetween(started_at, now) − paused_minutes` (minus the current pause if paused).
- `due_at = addWorkingMinutes(started_at, budget + paused_minutes)`, recomputed on pause and resume.
- Tag: `green` below the orange threshold (75%, a setting), `orange` from 75% to 100%, `red` once overdue. A paused clock keeps its tag and shows "Paused" in plain words.
- **The memo tag is the worst tag among open clocks.** A memo with no open clock is `grey`.

**Which clocks exist.**

| Kind       | Starts when                               | Budget                                                                                        |
| ---------- | ----------------------------------------- | --------------------------------------------------------------------------------------------- |
| `review`   | Draft sent for review                     | Priority TAT                                                                                  |
| `thru`     | The memo reaches a Thru office            | Priority TAT                                                                                  |
| `gateway`  | The memo enters the gateway               | `ememo.tat.gateway_days` (proposed default 1 working day; question Q4)                        |
| `holder`   | The memo reaches a To or forwardee office | Priority TAT                                                                                  |
| `assignee` | Minute or linked task                     | `min(chosen due, holder's due)`: the minute inherits the remaining TAT unless shorter (BR-12) |
| `queried`  | Query posted                              | Priority TAT. **The asker's clock pauses** until a Response answers the query.                |
| `adviser`  | Route for advice                          | Priority TAT                                                                                  |

Circulars have acknowledgement rows on `memo_parties`, not clocks, unless the action is For action (FR-6.4).

**Scheduled job: `ememo:tick`**, every 15 minutes, with `withoutOverlapping`.

1. Load open, unpaused clocks in chunks, using the `(completed_at, due_at)` index.
2. Recompute each tag. On a tag change, write a `tag_changed` event and notify the holder office.
3. On red, if `escalated_at` is null, escalate **once** to the holder's supervisor position (BR-14) and stamp it. Second-level escalation, when switched on, escalates once more to the next level.
4. Send reminders by priority cadence (settings): Normal at orange and then daily once red; Urgent at orange and then twice daily; Very urgent on dispatch, at orange and then every 2 hours.
5. Fire due bring-ups. The memo returns to Needs my action and a paused clock resumes.

**`ememo:daily`** at 06:30 Kampala time: coverage-gap check (FR-7.4), acknowledgement reminders for circulars, and the daily digest email for users who chose it. Urgent and red alerts are always sent instantly.

---

## 5. Actors, roles and capabilities

### 5.1 Who the actor is

A `MemoActor` value object is built once per request. It holds:

- the authenticated user;
- the delegate, when a "acting for" session is active;
- the delegate's memo scopes;
- substantive position IDs;
- acting position IDs, with an acting label such as "by X, acting Y";
- gateway units the user handles;
- registry and admin capabilities.

Every policy, folder query and presenter takes the actor. Nothing reads roles directly.

### 5.2 Prototype personas mapped to ATS

| Prototype                      | ATS                                  | Gets e-Memo access through                                                                           |
| ------------------------------ | ------------------------------------ | ---------------------------------------------------------------------------------------------------- |
| Commissioner, head of office   | `commissioner` with a position       | Position holder                                                                                      |
| Officer, PITO, ITO             | `officer` with a position            | Position holder                                                                                      |
| PA, Office of the PS (gateway) | `secretary` attached to the OPS unit | `SecretaryOfficeAttachment` to a gateway unit, plus an optional `PrincipalDelegate` with memo scopes |
| PS/ES                          | `ps`                                 | PS position holder                                                                                   |
| Records Officer                | `clerk`                              | The `ememo.registry` permission                                                                      |
| System Admin                   | `sysadmin`                           | The `ememo.admin` permission. No office, so no inbox and no memo content.                            |

### 5.3 New permissions (group `ememo`, added through `RoleSeeder` and a data migration)

| Permission             | Default roles                               | Grants                                                                                                      |
| ---------------------- | ------------------------------------------- | ----------------------------------------------------------------------------------------------------------- |
| `ememo.use`            | ps, commissioner, secretary, officer, clerk | The module itself. Composing still needs a current position.                                                |
| `ememo.registry`       | clerk                                       | Unfiled queue, filing, scan-in, register (no confidential content), reopening after 90 days, disposal lists |
| `ememo.reports`        | ps, commissioner, clerk, sysadmin           | Reports within organisational scope. Confidential memos appear as counts only.                              |
| `ememo.reports.export` | ps, clerk, sysadmin                         | Excel and PDF export                                                                                        |
| `ememo.admin`          | sysadmin                                    | E12 settings                                                                                                |

Position `workflow_capabilities` gain one optional value, `memo_sign`. Holders of positions at hierarchy level 40 or above (Principal and up) can sign by default. The capability lets administrators extend signing to other positions.

### 5.4 Reporting-line resolution (Thru suggestion and escalation)

`MemoReportingLine::supervisorOf(Position $p)`:

1. `supervisor_position_id`, when set.
2. Otherwise, the next more senior active position in the same unit (the closest `hierarchy_level` below `$p`'s), so a Principal reports to the Assistant Commissioner rather than straight to the Commissioner.
3. Otherwise, the head (lowest `hierarchy_level`) of the nearest ancestor unit that has one, walking up the tree to the ministry.

A Thru chain is suggested when the addressee is senior to the sender (lower `hierarchy_level`). It lists every office from the sender's supervisor up to, but not including, the addressee, and stops at an office as senior as the addressee, at a loop, or after 12 steps. Category extra-Thru stops are added, and submissions add PS/ES. Admin reports list positions that rely on the fallback, so the reporting lines can be set properly.

### 5.5 Business rules and where each is enforced

| Rule                                                                          | Enforced in                                                                                                                            |
| ----------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------- |
| BR-02 Removing a Thru level needs a reason, logged and visible to that office | `MemoRoutingService::skipThru()`. Writes a `thru_skipped` event and notifies the skipped office.                                       |
| BR-07 Delegates and PAs can never record a decision                           | `MemoPolicy::decide()` denies when a delegate session is active or the actor reaches the memo only through a gateway. Tested per role. |
| BR-10 Reopen within 90 days by the closing office, then only Records          | `MemoPolicy::reopen()`. The window is a setting.                                                                                       |
| BR-12 Minute due date inherits remaining TAT unless shorter                   | `MemoMinuteService`, which clamps the due date server-side.                                                                            |
| BR-14 The tag is the worst open clock, and red escalates once                 | `MemoClockService` and `ememo:tick` (`escalated_at`).                                                                                  |
| BR-15 Confidential memos skip the gateway and are visible only to parties     | `MemoDispatchService` and the `MemoVisibility` scope                                                                                   |
| BR-17 Closing an unfiled memo warns, or blocks when the setting is on         | `MemoLifecycleService::close()`                                                                                                        |
| BR-18 Nothing is hard-deleted; disposal only through an approved list         | No delete routes. Model guards. `MemoDisposalService` requires an approved list.                                                       |

**Confidential visibility.** `MemoVisibility::apply()` limits confidential memos to:

- holders of the From, To, Thru, minutee and forwardee positions, or users named on those rows;
- the drafter and signatory;
- delegates whose principal is a party and whose scopes include `confidential` (off by default).

The gateway, Cc offices, Records, administrators and report viewers are excluded. Reports and the register show confidential memos as counts only. This scope is part of every list, search, report, notification, attachment download and export query.

---

## 6. Routes, controllers and policies

All routes sit under `auth` and a new `ememo.enabled` middleware. It returns 404 when the switch is off, except for the three legacy routes, which keep showing the coming-soon page. Route model binding uses `uuid`.

| Method and URI                                    | Name                         | Controller                                                                                                                                      |
| ------------------------------------------------- | ---------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| GET `/ememo/dashboard`                            | `ememo.dashboard` (kept)     | `EMemo\DashboardController`: home cards, plus search when `?q=` is given                                                                        |
| GET `/ememo/inbox`                                | `ememo.inbox` (kept)         | `EMemo\FolderController@show` with folder `inbox`                                                                                               |
| GET `/ememo/create`                               | `ememo.create` (kept)        | `EMemo\ComposeController@create`                                                                                                                |
| GET `/ememo/folders/{folder}`                     | `ememo.folders.show`         | Folder list with filters and a cursor                                                                                                           |
| POST, PUT `/ememo/drafts`, `/ememo/drafts/{memo}` | `ememo.drafts.*`             | Save and autosave (FR-1.6), discard, send for review, return                                                                                    |
| POST `/ememo/drafts/{memo}/attachments`           | `ememo.attachments.store`    | Upload, 20 MB maximum, type allow-list                                                                                                          |
| GET `/ememo/routing/suggest`                      | `ememo.routing.suggest`      | Thru suggestion (JSON)                                                                                                                          |
| GET `/ememo/offices/search`                       | `ememo.offices.search`       | Office search by title or abbreviation (JSON)                                                                                                   |
| POST `/ememo/memos/{memo}/dispatch`               | `ememo.dispatch`             | Sign and dispatch, with re-authentication and throttling                                                                                        |
| GET `/ememo/memos/{memo}`                         | `ememo.show`                 | Memo view; records the read and the `opened` event                                                                                              |
| GET `/ememo/memos/{memo}/print`                   | `ememo.print`                | Official layout (HTML print and dompdf PDF); logs `printed`                                                                                     |
| GET `/ememo/memos/{memo}/history.pdf`             | `ememo.history.pdf`          | Memo history PDF                                                                                                                                |
| POST `/ememo/memos/{memo}/{action}`               | `ememo.actions.*`            | `endorse`, `return`, `forward`, `recall`, `minute`, `message`, `decision`, `close`, `reopen`, `bring-up`, `flag`, `file`, `acknowledge`, `task` |
| POST `/ememo/memos/{memo}/gateway/{action}`       | `ememo.gateway.*`            | `place`, `advice`, `return`, `flag-urgent`                                                                                                      |
| GET `/ememo/attachments/{attachment}`             | `ememo.attachments.download` | Authorised per request; logs `attachment_downloaded`                                                                                            |
| GET `/ememo/circulars/{memo}/coverage`            | `ememo.circulars.coverage`   | Acknowledgement report and reminders                                                                                                            |
| GET, POST `/ememo/acting`                         | `ememo.acting.*`             | Acting appointments, inbox delegation scopes, coverage gaps                                                                                     |
| GET, POST `/ememo/registry/*`                     | `ememo.registry.*`           | Unfiled queue, scan-in, register, subject files, disposal lists                                                                                 |
| GET `/ememo/reports/{report?}`                    | `ememo.reports.*`            | Reports with Excel and PDF export                                                                                                               |
| GET, PUT `/ememo/admin/*`                         | `ememo.admin.*`              | E12 settings                                                                                                                                    |
| POST, DELETE `/ememo/filters`                     | `ememo.filters.*`            | Saved filters (FR-10.4)                                                                                                                         |

**Policies:** `MemoPolicy` (view, update draft, dispatch, endorse, return, forward, recall, minute, message, decide, close, reopen, file, print, viewHistory), `MemoAttachmentPolicy`, `MemoGatewayPolicy`, `MemoHistoryEntryPolicy` (denies everything), `SubjectFilePolicy` and `EMemoAdminPolicy`. They are registered through `Gate::policy`, like `TaskPolicy` and `MailRecordPolicy`. **Every** state change re-checks the policy server-side and the optimistic `lock_version`.

**Services (`app/Services/EMemo/`):**

- `EMemoSettings`, `WorkingCalendar`
- `MemoActorResolver`, `MemoVisibility`, `MemoReportingLine`, `MemoOfficeDirectory` (wraps the shared title directory)
- `MemoDraftService`, `MemoSanitizer`, `MemoReferenceService`, `MemoSigningService` (with a `SignatureProvider` interface: `ImageReauthSignatureProvider` now, `PkiSignatureProvider` in phase 3)
- `MemoDispatchService`, `MemoRoutingService`, `MemoGatewayService`
- `MemoThreadService`, `MemoMinuteService`, `MemoTaskLinkService`
- `MemoClockService`, `MemoLifecycleService`, `MemoDecisionService`, `MemoCircularService`
- `MemoHistory` (event writer with the hash chain)
- `MemoNotifier`, `MemoSearchIndexer`
- `MemoRegistryService`, `MemoDisposalService`, `EMemoReportService`, `MemoDashboard`
- `ActingAppointmentService` (with an `ActingAppointmentSource` interface for the ISACS seam) and `CoverageGapDetector`
- `EdrmsExporter` interface: a phase-2 seam with no implementation yet

**Jobs and commands:** `ememo:tick` (every 15 minutes), `ememo:daily` (06:30), `ememo:verify-history`, `ememo:reindex`, plus a queued `FanOutMemoNotifications` job for circulars and large To lists. Both commands are added to `routes/console.php`, next to `ats:notify-overdue`.

**Notifications** (through `NotificationService`, category `memo_updates`): received, Thru endorsement needed, gateway arrival, placed before you, minuted to you, query awaiting you, response received, decision recorded, returned, recalled, tag orange, tag red, escalation, bring-up due, circular to acknowledge, coverage gap, task feedback.

- **Emails carry only the subject, sender office, priority and a link. Never the body or attachments.**
- Confidential memos use the existing `sensitive` flag, so the email does not carry the subject either.
- Urgent, Very urgent and red alerts are sent instantly. Other alerts go into the daily digest when the user has chosen it.

---

## 7. Pages (Inertia, React, TypeScript)

One page set works in **Basic and Full mode**. `EMemoLayout` reads `mailMode` and wraps the page in `BasicSettingsShell` (Basic) or the ATS `AppShell` (Full). Inside, it renders the prototype's folder rail (primary folders, then a "More folders" toggle) and a **New memo** button. It reuses the components in `resources/js/components/ats` (`modal`, `slideover`, `timeline`, `cursor-pagination`, `badges`, `stat-card`, `empty-state`, `toast-stack`, `form-error-summary`, `recipient-picker`, `staff-officer-picker`) and the theme tokens in `app.css`. No new colour values are added; any memo-specific CSS uses existing variables only.

| Page                      | Contents                                                                                                                                                                                                                                                                                                                                              |
| ------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `ememo/dashboard`         | Overdue, Due soon, On track and Bring-ups today cards. Needs my action table. Waiting on others list. Search results when `?q=` is given.                                                                                                                                                                                                             |
| `ememo/folder`            | Folder list: bold unread rows; status word with colour (never colour alone); priority and confidential pills; filters, More filters and saved filters; cursor pages; Export.                                                                                                                                                                          |
| `ememo/compose`           | Basics, Recipients (ordered To, Thru chips with a reason when one is removed, Cc), Content (subject of at most 250 characters, rich-text editor, attachments), Handling. A route-preview card and "What happens when I send?". Autosave.                                                                                                              |
| `ememo/show`              | Status bar ("Awaiting …"); few primary actions plus a **More** menu; the official paper memo; a side panel with **Thread**, **Route** (stops and a clocks table) and **History** tabs. Dialogs for minute, decision, task, forward, bring-up, file, close, reopen, recall, return, gateway place, advice and return, and sign with re-authentication. |
| `ememo/print`             | Blade template shared by the browser print stylesheet and dompdf: letterhead, crest, flag rule, memo type, the TO/THRU/CC/FROM/DATE/REF block, the subject in capitals, body, signature block ("Signed for the PS by PA under delegation" where it applies), attachments list, CONFIDENTIAL watermark and CLOSED stamp.                               |
| `ememo/circular-coverage` | Offices addressed, acknowledged, pending and coverage; Remind pending; Acknowledge for my office.                                                                                                                                                                                                                                                     |
| `ememo/acting`            | Acting appointments (live, scheduled, ended), inbox delegations with scopes, coverage-gap notices.                                                                                                                                                                                                                                                    |
| `ememo/registry/*`        | Registry desk cards, unfiled queue ("File · next folio"), scan-in, memo register, reference series, subject files and retention, disposal lists.                                                                                                                                                                                                      |
| `ememo/reports`           | The report catalogue, scope filters and export.                                                                                                                                                                                                                                                                                                       |
| `ememo/admin/*`           | TAT rules, orange threshold, office hours, reminders, escalation and reopen window; public holidays; gateways; categories; minute phrases; letterheads and signatures; templates; reference patterns.                                                                                                                                                 |

**Navigation:**

- **Basic mode:** the header's e-Memo menu shows **Create memo**, **Memo inbox** and **Needs my action**. The home quick actions point at the same pages. The home "Search memos" box lands on `ememo.dashboard?q=`, which now runs a real search.
- **Full mode:** `NavigationService` adds an **e-Memo** item for users with `ememo.use`. Records gets **Registry desk**, and administrators get **e-Memo settings** inside the settings area.
- Every e-Memo entry point is hidden unless the switch is on, and the routes enforce the same rule.

**UI logic covered by Vitest:** tag and status wording, folder counts, the Thru-skip dialog, the 250-character subject counter, the BR-12 due-date clamp hint, compose type rules (circular and submission notes), the More menu, and the thread composer's direct or all audience.

---

## 8. Replacing the placeholders

- `EMemoController` is split into `App\Http\Controllers\EMemo\*`. The three legacy route names stay on the same URLs.
- `ememo/coming-soon.tsx` remains the page shown **when the switch is off**, so production behaviour does not change before go-live.
- `BasicHomeSummary::memos` returns needs-action, overdue, due-soon and bring-ups-today counts when the switch is on, and `null` when it is off (the current behaviour).
- `HandleInertiaRequests::basicFeatures['ememo']` becomes `config('ememo.enabled') && $user->can('ememo.use')`.

---

## 9. Feature switch, settings and open decisions

**Switch.** `config/ememo.php` sets `'enabled' => env('EMEMO_ENABLED', false)`. Tests switch it on. There is no pilot-unit restriction: once switched on, e-Memo is open to every unit (decision on Q3).

**Settings (`EMemoSettings`).** Every change writes an `AuditLog` entry with the before and after values.

| Key                                                        | Default                                                                                                                      | Decision                                                                                                           |
| ---------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------ |
| `ememo.tat.normal_days`, `urgent_days`, `very_urgent_days` | 5 / 2 / 1                                                                                                                    | **D3**                                                                                                             |
| `ememo.tat.gateway_days`                                   | 1                                                                                                                            | New: D4                                                                                                            |
| `ememo.orange_threshold_percent`                           | 75                                                                                                                           |                                                                                                                    |
| `ememo.office_hours.start` and `end`, `ememo.working_days` | 08:00, 17:00, Mon–Fri                                                                                                        |                                                                                                                    |
| `ememo.reminders.*`                                        | Cadence from the prototype                                                                                                   |                                                                                                                    |
| `ememo.escalation.second_level`                            | off                                                                                                                          |                                                                                                                    |
| `ememo.reopen_window_days`                                 | 90                                                                                                                           |                                                                                                                    |
| `ememo.signing.method`                                     | `image_reauth`                                                                                                               | **D1**: legal opinion on signature image plus re-authentication                                                    |
| `ememo.signing.allow_totp`                                 | on                                                                                                                           |                                                                                                                    |
| `ememo.reference.pattern.{type}`                           | `MoES/{OFFICE}/MEMO/{YYYY}/{NNNN}`, `MoES/{OFFICE}/LM/{YYYY}/{NNNN}`, `MoES/PS/CIRC/{YYYY}/{NNNN}`, `MoES/SUB/{YYYY}/{NNNN}` | **D2**: registry reference format. The pattern is validated, and changing it never renumbers memos already issued. |
| `ememo.reference.office_code_source`                       | Unit code (for example `LEIT`)                                                                                               | Part of D2                                                                                                         |
| `ememo.filing.block_close_unfiled`                         | off (phase 1)                                                                                                                | BR-17                                                                                                              |
| `ememo.attachments.max_kb`, `ememo.attachments.types`      | 20480; pdf, doc(x), xls(x), jpg, png                                                                                         |                                                                                                                    |
| `ememo.digest.time`                                        | 07:00                                                                                                                        |                                                                                                                    |
| Categories and funds check                                 | Prototype list                                                                                                               | D10 (from the readiness page)                                                                                      |
| EDRMS export format                                        | Seam only                                                                                                                    | D11 (from the readiness page)                                                                                      |

**Demo data.** `EMemoDemoSeeder` mirrors the prototype's eight sample memos for training. It runs only when `EMEMO_DEMO_SEED=true`, refuses to run when `app()->isProduction()`, and is never called from `DatabaseSeeder`.

---

## 10. Build phases

Each phase ends with these checks green, then one or more commits on `main`. **Nothing is pushed.**
`php artisan test`, `npm run test:ui`, `vendor/bin/pint --test` (changed files), `npm run lint`, `npm run format:check`, `npm run build`.

| Phase | Deliverables                                                                                                                                                                                                                | Key tests                                                                                                                                                                                                                                                                             |
| ----- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1     | Migrations, enums, models and guards; `EMemoSettings`; `WorkingCalendar`; `MemoReferenceService`; `MemoActor` and `MemoVisibility`; `MemoReportingLine`; policy skeletons; permissions; config switch                       | Working-day maths across weekends, holidays and out-of-hours starts; reference series uniqueness and no gaps (parallel processes on MySQL where available; rolled-back transactions on SQLite); history immutability and hash chain; confidential visibility; reporting-line fallback |
| 2     | Compose, drafts, autosave, templates, letterheads, sanitiser, attachments, review, sign and dispatch with re-authentication, "for" signing, Thru suggestion and skip, return, forward, recall, official view and print, PDF | BR-02; re-authentication failure and throttling; dispatch-for scope; recall after opening refused; submission forces PS/ES Thru; sanitiser strips scripts and event handlers                                                                                                          |
| 3     | Folders, read receipts, flags, saved filters; thread with all message kinds; minutes with BR-12; queries with paused clocks; bring-up; linked ATS Tasks and feedback sync                                                   | BR-12; query pauses and resumes; correction leaves the original untouched; task progress posts Feedback; folder N+1 query-count tests                                                                                                                                                 |
| 4     | Gateway queue and triage, advice briefs, For my decision, decisions, circulars and acknowledgements, submissions with the Minister's decision                                                                               | BR-07 per role and in delegate sessions; BR-15; a For-approval memo cannot close without a decision; the decision locks; circular coverage                                                                                                                                            |
| 5     | Acting appointments (columns on `user_positions`), "by X, acting Y", the Acting for folder, delegation scopes, coverage gaps, ISACS seam                                                                                    | Acting label in events; an ended acting appointment loses access (SEC-05); confidential scope off by default                                                                                                                                                                          |
| 6     | Clocks, tags, `ememo:tick`, escalation, reminders, digest, notifications and email rules, search                                                                                                                            | BR-14 (escalates only once); tag is the worst clock; emails carry no body; search respects confidentiality                                                                                                                                                                            |
| 7     | Subject files, folios, retention, unfiled queue, scan-in, register, disposal lists, BR-17 and BR-18, EDRMS seam                                                                                                             | BR-17 warn and block; BR-18 has no delete path; folio numbers are unique                                                                                                                                                                                                              |
| 8     | E12 admin pages, reports and exports, the home dashboard, replacing the placeholders, navigation in both modes behind the switch, demo seeder                                                                               | BR-10; confidential counts only in reports; navigation hidden when the switch is off; existing navigation tests still pass                                                                                                                                                            |

### 10.1 Phase 2 notes (as built)

- **Routes.** Every new route sits in the `ememo.enabled` middleware group and answers 404 while the switch is off. The existing menu routes (`ememo/create`, `ememo/dashboard`, `ememo/inbox`) still show the coming-soon page when it is off.
- **Editor and sanitiser.** Tiptap (bold, italic, underline, lists in 1-2-3 or i-ii-iii, quotes, tables). HTMLPurifier cleans every body on save with an allow-list of formatting tags. Links, images, styles and event handlers are removed; the browser is never trusted.
- **Autosave.** Saves 3 seconds after the last change. `lock_version` refuses a stale tab with 409 instead of overwriting. History records `draft_edited` at most once every 15 minutes per person, so autosave does not flood the history.
- **Signing.** Re-authentication by password, or a 6-digit authenticator code when the setting allows it and the signer has two-factor on. 5 failures in 15 minutes lock signing for that user; each failure is audited. A delegate signs "for" the principal only with the `dispatch_for` scope, and confirms with their own password.
- **Routing.** Thru stops come from the reporting line. Category stops and the submission's PS/ES stop cannot be removed. Removing a suggested stop needs a reason (BR-02), shown on the route and recorded as `thru_skipped`. After the last Thru the memo enters the gateway when one is set for the To office and the memo is not confidential (BR-15).
- **Recall.** Refused as soon as any recipient office has opened the memo; the message names the office and the time. A recalled or returned memo can be copied to a new linked draft. The original is never changed.
- **Interim dashboard.** Lists "Needs my action", "Drafts and reviews" and "Recent memos" until the phase 3 folders replace it.
- **Deviations from the prototype.**
    1. The due date is worked out from the priority and shown read-only. The prototype has an editable due-date field.
    2. Until the signature-upload page (phase 8) exists, a memo without a stored signature image shows the office, the signer and "Signed electronically after re-authentication".
    3. The memo page has Route and History tabs. The Thread tab comes in phase 3; gateway placing and advice come in phase 4.
    4. Email notifications for dispatch, return and forward are deferred to phase 6, with the other notification rules.
    5. The history PDF export is deferred to phase 8 with the other exports.

### 10.2 Phase 3 notes (as built)

- **Folders.** Inbox, Needs my action, To endorse (Thru), Sent and Drafts sit in the folder rail. Copied to me, Minuted out, Bring-up, Flagged and Closed sit under "More folders". Gateway and decision folders came in phase 4 (section 10.3); the Acting folder comes in phase 5. Every folder runs through `MemoVisibility` first, so confidential memos never appear to non-parties. Pages hold 25 rows, with offset pagination because `due_at` can be null. Rows come from subqueries and eager loads, and a test checks that the query count does not grow with the number of memos. The rail counts inbox (unread only), Needs my action, To endorse and Drafts.
- **Read state and flags.** A memo is unread until opened, and again when someone else writes in its thread. Flags are personal (`memo_reads.flagged_at`). Saved filters are personal, per folder, up to 50 per person.
- **Thread.** Reply, query, response, feedback, comment and correction. Copied offices may only comment, and only when the sender allowed it. A direct message, and any file posted with it, is visible only to its author's and recipient's offices; the attachment download checks this on every request. A correction is a new message pointing at the original, which stays unchanged. Messages are append-only at the model level.
- **Queries (paused clocks).** A query goes to one office. The asker's open clocks pause and a Queried clock starts for that office. The response completes the Queried clock and resumes the paused ones; the paused working minutes are added back to the due time.
- **Minutes (BR-12).** The holder (an addressed or forwarded office) or a minutee may minute to up to 10 offices or named officers, for action, information or comment. For action or comment, the due time is the requested day's close of business, but never later than the minuter's own earliest open deadline. With no date asked, it inherits that deadline; with no deadline, the priority's TAT applies. The dialog explains when a date was limited. Minuting moves a "with holder" memo to "minuted".
- **Bring-up.** One active bring-up per person per memo. "Awaiting external input" pauses that person's clocks until the date or until they cancel. `ememo:bring-ups` fires due bring-ups every 15 minutes (it joins `ememo:tick` in phase 6). Folders and the dashboard also fire the viewer's own due bring-ups when they load.
- **Linked ATS assignments.** Created from the minute dialog ("Also create a linked ATS assignment") or from More → Create linked ATS assignment, through the existing `TaskService` and `TaskPolicy::create`. Progress, completion, submission, review and reassignment on the task post Feedback in the memo thread after the task change commits. A failure there is reported but never undoes the task change. Completing the task completes the linked minute clocks. The task page shows "Created from memo …" to people who can open the memo.
- **Dashboard.** Cards for Overdue, Due soon, On track and Bring-ups today (each opens the filtered folder), Needs my action, and Waiting on others. Search covers subject, reference and sender of memos the person can see; full-text search over bodies and attachments is phase 6.
- **Deviations from the prototype.**
    1. Minutes cannot be "for approval": approval stays with the addressee (decisions come in phase 4).
    2. The thread lives in a tab of the side panel rather than under the memo paper, so the paper stays readable on narrow screens.
    3. A minute's due date uses the end of the office day in Kampala, not a time of day chosen by the minuter.

### 10.3 Phase 4 notes (as built)

- **Gateway queue (E4).** A memo addressed to a principal with an active gateway waits "at the gateway" with a Gateway clock (1 working day by default). The queue lists it for the gateway's handlers: secretaries attached to the gateway unit, and delegates with the `manage_gateway` scope. Handlers may **place** it before the principal, **route it for advice**, **return it to the sender** or **flag it urgent**. Each action is recorded as the handler's own, on behalf of the gateway unit. Placing delivers the memo: a For-approval memo becomes "awaiting decision".
- **Advice briefs.** Advice is sought from one office at a time. The adviser gets a minute "for comment" and an Adviser clock, and an "Advice brief" option in the thread composer. Posting the brief completes the clock and marks the request done. The memo can be placed before every brief is back. A brief that arrives later still lands in the thread.
- **BR-15.** Confidential memos skip the gateway and go straight to the addressee. Gateway handlers cannot see them, and they never appear in the queue.
- **Decisions (BR-07).** Only an addressed office holder, in person, records the decision: approved, approved with conditions, not approved, or deferred. Every outcome except a plain approval needs a note. A formally acting holder may decide; a PA, gateway handler or delegate session never may, and "For my decision" is empty in a delegate session. A memo has one addressee decision. A unique index enforces it, the decision model is append-only, and the decision goes into the audit log. Once the decision is recorded the memo stays with the holder until it is closed.
- **Submissions and the Minister's decision (FR-6.5).** Nobody works the Minister's office in ATS. Once a submission passes its PS/ES Thru stop, the PS holder, or a handler of the gateway whose principal is the PS, records the decision the Minister took. That record carries who decided, an optional note and an optional signed copy. The record shows who entered it. The Office of the PS sees submissions that go through the PS for this purpose, and they appear in its gateway queue until the decision is recorded. After that the PS's Thru office closes the submission.
- **Circulars (FR-6.4).** Addressed and copied offices acknowledge for their office; an office holding several addressed positions acknowledges them all at once. Information circulars have no clocks. The sending and signing offices, and Records, see the coverage page: offices addressed, acknowledged and pending, with who acknowledged and when. Reminders to pending offices come with notifications in phase 6.
- **Closing and reopening (BR-10).** The office the memo is with closes it; for a circular, the sending office does. A For-approval memo cannot close without a decision, and a memo with open linked ATS assignments cannot close either. The close dialog lists what is blocking. Closing stops every clock and makes the thread read-only. The closing office may reopen it within the reopen window (90 days by default); after that only Records may. Reopening starts a new Holder clock on the closing office. BR-17 filing comes with the registry in phase 7.
- **Tests.** `phpunit.xml` now pins `EMEMO_ENABLED=false`, so a local `.env` with the switch on does not change test results. The e-Memo tests turn it on themselves.
- **Deviations from the prototype.**
    1. Flag urgent marks the memo for the principal but does not change its priority or deadline, because the signed memo cannot change.
    2. The Minister's decision is recorded by the Office of the PS rather than by a Minister's account, since the Minister has no ATS account.
    3. "Remind pending offices" on the coverage page waits for phase 6 notifications.

### 10.4 Prototype parity pass (as built)

Every product page and action in `ATS-eMemo-Prototype.html` is reproduced in the ATS theme. The prototype's meta pages (Readiness, Features, Spec IDs) are not part of the product.

- **Dashboard and rail.** The prototype's greeting, search, KPI cards, "Needs my action" table and "Waiting on others" list. The folder rail has New memo, Home, the primary folders with counts (red when overdue) and More folders.
- **Who may draft.** Everyone except Records and Admin, as in the prototype. Holders draft from their own office and up to three supervisors up the reporting line, "for review and signature". A PA attached to an officer (`secretary_office_attachments`) drafts from that officer's office, and never signs. The New memo button appears only when the person has at least one From office.
- **Compose.** Drag-and-drop attachments (several at once), switches, route preview as pills, and two new Handling fields:
    - **Due date.** The sender may pick the day the addressee's action is due. Their Holder clock then runs to the close of business that day, instead of the priority's turnaround. This needed the column `memos.requested_due_on`, which is nullable, additive and reversible.
    - **Subject file (optional now).** The sender may pick an open, non-confidential file. At dispatch the memo takes that file's next folio.
- **Folders.** The table columns are Status, Subject, From, With and Days. The filter row has search, status and More filters (priority, type, action, date). **Export** gives an Excel sheet of the rows the person can see, with the current filters. It holds subjects, references and offices, never bodies or attachments. Exports are throttled and every one is written to the audit log.
- **Memo page.**
    - **Link subject file** (More): the holder files an open memo, and it takes the next folio under a row lock. A confidential file takes only a confidential memo, and once a memo has a folio only Records may move it.
    - The file and folio show at the right of the toolbar.
    - The action buttons carry icons, and Minute is secondary when a decision is due.
    - Dialogs use the prototype's wording: Confirm signature, Sign & dispatch, Bring-up (BU), Create ATS assignment.
- **Coverage.** Uses the prototype's four KPI cards and has "Acknowledge for my office" when the viewer's office still owes an acknowledgement.
- **Timezone fix.** Minute deadlines, requested due dates and the "since" filter are stored in the app's timezone (Kampala wall-clock), as `WorkingCalendar` does. Before this fix they landed three hours early.
- **Deliberate differences.**
    1. "Send for review" shows only when the From office is not the person's own. The prototype always shows it, but sending your own memo to yourself for review does nothing.
    2. "Remind pending" on the coverage page comes with notifications in phase 6.

### 10.5 Fixes after the parity pass, and Phase 5 notes (as built)

**Fixes**

- **Who can draft.** From offers only offices that may sign (hierarchy level 40 or above, or the `memo_sign` capability):

    - offices the person holds that may sign;
    - then up to three signing offices up the reporting line, for review and signature;
    - a PA's officer;
    - for someone with no position yet, the head office of their unit or department.

    Locally this took drafting from about 160 to 345 of 354 active users. Before the fix, 179 office holders below the signing level got "You may not sign for this office" on Sign & send. The nine left are data gaps: units with no positions, or users with no unit or department, including the PS (user 2).

- **System administrators** use e-Memo like anyone else. Visibility still limits them to memos they are a party to, and confidential memos stay hidden.
- **Compose** no longer shows category, template, letterhead or subject file. Priority and action required are hidden and default to Normal and For action. Saves run one at a time, so Save or Sign never races an autosave.
- **More folders** are open by default.

**Phase 5 (E7)**

- **Acting appointments** are extra, non-primary `user_positions` rows with `is_acting`, a period, a reason and the appointing officer. They never change the officer's own post, role or title.
    - The office's supervisor on the reporting line (explicit or by the unit tree) appoints, as do e-Memo administrators and the system administrator.
    - Overlapping appointments to one office are refused.
    - Ending one takes effect at once; a scheduled one is cancelled. Both are audited.
    - Authority follows `UserPosition::current()`, so nothing carries over before the start or after the end (SEC-05).
- **"By X, acting Y"** is recorded on every action taken in an acting office.
- **Acting for folder.** Open memos for the offices held in an acting capacity. It appears in the rail only while the person is acting, together with the prototype's acting chip ("Acting AC/ICT until 18 Dec").
- **Acting & delegation page.** Appointments (Live, Scheduled, Ended), New acting appointment, End now, coverage gaps, and inbox delegations with their scopes.
    - The principal, in person, or an administrator edits a delegation's e-Memo scopes. View is added whenever another scope is chosen, and Confidential is off unless switched on.
    - **Deviation:** creating a delegate assignment stays with administrators (Admin › Principal delegates). A delegate session acts as the principal across all of ATS, not just e-Memo. "Delegate my inbox" therefore sets the scopes of an existing assignment.
- **Coverage gaps (FR-7.4).** Active offices that memos are waiting on, with no current holder or acting officer. They are shown to the office's supervisor and to administrators, as counts only. The daily nudge comes with notifications in phase 6.
- **Circulars page.** Circulars, and memos asking for acknowledgement, that the person can see. It shows progress, "Acknowledge" when their office still owes it, and a link to the coverage page where allowed.
- **ISACS seam (FR-7.5).**
    - `App\Contracts\EMemo\ActingAppointmentFeed` is bound to an empty feed by default.
    - `php artisan ememo:sync-acting` imports rows by `external_reference`, with source `isacs`.
    - To connect ISACS, bind a real feed.

### 10.6 Compose follow-ups and Phase 6 notes (as built)

**Compose**

- The route preview side panel is gone, so the form uses the full width.
- From shows the person writing the memo and the post they occupy (for example "Daniel Okello · IT Officer").
- **Nobody picks a signatory while drafting.**
    - If the writer's own office may sign, they sign and send.
    - Otherwise the draft goes to the nearest senior office on their line, which signs it when it arrives there.
    - That office is never one the memo is addressed to. Addressing the supervisor moves signing to the next office up.

**Notifications (FR-10.5)**

- `MemoNotifier` sends every memo alert through `NotificationService`, category `memo_updates`, linked to the memo by `related_memo_id`.
- Anyone who cannot open the memo is dropped. A confidential memo therefore never alerts the gateway, Cc offices or administrators.
- Alerts are sent after the action's transaction commits. A keyed alert reaches each person only once.

| When                                                                                     | Who is told                                                                                                          |
| ---------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------- |
| A clock opens: review, Thru, gateway, holder, minute, query, advice                      | The office holding it (acting holders included), the named officer, or the gateway's PA                              |
| Dispatched                                                                               | Cc offices ("copied to you"); addressees of circulars or acknowledgement memos that have no clock ("to acknowledge") |
| Returned, or returned to the drafter                                                     | The originating office and the drafter                                                                               |
| Decision recorded                                                                        | The originating office and the drafter                                                                               |
| Thru office removed (BR-02)                                                              | The removed office                                                                                                   |
| Query answered                                                                           | The asker                                                                                                            |
| Bring-up due                                                                             | Its owner                                                                                                            |
| Due soon (orange), overdue (red), reminders, escalation                                  | The clock's holder; the supervisor for escalation                                                                    |
| Coverage gap, each morning                                                               | The gap office's supervisor (counts only)                                                                            |
| Acknowledgement still owed, each morning from the first working day, or "Remind pending" | The pending offices                                                                                                  |

- **Email rules.**
    - An email carries the subject, the reference, the sender, the priority and a link. It never carries the body or attachments.
    - For a confidential memo the email says only "You have a new secure ATS notification", and the in-app text says "a confidential memo" instead of the subject.
- **Preferences.** Notification settings gain e-Memo updates (on by default) and the e-Memo daily digest (off by default).
    - With the digest on, routine alerts stay in the app and arrive in one email each morning, with subjects only.
    - Urgent and very urgent memos, overdue alerts, reminders and escalations are always emailed at once.

**Clocks and escalation (E9, BR-14)**

- `ememo:tick` runs every 15 minutes and replaces the separate bring-up schedule; `ememo:bring-ups` remains for manual runs.
    - It turns clocks orange once 75% of the working time is used (a setting) and red at the due time. Each change is written to the history and alerted.
    - The memo shows its worst open clock.
    - A red clock escalates **once** to the holder's supervisor on the reporting line. With second-level escalation on, it escalates once more after a further working day.
    - While red, the holder is reminded on the priority's cadence (in working minutes, from settings).
    - Every step is stamped on the clock, so repeated runs never repeat it.
- The supervisor a step was escalated to can open that memo. **For a confidential memo, escalation is recorded but the supervisor is not told and cannot open it** (BR-15 wins over BR-14).
- `ememo:daily` runs at 06:30 Kampala time and sends coverage-gap alerts, acknowledgement reminders and digests.

**Search (FR-10.2)**

- `memos.search_text` holds the reference, subject, sender, body, messages everyone on the memo can read, and attachment names. Direct messages are never indexed.
- It is refreshed on every history event that changes content. `php artisan ememo:reindex` rebuilds it.
- Dashboard and folder search use it: FULLTEXT on MySQL, LIKE elsewhere. The visibility scope still decides which memos appear.
- Attachment _content_ is not indexed (readiness item).

**Remind pending.** It is shown on the coverage page to those allowed to see coverage, while offices are pending. A reminder goes out at most once an hour per office, and each one is audited.

---

### 10.7 Workflow corrections: originator, chain, return and resubmit (as built)

The memo now follows the Ministry's real flow, replacing the review-and-sign-by-a-senior-office model that put a senior office (for example C/LEIT) on the FROM line of memos written by junior officers.

- **The originator is the author.** FROM offers only the writer's own offices: their substantive post first, then any office they formally act in. The originator signs and submits their own memo at any grade (`signatoryFor` no longer needs the signing level). "Send for review" and "Signed by" are gone from the form. A person with no office cannot originate (they see a 403). A PA writes for the PS only in a delegate session.
- **The chain is the originator's.** Thru is exactly the officers they enter, in that order. The reporting line is offered as a one-click "Add them to the chain", never imposed. Leaving a level out needs no reason: the BR-02 skip-reason check is removed (deviation). Offices required by rule (a submission through the PS, a category rule) are still added: rule stops first, chosen officers next, the PS last. Only the officers in the chain and the addressee see and act on the memo, one at a time.
- **Actions in the chain.** "Forward / endorse" passes the memo on, with an optional minute. "Return for revision" needs a reason and goes straight to the originator, whoever returns it, including the addressee.
- **Return and resubmit.** The originator revises the text (subject, body, due date, attachments). The route, addressees, type and confidentiality are locked while revising. Resubmission keeps DATE and REF, increments `memos.version`, saves the text in the append-only `memo_versions` table, and records a `resubmitted` event with the version and where it resumes. Setting `ememo.routing.resume_at_returner` (default on) resumes at the officer who returned it; officers before them stay done. When the setting is off, routing restarts at the first Thru officer. "Copy to a new draft" is now only for recalled memos.
- **Address block** (memo page and print/PDF):
    - TO: the addressees.
    - THRU: numbered, in order, and omitted when there are none.
    - FROM: the originator's name, rank (post) and office (unit), snapshotted on `memos.originator_*` at first submission.
    - DATE and REF: issued once, on first submission. Before that they read "Draft – issued on submission". After a resubmission, a REVISION line shows the version and the resubmission date.
    - REF follows the existing per-type reference pattern setting (`ememo.reference.pattern.*`, D2).
- **Audit trail.** Every entry stores the officer's post and the memo version in its metadata, alongside the existing name, time, action and comment or reason. The memo page labels actions Created, Submitted, Forwarded, Returned for revision, Resubmitted and Minuted. The Versions list under the history shows every submitted version.
- **Migration** `2026_12_09_000006` (additive, reversible): `memos.version`, `last_submitted_at`, `originator_name`, `originator_rank`, `originator_office`, and the `memo_versions` table.
- **Tests:** `MemoChainTest` covers the acceptance checks; the compose UI tests check the FROM text and the route line.

### 10.8 One-time codes for signing (as built)

- **No passwords.** Submitting or resubmitting a memo needs a 6-digit one-time code: emailed to the person signing, or the current code from their authenticator app. This replaces the password described in sections 2 and 10.1. `signature_method` is `image_otp`; memos signed before keep `image_reauth`.
- **Emailed codes** (`MemoSigningCodes`, table `memo_signing_codes`) work once, for one signer and one memo, for 10 minutes. Only a hash is stored. Asking again cancels the previous code, after 30 seconds. No code is sent until the memo is complete, and a submission that fails for another reason leaves the code usable. Five wrong codes in 15 minutes still lock signing for that person.
- **Delegates** receive and enter their own code.
- **Development.** The code is also shown in the dialog when `APP_ENV` is `local`, `development`, `dev` or `testing`. `EMEMO_SHOW_SIGNING_CODE` turns this on for another test server, or off. It never shows when `APP_ENV=production`.
- **Before go-live.** `APP_ENV` must be `production`. Email must be set up under Settings, and each person needs an email address on their account or an authenticator app (Security page). Someone with neither cannot submit a memo; the dialog tells them what to do.

### 10.9 Inbox and memo page (as built)

- **The inbox keeps its memos.** A memo that came to an officer's inbox stays there after they read, answer, return or close it, and after the originator receives or resubmits it. Closed memos are in Closed as well. Only a recalled memo leaves. The unread count is unchanged: a memo is new again only to the person it came back to. Memos to endorse stay in To endorse (Thru), as before.
- **History first.** The panel beside a memo opens on History, followed by Thread and Route.

### 10.10 Memo layout and the position audit (as built)

- **Header.** The crest and the ministry's name are on one line with the postal address beneath, on screen, in print and in the PDF. Internal memos also show the officer's department below the address. No other type does.
- **Minutes and comments.** They are below the memo body and attachments, on screen, in print and in the PDF. The section opens with the memo's flow (ITO → PITO → C/LEIT) and then has one numbered step per action, oldest first: place on the route (From, Thru 1, To), name and role, what they did and who it went to, comment, signature and date. `MemoMinuteTrail` puts it together from the signed minutes, Thru minutes written before minutes were signed (held only in the history), and comments Thru officers posted to everyone in the thread. Messages to one office stay private and are never printed.
- **Custom type.** The writer enters their own memo type (`memos.custom_type`, up to 60 characters). It is printed as the heading and shown in lists. Custom memos are routed like internal memos and numbered in their own series (`GEN`).
- **From line.** Name and short role title only: "Aneru – ITO". `MemoShortTitle` works out officer grades from the post's title, so a wrong short name in the title directory cannot change a grade.
- **History shows key actions only.** The panel lists creating, submitting, forwarding, returning, minuting, comments, questions, clarifications, decisions, closing, receiving and reopening (`MemoEventType::keyValues`). Opening, editing, printing, downloads, clocks and filing are still recorded in `memo_events`, and printing and downloads in the system audit log, but are not listed.
- **Position audit.** `php artisan ats:audit-positions` writes a spreadsheet of duplicate, vacant and wrongly linked posts, with a recommended fix for each, to `storage/app/private/reports`. It changes no data. The report names staff, so it is never committed. The To and Thru lists will show each post once, with its officer and department, after the fixes are approved and made.

### 10.11 Registry, Phase 7 (as built)

Records (`ememo.registry`, the clerk role by default) has four pages under `/ememo/registry`, linked from Work in the rail: the registry desk, the memo register, subject files and retention, and disposal lists. `MemoPolicy::registry`, `MemoPolicy::fileInRegistry` and `MemoDisposalListPolicy` guard them. They are closed to system administrators and to delegate sessions.

- **Filing (FR-8.2, FR-8.3).** Records files from the unfiled queue, oldest first. The suggested file is the one the unit last filed on, or else an open file it owns. `MemoFilingService` is the only place a folio is given. Records can move a filed memo with a reason; the folio it leaves is never used again. The office holding a memo can still file it once from the memo page.
- **Confidential memos (BR-15).** Shown to Records as counts only: unfiled, in the register, and past retention. The register's count ignores the filters, so a search cannot reveal what a confidential memo says. The office holding one files it. Confidential memos cannot yet go on a disposal list.
- **Scan-in (FR-8.5).** PDF only. The memo is from the office that wrote it, not from Records, and goes to the addressee, through the gateway if there is one. It is numbered in its own series, `MoES/PAPER/{YYYY}/{NNNN}` (a setting), so it never takes an office's number. The same original reference from the same office is refused. Thru officers are not entered: the paper has already been through them.
- **Closing an unfiled memo (BR-17).** Warns by default. With `ememo.filing.block_close_unfiled` on, it is blocked. A decision is still recorded then, but the memo stays open until it is filed.
- **Retention (FR-8.6).** A memo is due once it is Closed (received by its originator), filed, and the years of its file's retention class have passed since closing. Permanent classes and files without a class are never due. Changing a class applies to every memo on its files.
- **Disposal (BR-18).** One Records officer prepares a list, a different one approves it with the reference of the approval, then it is recorded as carried out. Eligibility is checked again at each step. Disposal marks the memo and stops it being reopened. No memo, attachment, history, file or list is deleted, so any "destroy" of the stored record itself remains to be decided.
- **EDRMS (FR-8.7).** `EdrmsExporter` is the connection point and `NullEdrmsExporter` the default. Nothing calls `export()` yet, and no PDF/A is produced.

To decide with the Ministry: the file plan and retention periods (entered by hand until supplied), the paper series pattern, who approves disposal (any second Records officer today), and how confidential memos are disposed of.

### 10.12 Settings, reports, navigation and demo data, Phase 8 (as built)

- **Settings (E12, FR-12.1–12.4).** Administrators (`ememo.admin`, the sysadmin role by default) open `/ememo/admin`, linked as "e-Memo settings" from the rail, the Full-mode sidebar and the Basic-mode eMemo menu. `MemoPolicy::administer` guards every route. Delegate sessions and Login As are refused. The page follows the prototype's cards:
    - turnaround rules (per priority, gateway, due-soon threshold, office hours, working days, reminders once overdue, second-level escalation, reopen window, clarification reminders);
    - public holidays;
    - offices and gateways, showing whom each office reports to and saying when that line comes from the unit tree;
    - categories with their extra Thru stops and funds check;
    - minute phrases;
    - letterheads, and the named delegates who may apply an officer's signature image;
    - two further cards: reference patterns and filing (D2, BR-17), and signing, routing and notices (D1);
    - templates.
- **How settings are saved.** Each card is saved as a whole: `EMemoSettings::setMany` checks every value before it saves any, so office hours are checked as the new pair. Every change is audited (category `settings`) with before and after values. Categories, phrases, letterheads and templates are retired, never deleted. A holiday entered by mistake can be removed. Template bodies are sanitised like memo bodies. A signature delegate is ended, never deleted.
- **Reports (§12).** `/ememo/reports` for `ememo.reports` (PS, commissioners, Records, sysadmin), with Excel and PDF export for `ememo.reports.export` (PS, Records, sysadmin).
    - **The reports.** The 12 reports the prototype lists, plus "Reporting lines": the offices whose supervisor comes from the unit tree (§5.4). The index page shows the prototype's gateway and Thru dwell bars and open red memos by department.
    - **Filters.** Department, division, unit, office, category, priority and period: a month, this year or all time.
    - **Scope.** The PS, Records and administrators see the whole Ministry; anyone else sees their own department. A memo is in a department if it starts there or reaches an office there.
    - **Confidential memos (counts only).** Rows never list a confidential memo; each report says how many it left out. Aggregates (turnaround, dwell, volume) count them. Memo history is shown only for a memo the viewer may see.
    - **Exports.** Exports are audited (category `ememo`), hold up to 10,000 rows, and write every cell as a string, so nothing runs as a formula. Login As may view reports but never export them.
- **Navigation.** With the switch on, the Full-mode sidebar adds e-Memo, Registry desk, e-Memo reports and e-Memo settings, each only for those who may open it. In Basic mode the last three join the eMemo menu instead of My Work. With the switch off, none of these appear: `MemoPolicy::before` refuses every ability. The existing Create Memo and Memo Dashboard links keep their Coming soon pages, as the navigation tests expect.
- **Home dashboard.** Already built to the prototype in the parity work: Overdue, Due soon, On track, Bring-ups today, Needs my action and Waiting on others, plus memo search from the home page.
- **Demo data.** `php artisan db:seed --class=EMemoDemoSeeder` runs only with `EMEMO_DEMO_SEED=true` and never in production. It is not in `DatabaseSeeder`.
    - **What it adds.** 2026–27 Uganda public holidays (Eid dates excluded, as they follow the moon), the prototype's phrases and categories, the PS gateway, three letterheads, two retention classes and four `DEMO/…` subject files.
    - **Sample memos.** It sends three of the prototype's memos through the real draft, sign and dispatch services, but only where the office holder may sign (active, password set, specimen on file when one is required). Email and notifications are faked while it runs. Running it twice adds nothing.

Not built: directorate filters (ATS has no directorate level in its unit tree) and the prototype's "Go-live readiness" and "Feature map" pages, which describe the prototype rather than the system.

## 11. Risks

1. **Reporting lines are empty in the seeded data.** The fallback in section 5.4 makes the Thru suggestion and escalation work, but they are only as good as the unit tree. Records and HRM should set `supervisor_position_id` for senior positions before go-live (readiness item 1).
2. **Shared positions.** Every holder of a shared position sees memos to that office. That is correct for "offices, not people", but it may surprise large pools such as "Education Officer". Senders can minute to named officers instead.
3. **Synchronous email.** `NotificationService` sends email inside the request. Circulars to many offices are queued, which needs a running queue worker in production.
4. **Scheduler.** `ememo:tick` needs `schedule:run` every minute (Windows Task Scheduler on IIS). Without it, tags and escalations stop.
5. **Search at scale.** FULLTEXT works on MySQL and MariaDB. Attachment _content_ search is phase 3 on the readiness page; phase 1 searches attachment names.
6. **dompdf fidelity.** Complex tables in the body may wrap differently in the PDF than on screen. The printed layout is tested against the prototype's paper memo.
7. **Delegate sessions are whole-account.** While a delegate acts for a principal, ATS treats them _as_ the principal. Memo scopes narrow what they can do in e-Memo, but the session itself is the existing model.

## 12. Questions for you

- **Q1. New dependencies.** _Approved; added in phase 2._ May I add **Tiptap** (`@tiptap/react`, starter kit, underline and table extensions, MIT licence) for the rich-text editor, and **ezyang/htmlpurifier** (LGPL) to sanitise memo bodies on the server? The alternative is a hand-rolled `contenteditable` editor and a DOM allow-list sanitiser. That is lighter, but harder to make robust.
- **Q2. Confidential memos and Records.** _Decided: counts only._ Following the brief, Records sees confidential memos as counts only, and the closing office files them. The prototype instead lets Records open them. Which do you want?
- **Q3. Pilot scope.** _Decided: no unit restriction._ e-Memo is not limited to selected units.
- **Q4. Gateway clock.** _Decided: 1 working day (setting)._ What turnaround should the Office of the PS gateway have? I propose 1 working day, as a setting.
- **Q5. Who may sign.** _Decided: as proposed._ I propose Principal level and above (hierarchy level 40 or above), plus any position given the `memo_sign` capability. Is that right?
- **Q6. Acting officers and decisions.** _Decided: as proposed._ I propose that an officer formally appointed as acting holder of an office _may_ record that office's decisions, because they hold the office, while delegates and PAs never may (BR-07). Is that right?
- **Q7. Database triggers.** _Decided in phase 1: no triggers_ (see section 2.5). Model and builder guards, the hash chain and `ememo:verify-history` enforce and detect.

## 13. Requirement traceability

| Epic    | Requirements             | Implemented in                                                                   |
| ------- | ------------------------ | -------------------------------------------------------------------------------- |
| E1      | FR-1.1–1.6               | Phase 2: `MemoDraftService`, compose page, templates, letterheads, autosave      |
| E2      | FR-2.1–2.4               | Phase 2: `MemoSigningService`, `MemoReferenceService`, PKI seam                  |
| E3      | FR-3.1–3.6, BR-02        | Phase 2: `MemoRoutingService`, Route tab                                         |
| E4      | FR-4.1–4.5, BR-15        | Phase 4: `MemoGatewayService`, Gateway queue, For my decision                    |
| E5      | FR-5.1–5.5, BR-12        | Phase 3: thread, minutes, `MemoTaskLinkService`, bring-up                        |
| E6      | FR-6.1–6.5, BR-07        | Phase 4: `MemoDecisionService`, `MemoCircularService`, submissions               |
| E7      | FR-7.1–7.5               | Phase 5: `ActingAppointmentService`, delegation scopes, `CoverageGapDetector`    |
| E8      | FR-8.1–8.7, BR-17, BR-18 | Phases 1 and 7: series, `MemoRegistryService`, `MemoDisposalService`, EDRMS seam |
| E9      | FR-9.1–9.5, BR-14        | Phases 1 and 6: `WorkingCalendar`, `MemoClockService`, `ememo:tick`              |
| E10     | FR-10.1–10.5             | Phases 3 and 6: folders, saved filters, search, notifications                    |
| E11     | FR-11.1–11.3, BR-10      | Phases 2 and 8: print and PDF, `memo_events`, history PDF, reopen                |
| E12     | FR-12.1–12.4             | Phase 8: admin pages, `EMemoSettings`                                            |
| Reports | §12                      | Phase 8: `EMemoReportService`, 12 reports, home dashboard                        |
