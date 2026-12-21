![Statamic MCP](https://raw.githubusercontent.com/danielgnh/statamic-mcp/main/art/banner.jpg)

# Statamic MCP

[![Latest Version](https://img.shields.io/packagist/v/danielgnh/statamic-mcp)](https://packagist.org/packages/danielgnh/statamic-mcp)
[![Tests](https://github.com/danielgnh/statamic-mcp/actions/workflows/tests.yml/badge.svg)](https://github.com/danielgnh/statamic-mcp/actions/workflows/tests.yml)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE.md)

Statamic MCP lets AI clients like Claude Code, Cursor, claude.ai, and ChatGPT read and write your Statamic 6 content: entries, taxonomy terms, globals, assets, and navigation menus, and read the submissions your forms collect. Every request runs as a real Statamic user, so the roles you already manage in the Control Panel decide what an agent can do.

It's built on Laravel's [`laravel/mcp`](https://laravel.com/docs/mcp) package, version 1.3 or newer. Coming from 0.x? [UPGRADE.md](UPGRADE.md) has the steps, and [CHANGELOG.md](CHANGELOG.md) lists every change.

## Requirements

- PHP 8.3 or newer
- Statamic 6.31 or newer, on Laravel 12 or 13
- `laravel/passport` and a database for Passport's tables, for OAuth mode only

## Installation

```bash
composer require danielgnh/statamic-mcp
```

The endpoint is now live at `/mcp/statamic`. It rejects any request without a valid token, so nothing is reachable until you issue one.

## Connecting a client

Clients that let you set an `Authorization` header use token mode, the default. That includes Claude Code, Cursor, and the MCP Inspector. Connector clients that only take a URL, like claude.ai, Claude Desktop, and ChatGPT, need OAuth mode.

### Token mode

Issue a token for the Statamic user the agent will act as:

```bash
php please mcp:token you@example.com --name="Claude Code"
```

The command prints the token once, then a ready-to-paste command for Claude Code and a config block for Cursor:

```bash
claude mcp add --transport http statamic https://example.com/mcp/statamic \
  --header "Authorization: Bearer mcp_..."
```

The user also needs the Access MCP permission. Grant it on their role in the Control Panel. Super admins already have it, and `mcp:token` warns you when it's missing.

Start Claude Code and ask which collections your site has.

### OAuth mode

```bash
php please mcp:setup --oauth
```

The wizard installs Laravel Passport, sets `STATAMIC_MCP_AUTH=oauth`, runs the migrations, and creates Passport's keys. It asks before each step and finishes by running `mcp:doctor`. Then add `https://example.com/mcp/statamic` as a connector in your client. The client registers itself and sends you through a Statamic login and a consent screen. Tools → MCP → Connections then lists the connection, and Disconnect revokes it.

![Tools → MCP → Connections in the Control Panel](https://raw.githubusercontent.com/danielgnh/statamic-mcp/main/art/connections.png)

Your users stay where they are. File-based users work, and the wizard never touches your user model or `config/auth.php`. Passport only needs a database for its own tables, and SQLite is fine. Connector clients reach your site from the internet, so it needs a public HTTPS URL.

To deploy, set `STATAMIC_MCP_AUTH=oauth` in each environment and run `php artisan migrate --force` as usual. The keys live in the database, so there is no key step. [docs/oauth.md](docs/oauth.md) covers manual setup, the consent screen, and disconnecting clients.

`mcp:setup` handles token mode too, and `--yes` runs it unattended. Laravel Boost users get guidelines that teach coding agents to run it that way, once they select this package in `boost:install`.

### Managing tokens

```bash
php please mcp:token you@example.com --expires-days=90   # issue
php please mcp:tokens                                     # list
php please mcp:token:revoke {id}                          # revoke
```

The package stores only a SHA-256 hash of each token, in `storage/statamic/mcp/tokens.yaml`, so token mode needs no database. A deleted user's tokens stop working.

Users manage their own tokens in the Control Panel under Tools → MCP → Connections, which opens for anyone with the Access MCP permission. Super admins see everyone's tokens and can revoke them.

## Permissions

The token is the user. There are no API scopes and no second access list. Every tool call checks the acting user's Statamic permissions.

To restrict an agent, give it its own user and role. A drafting agent for the blog looks like this:

1. Create a role with Access MCP, View blog entries, Edit blog entries, and Create blog entries.
2. Create the user `claude@example.com` with that role.
3. Run `php please mcp:token claude@example.com --name="Blog agent"`.

That agent can create blog drafts and edit blog entries. It can't publish, delete, or see any other collection. If the blog blueprint has an author field, it can only edit entries it's an author of, which includes the ones it creates. That's the same rule the Control Panel applies.

Three config options restrict every user at once. `read_only` hides all write tools. `resources` limits which collections, taxonomies, global sets, asset containers, navigations, and forms MCP can reach. The delete tools don't exist until you set `deletes` to `true`, and the user still needs the matching delete permission.

[docs/permissions.md](docs/permissions.md) has more recipes, including read-only, publishing, and multi-site agents.

## Drafts and publishing

`entries_create` always saves a draft, and `entries_update` never changes an entry's published status. What an edit does to a live entry depends on the collection:

- With revisions enabled, the edit becomes a working copy, the same one the Control Panel creates. Visitors keep seeing the live version until someone publishes it. Moving an entry with `parent` is the exception. Working copies don't store an entry's place in the tree, so the move is live at once, as in the Control Panel's tree view.
- Without revisions, the edit saves straight to the entry. If the entry is live, visitors see the change right away, same as saving it in the Control Panel.

Publishing is its own tool, `entries_publish`, and it needs the collection's publish permission. Because it's a separate tool, your MCP client asks you about it separately. You can let an agent call `entries_update` all session and still approve each publish yourself.

To see how a draft or working copy looks, an agent calls `entries_preview`. It returns a Live Preview URL that renders the entry through your templates. Anyone with the URL can open it for an hour, so the agent can fetch the page itself and check its work before anyone publishes.

Terms, globals, assets, and navigations have no draft state. Writes to them go live immediately.

Page builders don't cost the whole page per edit. When a Replicator field is large, `entries_get` returns an index of its sets, each with the id Statamic stores on it, its type, and a short preview. The agent then fetches the one set it needs with `fields: ["page_builder.<id>"]` and sends back only the changed field, as `{"page_builder": {"<id>": {"variant": "centered"}}}`. `entries_update` merges that into the set and saves the page the way the Control Panel does, so the other blocks keep their content, including changes someone made in the Control Panel in the meantime. Adding, removing, or reordering blocks works the same way: the agent sends the list of ids in their new order with the new block where it goes, `[{"id": "<id>"}, {"type": "faq", ...}]`, never the whole page. A typo in a long article is fixed with `{"article": {"find": "…", "replace": "…"}}`, not by sending the article back.

![How an agent edits one block of a 16-block page: an index of the blocks, 1,241 tokens; that one block, 584 tokens; the changed field, 43 tokens written and 100 read back. 1,968 tokens in total, against 14,050 for the whole page builder in and out](https://raw.githubusercontent.com/danielgnh/statamic-mcp/main/art/how-an-edit-works.svg)

Any other large value, such as a synced `array` field, comes back as a short preview until the agent asks for it with `fields`, and write results carry no copy of what was just written.

![What everyday tasks cost an agent, Statamic MCP 0.7 against 0.9: reading an entry with a large synced field 24.4k tokens against 758, adding a block 11.1k against 1.5k, editing one field of one block 10.7k against 1.5k, adding a menu link 4.7k against 3.1k, listing 25 images 2.3k against 1.5k, changing one global setting 1.7k against 1.4k](https://raw.githubusercontent.com/danielgnh/statamic-mcp/main/art/token-cost-per-task.svg)

## Tools

| Area | Tools |
|---|---|
| Discovery | `statamic_overview`, `blueprints_get` |
| Entries | `entries_list`, `entries_get`, `entries_create`, `entries_update`, `entries_localize`, `entries_preview`, `entries_publish`, `entries_unpublish`, `entries_delete` |
| Taxonomy terms | `terms_list`, `terms_get`, `terms_create`, `terms_update`, `terms_delete` |
| Globals | `globals_get`, `globals_update` |
| Navigation | `navigations_get`, `navigations_update` |
| Assets | `assets_list`, `assets_get`, `assets_upload`, `assets_update`, `assets_delete` |
| Forms | `submissions_list`, `submissions_get`, `submissions_delete` |

The server tells agents to call `statamic_overview` first. It lists the sites and resources the user can reach and what they may do in each. `blueprints_get` returns a blueprint's fields, the blocks of each page builder field, and a valid example payload. The four delete tools only exist when `deletes` is on, and `entries_localize` only on a multisite install.

Form submissions are read-only, as they are in the Control Panel. `submissions_list` returns a form's submissions newest first with their data and, on Statamic 6.44 or newer, their status and site, so an agent can summarize a week of contact requests in one call, and `submissions_delete` removes spam or honors an erasure request. Nothing creates or edits a submission through MCP.

[docs/tools.md](docs/tools.md) documents every tool, the upload limits, and how URL uploads block private network addresses.

## Guidelines for agents

`blueprints_get` tells an agent which fields a blueprint has. To teach it how your site uses them, write instructions in the blueprint and, for everything that isn't about one field, on the Guidelines page:

- Each field, section, and page builder set has an `instructions` key. `blueprints_get` returns it, and editors see the same text in the Control Panel.
- Tools → MCP → Guidelines holds the site's voice and tone, which `statamic_overview` returns, and rows on how a collection's entries are put together, which `blueprints_get` returns with the collection's blueprints. Only super admins can open it.

![Tools → MCP → Guidelines in the Control Panel](https://raw.githubusercontent.com/danielgnh/statamic-mcp/main/art/guidelines.png)

```bash
php please mcp:guidelines
```

The command lists the blocks that still have no instructions. On a site coming from 0.6.0, it first moves the guidelines out of the old global set. [docs/guidelines.md](docs/guidelines.md) covers the details.

## Languages

The Tools → MCP pages, the OAuth consent page, and the Access MCP permission follow each user's Control Panel language. Translations ship for German (`de`, `de_CH`), Spanish, French, Italian, Dutch, Norwegian, Portuguese (Brazil), and Russian. Any other language shows English. To change a wording or add a language, put the English text and its translation in your app's `lang/<locale>.json`, which takes precedence over the addon's. Console output stays English.

## Adding your own tools

The server is a `laravel/mcp` server class. Extend it, override `tools()`, and add, replace, or remove tools on the registry it receives:

```php
namespace App\Mcp;

use App\Mcp\Tools\EntriesList as SlimEntriesList;
use App\Mcp\Tools\NewsletterSend;
use Danielgnh\StatamicMcp\Server;
use Danielgnh\StatamicMcp\ToolRegistry;
use Danielgnh\StatamicMcp\Tools\AssetsUpload;
use Danielgnh\StatamicMcp\Tools\EntriesList;

class StatamicServer extends Server
{
    protected function tools(ToolRegistry $tools): void
    {
        $tools->add(NewsletterSend::class);
        $tools->replace(EntriesList::class, SlimEntriesList::class);
        $tools->remove(AssetsUpload::class);
    }
}
```

Then point the config at it:

```php
// config/statamic/mcp.php
'server' => App\Mcp\StatamicServer::class,
```

Your tools run behind the same authentication and Access MCP check as the built-in ones. `replace()` swaps a built-in tool for yours, usually a subclass that overrides `execute()` or `schema()` and keeps the name. `remove()` drops one. Extend `Danielgnh\StatamicMcp\Tools\Tool` to get the acting user and the permission helpers. [docs/tools.md](docs/tools.md#your-own-tools) has a complete tool, the helper reference, and a test.

An add-on registers its tools from its service provider instead, and every site that installs it serves them without a server class of its own:

```php
use Danielgnh\StatamicMcp\Server;

public function bootAddon(): void
{
    if (method_exists(Server::class, 'registerAddonTools')) {
        Server::registerAddonTools(SeoAudit::class);
    }
}
```

The site's own `tools()` runs after the add-ons', so it can still remove or replace their tools. With `read_only` on, add-on tools that do not declare `#[IsReadOnly]` are left out. The `method_exists()` check keeps the add-on working on sites without this addon or with a version before 1.2. [docs/tools.md](docs/tools.md#tools-from-an-add-on) covers tool names, what breaks the server, and testing.

## Skills

Guidelines reach an agent on every task. A skill is for the rest: a playbook an agent needs for one kind of job, with the example files that go with it. It is a folder with a `SKILL.md` and whatever that file refers to. A client that supports skills over MCP shows the model only each skill's name and description, and loads the rest when a task calls for it.

![How a skill loads: the model first sees only each skill's name and description, loads SKILL.md when a task matches, reads the example file it names, then works with the usual tools. Guidelines travel in every statamic_overview and blueprints_get, skills load on demand. A skill comes from a folder in $skills, a Skill class shown only to users with a permission, or an add-on](https://raw.githubusercontent.com/danielgnh/statamic-mcp/main/art/how-a-skill-loads.svg)

```
resources/mcp-skills/landing-page/
├── SKILL.md
└── examples/hero-first.yaml
```

List the folder on your server class:

```php
class StatamicServer extends Server
{
    protected array $skills = [
        'mcp-skills/landing-page',
    ];
}
```

Now ask Claude Code for a landing page for the new campaign. It loads `statamic:landing-page`, reads the example entry the playbook names, and starts from that entry instead of an empty page. Nobody has to name the skill.

![Claude Code, asked how to start a landing page for a new campaign, loads the skill statamic:landing-page, reads skill://landing-page/examples/hero-first.yaml and answers: start from the example entry, a hero block and a call-to-action block, and replace its copy](https://raw.githubusercontent.com/danielgnh/statamic-mcp/main/art/skill-in-claude-code.png)

What a skill can hold:

- A page type built from your blocks, with a sample entry to start from.
- How a page gets translated, with the glossary as a file.
- The checklist for a job posting, a press release, or a product launch.
- How to write alt text for a folder of images in your style.

An add-on ships skills of its own with `Server::registerAddonSkills()`, and a `Skill` class with `shouldRegister()` limits a skill to users with a permission. A folder skill is readable by every user with Access MCP, and `mcp:doctor` lists every skill and warns about the ones it cannot serve. Client support is in beta: Claude Code loads skills in interactive sessions, and a client without support sees each `SKILL.md` as a plain resource. So guidelines stay the place for what every agent must read. [docs/tools.md](docs/tools.md#skills) has a complete skill, per-user skills, add-ons, and what the doctor checks.

## Configuration

```bash
php artisan vendor:publish --tag=statamic-mcp-config
```

This creates `config/statamic/mcp.php`.

| Key | Default | What it does |
|---|---|---|
| `enabled` | `true` | Kill switch. When `false`, the endpoint, OAuth discovery and client registration, and the Tools → MCP pages are off, even when routes are cached. If Passport is installed, its own routes, such as `/oauth/authorize` and `/oauth/token`, stay. See [docs/oauth.md](docs/oauth.md#turning-mcp-off). Set with `STATAMIC_MCP_ENABLED`. |
| `route` | `mcp/statamic` | The endpoint path. |
| `auth` | `token` | `token` or `oauth`. Set with `STATAMIC_MCP_AUTH`. |
| `server` | `Danielgnh\StatamicMcp\Server` | The server class to mount. |
| `middleware` | `['throttle:60,1']` | Runs before authentication on the MCP route. OAuth client registration and discovery keep their own `throttle:60,1` per address, whatever this says. |
| `read_only` | `false` | Hides every write and delete tool. Set with `STATAMIC_MCP_READ_ONLY`. Reading an asset can still write Statamic's own `.meta` cache file for it, as viewing it in the Control Panel does. |
| `deletes` | `false` | Registers the delete tools. Set with `STATAMIC_MCP_DELETES`. |
| `resources` | `true` for each type | One key each for `collections`, `taxonomies`, `globals`, `asset_containers`, `navigations`, and `forms`. `true` exposes every handle. A list like `['blog', 'pages']` exposes only those. A type missing from a published config exposes nothing. |
| `per_page` | `25` | Default page size for list tools, capped at 100. |
| `uploads.max_size` | `10240` | Upload size limit in KB. |
| `uploads.source_allowlist` | `null` | Hosts `assets_upload` may download from. `null` allows any public host. Private and reserved addresses are always blocked, even for a listed host. |

The endpoint checks `enabled` and `auth` on every request, so a cached route list cannot keep serving the old value of either. On a site that caches routes, run `php artisan optimize` after changing them: the routes for the new value exist only after that, and until then MCP stays off. `mcp:doctor` names a stale route cache.

## Troubleshooting

```bash
php please mcp:doctor
```

The doctor runs every check, even after one fails, and prints the fix for each problem. It exits non-zero on failure, so it also works as a deploy step. [docs/troubleshooting.md](docs/troubleshooting.md) explains each check and what a 401, 403, 404, or 503 from the endpoint means.

## Versioning

Releases follow [semantic versioning](https://semver.org). A minor or patch release keeps what this README and [docs/](docs) describe working: tool names, their parameters and response fields, config keys and environment variables, Artisan and `please` commands, the HTTP routes, and the extension API in [docs/tools.md](docs/tools.md). That API is `Server` with `registerAddonTools()`, `ToolRegistry`, the `Tool` base class with the helpers listed there, `ToolException`, and the built-in tool classes, which you can replace, remove, or subclass by name.

Two things can change in any release. A security fix may narrow what a response reveals, as 1.0.0 did with augmented output, and the CHANGELOG says so. What `laravel/mcp` handles itself, such as the protocol and OAuth client registration, follows its own releases. Other classes under `src/`, the traits in `Tools/Concerns` included, are internal.

## Development

```bash
composer test     # Rector, Pint, PHPStan, and Pest
composer format   # Pint
```

## License

MIT. See [LICENSE.md](LICENSE.md).
