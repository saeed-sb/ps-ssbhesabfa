## 2.3.62 - 2026-12-09

- Restrict product mapping edits to Sync editors, verify the corresponding Hesabfa item before writes and deletions, and bind mismatch approvals to the original scan.
- Render provider errors as bounded plain text in back-office alerts. Require a bank transaction reference for manual bank payments and reuse it on retry.
- Restrict MCP queue execution to known synchronization jobs and declare its financial write effects.
- Coalesce incoming webhook notifications, limit pulls and journal processing in cron, and retain the cursor on invalid responses.
- Move ambiguous legacy writes to duplicate review during upgrade and guard both workers before replay.

## 2.3.61 - 2026-12-07

- Include the narrowly scoped Apache access exception for the authenticated Hesabfa webhook in installable packages, so module replacement preserves incoming price and stock notifications.
- Keep the webhook token, POST-only and request-password checks and inherited access restrictions for all other module files.

## 2.3.59 - 2026-11-30

- Apply gateway contact receipts and full fee expenses to verified website installment orders, deposits and balance payments independently of Vendor Pay. Resolve the exact verified gateway, amount, reference, customer and shop before posting.
- Use the recorded selling prices for those invoices and include any native payment surcharge once, so the invoice payable matches the full order receipt.
- Default new manual gateway receipts to the base receipt and net fee income method, independently of website accounting. Preserve saved plans and request identities when retrying.
- Keep website and manual accounting settings available independently of Vendor Pay, and detect pending website receipts when processing a return.

## 2.3.58 - 2026-11-30

- Group each gateway in Payment Methods into its own native PrestaShop section with the gateway name in the header. Preserve the single settings form and current field values.

## 2.3.57 - 2026-11-30

- Choose the manual gateway accounting method independently for each gateway: base receipt with net fee income, or full receipt with a separate gateway fee expense. Both methods use the gateway contact.
- Show the active method in Manual Gateway Payment and expose its contact, surcharge and accounting fields without requiring Qestyar.
- Preserve the original contact, amounts, accounts and method for retries; changing settings does not replay existing receipts or fee documents. The upgrade changes code only.
- Add standalone coverage for both methods, independent settings, partial retries and edited accounting entries.

## 2.3.56 - 2026-11-22

- Publish the common main and installment-receivables source from 2.3.55 as a new installable package.

## 2.3.54 - 2026-11-18

## 2.3.55 — 2026-11-18

- Verify installment fee reversals by exact header, amounts and transaction targets while accepting Hesabfa automatic journal references.
- Preserve existing return, payment and reversal entries when retrying their final verification.

- Let Hesabfa assign a sales return invoice number by omitting the number field when creating a new return.

## 2.3.53 - 2026-11-18

- Fully reverse installment receivable orders on cancellation. Copy the original sales invoice to the return, record its refund to the original gateway contact, and post the inverse of the original gateway fee.
- Save the return date and original accounting details so a retry completes the remaining stages without duplicating successful entries.
- Use the final order line prices for new Qestyar sales invoices.

## 2.3.52 - 2026-11-17

- Use Persian descriptions with the order and invoice numbers in new installment gateway fee documents.
- Retain the saved request payload when retrying earlier operations.

## 2.3.51 - 2026-11-17

- Use the standard accounts receivable ledger for Qestyar receipts and fee expense credits. Configure the Hesabfa contact code separately for each gateway.
- Keep the original accounts and contact code of any saved receipt plan when retrying.

## 2.3.50 - 2026-11-17

- Rename the per-gateway payment receipt posting method field in English and Persian.

## 2.3.49 - 2026-11-17

- Choose Qestyar installment accounting separately for each gateway. Gateways inherit the previous choice until changed individually.
- Show and save the fields used by the selected method while retaining settings for both methods.

## 2.3.48 - 2026-11-17

- Add an optional accounting method for new installment payments made through Qestyar. Configure a Hesabfa receivable account for each gateway.
- Register the full invoice payment in gateway receivables and debit the entire configured gateway fee to the expense account in a separate document.
- Preserve the posting amounts and account paths for retries. A successfully registered receipt stays linked to its invoice while the fee document is retried.

## 2.3.47 - 2026-11-12

