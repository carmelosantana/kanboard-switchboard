# Changelog

## 1.4.1 — 2026-12-19

- A second request that repeats installation now skips existing tables and indexes.

## 1.4.0 — 2026-12-11

- With Harbor's app shell, show a **Search or jump to…** field in the header in place of the header icon, the dock button and the user-menu link.
- List Harbor launcher apps in the palette under **Apps** and **Admin**, once each.
- Find any settings page by name: administrators get every page from Harbor's settings sidebar as a **Settings** command once they type.
- A dock action that covers an app is also found by the app's keywords.
- Head recently used commands with **Recent** when nothing is typed.
- Close the palette with a click on the backdrop.
- The header field uses the same surface, border and corner radius as Harbor's inputs.
- Give every row an icon, add key hints to the foot of the palette and use a neutral highlight for the selected row.

## 1.3.0 — 2026-12-02

- List permitted Harbor dock actions under **Quick actions** in the palette and add a **Search and commands** button to the desktop dock.
- Share Harbor's single-key shortcut setting and carry over the user's previous Switchboard preference when needed.
- Use Harbor's toast notifications when available and recommend Harbor 2.7.0.

## 1.2.0 — 2026-12-01

- Use Harbor's settings kit for personal shortcut settings and give Clear recent commands its own form.

## 1.1.0 — 2026-11-30

- Use Harbor's settings kit for the admin external provider toggles, with labels, descriptions and a shared save bar.
- Recommend Harbor 2.3.0 for the settings kit.
- Give the command palette's colors Harbor token fallbacks and scope its live-region styles to the palette root.

## 1.0.1 — 2026-11-25

- A command that ran is no longer reported as failed when recording it in recents fails; the error is logged.
- `%`, `_` and `!` in task, project and user search terms match literally.
- Command and provider ids follow one rule (`CommandId`), capped at 191 characters, the recents key length.
- Core command titles are translated.
- Toasts fill one `role="status"` region the layout renders empty, so screen readers announce them.
- Command and search rows share one accessible-name order: title, group, then hints.

## 1.0.0 — 2026-11-24

- Command palette on Ctrl/⌘+K (and Ctrl/⌘+Shift+K in editors), with `/` to focus page search and a header button.
- `switchboard:commands` registry: namespaced descriptors with permissions, risk tiers, typed input (up to 3 fields) and route, modal, post or handler targets.
- `switchboard:search` providers, queried in parallel from the browser. Built-in task, project and user search, and sensitive providers kept out of global search.
- A single execute endpoint that re-checks permission, validates input, confirms consequential commands with context-bound tokens, and asks the `switchboard:host` adapter for step-up.
- Per-user recents (frecency) in a small `switchboard_recent` table (SQLite, MariaDB, Postgres), and core shortcuts listed with their keys.
- No-JS page at `/switchboard` with the same commands, forms, confirm step and search.
- Per-user setting to turn off single-key shortcuts; admin setting for external providers.
- Styles on the shadcn tokens with fallbacks for stock Kanboard; reduced-motion aware.
