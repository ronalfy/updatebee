# Before/after URL checks

This document records the architecture for checking custom URLs before and after an update. It is the decision record. No plugin code belongs to this step.

One URL is checked twice during an update run: once before maintenance mode, as the baseline, and once after maintenance mode has cleared. The default check is a health check. The list of URLs, the stored results, and the success and failure notices are separate stores. Results use the same run UUID as the update logs (`batch_id` on `includes/Tables/Table_Logs.php`) and appear on Upcoming in Last update run.

Version 1 shows final status, final URL, and an optional required phrase on Upcoming. Failure alerts and success alerts are opt-in. That catches a recipe page returning 500, and a page returning 200 whose recipe card is missing.

## Screens

The URL list is edited on a sub-tab of Settings. Settings is the `dashboard` tab. That tab has no sub-tabs today. Scheduling is the pattern to follow: in-page tabs and a `subtab` query argument, as in `src/js/react/views/Cron/CronMain.tsx`. The current automatic-update form stays the first sub-tab.

Adding a check creates one row from the URL alone. That same URL is fetched before the run and after it. The form does not ask for a second URL.

Each row has a gear. The gear opens an editor for that row only, the same cog-and-drawer idea already used on Advanced (`src/js/react/views/Advanced/HideFeaturesDrawer.tsx`). In version 1 the editor writes the optional columns: label, enabled flag, required phrase, CSS selector, and an explicit status override. Empty optional fields stay empty. Saving the gear fills those cells on that table row. The URL itself stays editable on the row.

Exact body equality and exact selected-text equality are extra gear switches. Both default off. They are for stable endpoints. Selected response headers are left out of version 1.

Below the URL list, two cards configure this feature’s own notice policy. The success card holds success recipients. The failure card holds failure recipients. Each card also has its own Slack and Discord switches. Those switches use the Slack and Discord webhook URLs already saved for UpdateBee. They do not follow the on/off state of the update Slack or Discord reports. Both cards start empty and off, so alerts are opt-in.

Results for the latest update run appear on Upcoming, with that run. Upcoming already has a Last update run view fed by the run’s `batch_id` (`src/js/react/views/Upcoming/UpcomingRunResultsModal.tsx`). Version 1 of that view shows, for each URL, the outcome, the final status, the final URL, whether a configured phrase was present, and a flag when the final URL changed.

The Logs tab stays a list of plugin, theme, core, and translation updates.

## What a check is

The list is one network-wide set of absolute URLs. The plugin is network-activated (`Network: true` in `updatebee.php`).

Each URL row stores:

- the URL
- an enabled flag
- an optional label
- an optional required phrase
- an optional CSS selector
- an optional explicit HTTP status code
- an exact-body switch, default off
- an exact-selected-text switch, default off

An empty status override means the healthy status is any final 2xx. A saved code replaces that range for this URL. The field is not defaulted to 200, so a health endpoint that returns 204 can opt into 204. Two identical 500 responses are unhealthy on both sides.

Every check records the final HTTP status and the final URL. The recorded status is the final response after redirects. The response body is kept only long enough to evaluate the phrase, the selector, and an exact-body switch that is on. The body is not stored.

When a phrase is set, the check records whether that phrase is present. When a selector is set, the check records whether it matches at least one element. Presence is the default. The extracted text is stored for comparison only when exact selected-text equality is on. An empty phrase skips the phrase check. An empty selector skips the selector check.

A single snapshot is healthy when all of these hold:

- the request finished inside the budget below
- the final status is 2xx, or equals the explicit status override when one is set
- a configured phrase is present
- a configured selector is present

A final URL that differs from the baseline final URL is flagged on the result. The flag is visible on Upcoming. It does not, by itself, change the outcome.

Exact body equality, when the switch is on, requires the body hashes to agree. Exact selected-text equality, when the switch is on, requires the extracted text to agree. With either switch off, a nonce or an ad can change and the snapshot can still be healthy.

The pair has one outcome:

- **Healthy.** The baseline and the follow-up are both healthy.
- **Already failing before update.** The baseline is unhealthy and the follow-up is unhealthy. The page was already down. The update is not blamed for a new break.
- **Recovered.** The baseline is unhealthy and the follow-up is healthy. Upcoming shows the before failure and the healthy follow-up as their own outcome, separate from a clean pass and separate from a page that is still down.
- **Regressed after update.** The baseline is healthy and the follow-up is unhealthy.
- **Incomplete.** Either fetch did not finish. A timeout, a transport error, a response cut off before a required phrase or selector could be confirmed, or a URL skipped because the time budget ran out is incomplete. Incomplete is stored on its own. It is not folded into a match or a regression.

## When the two fetches run

The baseline is captured before WordPress enters maintenance mode. The follow-up runs once maintenance mode has cleared. Both fetches are stored under the explicit run UUID, including when `Logs::current_batch_id()` is already null.

Both fetches use `wp_safe_remote_get()` on the configured URL. The request sends `Cache-Control: no-cache` and `Pragma: no-cache`. It does not add a cache-busting query argument, so the final URL stays the URL the user configured. The follow-up is a new public request after maintenance mode is off. It is not the admin screen that ran the update, and it is not WordPress’s maintenance document. A cache that ignores those headers can still return a stored page. The result records the response that came back. The check does not purge caches.

### Forced run

`Updates_Init::run_auto_updates()` opens the batch with `Logs::begin_batch( 'automatic', $batch_id )` and then calls `wp_maybe_auto_update()` directly (`includes/Updates/Init.php`). That direct call does not fire the `wp_maybe_auto_update` action. Inside the updater, `wp_version_check()` can fire the action anyway. `Logs::begin_automatic_batch()` leaves an already-open batch alone, and `Logs::end_automatic_batch()` returns without clearing a UUID it did not open (`includes/Logs.php`).

The baseline runs after `begin_batch()` returns the UUID and before `wp_maybe_auto_update()`. The follow-up runs after `wp_maybe_auto_update()` returns and before `Logs::end_batch( 'automatic' )` in the `finally` block. The forced path does not also fetch from the action’s open or close hooks, so a nested `wp_maybe_auto_update` does not check the list twice.

### Manual completion

`Logs::perform_shutdown_task()` calls `end_batch( 'manual' )` and only then fires `updatebee_manual_updates_complete` (`includes/Logs.php`). A listener on that action cannot read `Logs::current_batch_id()`.

The UUID is the one stored with the baseline. The follow-up runs on shutdown before `end_batch( 'manual' )`, using that stored UUID. `updatebee_manual_updates_complete` is the signal that logging finished. It is not the moment of the follow-up fetch.

### WordPress bulk upgrades

`Plugin_Upgrader::bulk_upgrade()` and the theme bulk upgrade enable maintenance mode before each package runs. UpdateBee opens the manual batch from `upgrader_package_options` in `Logs::initialize_log_messages()`, which fires inside that package run, after maintenance mode is already on.

The baseline is taken earlier, from the start of the manual update request, before `WP_Upgrader::maintenance_mode( true )`. That includes the admin AJAX handlers that construct the upgrader (`wp_ajax_update-plugin` and `wp_ajax_update-theme`) and the matching bulk update requests. The UUID created for those baseline rows is passed into `Logs::begin_batch( 'manual', $uuid )` when logging starts, so the log rows and the URL results share one id.

`upgrader_process_complete` can fire for each package while a multi-package bulk upgrade still has maintenance mode on. The follow-up waits until the upgrader has turned maintenance mode off. On this path that is the shutdown check described above, still before `end_batch( 'manual' )`.

A cron run that is not forced uses the `wp_maybe_auto_update` action. Core’s updater runs at priority 10. The baseline is taken when `begin_automatic_batch()` opens the UUID at priority 0, before core enters maintenance. The follow-up is taken at the start of `end_automatic_batch()`, after core has left maintenance and before that method clears the UUID. The forced path’s own before-and-after calls stay the only fetches for a forced run.