- Recognize invoice creation and edit notifications from previous fiscal years using explicit yearId reads when the current-year lookup is empty and no later deletion is recorded.
- Validate invoice identity, number, type and fiscal date, then acknowledge confirmed historical changes without importing item snapshots, stock, prices, order changes or loyalty changes. Continue ordered checkpoint advancement.
- Preserve current-year synchronization and existing deletion recovery. Unproven missing records, malformed responses and API failures remain errors instead of being silently skipped.
- Add regression coverage for all invoice creation/edit families, API and UI events, unavailable historical item data and a current-year event following a skipped historical event. The upgrade changes code only.

## 2.3.46 - 2026-10-28

- Recover queued invoice creations and updates that return an empty successful lookup only when a validated later deletion exists for the same invoice identity and action family.
- Refresh authoritative stock using cumulative item history and the current event, preserve ordered checkpoint advancement, and omit callbacks for the vanished invoice.
- Keep missing, malformed and mismatched API responses blocking processing. Add regression coverage for deleted return invoice 6487 and journal proof failures. The upgrade changes code only.

## 2.3.45 - 2026-10-28

- Read invoice line codes from the embedded Item.Code when ItemCode is null, absent or blank. Preserve explicit top-level codes and leading zeroes.
- Continue rejecting malformed or truly missing codes before callbacks, snapshots or stock changes; never infer a line mapping from event order.
- Add regression coverage for invoice 6481, embedded codes beyond Extra, code validation and leading zeroes. The code-only upgrade preserves journal state and checkpoints.

## 2.3.44 - 2026-10-27

- Refresh current Hesabfa stock for the union of previous invoice items, event item codes and the live invoice items, including removed or replaced products and edits with an empty Extra field.
- Keep cumulative invoice item snapshots in the webhook journal before applying stock, bootstrap older invoices from their stored event history, and preserve the snapshot across failed attempts and retries.
- Process inventory for API-originated invoice changes without replaying financial callbacks. Handle sales, purchase and return invoice deletions without fetching the deleted invoice.
- Add an idempotent metadata-only upgrade and an invoice-history index. Upgrading does not replay completed events, rewind the checkpoint, change settings or write accounting data.

## 2.3.42 - 2026-10-21

- Register the uncovered gateway fee as an expense when the customer surcharge is lower than the gateway fee. Preserve profitable payments as income and merchant-paid fees on their existing path.
- Add a per-payment-method expense account path and configurable expense descriptions, including Persian settings labels.
- Apply expense accounting to automatic payments, manual gateway receipts and verified Payment Hub balance-payment snapshots.
- Preserve payment dates and transaction references. Retain exact expense document numbers, verify completed operations, and stop on missing or edited automatic documents, unavailable verification and ambiguous responses.
- Add isolated expense, settings, retry and upgrade checks. Upgrading initializes missing description templates only, without replaying payments or accounting entries.

## 2.3.41 - 2026-10-20

- Reassign the existing sales invoice freight person after a Delivery Manager carrier change, then recompute the owned freight expense or income document against the updated invoice.
- Preserve the sales invoice identity, goods, quantities, serials, billed freight, payment totals and customer balance. Verify all protected fields after saving the invoice.
- Queue carrier changes within the delivery transaction, including changes made before actual fulfillment cost is known. Reuse pending jobs and recover invoice writes with durable UUIDs and read-back checks.
- Serialize carrier operations and financial updates. Stop stale requests, unmapped carriers, edited journals or invoices, expired requests and fiscal-year mismatches for review.
- Add a nullable invoice recovery field and register the carrier-change hook during upgrade. Upgrading does not enable settings or replay existing orders.

## 2.3.40 - 2026-10-18

- Refresh owned freight adjustment documents after the current shipment tracking code, actual sender cost or carrier changes, while preserving customer invoice totals.
- Reclassify the original carrier payable to the replacement carrier when person codes differ, including equal-cost and postpaid replacements.
- Verify current native tracking, Tipax/Mahex booking state and AloPeyk/Snapp ride identity before new accounting writes; stale, cancelled or unresolved provider records require review.
- Prevent resending an outdated pending request after shipping cost or tracking changes. Recover an already accepted request by readback before applying a later correction.
- Preserve owned document identity, fiscal-year and manual-edit guards, durable request IDs and idempotent queue processing.
- Add 43 isolated regression checks and a code-only upgrade. The upgrade does not change settings, enable accounting, replay jobs or contact external services.

