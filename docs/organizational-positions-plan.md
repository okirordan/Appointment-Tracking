# Positions, titles and abbreviations: audit and plan

Status: **phases 1 to 3 are built** (10 December 2026). Phases 4 to 6 have not started: the modules still keep their own reading code, and the data clean-up has not run. The findings below describe the system before this work.
Audited on 10 December 2026, on branch `feature/ememo-routing-previews` and the **local** database. Production counts may differ, so phase 5 starts with a dry run there.

## Summary

- The right foundation already exists. `positions` holds posts, `user_positions` holds dated appointments, and the two are separate. We should build on them, not add a second structure.
- It is not the single source because **a post has no abbreviation of its own**, and **no screen can create or edit a post**. Abbreviations are kept in two other tables, worked out from the words of the title, or hardcoded.
- **Azena Katuramu's post is correct.** The abbreviation was saved against their user account, where memos do not look. The memo search for "SITO" offers two vacant posts in other departments instead. Two submitted memos are stuck on one of them.
- **The Permanent Secretary and the Ministers have no posts**, so no memo can be addressed to them.

## 1. Findings

### 1.1 The Azena Katuramu case

| Check | Result |
| --- | --- |
| Appointment | Holds post #109, Senior IT Officer, Division of Educational Information Technology Services. Current since 16 July 2026. |
| FROM line on a memo Azena writes | "SITO". Correct, but only because `MemoShortTitle` works it out from the words of the title. |
| Memo search "SITO" | Returns #50 (Higher Education) and #161 (Students Financing). **Both are vacant. Azena's post is missing.** |
| Memo search "Senior IT" | Finds Azena's post, labelled "Senior IT Officer", not SITO. |
| Memo search "Azena" | Nothing. The search ignores names of office holders. |

**Cause.** On 9 December the shorthand SITO was saved for posts #50 and #161 and for Azena's *user account*. Azena's *post* was given ITO, a different grade, which was switched off on 10 December. Memos read only shorthand saved for a post (`MemoOfficeDirectory`, `RoutingController::offices`). Mail also reads shorthand saved for a person, so mail shows Azena correctly.

**Effect.** These memos name the wrong SITO:

| Memo | State | Post named |
| --- | --- | --- |
| MoES/LEIT/MEMO/2026/0001 | Waiting at Thru | #50, vacant |
| MoES/LEIT/MEMO/2026/0003 | Waiting at Thru | #50, vacant |
| Draft (memo ID 8) | Not sent | #161, vacant |
| MoES/LEIT/MEMO/2026/0002 | Closed, SITO on copy | #50. Leave as it is. |

No recipient has opened 0001 or 0003, so their originators can recall them, copy them to a new draft and choose the right post. That keeps the history intact. They should not be edited in the database.

The same fault affects anyone whose shorthand is saved against the person. Locally that is the PS, Azena, Moses Barisigara Atuhereize, Kirabira Musa and Ainomugisha Joel. Moses's post also has its own shorthand, so memos to that post work.

### 1.2 Where titles and abbreviations are defined today

| Place | Holds | Problem |
| --- | --- | --- |
| `positions` (296) | Title, office, role, grade, reporting line | No abbreviation. Filled only by a seeder and migrations. |
| `users.title` | A copy of the title | Free text for anyone without a post. Written from six places. |
| `annotation_titles` (93) | Abbreviation and full title for mail | Only 7 match the title of a post. Many have the abbreviation as the full title ("C/PES"). Contains misspellings ("Commisioner"). Secretaries can add more. |
| `recipient_aliases` (15) | Shorthand for a person, post, department or unit | The same code can point to several posts and people. |
| `secretary_office_attachments.official_job_title` | A secretary's title | Free text that overrides the title of the post. |
| `departments.head_user_id`, `departments.head_name`, `organizational_units.head_user_id` | Head of office | Three copies, none tied to the head post. LEIT has a head in one and not the other. Higher Education names a head who does not hold the Commissioner post. |
| `MemoShortTitle` | Abbreviation worked out from the title's words | Gives one code to different jobs: SRO is both Senior Records Officer and Senior Research Officer. Also PRO and EO. |
| `OfficialOrganizationalCodes`, `MinistryShorthand`, `OrganizationalRoutingLabel` | Hardcoded PS, MES and MSE codes, and the "C/" + department rule | Cannot be changed by an administrator. PS is rewritten to PS/ES in one class only. |

### 1.3 Data quality

| Finding | Count |
| --- | --- |
| Active posts with a stored abbreviation that memos can use | 8 of 296 |
| Active officers with a post but no abbreviation in mail | 243 |
| Active accounts with no post | 101 (100 staff, 1 administration account) |
| – with one clear matching post in their department | 8 |
| – with several possible posts | 18 |
| – whose job title has no post in their department (34 are Senior Inspectors of Schools) | 66 |
| – with no department | 8 |
| Active posts that nobody holds | 139 |
| Senior posts meant for one officer but held by two | 5 |
| Likely duplicate posts to merge | 3 |
| Posts whose title is too vague ("Assistant Commissioner") or combines two roles | 8 |
| Accounts with a post but an empty `users.organizational_unit_id` | 248 |
| Broken links, or two primary posts for one person | 0 |

