# ssbhesabfa 2.3.62

This release addresses the seven findings in the December 9 security review of the PrestaShop integration.

- Product mapping edits require the Sync edit permission. Catalog synchronization, opening stock updates and queued item deletions verify the remote item against the product and combination. A missing or inconsistent item tag requires reconciliation before the write can proceed.
- Item mismatch approvals use an expiring employee-specific scan result. The module checks the current mapping and fetches the target item again before accepting the change.
- Back-office alerts render Hesabfa errors as bounded plain text.
- Manual bank receipts require the original transaction reference. Use the same reference on a retry. The gateway-contact methods retain their existing reference handling.
- The MCP job processor accepts known synchronization jobs and declares its remote write effects. Only the regular queue and authorized back-office processing can execute queued deletions.
- An authenticated webhook records a pending notification. The existing module cron pulls changes in bounded batches under a lock. Keep webhook processing enabled on the cron. Provider errors, oversized responses and invalid changes retain the ingestion cursor for recovery.
- Upgrades check ambiguous legacy writes in the job and internal API queues. Review entries marked for duplicate checking against the existing transaction in Hesabfa before deciding how to proceed.