## 2.3.39 - 2026-10-17

- Capture live carrier-person mapping and durable freight-margin accounting with shop-scoped settings, recovery jobs and audits.
- Use verified Payment Hub receipt fee snapshots and preserve completed invoice idempotency when local mappings change.
- Create only the two owned freight-margin tables and register the shipping-cost hook during upgrade; do not replay accounting work.

## 2.3.38

- Fixed invoice-driven stock synchronization stopping after the first ten Hesabfa items. Both webhook lookup paths now fetch all requested item codes with explicit pagination and batches of at most 100 codes.
- Validate every page before applying any invoice item changes. Failed, repeated, empty or inconsistent pages fail the change instead of applying a partial result or falsely marking valid items as missing.
- Preserve leading-zero item codes, remove duplicate/blank codes, and retain warnings for genuinely missing items.
- Added isolated regression coverage for 28-item and 205-item invoices, server-capped pages, later-batch failures, malformed results, missing items and empty input.
- Added a no-schema upgrade handler. Upgrading does not replay completed changes, write accounting documents, or modify settings. Previously skipped stock updates require a targeted reconciliation; do not reset the global webhook checkpoint.

## 2.3.37

- Fixed webhook and header-authenticated cron bootstrap failures when HesabfaSecurity was loaded before the module. The shared security class now loads with require_once.
- Added isolated regressions for endpoint-first and module-first loading, with the real module source and unchanged header-only authentication checks.
- Clarified scheduler migration requirements: send the existing cron token in X-SSB-Hesabfa-Token using a private curl config; query-token cron calls remain rejected.
- Added a no-schema upgrade handler. Existing integration settings, mappings, queues and accounting operations are preserved.

## 2.3.36

- Preserved completed automatic invoice operations, references and request IDs when later local mapping repair fails, preventing a completed invoice from becoming replayable.
- Restricted completed-operation ID resets to externally verified manual receipt/document deletion.
- Added real-database regressions for failed mapping repair and verified manual restoration, plus an upgrade recheck for unfinished writes without request IDs. Includes all security hardening and deployment requirements from 2.3.35.

## 2.3.35

- Enforced fail-closed section and action permissions before admin rendering or mutations, including AJAX exports and order registration; removed stored API credentials from forms and preserved blank secret fields on save.
- Required the cron token in an HTTP header instead of a URL query. Disabled modules and installations with multiple shops are rejected before processing.
- Required a nonempty, strictly typed webhook password with timing-safe comparison, POST requests, and a 64 KiB body limit. Unauthenticated requests never create module DB logs.
- Restricted debug logs to response metadata, redacted credentials in ordinary messages and historical log views, and removed raw webhook/request/response logging.
- Serialized direct financial writes, persisted request UUIDs before sending, reused them on ambiguous retries, and held expired/legacy writes for reconciliation instead of replaying them.
- Made queue claims depend on affected rows, reloaded rows under object locks, preserved attempted/running jobs during merge, and prevented stale recovery from reclaiming live workers.
- Added repeatable operation-schema migration, HTTP boundary checks, ACL/secret tests, and real MySQL cross-process regression tests on PHP 7.4 and 8.1. See the security upgrade guide for scheduler migration and credential rotation.

## 2.3.34

- Verified completed manual invoice payments and fee-income documents directly in Hesabfa before accepting a retry.
- Restored deleted remote records only when the administrator resubmits the manual form; blocked conflicting amounts, bank accounts, document details, or unverifiable results.
- Retained external receipt/document numbers, serialized manual submissions per invoice, and distinguished existing payments from newly created payments in messages and logs.
- Added Persian messages and 13 manual-payment regression checks.
- Included pending queue fixes: uncached worker locks, guarded empty repository writes, stale webhook recovery under the processing lock, and inventory refresh after deleted invoices.
- Added a standalone no-schema upgrade handler; the upgrade itself does not replay financial operations.

## 2.3.33