The existing `ats:audit-positions` spreadsheet lists every row. Its Yes/No column has not been filled in yet.

### 1.4 How modules read this data

| Module | Reads from | Consistent? |
| --- | --- | --- |
| Memo To, Thru and Cc | Post shorthand, else the full title | No. Differs from mail. |
| Memo FROM, minutes, status tracker | `MemoShortTitle`, from the words of the title | No |
| Incoming and outgoing mail | Person, post, unit or department shorthand, then the mail title list | No |
| Tasks and workflow history | `users.title` in about 15 places, `officialTitle()` in others | No. Two different rules. |
| Reports, performance, search, dashboards | `users.title` | No |
| Organisation structure | `head_user_id` | No link to posts |
| Access to mail and offices | The post's office for officers, but `users.organizational_unit_id` first for most other roles | No. Two different orders. |

### 1.5 Historical records

Good: memo parties, origin labels, originator name and rank, minutes, new workflow steps and new mail events already store the title used at the time. Memo history is hash-chained.

Not safe yet:

- The memo FROM abbreviation and minute abbreviations are worked out again each time a memo is opened.
- The office on a memo decision, a direct message and a minute's target is read from the post as it is now.
- The sender and addressee labels of mail are looked up from current titles. **Renaming a title today would change how old letters display.**

### 1.6 Faults that affect changes of personnel

1. A change of post with a future date takes effect on the account at once. The old post ends immediately and the officer holds nothing until the new one starts.
2. Deactivating or deleting an account does not end its appointment.
3. Creating a user writes the appointment directly, so no entry is made in the position history.
4. Running the structure seeder again removes posts that are not in its file and clears every reporting line (281 are set).
5. Assigning a post replaces the person's system role with the post's role.

## 2. Why this happens

Each module needed a short label, and the post could not supply one, so each module built its own. Nothing forces them to agree. Because administrators cannot edit posts, the Recipient Shorthand page became the only place to fix a label, and it accepts a *person* as readily as a *post*.

## 3. Proposed data structure

Extend the existing tables. No new position table.

```
organizational_units ──< positions ──< user_positions >── users
   (where)                (what)          (who, when)
```

| You asked for | Where it lives |
| --- | --- |
| Position | `positions.title`, e.g. Permanent Secretary |
| Title / designation | `positions.official_title` (new). Empty means "same as the title". |
| Abbreviation | `positions.abbreviation` (new) |
| Organisational assignment | `positions.organizational_unit_id`. Department and division follow from the office. |
| User assignment | `user_positions`: person, post, start, end, acting or substantive |

Other new columns on `positions`:

- `is_head`: the head post of its office, one per office. Replaces the three separate head fields as the source.
- `capacity`: how many officers may hold it. 1 for senior posts, empty for shared grades. Vacancies and conflicts come from this.
- `merged_into_position_id`: where a duplicate went. The old row stays so old records still resolve.

Existing structures:

- **`annotation_titles`** gains `position_id`. A linked title takes its wording from the post. Titles that are not posts ("Stores", "Security Registry") stay as mail labels. IDs never change, so old mail keeps its links.
- **`recipient_aliases`** becomes a list of extra search words only. It no longer decides what is displayed, and a job title can no longer be saved against a person.
- **`users.title`, department, division and unit** stay as read-only copies, written by one service.
- **Secretaries** hold a real post. The attachment only says whose office they support.

**One way to read it.** A new `PositionDirectory` service answers "who is this officer, officially?" with name, title, abbreviation, office, department and whether acting. It also supplies the values a document stores. `MemoShortTitle` remains only to *suggest* an abbreviation to the administrator.

**One way to write it.** `UserPositionService` handles every appointment, transfer, acting period and end date. Future-dated changes wait for their date.

## 4. Proposed administration page

**Positions & Titles** at `/admin/positions`, in the existing admin style and behind the existing `admin.access` permission. It replaces Recipient Shorthand, and the old address redirects.

| Tab | Purpose |
| --- | --- |
| Positions | Search and filter by department, vacant, conflict or missing abbreviation. Create, edit, activate, deactivate and merge. |
| Staff without a post | Each person with suggested posts and an Assign button |
| Titles to match | Mail titles not linked to a post: link, keep as a mail label, or retire |
| Search words | Extra shorthand that finds a post, department or unit |

Opening a post shows its title, abbreviation, office, reporting line, current holder, acting officer and past holders. From there an administrator can assign, transfer or end an appointment, with a date and a reason. They can also correct its dates, or give an officer a second position beside the main one. A second position brings its memos but does not change the officer’s title, office or system role.

