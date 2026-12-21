# Tool reference

All 28 tools, in the order an agent typically meets them. Every agent session
should start with `statamic_overview`.

## Discovery

| Tool | What it does |
|---|---|
| `statamic_overview` | Call this first. Sites, each with `can_access`, whether you may work in it; the collections, taxonomies, global sets, asset containers, navigations, and forms exposed to MCP and visible to you (forms carry `stores_submissions`, false on a form that only sends email, and their submission count, without spam and unfinished ones); your capability flags per resource (`can_create`, `can_edit`, `can_publish`, `can_upload`, `can_delete` — delete flags appear only when deletes are enabled; collections whose blueprint has an `author` field add `can_edit_other_authors`, `can_publish_other_authors`, and `can_delete_other_authors`); `date_behavior` on dated collections (`future` and `past`: `public`, `unlisted`, or `private`, as in the collection settings); on multisite, each collection's `sites`, `propagate` (whether `entries_create` makes a localization in every site at once), and `origin_behavior` (`root`: `entries_localize` always localizes from the root entry); the acting user, including their `id`; the server block (`read_only`, `deletes`, and `timezone`, the zone a date without an offset is read in); the site's `guidelines` when Tools → MCP → Guidelines has a site text. |
| `blueprints_get` | A blueprint's fields (handle, type, rules, required, options, instructions, `time_enabled` on date fields, and on multisite `localizable`: only such a field can hold a value of its own in a localization) plus a valid example payload for writes. Works for collections, taxonomies, globals, forms, where the fields are the keys of a submission's data, and navigations, where the fields are what a branch's `data` takes in `navigations_update` and the example is one branch's data; `title` and `url` are branch keys beside `data`, which `example_notes` says when the blueprint defines them. On collection and taxonomy blueprints, `slug` (and `date` on dated collections) is listed in the fields but left out of the example, because the entry and term write tools take it as a top-level parameter; `example_notes` says so. Replicator and Bard fields list their `sets`, the blocks of a page builder, each with its display name, group, and instructions. Pass `set` with a set's handle to get that set's fields and an example row. A handle is found anywhere in the blueprint, sets inside other sets included; when it has different fields in different places, the error lists their paths, such as `page_builder.section_combined.sections.section_hero`, to pass instead. Grid and group fields list their fields, and asset, entry, term, and user fields report `container`, `collections`, `taxonomies`, `max_files`, and `max_items` when configured. `example_notes` keys notes on nested values by their path in the example. Tabs and sections with instructions come back in `tabs`, with the handles of the fields under them. The Guidelines page's rows for the collection or taxonomy come back as `guidelines`. See [guidelines.md](guidelines.md). |

## Entries

