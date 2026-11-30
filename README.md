# NOVA Statamic addon

Open NOVA field mapping in the CMS admin to configure a layout using an existing example page.

See [installation and updates](INSTALL.md) for the stable Composer package.

On multisite installations, step 1 opens on the selected control-panel site. Choose another Statamic site to filter collections, example entries and search results. **All editable sites** shows examples from every site you can access.

### Bilingual local preview

After installing the standard local demo, run these commands to start the Dutch and English preview. It uses the demo editor login and keeps its content and layouts in a separate volume.

```sh
docker compose --profile multisite run --rm --no-deps --entrypoint sh multisite /extension/dev/multisite-preview.sh
docker compose --profile multisite up -d multisite
```

Open [NOVA in the bilingual preview](http://localhost:18754/cp/nova), choose **English**, then **Inspectiegids · Inspectieverslag**. The example opens at [Home inspection report](http://localhost:18754/en/inspectiegids/inspection-report).

Choose **Nederlands → Blogs · Nieuwsbericht** to map the [Dutch blog example](http://localhost:18754/blogs/afvoer-onderhouden). The entry has a publication date, an introduction, a Markdown article and separate SEO fields. Its collection uses the URL format `/blogs/{slug}`.

## NOVA connection and delivery logs

Each posting-service origin and website UUID has its own saved layouts. Switching back restores that connection’s revisions. Rotating a token keeps the same layouts. On upgrade, existing layouts belong to the currently configured connection. Layouts created before a site first connects follow that first connection.

If posting-service rejects delivery discovery with HTTP 401 or 403, **NOVA connection** shows the rejection. Check the website token and its delivery-read permission, then choose **Save connection** to recheck access and resume a waiting notification from its saved cursor.

The webhook defaults to draft deliveries. To allow posting-service to publish new entries, select **Allow deliveries to publish new entries** under **Webhook publication mode** and assign a posting user with publish permission. An explicit publish delivery creates a public entry in a supported flat collection and returns its final URL. New dated entries use the current site date. Later deliveries retain the native entry date. For a date-based route, the delivery URL must match the resulting native URL. Demo routes and deliveries without publication intent create drafts. The manual draft commands retain their draft-only behavior.

Open **NOVA connection** in the mapping editor to save the service origin, website UUID, access token and notification signing secret. Administrators can refresh released deliveries from posting-service. Run the existing `bin/inspect-deliveries.php` command from the CMS root with the service environment variables unset to use the saved connection and record verified snapshots or failed inspections in the local delivery log. Explicit environment credentials keep their previous standalone behavior.

A newer delivery version can update mapped scalar fields, Markdown blocks, Grid and Replicator children, and Bard text runs on an entry created by the same connection for the same source and URL. Unmapped fields and fields omitted on creation retain their current values. Choose **Allow deliveries to publish and update NOVA entries** to enable live updates. A draft-intent update preserves the publication status of a live entry. Entries created before the addon started recording source ownership require review.

With saved credentials, run the delivery inspector with `--plan` to resolve each configured snapshot against its exact synchronized revision. It reports native destination field names and creation omissions. Missing optional values preserve existing content.

For a single unpublished entry in a flat collection, run the inspector with `--create-draft`, `NOVA_CREATE_DRAFT_DELIVERY` set to the delivery UUID and `NOVA_POSTING_USER_ID` set to the authorized native user ID. This mode requires the saved connection and a same-site URL matching the collection route. It creates an unpublished entry using the selected example and retains its native ID across retries. This command creates a local draft only.

## Guided layout editor

Select a single-image Assets field and choose **Image URL (existing container image)** to match a delivery to a file in its configured Statamic container. The delivered URL must be the file’s public URL, and the posting user needs permission to view it. Multi-file fields can keep their example selections or omit them on creation. Try **Inspectiegids · Beeldadvies → Afvoer in beeld** in the local control panel.


For Replicator fields, step 3 lists the text, textarea and link fields in each enabled set. The label includes the set name and occurrence, so two steps with the same blueprint can have different mappings. An optional child field can be omitted independently. Try **Inspectiegids · Stappenplan → Cameraonderzoek in twee stappen** on the local site.

Later deliveries follow the block's native ID when an editor reorders or inserts steps. Other blocks and fields keep their current values. If a mapped block has been deleted, disabled, given another set type or assigned a duplicate ID, the delivery stops for review.

For deliveries with URL-family metadata, the addon can create the original entry and retain its native ID. The original must match the family’s primary URL, URL ID and language. A translation can then link to that original in another site of the same collection and blueprint. If the translation arrives first, the worker retains it until the matching original is delivered. The delivery log shows the wait. If NOVA published the original before posting-service supplied URL-family metadata, the addon can link it from its saved delivery record after verifying the service identity, native entry, URL, locale and editing permissions.

A dated collection such as **Nieuws** can sync its stable URL prefix for all years. For example, the route `/nieuws/{year}/{slug}` offers **Sync for /nieuws/**.

When a localized example inherits fields from its origin, the editor and synchronized design include those stored values. Regional overrides take precedence, including fields explicitly left empty. Sync again to capture later changes to the origin.

For Bard documents, choose a top-level heading or paragraph, a list item, a quotation paragraph, or paragraph text inside a table header or cell. Omitting table text preserves the cell and its span. When it contains multiple text runs, each run has its own destination and keeps its inline formatting on publication. Click the words before or after inline formatting to select that text run. When the same words appear in multiple places, use the field list. On entries created with Bard update tracking, later versions preserve current formatting and edit the previously mapped text in place. Moved, edited or ambiguous text requires review. Each updated run needs a nonempty replacement. In **Inspectiegids · Inspectieverslag**, try **Inspectieverslag aan huis** for formatted paragraphs, **Werkvolgorde bij een inspectie** for nested lists, and **Meetwaarden per inspectiepunt** for a table. **Ervaring na de inspectie** contains two paragraphs inside one quotation.

In **Inspectiegids → Na de inspectie**, click the inline link in the preview to select its URL, then click again to select its label. Each can have its own mapping. This works for a single inline link with plain text on one heading or paragraph line. Omitting its URL on creation keeps the label as text.

For a Markdown field, step 3 lists its plain, single-line ATX headings (such as `## Lokale dienstverlening`), paragraphs and plain single-line list items individually. Click a unique heading or paragraph in the preview, or choose it by name from the field list. You can map it, keep it, or omit it from newly created entries. For lists, try **Inspectiegids → Checklist voor de inspectie**. Numbering, bullet style and surrounding lines are preserved. Code blocks, formatted list items, task checkboxes and other unsupported Markdown remain in the captured source. For entries created with Markdown update tracking, a later delivery can follow a unique mapped line after an editor inserts surrounding copy. Changed or ambiguous blocks require review. Updated blocks need a nonempty replacement. Try **Inspectiegids → Inspectie aan huis** on the local site.

Sync captures the example entry's stored field values in private revision storage. Later edits or deletion of the example leave those values available for deliveries using that revision. The posting user still needs permission for the destination collection and site. Sync again to capture edits. Revisions saved before example capture continue to read the live entry.

New layouts share their field rules across examples of the same destination and NOVA content type. When you choose another example in step 2, saving asks you to confirm the change. Syncing that revision keeps the posting-service template ID. Deliveries for an earlier revision still refer to its original example. Layouts saved before this change keep their example-specific history.

The editor follows the WordPress plugin’s static-layout workflow. Choose the NOVA content type and native destination, choose an example, then configure its content rules. Select a field from the list or click a uniquely identified field on the page. The preview displays the existing page and outlines the selected field. Posting-service performs content adaptation.

For an unpublished example with a page URL, the editor opens a native Statamic live preview after checking the mapping user can edit that entry and site. Published examples use their public URL.

Group fields expose their text, textarea and link children in the field overview, including nested Groups. The full field label identifies its group. A mapped child can be updated independently, and optional children can be omitted on creation. Nested SEO title and description fields also appear under **SEO metadata**.

Configure multiple fields before choosing **Save layout**. One save commits the field purposes, custom-purpose guidance and SEO selections together as a local revision. **Keep existing content** removes a field binding. **Omit this field from new pages** records a separate omission for an optional destination. Under **SEO metadata**, select the destination for NOVA's SEO title or meta description. New layouts preselect blueprint text and textarea fields recognized by handle or display name, including SEO-titel and Metabeschrijving. Previously saved layouts retain their selections. After saving a scalar layout, choose **Sync as content type default** to register its V3 template with posting-service and select it for that content type. This action requires configuration privileges and a site token with template-write access. A conflicting default or remote edit requires review. The plugin retains a local field map for each confirmed remote revision. Sites using NOVA-managed content templates use a separate service contract.

For flat collections with a fixed URL prefix followed by `{slug}`, choose **Sync for /werkgebieden/** (or the prefix shown for your collection) to use a different layout for that path. The content-type default continues to handle other paths. The editor checks the current site's route against the example entry and flags a conflicting assignment before changing it.

Run `docker compose exec -T web php /extension/tests/layout-rules.php` to verify revision, field, content type and locale isolation.

In **Content rules → SEO metadata**, choose an unused custom field and select **SEO title** or **Meta description**, then choose **Add SEO mapping**. Save the layout to retain the selection and any field guidance.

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

On a multisite installation, the example picker shows each entry’s site handle. Before reserving a draft or updating an entry, the writer checks that Statamic resolves the destination URL to the site used by the saved layout. A nested regional site owns its own URL prefix. If two sites share the same base URL, deliveries targeting that ambiguous base require review.

This development version supports layout mapping and a same-origin design preview. Click a visible heading or text block to select its field when one native text value matches one block in the main content. Explicit `data-nova-field` markers take precedence. Use the field list for duplicate values, repeated blocks or text transformed by the template. Remaining areas include multilingual writes, media imports, additional rich and repeating field types, and updates within structured fields. The exception scenarios in [WordPress parity](docs/wordpress-parity.md) are acceptance criteria.

The read-only command `php bin/inspect-deliveries.php` inspects the first page of discovery results using NOVA_SERVICE_URL, NOVA_SITE_ID and NOVA_SITE_TOKEN. It checks the site's identity, discovery identity, strong ETag and attempt header for each fetched snapshot. It outputs delivery identifiers and the cursor. Run `docker compose exec -T web sh /extension/tests/inspect-deliveries.sh` for the local fixture and rejected credential checks.

Run `php tests/publication-policy.php` for the publication-status regression cases. An optional first argument accepts the pinned WordPress publication-policy PHP file for a differential check.

For a selected draft delivery, `--deliver-draft` uses the same delivery UUID and posting user as `--create-draft` and requires a site token with `deliveries:read` and `receipts:write`. It fetches the selected delivery directly, journals its exact bytes and attempt, and waits for posting-service to acknowledge intake before writing. It checks the saved entry, mapped values and omissions before reporting its native ID, draft status and provisional URL. Retry the same command after a transport failure to replay the pending event. A completed attempt retains its receipt identity and drops the stored content bytes.

Run `docker compose exec -T --user application web php /extension/tests/draft-receipts.php` to test both interrupted receipt stages on the local Statamic installation with the HTTP fixture.

For an unstructured collection with a route such as `{mount}/advies/{slug}`, NOVA uses the mount page on the example’s site to sync the collection’s URL prefix.

For Pages collections using `{parent_uri}/{slug}`, the delivery URL selects the parent in the site's existing tree. The posting user needs permission to reorder entries for placement. NOVA saves the page as a draft, verifies its native URL and publishes it when requested. A missing parent, maximum-depth violation, or slug already used by another entry requires review. A mounted tree can use the mount as its top-level parent and the native parent URI for nested pages. For example, the local Inspectiehandboek uses `{{ if parent_uri }}{{ parent_uri }}{{ else }}{{ mount }}{{ /if }}/{{ slug }}`. Its layout can be synced for `/inspectiehandboek/` and used at any depth allowed by the collection. In a collection with automatic propagation enabled, NOVA stages a new original as a draft and verifies site isolation before publishing. A translation delivery creates the linked entry on its own site. Editorial entries continue to use the collection’s propagation settings.

The bilingual preview also includes **Inspectieroutes**, a Dutch and English tree with automatic propagation enabled. For a `{parent_uri}/{slug}` tree, step 3 offers the selected example’s top-level branch as a sync route, such as `/en/service-area/`. Run `docker compose exec --user application -T multisite php /extension/tests/native-propagation.php` to verify interrupted publication, native editorial propagation, localized placement, replay and both public URLs.

A regional delivery such as `nl-BE` can use a site configured with the base locale `nl` when it is the only Dutch site and owns the destination URL. Later updates retain the regional identity of the original delivery.

Use the ready notification URL from **NOVA connection** when registering the site in posting-service. Save the matching signing secret and a posting user with native editing permissions. The webhook starts discovery after acknowledging the signed notification. To resume after a process interruption or retry a temporary service failure without another webhook, run the plugin’s `bin/inspect-deliveries.php --listen-ready` under a process supervisor from the CMS root. The listener checks local state while idle. For a pending notification, it starts a worker when the earliest delivery or discovery retry is due. An authenticated notification wakes discovery using the saved service origin, token and cursor. **202 Accepted** confirms receipt of the notification. Delivery receipts report the subsequent native write.


If a mapped destination disappears from the example, open **Missing destination fields** in Content rules. Move its saved purpose and guidance to an available compatible field, or remove the rule. **Save layout** creates a revision. Sync that revision when the remaining destinations are ready.

In Content rules, page titles and recognized SEO fields offer purposes specific to those destinations. Older saved purposes remain available on their existing fields. Select **Require a supplied value for this field** to require an optional mapped destination in the synchronized template. Requirements from the native field definition are locked.