- Fixed PHP 8 log-level normalization so textual `DEBUG`, `INFO`, `WARNING`, and `ERROR` values are no longer misclassified as `CRITICAL`.
- Added a database processing lock so webhook and cron workers cannot process the ordered journal concurrently.
- Deferred transient Hesabfa API and network failures without flooding `WEBHOOK_CHANGE_FAILED` logs, while preserving detailed error codes.
- Increased the default webhook cron batch to 80 with a configurable cap of 100.
- Collapsed superseded product-price changes in bulk while preserving checkpoint order and processing the latest value.
- Added a focused log-level regression test and a standalone no-schema upgrade handler.

## 2.3.32

- Added provider-level bank mapping for Saman and DigiPay methods exposed by `ssbpaymenthub`.
- Replaced the generic Payment Hub row with one clearly labeled row per provider, including inactive providers that may be configured ahead of activation.
- Made accounting mapping keys depend on the stable provider code instead of the editable checkout title.
- Resolved each order from the provider recorded by Payment Hub, with a title fallback for older transactions.
- Added a standalone no-schema upgrade handler; existing mappings, queues, logs, invoices, and accounting records remain unchanged.

## 2.3.31

- Added `{customer_charge_percent}`, `{fee_percent}`, and `{income_percent}` placeholders to automatic and manual fee-income document descriptions.
- Exposed the configured customer-charge and gateway-fee rates plus the calculated net income rate in the payment fee breakdown.
- Updated default fee-income templates and safely migrates unchanged English or Persian templates to include all three rates.
- Expanded back-office help and internal documentation for the new accounting-description placeholders.
- Added a standalone configuration-only upgrade handler; mappings, queues, logs, invoices, and accounting records remain unchanged.

## 2.3.30

- Fixed `psy_paymenthelper` payment resolution so the currently active gateway method takes precedence over historical short-title configuration keys.
- Prevented stale customer-charge percentages from shadowing updated gateway settings and leaving a residual customer or invoice balance.
- Kept direct legacy configuration as a fallback only when no active Payment Helper method matches the order payment title.
- Added a standalone no-schema upgrade handler; existing settings, mappings, queues, logs, and accounting data remain unchanged.

## 2.3.29
- Declared the module as compatible with the official PrestaShop MCP Server.
- Added seven schema-validated MCP tools for secret-free status and mapping inspection, bounded queue and issue reads, controlled synchronization queueing, and explicit single-job execution.
- Reused the existing mapping, queue, retry, rate-limit, and request-UUID services instead of exposing an unrestricted Hesabfa API bridge.
- Added Composer PSR-4 metadata for MCP discovery while keeping the MCP server itself as an external runtime dependency.
- Added a no-schema upgrade handler; existing settings, mappings, queues, logs, and accounting records are unchanged.

## 2.3.28

- Replaced the removed `Tools::jsonEncode()` call with native `json_encode()` in the admin batch-export AJAX response for PrestaShop 8 compatibility.
- Preserved the existing JSON encoding behavior on PHP 7.4 and PHP 8.1.
- Added a standalone no-schema upgrade handler; existing Hesabfa settings, mappings, queues, logs, and accounting data remain unchanged.

## 2.3.27

- Fixed missing `returnOrder` mappings by persisting invoice results through the atomic mapping repository instead of updating a nonexistent ObjectModel row.
- Verified the stored invoice number before an invoice operation or queue job can report success.
- Made completed invoice operations repair a missing local mapping from their saved Hesabfa reference without issuing another financial API request.
- Added an idempotent upgrade repair for missing return-invoice mappings backed by successful historical operations.

## 2.3.26

- Added an optional catalog setting that stores mapped Hesabfa item codes in PrestaShop product and combination references.
- Added immediate reference updates after every successful product mapping write, including manual item-code repairs.
- Added a bulk reference repair when the catalog settings are saved with the option enabled, replacing the need for an hourly MySQL event.
- Kept the Hesabfa mapping as the source of truth when a reference write fails and added a structured repair log instead of returning a misleading mapping failure.
- Batched invoice-webhook item retrieval, skipped deleted remote items safely, and resolved completed payment-mapping issues.
- Added automatic customer-before-address queue recovery and continued retries for transient connection, rate-limit, and dependency failures.
- Preserved request UUID creation timestamps when legacy rows contain zero dates.
- Added a standalone upgrade handler that creates the new setting without overwriting existing references by default.