| Tool | What it does |
|---|---|
| `entries_list` | Paginated summaries (id, title, slug, status, url, date, updated_at) — never field data. Filter by `status`: `published`, `draft`, `scheduled`, or `expired`. Deterministic ordering: dated collections newest-first, others alphabetical, id as tiebreaker. |
| `entries_get` | Full entry by id or collection + slug. A slug that several entries of the site share, as pages under different parents can, is an error that lists their ids and URLs. Raw (round-trippable) by default; `format=augmented` for display only. Large values are truncated to previews unless requested via `fields`: Bard and Markdown over 500 bytes, and any other value over 4 KB, such as a synced `array` field or a key the blueprint no longer defines, which `fields` can name in raw format. A Grid stays inline whatever its size. A long Bard field with sets lists them under `sets` in its preview, each by the id `entries_update` merges into. A large Replicator field, a page builder, comes back as an index of its sets, each with its `id`, `type`, and a short preview; `fields: ["page_builder"]` returns the whole field, and `fields: ["page_builder.<id>"]` one set of a Replicator or Grid field as an object keyed by its id, the shape `entries_update` merges by id. On revision-enabled entries, `has_working_copy` reports staged changes. The returned data is the staged working copy when there is one, as in the Control Panel's edit form: the version `entries_update` builds on and `entries_publish` would promote. `working_copy: false` returns the live entry instead; `source` says which one you got. `blueprint` names the entry's blueprint, the one `blueprints_get` describes. |
| `entries_create` | Raw-data create through the same validate-and-process steps as the CP's save, so stored values match what the CP writes. Always saves an unpublished **draft**; nothing goes live here. On revision-enabled collections the draft gets an initial revision attributed to you. On a structured collection the entry goes into the collection's tree, at the top level or under `parent`, the id of another entry in the same collection and site. Like the CP, it refuses a URL another entry of the site already has. On a collection in more than one site the entry exists in that site only, unless the collection's `propagate` is on and every site gets a localization at once; the response lists them under `localizations`. |
| `entries_localize` | Only registered on multisite installs (`statamic.system.multisite`). Adds an entry to another site of its collection, the way the CP's Localize action does. The new entry is a **draft** localization of the one passed: it inherits every field it does not override, `data` holds its own values (a translated title and content), and `slug` defaults to the origin's. Only fields the blueprint marks localizable take a value of their own; the rest show the origin's value in every site, and the CP makes them read-only there. The origin is the entry passed, or the root entry when the collection's `origin_behavior` is `root`, as in the CP. On a structured collection it joins the target site's tree under the localization of the origin's parent, or at the top level when the parent has none there. Needs the edit permission for the origin entry, as in the CP, plus access to the target site. A site that already has the entry is an error naming that entry. |
| `entries_update` | Shallow top-level merge of raw data (nested structures replaced wholesale). A Bard, Markdown, text, or textarea field also takes `{"find": "...", "replace": "..."}`, which changes one piece of its text: `find` must match the stored text exactly once, inside one formatting run for Bard (bold, a link, or a line break ends a run), so fixing a sentence never costs the whole article. A miss or several matches is an error that quotes the nearby text. It works inside a set addressed by id too, and in `terms_update` and `globals_update`. A Replicator or Grid field also takes an object keyed by set id that merges into just those sets: `{"page_builder": {"wKJQXf2s": {"variant": "centered"}}}` changes one field of one block; send only the fields you change, and `null` to remove a set. A list sets the order: an item with a stored id merges into that set the same way, so `{"id": "wKJQXf2s"}` keeps it as it is, an item in another type replaces its set, an item without an id is a new set, and the sets left out are removed. Adding a block is the list of ids with the new set where it goes, `[{"id": "wKJQXf2s"}, {"type": "faq", ...}, {"id": "3kPq9xYz"}]`, never the whole page; the result lists the new set's id under `added`. A new set sent with a blank id, `0`, or an id another new set also has gets a fresh id instead, also through the create tools, `terms_update`, and `globals_update`, so each id the by-id calls take names one set. A bare id the field doesn't store is refused, so a block someone removed in the meantime never comes back empty. When stored sets or rows share an id, as after copying a block in the YAML, an item with that id is refused unless it is one of them unchanged: send those sets complete and without their id, and each gets its own. Inside a set the merge is shallow as well: each named field is replaced whole, a Group included, `null` clears it, and a Replicator or Grid nested in the set merges by id the same way. A Bard field with sets takes an object keyed by set id as well, the id in each set node's `attrs`, which `entries_get` lists under `sets` when it previews a long Bard field: `{"body": {"img4Kd9q": {"alt": "The team"}}}` merges into that set the same way and leaves the text as stored, `null` removes a set, and `enabled` shows or hides it. A ProseMirror document sent whole is still the whole field. The whole field is then validated and saved as the Control Panel saves it: whatever a set already stores passes, keys its blueprint no longer defines and sets of removed types included, but a block that no longer passes its blueprint's rules blocks the write and is named by id in the error. At the top level, a key the entry stores without a blueprint field, such as `template` or `layout`, can be sent back unchanged and nothing else, since the Control Panel never writes one; the same holds in `terms_update`, and in `globals_update` for a set with a blueprint. Every unknown key is reported in one error. `null` clears the field; an empty list or object is refused, since PHP cannot tell `{}` from `[]` and `{}` would wipe the page. Validation errors name sets by id, as in `page_builder.wKJQXf2s.heading`. Never changes publish state. On a localization, `data` may only name fields the blueprint marks localizable; the rest are changed on the origin entry. `site` is a selector and never moves an entry: `entries_localize` adds one to another site. On revision-enabled collections, edits to a published entry become a **working copy** — the live entry is never touched; an existing working copy is amended (created vs amended is stated in the result). Without revisions, edits save straight to the entry, so changes to a published entry are live at once. No-op updates save nothing. `parent` moves the entry and its children in a structured collection's tree. The id of an entry in the same collection and site makes it that entry's last child, and `""` moves it to the top level. An omitted or null `parent` leaves the entry where it is. A move needs the collection's reorder permission on top of edit, so on a blueprint with an `author` field, moving someone else's entry also needs `edit other authors`. The move saves the live tree at once, also on revision-enabled collections, because working copies don't store an entry's place in the tree. An update that would give the entry a URL another entry already has is refused, as in the CP. |
| `entries_preview` | A short-lived URL that renders the entry through the site's own templates, drafts included, using Statamic's Live Preview. On revision-enabled entries it shows the staged working copy, not the live entry. Needs the collection's edit permission, or `edit other authors` for an entry you are not an author of on a blueprint with an `author` field, the same check as Live Preview in the CP. Anyone with the URL can open it until `expires_at`, an hour after the call. `target` picks one of the collection's preview targets, and the response lists them all in `targets`. An entry in a collection without a route has no page, so the call fails. `read_only` keeps this tool because it changes no content. The page shows the entry as it was when you called the tool, so call it again after an edit. |
| `entries_publish` | Makes an entry live. Needs the collection's publish permission. On revision-enabled collections it promotes the staged working copy (or the draft itself) and records a publish revision attributed to you, the same flow as the CP's Publish button. An entry dated in the future on a collection whose future dates are private comes back `scheduled`, not live (see [Scheduling](#scheduling)). An already-published entry with nothing staged is a no-op. |
| `entries_unpublish` | Takes a live entry offline. Same permission as publish, since Statamic has no separate unpublish permission. On revision-enabled collections a staged working copy is applied to the entry and cleared, with an unpublish revision attributed to you. A draft is a no-op. |
| `entries_delete` | Only registered when `deletes` is enabled. Deleting an origin cascades to all localizations (requires site access to each). Revisions and an unpublished working copy go with their entry, as in the CP. The home page of a tree with a root page can't be deleted, and neither can an entry whose localization is the home page of its site: without it Statamic can no longer read that tree. The CP offers no delete for a home page either. |

On a blueprint with an `author` field, the write tools and `entries_preview` also apply
Statamic's author rules: an entry you are not an author of needs the "other authors"
permission, and `entries_create` makes you the author unless `data` names one. See
[How authorization works](permissions.md#how-authorization-works).

On a multi-site install an entry belongs to one site. `entries_get` returns
`localizations`, one key per site of the collection you can access, with the id and
status of the entry there, or null where it has none. To translate a page, call
`entries_localize` with the origin's id, the target site, and the translated fields
in `data`, then `entries_update` on the new entry for further changes and
`entries_publish` to take it live in that site. A field the blueprint doesn't mark
localizable follows the origin in every site, in the CP as well, so mark the fields
to translate as localizable in the blueprint; `blueprints_get` reports the flag.
Collections with `propagate` on get a localization in every site from
`entries_create` already; `statamic_overview` reports each collection's `sites`,
`propagate`, and `origin_behavior`.

## Taxonomy terms

| Tool | What it does |
|---|---|
| `terms_list` | Paginated term summaries — no publish state on terms, so no status filter. |
| `terms_get` | Term by id (`taxonomy::slug`) or taxonomy + slug, raw or augmented. With `site`, `data` holds local overrides and `inherited` what falls back from the term's origin site (the taxonomy's first configured site). Previews, set indexes, and `fields` work as in `entries_get`. |
| `terms_create` | Creates in the taxonomy's origin site; localize afterwards with `terms_update` + `site`. Terms have no draft state — created terms are live immediately. |
| `terms_update` | Same merge contract as entries, set-scoped merges included. `slug` renames the term: on the origin site (the taxonomy's first configured site) this changes the term id and moves the file; on other sites it stores a localized slug override, which needs `localizable: true` on the blueprint's slug field. Statamic leaves that off by default, and without it the Control Panel locks the field and, since Statamic 6.43, drops such a slug on its next save, so the tool only takes the first site's slug there, which lets a site with an old copy follow a rename. |
| `terms_delete` | Only registered when `deletes` is enabled. Removes the term from every site at once; Statamic's reference updater then strips references from entries (runs on the queue; skipped when `statamic.system.update_references` is false). |

## Globals

| Tool | What it does |
|---|---|
| `globals_get` | Raw global variables — one set by handle, or every set you can access. With `site`, includes values inherited from the origin site. |
| `globals_update` | Merge-patch a set's variables per site (localizations created transparently on first write), with the same set-scoped merge for Replicator and Grid variables as `entries_update` on sets that have a blueprint. Globals have no draft state: saved values are live immediately. |

## Navigation

| Tool | What it does |
|---|---|
| `navigations_get` | A navigation's tree for one site, in the shape Statamic stores and `navigations_update` accepts. Each entry branch also carries `resolved` with the linked entry's current title, url, and status. That block is read-only, and `navigations_update` ignores it. The response also lists what a write has to respect: `max_depth`, `expects_root`, the collections entry branches may link, and the blueprint fields that branch `data` takes. `blueprints_get` with `type: navigation` describes those fields in full, the sets of a Replicator or Bard field and each set's fields included. The read never saves, so a branch stored without an id comes back without one. |
| `navigations_update` | Replaces a site's tree with the complete tree you send, the way saving the tree in the CP does. Branches keep the ids they come with, and a branch without one gets a new id, which the result lists under `added`. An entry branch has to link an existing entry of one of the navigation's collections in the same site. A branch without an entry needs a url or a title, and a title alone makes a text item. The tool enforces `max_depth` and the root page rule, and it runs branch `data` through the navigation's blueprint. A tree that equals the stored one saves nothing. Navigations have no draft state, so the saved tree is live at once. |

To build a menu for new pages, create them with `entries_create`, passing `parent` to nest them in a structured collection. Then send `navigations_update` a tree whose entry branches link their ids.

## Forms

| Tool | What it does |
|---|---|
| `submissions_list` | A form's submissions, newest first, each with its id, date, status, site, and full data keyed by field handle. Submissions are flat and small, so the list carries the data itself instead of sending you back for each one. `search` is the CP's search: a substring match over the text, textarea, and integer fields, and over the date as stored (`YYYY-MM-DD HH:MM:SS`, UTC). Filter by date with `since` (inclusive) and `before` (exclusive) instead. A field the visitor did not send is absent from `data`. A time without an offset is read in `server.timezone`, and a date alone means midnight, so `before: 2026-09-27` covers everything up to the end of the 26th. Paginated like the other list tools. `status` is `finalized`, `spam`, or `partial` (a multi-page form the visitor has not finished). The list and its `total` include all three, where the CP opens with finalized submissions only. `site` is the site the visitor sent the form from, or the default site when that is unknown. Statamic before 6.44 records neither, so both keys are absent there. |
| `submissions_get` | One submission by form handle and id, with the same keys plus `cp_url`. The id is looked up within that form only. |
| `submissions_delete` | Only registered when `deletes` is enabled. Removes the submission. Files it uploaded stay in their asset container, as when deleting in the CP. |

Reading takes `view {form} form submissions` and deleting takes `delete {form} form submissions`. `configure forms` grants both on every form, which is how Statamic's own form policies read it. Nothing creates or edits a submission: it is what a visitor sent through the front-end form, with its honeypot, validation, and emails. On Statamic 6.44 or newer, a wrong `status` is corrected in the CP, with Mark as Spam or Mark as Not Spam. `statamic_overview` lists the forms you may read with `stores_submissions` (false on a form that only sends email) and the number of finalized submissions across all sites, and `blueprints_get` with `type: form` names the fields.

## Assets

| Tool | What it does |
|---|---|
| `assets_list` | Paginated asset summaries per container (path, url, is_image, size, dimensions, alt), ordered by path; the other asset tools take the container and this path. Optional `folder` filters to a subtree. |
| `assets_get` | One asset's full detail: the summary columns plus raw blueprint data (alt text, custom fields — the shape `assets_update` accepts), mime type, last modified, CP edit link. |
| `assets_upload` | Upload from a `source_url` (server-side download with fail-closed SSRF guards — see below) or inline `content_base64` for small files. Optional `folder` created on demand. Never overwrites — collisions are errors. Uploads are live immediately. |
| `assets_update` | Merge-patch an asset's metadata (alt text + custom blueprint fields) — the file itself is untouched. `focus` (the CP's focal point) passes through for lossless round-trips. |
| `assets_delete` | Only registered when `deletes` is enabled. Removes the file and its metadata; Statamic's reference updater then strips references from entries (queued; skipped when `statamic.system.update_references` is false). |

## Write responses

Every write response states the resulting liveness ("saved as draft — not live",
"published", "published — working copy is now live", "scheduled — published, but
not live until its date", "expired — published, but its date has passed, not live",
"unpublished — not live", "working copy created — live entry unchanged", "working
copy amended — live entry unchanged", "created — live", "updated — live") and
includes `cp_edit_url` linking the CP edit page (delete responses omit
`cp_edit_url` — the page would 404).
Collections with revisions enabled get working copies through the same mechanism
the CP uses, so an edit there never touches the live entry, and `entries_publish`
promotes the working copy the way the CP's Publish button does. Without revisions,
an edit to a published entry is live as soon as it saves.

## Scheduling

Scheduling is Statamic's own. On a dated collection whose future date behavior is
private, a published entry dated in the future is `scheduled`: it returns a 404
until its date, then goes live with no further call. So an agent schedules a post
by setting its date with `entries_create` or `entries_update` and calling
`entries_publish`. The result says `scheduled`, and the CP shows its Scheduled
badge.

`statamic_overview` reports each dated collection's `date_behavior`. Where
`future` is `public`, a future-dated entry is live as soon as it is published, and
the result says so. A collection created in the CP defaults to `future: private`,
while one defined in YAML without `date_behavior` defaults to public. Where `past`
is `private`, an entry whose date has passed is `expired` and hidden.

Dates accept an offset (`2026-10-06T09:00:00+02:00`). A time without one is read
in `server.timezone` from `statamic_overview`, which is `app.timezone`. An entry's
`date` comes back in UTC with its offset. `blueprints_get` reports `time_enabled`
on the date field. Without it, the CP shows only the day of a scheduled entry, not
the time. A localization inherits its origin's date unless the date field is
localizable, so schedule it on the origin entry.

The entry goes live on time even without cron, because Statamic checks the date
on every request. Statamic's scheduler (`schedule:run` plus a queue worker) is what
refreshes the static cache and search index at that minute, the same as for
entries scheduled in the CP.

## Asset uploads and the SSRF policy

`assets_upload` accepts a `source_url` (the server downloads the file) or inline
`content_base64` (small files). URL fetching is **fail-closed**: only `http`/`https`;
the server resolves DNS itself and refuses a host if any of its addresses is
private, loopback, link-local, carrier-grade NAT, documentation, benchmarking,
multicast, or in another IANA special-purpose range that isn't globally
reachable. For IPv6 it accepts only global unicast (`2000::/3`) and the NAT64
form of an address it would accept. That covers the metadata addresses
`169.254.169.254`, `100.100.100.200`, and `fd00:ec2::254`, and the guard also
refuses Azure's wire server, `168.63.129.16`. The connection goes to the
validated IP whatever host curl reads from the URL (no DNS-rebinding window);
every redirect hop (max 3) is re-validated; the requests of one download, redirects included, share 15 seconds,
though a slow DNS lookup is not cut off. A `Content-Length` over
`uploads.max_size` aborts the download. Without one, a larger body is refused
when the transfer ends, which can take the full 15 seconds. The request offers
no compression, and an answer that is compressed anyway (`Content-Encoding`) is
refused and never inflated: a few hundred kilobytes can inflate to gigabytes,
and the cap would only count the small number. URL uploads need
`ext-curl` with `curl_exec` enabled and are refused without it.

The guard knows address ranges, not your network. A public address that your
network treats as internal still passes, and so does another cloud provider's
internal service on a public address. Set `uploads.source_allowlist` to pin
uploads to known hosts if the server can reach anything like that. The allowlist
narrows the guard and doesn't override it, so a listed host that resolves to a
refused address stays refused.

Container-level validation rules (e.g. `mimes:jpg,png`) and Statamic's global
file guards apply on top, exactly as in the Control Panel. The global guards go
by the filename the caller sends, and the response gives the asset's URL, so
without a `mimes` rule a caller can store what the URL returned as `x.txt` and
read it.

## Your own tools

The README shows the shape: a server class that extends `Danielgnh\StatamicMcp\Server`,
overrides `tools()` to add, replace, or remove tool classes, and is named in the
`server` config key. An add-on registers its tools with
`Server::registerAddonTools()` instead. This section starts with a complete tool, then
covers what the base tool class gives you, tools from an add-on, what `read_only`
expects from you, how to replace one of ours, and how to test.

### A complete tool

```php
namespace App\Mcp\Tools;

use Danielgnh\StatamicMcp\Tools\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('newsletter_send')]
#[Description('Send the newsletter draft to every subscriber.')]
class NewsletterSend extends Tool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->string()->description('Entry id of the newsletter draft.')->required(),
        ];
    }

    public function shouldRegister(Request $request): bool
    {
        return $this->writesEnabled();
    }

    protected function execute(Request $request): Response
    {
        $this->ensureWritesEnabled();
        $this->ensurePermission($this->user($request), 'edit newsletter entries');

        $validated = $request->validate(['draft_id' => 'required|string']);

        // ...

        return $this->json(['sent' => true]);
    }
}
```

### What the base class gives you

Extend `Danielgnh\StatamicMcp\Tools\Tool` and implement `execute(Request $request): Response`.
Throw `Danielgnh\StatamicMcp\Tools\ToolException` anywhere in it and the message becomes
a tool error response instead of a 500. The protected helpers:

| Helper | What it does |
|---|---|
| `user($request)` | The acting Statamic user, in token and OAuth mode alike. Throws a tool error when no user is authenticated. |
| `can($user, $permission)` / `ensurePermission($user, $permission)` | Statamic's native permission check, super users pass. The throwing form names the missing permission and the remedy. |
| `ensureExposed($type, $handle)` / `exposedHandles($type)` | Honors the `resources` allowlist for `collections`, `taxonomies`, `globals`, `asset_containers`, `navigations`, and `forms`. A handle that exists but is not exposed reads as not found, on purpose. |
| `findExposedEntry($id, $user, $site = null)` | The entry with that id. A tool error when it does not exist, its collection is not in the `resources` allowlist, or the user lacks `access {site} site` for its site. With `$site`, an id from another site is an error that lists the matching localization ids. |
| `ensureEntryPermission($user, $ability, $entry)` | `edit`, `publish`, or `delete` for the entry's collection: `{ability} {collection} entries`, or `{ability} other authors {collection} entries` when the blueprint has an author field and the user is not an author. |
| `ensureAuthorUnchanged($user, $entry, $data)` | Refuses a different `author` in `$data` without `edit other authors {collection} entries`. |
| `canAccessSite($user, $site)` / `ensureSiteAccess($user, $site)` | `access {site} site` on a multisite. A single site always passes. |
| `writesEnabled()` / `ensureWritesEnabled()` | The `read_only` switch. |
| `deletesEnabled()` / `ensureDeletesEnabled()` | The `deletes` switch, with `read_only` checked first. |
| `json($data)` | A compact JSON text response. |
| `notFound($what, $given, $available)` | The same not-found shape the built-in tools return. |

Load content through these helpers rather than `Entry::find()` or another facade. A tool
that skips them lets an editor read or change content that the `resources` allowlist
hides or that their roles do not grant. `findExposedEntry()` checks the allowlist and the
site, not the collection: a tool that reads an entry also calls
`$this->ensurePermission($user, "view {$entry->collectionHandle()} entries")`, as
`entries_get` does, and a tool that changes one calls `ensureEntryPermission()`.

Declare parameters in `schema()` and validate them in `execute()`, as `NewsletterSend`
does. laravel/mcp does not enforce the declared schema server-side, so
`$request->validate()` is the real guard.

A plain `Laravel\Mcp\Server\Tool` works too. It just runs behind the addon's middleware
without the helpers above.

### Tools from an add-on

An add-on registers its tools from its service provider. Every site that installs it then
serves them, without a server class of its own:

```php
use Danielgnh\StatamicMcp\Server;

public function bootAddon(): void
{
    if (method_exists(Server::class, 'registerAddonTools')) {
        Server::registerAddonTools(SeoAudit::class, RedirectsList::class);
    }
}
```

The `method_exists()` check lets the add-on run on sites without this addon and on
versions before 1.2. Those have no `registerAddonTools()`, and a call there falls into
laravel/mcp's test helpers and fails every request of the site. `class_exists()` does not
catch that.

The server builds its tool list on every MCP request: the built-in tools first, then the
add-on tools in the order their providers booted, then the site's own `tools()`. A site
can therefore still `remove()` an add-on's tool or `replace()` it with a class of its own.
A class registered twice, by one add-on or by two, is served once.

What an add-on's tools need:

- A name that starts with the add-on's own prefix, such as `seo_audit`. When two tools
  share a name, `tools/call` reaches the first one the server serves. The built-in tools
  come first, but a built-in that a switch hides, such as `entries_delete` while
  `deletes` is off, leaves its name to the next tool.
- `#[IsReadOnly]` on every tool that only reads. With `read_only` on, the server leaves
  out each add-on tool whose own class does not declare it, so a forgotten attribute hides
  a tool instead of letting it write. A parent class's attribute does not count, because
  laravel/mcp does not pass it on to clients either.
- A constructor and `shouldRegister()` that never throw. laravel/mcp builds every tool for
  each `tools/list` and `tools/call`, so one tool that cannot be built breaks every call on
  the server. Check missing configuration in `execute()` and throw a `ToolException` there.

`registerAddonTools()` stores the class names without loading them. A class that is not a
laravel/mcp tool fails the MCP endpoint with a 500 and leaves the rest of the site
running.
`php please mcp:doctor` lists each add-on tool with its class and names the ones the server
does not serve. It fails on two tools with one name, on a tool that cannot be built, and
on a class that is not a tool. It warns about a tool whose `shouldRegister()` throws, since
one that reads the request user can throw in the console alone. It also warns when the
`server` config names a class that does not extend `Danielgnh\StatamicMcp\Server`, because
that server never loads add-on tools.

### Your tools and read_only

`read_only` hides the built-in write tools because each one implements `shouldRegister()`.
Add-on tools follow the rule above.

The switch knows nothing about the tools a site adds in its own `tools()`, so a tool that
writes needs the same two lines the built-in ones have, as `NewsletterSend` shows.
`shouldRegister()` returning `$this->writesEnabled()` hides the tool from `tools/list`, and
`$this->ensureWritesEnabled()` at the top of `execute()` refuses the call when a client
still has the tool cached.

Read tools need neither. Mark them `#[IsReadOnly]` so clients can tell.

An add-on tool that only reads but lacks the attribute disappears while `read_only` is on.
Ask its author to add `#[IsReadOnly]`. Until then, `replace()` it in `tools()` with a
subclass of your own that declares it: the server only leaves out classes that add-ons
registered, so check that the tool really does not write.

### Replacing and removing tools

`replace()` swaps one class for another in place. The usual replacement is a subclass of
our tool: override `execute()` or `schema()`, redeclare `#[Description]` if the wording
changes, and keep the name, which laravel/mcp reads from the parent class. Our tools keep
their internals private, so a change deeper than `execute()` means copying the class, and
owning a copy beats overriding a private helper. `remove()` drops a tool for good.
Removing a class that is not registered is a no-op; replacing one that is not registered
throws.

Tool names must be unique on the server. `add()` dedupes by class, not by name, so if two
classes carry the same `#[Name]`, `tools/call` reaches the first one and `tools/list`
shows both. That is what `replace()` is for, and `php please mcp:doctor` fails until the
names are unique.

The server puts every tool on the first page of `tools/list`, however many there are,
because some clients never send a cursor.

### Testing

laravel/mcp's test harness runs against your server class. Act as a Statamic user and
call the tool by class:

```php
use App\Mcp\StatamicServer;
use App\Mcp\Tools\NewsletterSend;
use Statamic\Facades\User;

$user = User::make()->email('editor@site.com')->makeSuper();

StatamicServer::actingAs($user)
    ->tool(NewsletterSend::class, ['draft_id' => $draft->id()])
    ->assertOk()
    ->assertSee('"sent":true');
```

The harness honors `shouldRegister()`, so a hidden tool answers "not found". To pin the
in-handler re-check, call `handle()` on a fresh instance directly.

An add-on runs the same harness against `Danielgnh\StatamicMcp\Server`. Statamic's
`AddonTestCase` skips package discovery, so add laravel/mcp's provider, which passes tool
arguments into the request, and this addon's provider, which loads its config defaults:

```php
use Danielgnh\StatamicMcp\ServiceProvider as McpAddonServiceProvider;
use Laravel\Mcp\Server\McpServiceProvider;

protected function getPackageProviders($app)
{
    return [
        ...parent::getPackageProviders($app),
        McpServiceProvider::class,
        McpAddonServiceProvider::class,
    ];
}
```

Your own provider's `bootAddon()` then registers the tools, and the test calls them:

```php
use Danielgnh\StatamicMcp\Server;

Server::actingAs($user)
    ->tool(SeoAudit::class, ['url' => '/about'])
    ->assertOk();
```

## Skills

A skill is a folder with a `SKILL.md` and any files it refers to: a playbook with example
entries, a checklist, a how-to for one kind of page. A client that supports skills over
MCP shows the model each skill's name and description and loads the rest only when the
model asks for it.

Guidelines stay the place for anything every agent must read. They travel inside
`statamic_overview` and `blueprints_get`, so every client gets them. A skill reaches the
model only in clients that support skills, and only when the model decides to load it. At
the time of writing, November 2026, support is in beta in Claude, Claude Code, and VS
Code. Claude Code loads skills from a server in an interactive session only: not with
`claude -p`, not through the Agent SDK, and not when it connects through a custom
`ANTHROPIC_BASE_URL`.

A client without support lists each `SKILL.md` as a plain resource and none of the other
files. The model can still read them, but only when `SKILL.md` gives their path, so name
every file a skill needs in its text.

![How a skill loads: the model first sees only each skill's name and description, loads SKILL.md when a task matches, reads the example file it names, then works with the usual tools. Guidelines travel in every statamic_overview and blueprints_get, skills load on demand. A skill comes from a folder in $skills, a Skill class shown only to users with a permission, or an add-on](https://raw.githubusercontent.com/danielgnh/statamic-mcp/main/art/how-a-skill-loads.svg)

### What it looks like in a client

Claude Code lists a skill as `<server>:<skill>`, so `statamic:landing-page` for a server
added under the name `statamic`. Type `/` to see the skills a server offers. Nobody has
to name one. Asked "I need to build a landing page for a new campaign. What is the first
step?", Claude Code loads `statamic:landing-page`, reads the example entry the playbook
names, and answers from both: start from the example, replace its copy, and read the
pages blueprint before writing. From there it works with the same tools as always.

![Claude Code, asked how to start a landing page for a new campaign, loads the skill statamic:landing-page, reads skill://landing-page/examples/hero-first.yaml and answers: start from the example entry, a hero block and a call-to-action block, and replace its copy](https://raw.githubusercontent.com/danielgnh/statamic-mcp/main/art/skill-in-claude-code.png)

### What to put in a skill

A skill pays off for guidance that is long, comes with example files, and matters for
some tasks only:

| Skill | What it holds |
|---|---|
| `landing-page` | The block order your campaign pages follow, and a sample entry per page type to start from. |
| `translate-page` | Which fields get translated, a glossary file, and when to call `entries_localize`. |
| `job-posting` | The checklist for a vacancy: required fields, tone, the terms to set, and who publishes. |
| `image-alt-texts` | How to walk `assets_list` and write alt text your way with `assets_update`, with good and bad examples. |
| `form-report` | How to summarize a form's submissions from `submissions_list`, and what counts as spam. |
| `seo-audit` | Shipped by an add-on: the checks to run over a collection, and the fields the add-on keeps its data in. |

A rule about one field belongs in that field's `instructions`. A rule every agent needs
on every task belongs in the guidelines.

A complete skill is short. This one makes an agent build campaign pages the way the site
already does:

```
resources/mcp-skills/landing-page/
├── SKILL.md
└── examples/
    ├── hero-first.yaml
    └── event.yaml
```

```markdown
---
name: landing-page
description: Build a landing page from the page builder blocks. Use for a new campaign, product, or event page.
---

# Landing pages

1. Read the example closest to the request: `examples/hero-first.yaml` for a campaign
   or a product, `examples/event.yaml` for an event. Never start from an empty entry.
2. Call `blueprints_get` for the `pages` collection, so the fields and the block
   instructions are current.
3. Create the page with `entries_create`. Keep the block order of the example and
   replace all of its copy.
4. Call `entries_preview` and give the editor the link. Leave publishing to the editor.
```

```yaml
# examples/hero-first.yaml
title: 'Spring campaign'
page_builder:
  - type: hero
    headline: 'Spring is here'
  - type: cta
    label: 'Buy now'
```

### Skills on your server class

List the folders in `$skills` on the server class the README describes. A relative path
starts at `resources/`:

```php
namespace App\Mcp;

use Danielgnh\StatamicMcp\Server;

class StatamicServer extends Server
{
    protected array $skills = [
        'mcp-skills/landing-page',
        Skills\PricingPlaybook::class,
    ];
}
```

```
resources/mcp-skills/landing-page/
├── SKILL.md
└── examples/hero-first.yaml
```

`SKILL.md` starts with a frontmatter block. `name` must equal the folder name, in
lowercase letters, digits, and hyphens. `description` tells the model when to load the
skill, in at most 1,024 characters:

```markdown
---
name: landing-page
description: Build a landing page from the page builder blocks. Use for a new campaign or product page.
---

Start from `examples/hero-first.yaml` and replace the copy.
```

Skills run behind the same authentication and Access MCP check as the tools. Past that, a
folder path has no gate: every user with Access MCP can list the skill and read every
file in it, whatever their roles allow elsewhere. The frontmatter is returned as written,
so keep role names and internal notes out of it. Dotfiles and symlinks inside the folder
are never served.

### A skill for some users only

A skill that quotes content from a collection, or that only some roles should follow, is
a class with `shouldRegister()`:

```php
namespace App\Mcp\Skills;

use Danielgnh\StatamicMcp\Support\ActingUser;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Skill;

class PricingPlaybook extends Skill
{
    public function path(): string
    {
        return 'mcp-skills/pricing-playbook';
    }

    public function shouldRegister(Request $request): bool
    {
        return ActingUser::resolve($request->user())?->hasPermission('edit pricing entries') ?? false;
    }
}
```

A user it refuses does not see the skill in `skills/list` or `resources/list` and cannot
read any of its files. `ActingUser::resolve()` returns the Statamic user in token and
OAuth mode alike.

### Skills from an add-on

An add-on registers its skills from its service provider, next to its tools:

```php
use Danielgnh\StatamicMcp\Server;

public function bootAddon(): void
{
    if (method_exists(Server::class, 'registerAddonSkills')) {
        Server::registerAddonSkills(__DIR__.'/../resources/mcp-skills/seo-audit');
    }
}
```

Pass absolute folder paths or `Skill` class names. A relative path would point into the
site's `resources/`, not the add-on's. The `method_exists()` check is needed for the same
reason as with `registerAddonTools()`.

The server serves the site's own `$skills` first, then the add-on skills in the order
their providers booted. Of two skills with one name that a user may see, the first is
served, so a site replaces an add-on's skill by listing one of its own with that name. A
skill whose `shouldRegister()` refuses a user takes no name for that user: they get the
next skill with that name. Start an add-on's skill names with the add-on's prefix, as
with tool names.

A skill names tools in its text. With `read_only` on, the write tools are gone and the
skill is still served, so a skill that needs them should say what to do without them.

### What breaks, and what the doctor says

laravel/mcp skips a skill it cannot serve and writes the reason to the log: a folder that
does not exist, a `SKILL.md` without valid frontmatter, a name that differs from the
folder name, a name another skill already took, more than 512 files, or more than 16 MiB.
The other skills and all tools keep working.

A `Skill` class whose constructor or `shouldRegister()` throws is worse: every
`skills/list`, `skills/get`, and `resources/list` fails while it is registered, and so
does every `resources/read` of a skill file. Tools are not affected.

`php please mcp:doctor` lists each skill with its source, names every skipped one with
the reason, and says which add-on skill a site skill replaces. It fails on a `Skill`
class that cannot be built. It warns about a `shouldRegister()` that throws, and when the
`server` config names a class that does not extend `Danielgnh\StatamicMcp\Server`,
because that server never loads add-on skills.

It also warns about a skill folder in the public directory or on the disk of an asset
container. Every file in a skill folder is served, and whoever can write to the folder
decides what every agent reads. On an asset disk that includes any user or agent who can
upload. Keep skill folders under `resources/`, where only a deploy changes them.

Each of those four methods walks every skill folder and parses every `SKILL.md`, and
`skills/list` also reads and hashes every file of the skills on its page. Nothing is
cached. Keep skills small: a few files of text, not an archive.
