## Preparation

You need to provide a database to use with the connector, according to the following schema:
```
CREATE TABLE `qi_object` (
    `object_id` INT NOT NULL,
    `metadata` LONGTEXT NOT NULL,
    PRIMARY KEY (`object_id`)
);
CREATE TABLE `resource` (
    `import_timestamp` TIMESTAMP NOT NULL,
    `resource_id` INT UNSIGNED NOT NULL,
    `object_id` INT UNSIGNED NOT NULL,
    `inventory_number` VARCHAR(255) NOT NULL,
    `original_filename` VARCHAR(255) NOT NULL,
    `width` INT UNSIGNED NOT NULL DEFAULT 0,
    `height` INT UNSIGNED NOT NULL DEFAULT 0,
    `filesize` INT UNSIGNED NOT NULL DEFAULT 0,
    `linked` TINYINT UNSIGNED NOT NULL DEFAULT 0
);
CREATE TABLE `unlinked_resource` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `import_timestamp` TIMESTAMP NOT NULL,
    `resource_id` INT UNSIGNED NOT NULL,
    `object_id` INT UNSIGNED NOT NULL,
    `inventory_number` VARCHAR(255) NOT NULL,
    `original_filename` VARCHAR(255) NOT NULL,
    `width` INT UNSIGNED NOT NULL DEFAULT 0,
    `height` INT UNSIGNED NOT NULL DEFAULT 0,
    `filesize` INT UNSIGNED NOT NULL DEFAULT 0,
    `linked` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY(id)
);
```

## Full Qi processing

A full processing run retrieves all Qi objects into a `qi_object_staging` table. The existing `qi_object` cache remains active while the data is being retrieved. Pages are requested until Qi returns fewer than 500 records. The connector then swaps both tables with one atomic MySQL `RENAME TABLE` statement. An empty result, a repeated full page without new object IDs, an HTTP error, invalid response or database error discards the staging table and leaves the existing cache untouched.

The database user running the connector therefore needs permission to create, drop and rename tables in addition to the regular read and write permissions. Connector processes are serialized through `/tmp/connector_process.lock`, so overlapping runs cannot modify the staging table concurrently.

Partial runs also save every freshly retrieved Qi object to `qi_object`. This includes individual object refreshes for recent imports, so their images do not disappear from the local view when the two-week refresh window expires. Full runs continue writing to staging until the complete cache is ready.

The local cache keeps Qi's `deleted` flag. Qi returns this flag even when `get_fields` does not list it, so the connector requests the configured fields unchanged. A set flag (for example `"2"`) excludes the object from inventory matching, image transfers, metadata updates and reindex requests, regardless of `only_online_records`. A missing, null, empty or zero flag allows the normal online and inventory checks. A deletion received during a partial run takes effect in that run. An active object can use the same inventory number as a deleted object. A later active response makes a restored object eligible again. Import registrations retain their history.

With `update: false`, the connector reads ResourceSpace and Qi and refreshes its local Qi cache. Image transfers, metadata writes, import registrations and Qi reindex requests require `update: true`.

Partial runs verify new link and upload targets before writing image or ResourceSpace metadata. A target already returned by the changed-object query or the recent-import refresh counts as verified. For a target known only from the local cache, the connector requests it once and checks its current images and inventory number. An existing RS link takes priority over filename matches or a pending first import. A failed request, empty or mismatched response, unavailable object or changed inventory match postpones the new link or upload. Full runs use the completed snapshot for this check. Existing successful link history continues to block reimports.

For recent pending links, the connector requests a reindex after confirming that the object is active and its number still matches. If any expected photo is missing from the snapshot, a successful reindex triggers one further read of that object before linking. This lets a photo made visible by reindexing receive its Link DAMS in the same run.

## Weekly schedule (operator only)

Do not schedule the full run at the same time as a partial run. Both use the same non-blocking process lock: whichever starts first runs, and the other exits immediately. The supplied schedule started both jobs on Sundays at 18:10.

For the current partial window, use a separate Sunday morning slot. Apply this crontab change manually on the host that owns the jobs; the times below use that host's cron timezone:

```cron
10 18-23,0-2 * * * /opt/connector/run.sh
*/5 * * * * php /opt/connector/bin/console app:place-images-in-ftp-folder >> /var/log/ftp_connector_log/log.log
10 6 * * 0 /opt/connector/run.sh full-processing
```

Only the full run moves, from Sunday 18:10 to Sunday 06:10. Successful full runs in the supplied logs took 9:09:55 and 10:14:50. Starting at 06:10 therefore leaves about 1 hour 45 minutes before the first evening partial, based on the longer observed run. The last preceding partial starts at 02:10. This is an observed scheduling margin, not a maximum runtime guarantee; retain the process lock so an unusually long run still prevents concurrent syncs.

The five-minute FTP-folder job can retain its existing schedule. It moves queued files and is separate from `app:process`. Moving the full run avoids the deterministic start collision, but does not fix Qi HTTP failures: the full attempt on 18 October 2026 failed after three HTTP 500 responses. Check that each weekly full run logs `Replacing the Qi cache` and completes successfully. If it fails, an operator should arrange a separate retry outside the partial window rather than waiting another week or starting repeated overlapping retries.

