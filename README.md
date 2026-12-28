# WP Live URL Migrator

Serialization-safe WordPress database URL and domain search-replace plugin for migrating sites cleanly (e.g., `localhost` to live HTTPS) without breaking serialized PHP options or page builder JSON payloads.

## Features
- **Serialization-Safe Engine:** Safely recalculates string byte lengths inside serialized PHP arrays and objects across all WordPress database tables.
- **JSON-Escaped URL Support:** Handles escaped URLs (`https:\/\/...`) used by Elementor, Gutenberg blocks, ACF, and REST payloads.
- **Dry-Run Preview:** Inspect exact table and row match counts before modifying the database.
- **Safety Controls:** Built-in JSON backup export, `guid` column protection, and automatic object/rewrite cache flush after migration.

## Installation
1. Upload `wp-live-url-migrator.php` to `wp-content/plugins/wp-live-url-migrator/` (or upload via WordPress Admin).
2. Activate **WP Live URL Migrator** in **Plugins**.
3. Run a **Dry-Run** first, export a backup, and execute the live search-replace.

## License
MIT License — Copyright (c) 2026 Tandle Saikiran.

## Author
**Tandle Saikiran** — [Portfolio](https://webzap.in/) · [LinkedIn](https://www.linkedin.com/in/tandlesaikiran/)


## Pre-Launch Migration Checklist (cPanel & Production)
- [ ] Export a full database backup (`.sql`) and confirm files are zipped before running search & replace.
- [ ] - [ ] Run **Dry-Run Mode** first to preview exact table/row counts across serialized & JSON-escaped fields.
- [ ] - [ ] Keep `wp_posts.guid` unchanged unless strictly moving a brand-new staging build to production.
- [ ] - [ ] Flush object cache, page cache, Elementor CSS, and rewrite rules (`Settings > Permalinks > Save`).
- [ ] - [ ] Verify HTTPS redirects, mixed-content warnings, forms, and checkout flows on the live domain.
- [ ] 