## Request budget

Twenty-five URLs means up to 50 fetches, one before and one after. Saving the URL list enforces a maximum of 25 rows. The constant lives on the table class.

Each fetch uses `wp_safe_remote_get()` with these limits:

- 5 seconds for that request
- 3 redirects
- 1 MiB of body (`limit_response_size`)

The before pass and the after pass each stop after 15 seconds of fetch time. A request that exceeds its own 5 seconds is stored as incomplete with a timeout, and the pass continues with whatever budget remains. URLs not started because the pass budget ran out are stored as incomplete. The update proceeds either way. The check does not hold the update past that budget.

A body cut off at 1 MiB before a required phrase or selector could be confirmed is incomplete. It is not recorded as a missing phrase.

## URL list table

The URL list is the custom table `updatebee_url_checks`. It is registered through `includes/Tables/Tables.php` and created with the network base prefix, the same way as `updatebee_logs`.

This is the list the Settings sub-tab edits. `updatebee_options` does not hold it.

Rows are not expired by log retention. They are removed when plugin data is cleared, through the existing table cleanup in `includes/Uninstall.php`.

## Results table

Results are the custom table `updatebee_url_check_results`, with the same registration and prefix.

One row per URL per run, indexed by `batch_id`.

The row stores the config id and a copy of the URL, label, phrase, selector, status override, and exact-match switches from check time, so history still reads correctly after the list changes.

Before and after each keep:

- final status
- final URL
- phrase-present flag
- selector-present flag
- body hash, when exact body equality is on
- extracted text, when exact selected-text equality is on
- checked time
- an error string

The row also stores the outcome (`healthy`, `already_failing`, `recovered`, `regressed`, or `incomplete`) and a `final_url_changed` flag.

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

At the end of an automatic, forced, or manual run, after the follow-up pass:

- **Healthy** and **recovered** rows go to the success email. A recovered row includes the unhealthy baseline so the alert shows that the page was already failing and came back.
- **Regressed**, **already failing**, and **incomplete** rows go to the failure email.

One run can send both. Each email lists the URL, the outcome, the starting status, the finishing status, the final URL, the final-URL flag, and phrase or selector presence when one is configured.

The email sends only when that card has at least one recipient. The same send also posts a separate Slack message and a separate Discord message when that card’s switch is on and the webhook URL is saved. An empty recipient list still allows the Slack or Discord post. This follows the fatal-alert split in `includes/Emails/Email_Fatals.php`, where the email and the chat posts are gated separately.

Upcoming still shows the last run either way, including when both cards are off. There is no digest schedule and no admin notice.

```mermaid
flowchart LR
  settingsTab[Settings sub-tab] --> urlTable[updatebee_url_checks]
  settingsTab --> noticeOption[updatebee_url_check_notices]
  beforeMaintenance[Before maintenance] --> resultsTable[updatebee_url_check_results]
  afterMaintenance[After maintenance clears] --> resultsTable
  resultsTable --> upcoming[Upcoming last run]
  resultsTable --> noticeOption
  noticeOption --> successEmail[Success email opt-in]
  noticeOption --> failureEmail[Failure email opt-in]
  successEmail --> successChat[Slack and Discord]
  failureEmail --> failureChat[Slack and Discord]
  clearLogs[clear_logs_days] --> resultsTable
```

## Left out of this design

- Stored response bodies and full header sets.
- Selected-header equality in version 1.
- Page-check rows inside `updatebee_logs` or `updatebee_options`.
- A history screen. The results table keeps older pairs. The only planned view is the latest run on Upcoming.
- Adding URL results to the existing update success or failure email, the update Slack or Discord report, or the webhook `failure` report.
- An admin notice, and a digest schedule for these emails.
- Cache purging. A cache that ignores `Cache-Control: no-cache` can still answer with a stored page.
- Settings JSON export. `includes/Admin/Settings_Transfer.php` exports `updatebee_options`. That export does not include these tables or `updatebee_url_check_notices` unless that is added later.
