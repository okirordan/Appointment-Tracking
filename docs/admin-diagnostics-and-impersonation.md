# Administration diagnostics and support access

The header has one appearance button. Its icon indicates the next mode in the
Light → Dark → System → Light cycle. The existing `ats-theme` browser preference
persists across navigation and sign-ins on the same browser and site.

## Logs

Administration → Logs separates User Activity, Activity Log, System Logs,
Laravel Errors and Failed User Actions. Filters cover user, date range, module,
action, severity and text search, with 25 entries per page. View details shows
the recorded context, including before/after values where the action supplies
them. Existing ordinary-administrator mail isolation remains in effect.

New events include selected full-page views, rejected requests and validation,
Laravel logging events, queue lifecycle events and scheduled task events.
Request bodies, queue payloads and exception argument values are not collected.
Credentials are redacted when recording and displaying diagnostics. New
exceptions retain their type, message, file, line and safe trace locations.
Diagnostics failures do not interrupt the original application operation.

For existing installations, run `php artisan migrate --force`. Optionally run
`php artisan ats:import-laravel-diagnostics` to import recent historical headers.
This scans the newest three Laravel log files, at most 5 MB and 1,000 entries
per file, and deduplicates imported entries. Historical contexts and stack
arguments are deliberately omitted; their safety cannot be established from
unstructured log files. New events are collected automatically.

## Super Admin support access

`super_admin` is a reserved supplementary role for a System Administrator.
Grant it to an active account from the server console with
`php artisan ats:super-admin <username>`. This also makes the account a System
Administrator if it is not one, and keeps any position it holds, so it restores
an administrator who lost their role. `--revoke` removes Super Admin and leaves
System Administrator. Browser forms cannot grant this role. Ordinary
administrators cannot modify reserved accounts, including locked, inactive or
deleted accounts.

`php artisan ats:super-admin superadmin --create` creates a general Super Admin
account. Its password is random and never shown: another Super Admin issues the
first one with **Reset password** in User Management, and it must be changed at
first sign-in.

## System Administrators

System Administrator access belongs to the person, not to a position. Assigning
or changing an approved position never removes it, and an administrator cannot
be attached to an office as a secretary until it is removed.

Only Super Admins give or remove it, under **Role** on the person's profile or
when adding a user, and only for staff placed in the LEIT department
(`ATS_ADMINISTRATOR_DEPARTMENT` sets another department code). A Super Admin's
own role cannot be changed in the browser.

In User Management, find an eligible user and choose **Login As**. A confirmation
explains that the target's permissions and visibility will apply. ATS rotates
the server session, clears previous work mode and password confirmation, and
uses the target identity through the existing authentication and policy system.
No target password is requested or changed. Administrator, deactivated, locked
and deleted accounts, and accounts whose role is switched off, are ineligible;
User Management shows Super Admins the reason in place of the button.

Staff who have not yet set their own password are eligible. The forced password
change is skipped for the support session only, and still applies when they sign
in themselves.

e-Memo is view-only during support access, whoever the target is. Nothing can be
drafted, signed, sent, commented on, acknowledged, recalled, reopened or set up
(acting appointments included), and every e-Memo page says so. `GuardImpersonation`
refuses every `ememo/*` request that is not a read, so new routes are covered, and
`MemoPolicy::before` refuses every ability outside `VIEW_ONLY_ABILITIES`, so the
buttons are not offered either. `MemoSpecimenService` still refuses to sign.

Reading leaves no trace in the officer's name: the memo is not marked opened or
read. Printing and downloading are recorded in the memo history as the Super
Admin's, with the name of the officer they were viewing as.

Session locking uses the shared database cache store by default, independently
of the application's read/write cache failover. Redis lock acquisition can fail
after the failover cache has already returned a lock object. `SESSION_BLOCK_STORE`
can explicitly select another reliable shared lock store when required.

A persistent banner identifies the target and provides **Return to Super Admin**.
Administration and account-security changes, including push-subscription changes,
are blocked while impersonating. The original account's privileges are not
available to the target session. Returning verifies the original account's
current role, account state and credential version. If these were revoked, the
session ends at sign-in instead. Disabling the target does not trap the operator.

Support sessions last at most one hour. Expiry is enforced before subsequent
requests. Keep Laravel's normal scheduler running every minute to close audit
sessions even when a browser is abandoned. Signing out closes support without
restoring the original account. Start/end records include actor, target, time
and request IP where available; actions during support carry both identities
and the support record ID. Existing audit records remain append-only.

The migration's rollback preserves support history and the reserved role.
To disable support access, revoke role assignments rather than deleting history.