## 2.3.25

- Prevented empty product-form fields from silently deleting existing Hesabfa item mappings.
- Added cross-process product synchronization locks to serialize concurrent product and combination hooks.
- Added preflight mapping recovery from exact Hesabfa `ProductCode` and JSON `Tag` matches before any request can send `Code=null`.
- Made mapping writes atomic with `INSERT ... ON DUPLICATE KEY UPDATE` and stopped reporting success when local persistence fails.
- Added duplicate-candidate logging while deterministically keeping the oldest matching Hesabfa item as the canonical mapping.
- Added a standalone no-schema upgrade handler for version 2.3.25.

## 2.3.24

- Added cron processing for Hesabfa webhook changes already stored in the local journal, without calling `setting/getChanges` again.
- Added the optional `webhook_limit` cron parameter, defaulting to 20 and capped at 50; setting it to 0 disables webhook-backlog processing for that request.
- Added processed, pending, failed, checkpoint and last-error webhook fields to the cron JSON response.
- Reused the ordered webhook journal processor for both live webhook requests and cron backlog recovery.
- Added a standalone no-schema upgrade handler for version 2.3.24.

## 2.3.23

- Made `ssbpurchaseprocess` optional for invoice notes, returning an empty note when the module is unavailable, disabled, incomplete, or returns invalid feature data.
- Fixed duplicate confirmation dialogs on item-code mapping and other inline admin actions.
- Namespaced and de-duplicated the delegated confirmation handler so loading the admin asset again cannot register a second prompt.
- Removed the duplicate `class` attribute from the item-code mapping approval form.
- Added a standalone no-schema upgrade handler for version 2.3.23.

## 2.3.22

- Fixed automatic payment registration when `psy_paymenthelper` stores a short order payment title such as `تارا` but exposes a longer configured title such as `درگاه پرداخت تارا`.
- Preserved the existing payment-method configuration key so the Hesabfa bank code, fee type, fee payer and related fee settings remain attached to the selected gateway.
- Added lookup-only normalization for the Persian payment-gateway prefix, repeated whitespace and letter case.
- Added a standalone no-schema upgrade handler for version 2.3.22.

## 2.3.21

- Changed webhook synchronization to return structured API, received, processed, failed, error, checkpoint, and remaining-work details.
- Corrected the manual **Sync changes** action so API failures are errors, empty results are informational, partial failures are warnings, and confirmation appears only after all available changes complete.
- Preserved the failing change ID and error for operator diagnosis, and stopped silently accepting journal, item-fetch, completion-state, or checkpoint persistence failures.
- Changed inbound item synchronization to skip Hesabfa items whose tagged PrestaShop product, combination, or local mapping no longer exists, instead of failing the ordered change journal.
- Added Persian translations for the new synchronization outcomes.
- Added a standalone no-schema upgrade handler for version 2.3.21.

## 2.3.20
- Removed `dead` jobs from the global manual-attention alert count.
- Global queue warnings now treat only `needs_attention` and `duplicate_check` as manual-attention states.
- Kept `dead` records available in queue history without keeping the admin alert active.
- Updated README and internal API documentation to match the queue alert policy.

## 2.3.19

- Added a global back-office warning when main queue or internal API jobs are waiting for retry or require manual attention.
- Corrected log statistics so Errors counts only severity 3 and 4, while Warnings counts severity 2.
- Preserved the queue tabs, pagination, and RTL fixes introduced in 2.3.18.

## 2.3.18

- Split the Queue controller into separate tabs for the Hesabfa job queue and the Internal API request queue.
- Isolated each queue tab's filters, pages, and action URLs.
- Fixed compact pagination order in RTL back-office pages by rendering pagination in a stable left-to-right sequence.
- Kept compact page ranges for logs and both request queues.
- Added a standalone no-schema upgrade file for version 2.3.18.

## 2.3.17

- Added manual **Mark as dead** actions to the main Hesabfa job queue and the Internal API request queue.
- Manual dead actions are available only for pending, retry-wait, needs-attention and duplicate-check records.
- Running and completed records cannot be manually marked dead.
- Clarified that retryable failures are automatically retried by cron after their backoff delay, while needs-attention, duplicate-check and dead records require manual action.
- Added a standalone no-schema upgrade file for version 2.3.17.

