# MakeItSo

An AI agent that lives inside your WordPress admin. You chat with it, it modifies your site — files, database, themes, plugins, content, settings.

## Why this exists

Tools like Cursor, Claude Code, and Copilot Workspace are great for developers working locally with full shell access. But a huge number of WordPress sites run on shared hosting where you get:

- No SSH
- No CLI
- 30–60 second PHP execution limits
- No background processes
- No Docker, no Node, no build tools

MakeItSo is built for that world. It runs entirely inside WordPress as a regular plugin. No server access needed. If you can install a plugin, you can run an AI agent.

## How it works

1. You open the MakeItSo page in WP admin.
2. You type what you want: "install the flavor theme", "create a contact page with a hero section", "add a custom post type for testimonials".
3. The plugin sends your request to an LLM (Anthropic, OpenAI, or Google — your choice, your API key).
4. The LLM breaks your request into small tasks and queues them in the database.
5. You click "Run All". Tasks execute one at a time, each within PHP time limits.
6. If a task runs out of time, it serializes its state to the database and picks up where it left off on the next request.
7. Every change is snapshotted. You can rollback any task.

No WebSockets, no SSE, no cron jobs. Just AJAX calls chained together.

## What the agent can do

It has 10 built-in tools:

| Tool | What it does |
|------|-------------|
| `file_read` | Read any file in wp-content |
| `file_write` | Write/create files (with snapshots for rollback) |
| `db_query` | Run SELECT queries against the WordPress database |
| `wp_option` | Get, set, or delete WordPress options |
| `post_crud` | Create, read, update, delete posts and custom post types |
| `theme` | List, inspect, switch, install, or search themes |
| `plugin_generate` | Create custom plugins from scratch, install from WordPress.org, activate/deactivate |
| `http_request` | Make HTTP requests (wp_remote_request wrapper) |
| `wp_cli` | Run WP-CLI commands (only if shell_exec is available) |
| `settings` | Read and modify WordPress settings |

The agent decides which tools to use based on your request. It reads before it writes, checks before it changes.

## Requirements

- WordPress 6.4+
- PHP 7.4+
- An API key for at least one LLM provider (Anthropic, OpenAI, or Google)
- The [WordPress AI Client](https://github.com/WordPress/wordpress-ai-client) library (bundled in vendor/)

## Installation

1. Download or clone this repo into `wp-content/plugins/makeitso/`
2. Run `composer install` in the plugin directory (or use the pre-built zip with vendor/ included)
3. Activate the plugin
4. Go to **Settings > AI Credentials** and enter your API key
5. Open the **MakeItSo** page from the admin menu

## Safety features

### Snapshots and rollback

Every file write, option change, and post modification is snapshotted before the change happens. Each task has a "Rollback" button that restores everything to its original state.

### Emergency recovery

If the agent creates a plugin that crashes your site, two layers of protection kick in:

1. **Automatic deactivation**: A shutdown handler detects fatal errors from agent-created plugins and deactivates them in the database. Your site recovers on the next page load.
2. **Recovery URL**: A secret URL (shown in the MakeItSo header as "Emergency Recovery") that deactivates all agent-created plugins and rolls back the last task. Works even when wp-admin is completely broken.

### Path restrictions

File operations are restricted to `wp-content/`. The agent cannot modify WordPress core files, `wp-admin/`, `wp-includes/`, or `wp-config.php`.

### Database restrictions

The `db_query` tool only allows SELECT statements. All write operations go through WordPress APIs (options, posts, etc.) which enforce their own validation.

## Caveats

### It's slow

Every action is an LLM API call. A round trip to the API takes 5–30 seconds. A task that needs to read 3 files, write 2, and create a post might take 10+ API calls, chained across multiple AJAX requests. Complex tasks (build a plugin, create a themed page) can take several minutes.

### It's expensive

Every tool call, every continuation, every decomposition is an API call. A single chat message that creates a contact page with patterns might make 30–50 API calls. At Claude/GPT-4 pricing, a complex session can cost $0.50–$2.00.

### The LLM can be wrong

The agent generates code. That code might have bugs, might not follow best practices, might not work with your specific theme or plugin combination. Always review what it creates. The rollback feature exists for a reason.

### Task decomposition is imperfect

The LLM decides how to break your request into tasks. Sometimes it over-splits (10 tasks for something that needs 2). Sometimes it under-splits (one massive task that times out). Sometimes it creates tasks in the wrong order. This is inherent to LLM-based planning.

### Continuation has limits

When a task runs out of PHP execution time, it serializes its conversation state (all messages, tool results, iteration count) to the database and resumes on the next request. This works well for most cases but the serialized state can get large for tasks with many tool calls.

## Security risks

**This plugin gives an LLM write access to your WordPress installation.** Read that again.

### What this means in practice

- The agent can create, modify, and delete files in `wp-content/`
- The agent can change any WordPress option (site URL, admin email, active plugins, etc.)
- The agent can create, modify, and delete any post, page, or custom post type
- The agent can install themes and plugins from WordPress.org
- The agent can activate and deactivate plugins
- The agent can make outbound HTTP requests from your server

### Who should NOT use this

- Production sites with real traffic and real users
- Sites with sensitive data (e-commerce, medical, financial)
- Sites where uptime matters
- Multi-author sites where you don't control all admin accounts

### Who this is for

- Developers experimenting on local or staging sites
- People learning WordPress who want an AI assistant
- Quick prototyping on throwaway installations
- Hobby sites where breaking things is acceptable

### The API key risk

Your LLM API key is stored in the WordPress database (via the AI Credentials settings page). Anyone with admin access to your WordPress site can see it. On shared hosting, the database credentials are in `wp-config.php` which may be readable by other accounts on the same server.

### The prompt injection risk

If the agent reads content from your site (posts, comments, plugin files) that contains adversarial text designed to manipulate LLMs, the agent could be tricked into taking unintended actions. This is a fundamental limitation of LLM-based agents, not specific to this plugin.

### The rollback limitation

Snapshots capture the state before each change, but they don't capture everything. If the agent modifies a file that was already modified by another process between the snapshot and the rollback, the rollback will overwrite those intermediate changes. Rollback also can't undo side effects like sent emails, external API calls, or changes made by activated plugins.

## Architecture

```
User types in admin UI
       |
       v
REST API receives message
       |
       v
LLM decomposes request into tasks (stored in DB)
       |
       v
User clicks Run All
       |
       v
Per task: LLM call -> tool execution -> time check
       |                                    |
       |                          Over budget? Save state,
       |                          return needs_continuation,
       |                          frontend fires new AJAX
       |
       v
Task complete -> next task -> repeat
```

Each task gets one LLM call per PHP request. After tool execution, state is saved and the frontend fires a new request for the next LLM call. This keeps each request well within PHP time limits.

## License

GPL-2.0-or-later
