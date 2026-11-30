# Before/after URL checks

This document records the architecture for checking custom URLs before and after an update. It is the decision record. No plugin code belongs to this step.

One URL is checked twice during an update run: once at the start, as the baseline, and once when the run finishes. The two snapshots are compared. The list of URLs, the stored results, and the success and failure notices are separate stores.

## Screens

The URL list is edited on a sub-tab of Settings. Settings is the `dashboard` tab. That tab has no sub-tabs today. Scheduling is the pattern to follow: in-page tabs and a `subtab` query argument, as in `src/js/react/views/Cron/CronMain.tsx`. The current automatic-update form stays the first sub-tab.

Adding a check creates one row from the URL alone. That same URL is fetched before the run and after it. The form does not ask for a second URL.

Each row has a gear. The gear opens an editor for that row only, the same cog-and-drawer idea already used on Advanced (`src/js/react/views/Advanced/HideFeaturesDrawer.tsx`). The editor writes the optional columns: label, enabled flag, CSS selector, phrase, header names, and expected status. Empty optional fields stay empty. Saving the gear fills those cells on that table row. The URL itself stays editable on the row.

Below the URL list, two cards configure this feature’s own notice policy. The success card holds success recipients. The failure card holds failure recipients. Each card also has its own Slack and Discord switches. Those switches use the Slack and Discord webhook URLs already saved for UpdateBee. They do not follow the on/off state of the update Slack or Discord reports.

Results for the latest update run appear on Upcoming, with that run. Upcoming already has a Last update run view fed by the run’s `batch_id` (`src/js/react/views/Upcoming/UpcomingRunResultsModal.tsx`).

The Logs tab stays a list of plugin, theme, core, and translation updates.

## What a check is

The list is one network-wide set of absolute URLs. The plugin is network-activated (`Network: true` in `updatebee.php`).

Each URL row stores:

- the URL
- an enabled flag
- an optional label
- an optional CSS selector
- an optional phrase
- the response header names to compare
- an optional expected HTTP status code

One expected code per URL. Empty means no expected code. The field is not defaulted to 200, so a 204 or a redirect that lands on another success code can still match its baseline.

Every check records HTTP status, final URL, the selected headers, and a hash of the body. The response body is not stored. The recorded status is the final response after redirects. The final URL is compared on its own.

When a selector is set, the check also records the extracted text. When a phrase is set, it records whether that phrase was found. An empty selector skips the text comparison. An empty phrase skips the phrase comparison.

A pair matches when all of these agree:

- the starting status and the finishing status
- the final URL
- the selected headers
- the body hash
- the extracted text, when a selector is set
- phrase presence, when a phrase is set

When an expected status is set, the finishing status must also be that code. Both statuses are still stored, so a baseline that was already the wrong code stays visible. A failed request is a non-match, and the error is stored.

The before snapshot is taken once at the start of an update batch. The after snapshot is taken once when that batch finishes. This is one pair per URL per run, for both automatic and manual runs. The pair uses the existing run UUID (`batch_id` on `includes/Tables/Table_Logs.php`).

## URL list table

The URL list is the custom table `updatebee_url_checks`. It is registered through `includes/Tables/Tables.php` and created with the network base prefix, the same way as `updatebee_logs`.

This is the list the Settings sub-tab edits. `updatebee_options` does not hold it.

Saving enforces a maximum row count so one run cannot fetch an unbounded set. The constant lives on the table class. The starting value is 25.

Rows are not expired by log retention. They are removed when plugin data is cleared, through the existing table cleanup in `includes/Uninstall.php`.

## Results table

Results are the custom table `updatebee_url_check_results`, with the same registration and prefix.

One row per URL per run, indexed by `batch_id`.

The row stores the config id and a copy of the URL, label, selector, phrase, header names, and expected status from check time, so history still reads correctly after the list changes.

Before and after each keep:

- status
- final URL
- selected header values
- body hash
- extracted text
- phrase-found flag
- checked time
- an error string

A `matched` flag stores the comparison.

Upcoming reads the rows for the latest run’s `batch_id`.

Retention follows `clear_logs_days`. `includes/Cron/Clear_Logs.php` deletes expired result rows on the same schedule as `updatebee_logs`. The URL list is left in place.

## Notice policy

Success and failure are a separate policy from update emails, Slack reports, Discord reports, and webhooks. A URL result is not added to those update reports.

The policy is stored in its own site option, `updatebee_url_check_notices`, with autoload off. It holds:

- success recipients
- failure recipients
- success Slack switch
- success Discord switch
- failure Slack switch
- failure Discord switch

`updatebee_options` does not hold this policy. The URL table does not hold it either.

At the end of an automatic or manual run, matched URLs go to the success email and unmatched URLs go to the failure email. One run can send both. Each email lists the URL, the starting status, the finishing status, and which comparison failed or matched.

The email sends only when that card has at least one recipient. The same send also posts a separate Slack message and a separate Discord message when that card’s switch is on and the webhook URL is saved. An empty recipient list still allows the Slack or Discord post. This follows the fatal-alert split in `includes/Emails/Email_Fatals.php`, where the email and the chat posts are gated separately.

Upcoming still shows the last run either way. There is no digest schedule and no admin notice.

```mermaid
flowchart LR
  settingsTab[Settings sub-tab] --> urlTable[updatebee_url_checks]
  settingsTab --> noticeOption[updatebee_url_check_notices]
  updateRun[Update batch] --> urlTable
  updateRun --> resultsTable[updatebee_url_check_results]
  resultsTable --> upcoming[Upcoming last run]
  resultsTable --> noticeOption
  noticeOption --> successEmail[Success email]
  noticeOption --> failureEmail[Failure email]
  successEmail --> successChat[Slack and Discord]
  failureEmail --> failureChat[Slack and Discord]
  clearLogs[clear_logs_days] --> resultsTable
```

## Left out of this design

- Response bodies and full header sets.
- Page-check rows inside `updatebee_logs` or `updatebee_options`.
- A history screen. The results table keeps older pairs. The only planned view is the latest run on Upcoming.
- Adding URL results to the existing update success or failure email, the update Slack or Discord report, or the webhook `failure` report.
- An admin notice, and a digest schedule for these emails.
- Settings JSON export. `includes/Admin/Settings_Transfer.php` exports `updatebee_options`. That export does not include these tables or `updatebee_url_check_notices` unless that is added later.