## Inventory-number matching

Enter one or more inventory numbers in the ResourceSpace free-text field, in the desired order. With `A, B`, the connector links or queues the same photo on both matching Qi objects. Each photo receives its ResourceSpace credits and other configured image metadata. The connector keeps the existing filename sort order for each Qi object.

A comma inside matching round parentheses belongs to the inventory number. For example, `B543/32 (Sm.1468.A, Sm.1468.B), S96/36` links the photo to two objects. The first number includes the entire parenthesized text. Outside parentheses, a comma always separates two entries. To link an old Qi object whose number contains such a comma, first correct its number in Qi and enter the corrected number in ResourceSpace.

Only the first position supplies metadata and Link CMS to ResourceSpace. With `A, B`, this happens when the image is found on object A or successfully queued for A. Changing the order to `B, A` makes B the source. If the first position is empty, excluded, deleted, missing in Qi, ambiguous, or its retrieval fails, the connector leaves the existing ResourceSpace fields alone. Other matching objects can still receive the image. Import mappings cannot overwrite the inventory-number field.

Spaces around each number, including non-breaking spaces, are ignored. Matching and duplicate detection ignore ASCII letter case and preserve the spelling of the source values. Excluded prefixes are checked on each individual number using the configured case. If two Qi objects share the same number, including a case-only difference, the connector skips that number. For long lists the connector reads the full ResourceSpace field before matching.

Removing B stops further image synchronization from ResourceSpace for B. A file already queued for B can still arrive in Qi. If its Link DAMS back to ResourceSpace was pending when B was removed, the connector leaves it unfilled. Existing images, links and import history are retained. Both full and partial runs apply this rule.

## Import safety

A ResourceSpace resource that was successfully linked to a Qi object is never automatically imported or linked again to that same object. The identity is the pair of ResourceSpace resource ID and Qi object ID, not the individual Qi media ID.

- Both active `resource` registrations and historical `unlinked_resource` rows with `linked > 0` protect the pair. Archived attempts with `linked = 0` do not establish a successful link.
- Missing images or RS links in a Qi response produce a warning. The connector retains the successful registration instead of deleting it and making another import possible.
- Images that still have the correct RS link continue receiving metadata updates. Removing duplicate image associations while keeping one correctly linked image does not require changing the connector database.
- An existing correct RS link without an import registration is recorded when observed, so it is protected in future runs as well.
- Pending first imports remain reserved. For up to two weeks the connector can finish their initial link. After that, or when successful history already exists for the pair, it reports manual review instead of reindexing, relinking or automatically uploading another copy.
- A first import or first filename-based link remains possible for a pair without an active registration or successful history. History on another Qi object does not block a new pair.
- The connector creates a `downloads/` subdirectory inside `tmp_ftp_folder` on the first upload. It downloads the photo there and checks the image dimensions and file size. Once the checks pass, it renames the file to its normal name in `ftp_folder`, or places it in the numbered waiting directory if another photo is ahead of it. The FTP job only collects files from numbered directories, so it skips `downloads/`. Failed downloads and unreadable images are logged and discarded so a later run can retry the pair.
- Keep `tmp_ftp_folder` and `ftp_folder` on the same filesystem mount. Both jobs check the actual destination before moving a file. If they cannot safely rename it, a new upload is skipped without an import registration and a previously queued file stays in its waiting directory.
- On Linux the check also reads `/proc/self/mountinfo` to detect separate mounts with the same device number. If the process is killed during a download, the unfinished file may remain in `tmp_ftp_folder/downloads/` and is ignored by the FTP job.

This uses the existing tables and does not require a schema migration. The partial-run check above adds a Qi request only for an object that needs a new link/import and has not yet been retrieved during that run. Preserve the active registrations and historical archive when cleaning up duplicates. An intentional reimport of a previously linked pair requires a separate, explicit operator action; the connector has no automatic reset.

### Applying the change and cleaning up (operator only)

Deploy the updated connector files together before cleaning up Qi. Coordinate the change with running connector jobs. Files already queued in the FTP or temporary import folder by the previous code can still be ingested by Qi; an operator must inspect and resolve those queues as needed. This change does not remove queued files or existing Qi duplicates.

Then remove the extra image associations from each Qi object, leaving one image with the correct RS link per resource. Merely clearing the Link DAMS field is not the same as removing an extra image association. Either an older or newer image can be kept; compare its quality and metadata before choosing. Keep the corresponding rows in `resource` and `unlinked_resource` intact.

All production deployment, queue inspection and Qi cleanup are manual operator work. Do not run the connector or inspect live services as part of local validation.

### Offline regression tests

The standalone tests use in-memory database and HTTP fixtures and a local temporary directory for the file-copy test. They load source classes directly without starting Symfony or reading application configuration.

```sh
php -n -d allow_url_fopen=0 -d disable_functions=curl_init,curl_exec,fsockopen,pfsockopen,stream_socket_client,exec,shell_exec,system,passthru,proc_open,popen,mail tests/import_safety.php
```