## 2.3.16

- Added filters and database-backed pagination to the Hesabfa request queue.
- Added filters and database-backed pagination to the Internal API request queue.
- Added independent query parameters so filters and pages of both queue tables are preserved.
- Changed log pagination to a compact first/current/last page layout with ellipses.
- Added Persian translations for the new queue filter interface.
- Added a standalone no-schema upgrade file for version 2.3.16.

## 2.3.15

- Stopped price and stock synchronization when the Hesabfa item code from Tag does not match the existing local mapping.
- Kept the existing mapping unchanged and returned success after logging the mismatch, so the webhook checkpoint can continue without applying data from the wrong Hesabfa item.
- Added a standalone no-schema upgrade file for version 2.3.15.

## 2.3.13

## 2.3.14

- Added store-tag filtering to webhook processing for invoice items, products and contacts.
- Hesabfa objects without a valid PrestaShop tag are ignored instead of blocking the webhook checkpoint.
- Invoice item lookup failures are skipped so unrelated Hesabfa items do not stop later changes.
- Added a standalone no-schema upgrade file for version 2.3.14.
- Confirmed backup files are excluded from the release archive.

- Completed Persian translation coverage for every current translatable PHP and Smarty string.
- Added missing Persian translations for admin dashboards, queues, payment settings, product mapping, order registration and export progress messages.
- Corrected the English cURL configuration error text.
- No database migration is required.

## 2.3.12

- Invoice webhook processing now skips Hesabfa items that have no online-store Tag instead of blocking the entire ordered change queue.
- Direct product webhook changes still fail for unlinked items, preventing broken product relations from being silently ignored.
- Added explicit failures for linked items whose local mapping, product, or combination is missing.
- Hesabfa item fetch failures inside invoice changes are no longer silently ignored.
- No database or configuration migration is required for this code-only release.

## 2.3.11

- Added `{order_reference}` to the available accounting/payment description placeholders.
- Automatic order-payment fee documents now render `{order_reference}` from the PrestaShop order reference.
- Manual gateway payments now include an optional order-reference input used by manual payment and fee-income templates.
- Kept the existing separate-upgrade policy; no `upgrade-2.3.11.php` is needed because this release has no database or configuration migration.

## 2.3.10 - Separate upgrade policy

- Restored `upgrade-2.3.9.php` as the consolidated migration for all changes through version 2.3.9.
- Added a separate `upgrade-2.3.10.php` for version 2.3.10.
- Version 2.3.10 has no database changes, so its upgrade handler intentionally returns success without altering data.
- Future releases must keep their own version-specific upgrade file when a migration is required.

## 2.3.10
- Corrected the default Hesabfa bank account path to `دارایی ها : دارایی های جاری : موجودی نقد و بانک : بانک`.
- `setOrderPayment()` now returns failure when invoice payment or fee-income document registration fails instead of silently completing successfully.
- Preserved the actual Hesabfa/local error response for queue classification and retry/attention handling.
- Added explicit follow-up issues for missing payment mapping, payment-method configuration, bank code, and fee-income account path.
- Kept `upgrade-2.3.9.php` as the final consolidated 2.x migration and added a separate `upgrade-2.3.10.php`.

## 2.3.9
- Consolidated all historical 1.x migrations into `upgrade-1.9.9.php`.
- Consolidated all 2.x migrations through this release into the self-healing `upgrade-2.3.9.php`.
- Reduced the upgrade directory to two executable migration files plus `index.php`.
- The consolidated 2.x migration repairs tables, missing columns, mapping indexes, queue metadata, configuration defaults, hooks, and admin tabs without deleting valid fiscal-year order mappings.
- Preserved retry UUID metadata and backfilled payload hashes and stored API responses when earlier upgrades were skipped.

## 2.3.8
- Allowed repeated Hesabfa invoice numbers for `order` and `returnOrder` mappings across fiscal years while preserving unique PrestaShop object mappings.
- Replaced the fresh-install unique `(obj_type, id_hesabfa)` index with a normal lookup index.
- Added a self-healing upgrade that repairs missing queue columns and normalizes mapping indexes even when earlier migrations were skipped.
- Invoice save/update now fails visibly when the local mapping cannot be persisted and no longer writes a misleading success log.
- Confirmed 10-digit Iranian postal codes, UUID v4 for new operations, persisted UUID reuse for retries, and 5/20-second HTTP connection/total timeouts.


