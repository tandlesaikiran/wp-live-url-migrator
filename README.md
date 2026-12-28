# WP Live URL Migrator — Serialization-Safe DB Search & Replace

Safely migrate WordPress databases from `http://localhost/...` or staging URLs to live HTTPS domains across **every database table**.

## Features
- **True PHP Serialization-Safe Replacement:** Properly unserializes, replaces recursively, and re-serializes arrays/objects (options, widgets, theme mods, page builders) without corrupting byte counts.
- **JSON-Escaped URL Support:** Also replaces escaped JSON URLs (`http:\/\/localhost`) used by Elementor, Gutenberg & REST payloads.
- **Dry-Run Preview Mode:** Inspect exact affected tables, rows, and match counts before altering a single database row.
- **One-Click JSON Backup Download:** Export tables cleanly before running a live migration.
- **Table Multi-Select & GUID Safety:** Skip `guid` columns by default; choose all or specific tables.
- **Post-Migration Cleanup:** Automatically flushes rewrite rules, object cache, and Elementor CSS cache.
- **Audit Log:** Stores the last 20 Dry-Run and Live migrations in wp-admin.

## Installation
1. Zip `wp-live-url-migrator` and upload via **Plugins → Add New → Upload Plugin**.
2. Open **Tools → Live URL Migrator**.

## License
MIT © 2026 Tandle Saikiran
