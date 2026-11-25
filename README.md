# NOVA Statamic addon

Open NOVA field mapping in the CMS admin to configure a layout using an existing example page.

## NOVA connection and delivery logs

Open **NOVA connection** in the mapping editor to save the service origin, website UUID, access token and notification signing secret. Administrators can refresh released deliveries from posting-service. Run the existing `bin/inspect-deliveries.php` command from the CMS root with the service environment variables unset to use the saved connection and record verified snapshots or failed inspections in the local delivery log. Explicit environment credentials keep their previous standalone behavior.

With saved credentials, run the delivery inspector with `--plan` to resolve each configured snapshot against its exact synchronized revision. It reports native destination field names and creation omissions. Missing optional values preserve existing content.

For a single unpublished entry in a flat, undated collection, run the inspector with `--create-draft`, `NOVA_CREATE_DRAFT_DELIVERY` set to the delivery UUID and `NOVA_POSTING_USER_ID` set to the authorized native user ID. This mode requires the saved connection and a same-site URL matching the collection route. It creates an unpublished entry using the selected example and retains its native ID across retries. This command creates a local draft only.

## Guided layout editor

The editor follows the WordPress plugin’s static-layout workflow. Choose the NOVA content type and native destination, choose an example, then configure its content rules. Select a field from the list or click a uniquely identified field on the page. The preview displays the existing page and outlines the selected field. Posting-service performs content adaptation.

Configure multiple fields before choosing **Save layout**. One save commits the field purposes, custom-purpose guidance and SEO selections together as a local revision. **Keep existing content** removes a field binding. **Omit this field from new pages** records a separate omission for an optional destination. Under **SEO metadata**, select the destination for NOVA's SEO title or meta description. New layouts preselect recognized native SEO fields. Previously saved layouts retain their selections. After saving a scalar layout, choose **Sync as content type default** to register its V3 template with posting-service and select it for that content type. This action requires configuration privileges and a site token with template-write access. A conflicting default or remote edit requires review. The plugin retains a local field map for each confirmed remote revision. Sites using NOVA-managed content templates use a separate service contract.

Run `docker compose exec -T web php /extension/tests/layout-rules.php` to verify revision, field, content type and locale isolation.

## Local development site

Docker Compose binds the site to loopback port 18752. The source tree is mounted read-only inside the web container. CMS files and content persist in Docker volumes. The admin is at http://localhost:18752/cp/nova.

On a fresh checkout and empty volumes, run these PowerShell commands. The account is editor@example.test. The generated local password is stored in the ignored .local directory.

```powershell
docker compose up -d
docker compose exec -T web composer create-project --no-interaction statamic/statamic . ^6
New-Item -ItemType Directory -Force .local | Out-Null
$env:NOVA_LOCAL_PASSWORD = [Guid]::NewGuid().ToString('N') + 'Az7!'
Set-Content .local/editor-password.txt $env:NOVA_LOCAL_PASSWORD
docker compose exec -T -e NOVA_LOCAL_PASSWORD web sh /extension/dev/install.sh
Remove-Item Env:NOVA_LOCAL_PASSWORD
```

Use `docker compose stop` and `docker compose start` for an existing installation. The installer provisions a fresh example site.

## Delivery compatibility

This development version supports layout mapping and a same-origin design preview. Click a visible heading or text block to select its field when one native text value matches one block in the main content. Explicit `data-nova-field` markers take precedence. Use the field list for duplicate values, repeated blocks or text transformed by the template. Automatic delivery execution, multilingual writes, rich or repeated content, media imports and publication updates still need implementation and integration tests. The exception scenarios in [WordPress parity](docs/wordpress-parity.md) are acceptance criteria.

The read-only command `php bin/inspect-deliveries.php` inspects the first page of discovery results using NOVA_SERVICE_URL, NOVA_SITE_ID and NOVA_SITE_TOKEN. It checks the site's identity, discovery identity, strong ETag and attempt header for each fetched snapshot. It outputs delivery identifiers and the cursor. Run `docker compose exec -T web sh /extension/tests/inspect-deliveries.sh` for the local fixture and rejected credential checks.

Run `php tests/publication-policy.php` for the publication-status regression cases. An optional first argument accepts the pinned WordPress publication-policy PHP file for a differential check.

For a selected draft delivery, `--deliver-draft` uses the same delivery UUID and posting user as `--create-draft` and requires a site token with `deliveries:read` and `receipts:write`. It fetches the selected delivery directly, journals its exact bytes and attempt, and waits for posting-service to acknowledge intake before writing. It checks the saved entry, mapped values and omissions before reporting its native ID, draft status and provisional URL. Retry the same command after a transport failure to replay the pending event. A completed attempt retains its receipt identity and drops the stored content bytes.

Run `docker compose exec -T --user application web php /extension/tests/draft-receipts.php` to test both interrupted receipt stages on the local Statamic installation with the HTTP fixture.

To enable scheduled drafts, enter the posting user’s email in **NOVA connection** and save. The addon registers a minute task with Laravel’s scheduler. Have the host run `php artisan schedule:run` from the Statamic root every minute. The user needs permission to edit the example and create entries in the destination collection. Clear the email to turn polling off.

For installations managing the worker through a separate cron entry, schedule `php /absolute/path/to/plugin/bin/inspect-deliveries.php --work-drafts` once per minute under the CMS service account. Set `NOVA_CMS_ROOT` to the installed CMS root and `NOVA_POSTING_USER_ID` to the approved native user. This opt-in worker uses the saved connection. Each invocation queues up to ten released deliveries and processes up to ten due items. The worker checkpoints discovery separately from the admin history, retries individual failures with backoff, and reports outstanding work in its JSON output. Draft creation uses the same supported mappings and publication policies as the manual delivery command.

If a mapped destination disappears from the example, open **Missing destination fields** in Content rules. Move its saved purpose and guidance to an available compatible field, or remove the rule. **Save layout** creates a revision. Sync that revision when the remaining destinations are ready.

In Content rules, page titles and recognized SEO fields offer purposes specific to those destinations. Older saved purposes remain available on their existing fields. Select **Require a supplied value for this field** to require an optional mapped destination in the synchronized template. Requirements from the native field definition are locked.
