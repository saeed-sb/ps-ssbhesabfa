# ssbhesabfa 2.3.61

Module replacement could remove the server-side access exception for `ssbhesabfa-webhook.php`. PrestaShop's inherited module access rule then returned HTTP 403 before the authenticated notification handler ran, preventing incoming Hesabfa price and stock changes from reaching the synchronization journal.

This release includes the scoped `.htaccess` exception in the installable package. Only the existing webhook entry point is allowed through the inherited rule; its token, POST method and request-password checks remain in place. Other module PHP files retain their inherited restrictions.

This is a file-only fix and requires no database or accounting-setting migration. Existing queued changes continue through the normal synchronization process.

The release workflow checks PHP 8.1 and 8.2 source syntax, module/XML versions and the repository's approved standalone tests, then builds and verifies the immutable ZIP and checksum assets. The live iPhoneChi repair was separately checked with actual incoming HTTP 200 notifications, 21 affected item prices matching Hesabfa and an empty synchronization queue. This release workflow does not install the module or exercise production services.