## 2.3.7
- Removed direct rerun actions for completed main-queue and internal-API records.
- Moved the live-connection check from asynchronous hook enqueue time to queue execution time.
- Added a master automatic-sync switch and API-configuration guard.
- Disconnected queued jobs now remain in `retry_wait` without consuming an attempt.
- Added validated product mapping management, duplicate-code detection, mapping removal by clearing the field, Persian/Arabic digit normalization, and visible product-page notices.
- Product and combination deletions now use retryable queue jobs and keep local mappings until Hesabfa confirms deletion.
- Fixed combination row numbering in the product edit panel.
## 2.3.6 - Internal API documentation
- Added a complete standalone internal API guide at `docs/internal-api-guide.html`.
- Added a direct documentation link in the Internal API admin section.
- Documented bridge inputs, synchronous and queued outputs, queue statuses, retry/requestUniqueId behavior, security guidance, and practical examples.
- Added a generated reference table for all allowed `HesabfaApi` methods and their argument signatures.
- Clarified the recommended `SSBHESABFA_LIVE_MODE` policy: queue creation should preserve events during temporary outages, while API execution must verify connectivity.

## 2.3.5
- Added error-aware queue states: `retry_wait`, `needs_attention`, and `duplicate_check`.
- Technical or ambiguous failures keep the same persisted request UUID during automatic retries.
- Explicit validation/business failures stop automatic retries and require a new operation.
- Hesabfa duplicate request error `120` and UUIDs older than 24 hours move to duplicate checking.
- Added payload hashes, request UUID creation timestamps, last API error codes, and queue response diagnostics.
- Running a completed or terminal row again now starts a new logical operation with fresh UUIDs.

# Changelog

## 2.3.4
- Persisted random UUID v4 request IDs per queue/Internal API operation and reused them across retries.
- Assigned independent stable request IDs to separate write calls executed by the same job.
- Reset persisted request IDs when a new event is merged into an existing synchronization job.
- Improved `hesabfa_code` logging by recognizing contact, service, invoice, payment, and receipt codes and falling back to saved object mappings.

## 2.3.3
- Increased exported customer postal-code length from 9 to 10 digits.
- Changed Hesabfa write-request IDs from deterministic UUID v5 values to fresh random UUID v4 values for every request.

## 2.3.2
- Fixed product-delete mapping lookup so only product mappings are considered, preventing order/customer mappings with the same PrestaShop ID from being removed by mistake.

## 2.3.1
- Fixed PrestaShop 8 SQL failures caused by combining `DbQuery::limit(1)` with `Db::getRow()` in the job merge lookup.
- Fixed product update hooks so product-object payloads correctly resolve the product ID before queueing sync jobs.
- Added a fallback language list for admin forms when the form renderer is executed without a populated controller context.

## 2.3.0
- Added resumable 100-record customer/product exports with persistent state; full API batch failures retry the same cursor.
- Added queue backoff, `next_run_at`, stale lock recovery, dead-letter status, and manual requeue.
- Added a shared 200 requests/minute Hesabfa rate limiter.
- Added webhook change journal and per-change checkpointing.
- Added unique mapping constraints with duplicate cleanup during upgrade.
- Moved customer and address hook sync to the queue.
- Extracted HTTP, export, queue, webhook, payment-fee, and queue-rendering responsibilities into services.

## 2.2.14

- Use official PrestaShop ObjectModel lifecycle for product and combination price updates.
- Use explicit shop resolution for product, combination and stock changes.
- Prevent inbound Hesabfa price updates from creating outbound synchronization loops.
- Validate product and combination relationships before stock writes.
- Improve error logging when official PrestaShop write operations fail.

## 2.2.13

- Add AJAX batch export for products and customers with progress display and stored cursors.

## 2.2.12

- Fix `HesabfaAPI.php` syntax and preserve requestUniqueId integration.

## 2.2.11

- Display the admin order card only in `displayAdminOrderSide`.