Safeguards:

- Warns before a second person takes a post meant for one.
- Warns when an abbreviation is already used by a different grade.
- Shows any change of system access before saving.
- A post with a holder, open memos or posts reporting to it cannot be deactivated until those are moved.
- Every change is written to the audit log.

Other pages keep their own job. Organisation Structure still manages offices, and shows the head from the head post. The user profile shows the post and opens the same Assign dialog. The e-Memo Acting page stays for supervisors and uses the same service.

## 5. Integration plan

| Module | Change |
| --- | --- |
| e-Memo | To, Thru, Cc, FROM, minutes, tracker and history use the post's abbreviation. The search also matches the holder's name, and shows office and holder for each result. Vacant posts are marked. |
| Mail | Pickers, sender and addressee labels, forwarding and printing use `PositionDirectory`. |
| Tasks and workflow | All stored titles come from one method instead of `users.title`. |
| Reports, performance, search, dashboards | The same method |
| Organisation structure | Heads come from the head post. |
| User accounts | The free-text title is removed. Creating a user goes through `UserPositionService`. |
| Hardcoded codes | PS, MES and MSE codes move to the posts. Access checks that look for the `OPS` office are not changed. |

An automated test will fail if new code reads a title directly or writes an appointment outside the service.

## 6. Delivery and data migration

Each phase ends with a full test run and can be released alone.

1. **Protect history first.** Add the missing stored labels to memos and mail, and fill them with what each record shows today. Nothing looks different. This must come before any rename.
2. **Add the structure.** New columns, `PositionDirectory` and the corrected `UserPositionService`. Fix the faults in 1.6.
3. **Build the Positions & Titles page.**
4. **Switch the modules**, one at a time: e-Memo, mail, tasks, then reports and search.
5. **Clean up the data.** A command, `ats:consolidate-positions`, reports by default and changes data only with `--apply`:
   - *Automatic, because there is only one right answer:* move a person's job shorthand to the post they hold, including Azena's. Link mail titles that match a post exactly. Create the Permanent Secretary post and appoint the current holder. Create the four ministerial posts as vacant. Set abbreviations already in use.
   - *Needs your approval, row by row:* merges, renames, posts with two holders, suggested abbreviations, the 100 staff without a post, and any new posts.
   - Runs in a transaction, can be repeated safely, and saves a before-and-after file.
6. **Retire the old paths**, then check every acceptance criterion.

Nothing is deleted. Merged posts and retired shorthand are kept, switched off.

## 7. Risks

| Risk | How it is handled |
| --- | --- |
| A post changes what someone can see, because it carries a system role and an office | Compare each person's role and visible offices before and after. Any difference needs approval. |
| Giving the PS a post affects PS Office mail access | Dedicated tests for PS, PS Office secretary and registry before applying |
| Filling the 248 empty office fields changes access for commissioners and secretaries | Done separately, after the same comparison |
| Merging a post hides its old memos from the new holder | Holders of the surviving post can also open memos of posts merged into it. |
| Memo history fails its integrity check | `memo_events` is never edited. The check runs before and after. |
| Production data differs from local | Dry run on production first, with a database backup before applying |
| 96,303 mail records need a stored label | Filled in small batches that can be resumed |
| The seeder undoes administrators' work | It becomes create-only and never removes or resets posts. |
| A fault after release | Old columns stay filled for one release, so the code can be rolled back without restoring data. |

## 8. Decisions needed

| # | Question | Recommendation |
| --- | --- | --- |
| 1 | Is the Permanent Secretary's abbreviation **PS** or **PS/ES**? Your brief says PS. The mail register shows PS/ES. | PS/ES on documents, with PS as a search word |
| 2 | May posts of the same grade share an abbreviation, such as SITO in three departments? | Yes. The memo shows SITO, and the search shows the office and holder so the right one is chosen. |
| 3 | What happens to the 139 vacant posts? | Keep them active and marked Vacant. Do not allow one as a Thru stop unless someone is acting. |
| 4 | Who approves the row-by-row list in phase 5? | One person from Human Resource Management |

Phases 1 to 3 do not depend on these answers. Question 3 is needed for phase 4, the others for phase 5.

## 9. Acceptance criteria

| Criterion | Proved by |
| --- | --- |
| One source, and all modules read it | The automated test in section 5 |
| One management page | The old page redirects. No other form edits a title or abbreviation. |
| Reliable assignment, vacancies and changes of personnel | Tests for transfer, acting, future date, vacancy and account removal |
| Memos show the right post and abbreviation | Searching "SITO" or "Azena" finds post #109, and a memo sent to it reaches Azena |
| Historical records unchanged | The same memos and letters display identically before and after a rename and a change of holder |
| Existing work unaffected | The full test suite. The 283 related tests pass today. |
| No unexplained duplicates | `ats:audit-positions` reports none, or each has a recorded reason |
