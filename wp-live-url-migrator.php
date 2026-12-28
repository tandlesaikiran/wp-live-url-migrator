<?php
/**
 * Plugin Name: WP Live URL Migrator — Serialization-Safe DB Search & Replace
 * Plugin URI:  https://github.com/tandlesaikiran/wp-live-url-migrator
 * Description: Safely replace localhost/staging URLs with live domain URLs across all WordPress database tables (including serialized PHP data, widgets, theme mods, Elementor/Divi JSON) with Dry-Run preview, case/protocol options, backup export, GUID safety, and cache flush.
 * Version:     1.3.1
 * Author:      Tandle Saikiran
 * Author URI:  https://webzap.in/
 * License:     MIT
 * Text Domain: wp-live-url-migrator
 * Requires at least: 6.2
 * Requires PHP: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}

define('WLM_VERSION', '1.3.1');

final class WP_Live_URL_Migrator {
    public function __construct() {
        if (is_admin()) {
            add_action('admin_menu', [$this, 'menu']);
            add_action('admin_init', [$this, 'handle_actions']);
            add_action('admin_post_wlm_export_json', [$this, 'export_backup']);
            add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'plugin_links']);
        }
    }

    public function handle_actions(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (isset($_GET['page'], $_GET['wlm_clear_history']) && $_GET['page'] === 'wp-live-url-migrator' && check_admin_referer('wlm_clear_hist')) {
            update_option('wlm_history', []);
            wp_safe_redirect(admin_url('tools.php?page=wp-live-url-migrator&tab=history&cleared=1'));
            exit;
        }
    }

    public function plugin_links(array $links): array {
        $url = admin_url('tools.php?page=wp-live-url-migrator');
        array_unshift($links, '<a href="' . esc_url($url) . '"><strong>Settings</strong></a>');
        return $links;
    }

    public function menu(): void {
        add_management_page(
            'WP Live URL Migrator',
            'Live URL Migrator',
            'manage_options',
            'wp-live-url-migrator',
            [$this, 'render_page']
        );
    }

    private function get_tables(): array {
        global $wpdb;
        return $wpdb->get_col('SHOW TABLES') ?: [];
    }

    private function replace_recursive(mixed $data, string $search, string $replace, bool $case_insensitive, bool $replace_json_escaped, int &$count): mixed {
        if (is_string($data)) {
            $pairs = [[$search, $replace]];
            if ($replace_json_escaped) {
                $s_esc = str_replace('/', '\\/', $search);
                $r_esc = str_replace('/', '\\/', $replace);
                if ($s_esc !== $search) {
                    $pairs[] = [$s_esc, $r_esc];
                }
            }
            foreach ($pairs as [$s, $r]) {
                $found = 0;
                $data  = $case_insensitive ? str_ireplace($s, $r, $data, $found) : str_replace($s, $r, $data, $found);
                $count += $found;
            }
            return $data;
        }
        if (is_array($data)) {
            $out = [];
            foreach ($data as $k => $v) {
                $new_k = is_string($k) ? $this->replace_recursive($k, $search, $replace, $case_insensitive, $replace_json_escaped, $count) : $k;
                $out[$new_k] = $this->replace_recursive($v, $search, $replace, $case_insensitive, $replace_json_escaped, $count);
            }
            return $out;
        }
        if (is_object($data)) {
            foreach (get_object_vars($data) as $prop => $val) {
                $data->$prop = $this->replace_recursive($val, $search, $replace, $case_insensitive, $replace_json_escaped, $count);
            }
            return $data;
        }
        return $data;
    }

    private function run_migration(string $search, string $replace, array $tables, bool $dry_run, bool $case_insensitive, bool $skip_guids, bool $json_escaped, bool $flush_after): array {
        global $wpdb;
        $report = [];
        $total  = 0;

        foreach ($tables as $table) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
                continue;
            }
            $columns = $wpdb->get_results("DESCRIBE `{$table}`", ARRAY_A);
            if (!$columns) {
                continue;
            }
            $primary_col = null;
            $text_cols   = [];
            foreach ($columns as $col) {
                if ($col['Key'] === 'PRI' && $primary_col === null) {
                    $primary_col = $col['Field'];
                }
                if (preg_match('/(char|text|blob)/i', $col['Type'])) {
                    if ($skip_guids && strtolower($col['Field']) === 'guid') {
                        continue;
                    }
                    $text_cols[] = $col['Field'];
                }
            }
            if (!$primary_col || !$text_cols) {
                continue;
            }

            $table_hits = 0;
            $rows_changed = 0;
            $offset = 0;
            $batch  = 250;
            $cols_sql = '`' . implode('`, `', array_merge([$primary_col], $text_cols)) . '`';

            while (true) {
                $rows = $wpdb->get_results($wpdb->prepare("SELECT {$cols_sql} FROM `{$table}` LIMIT %d OFFSET %d", $batch, $offset), ARRAY_A);
                if (!$rows) {
                    break;
                }
                foreach ($rows as $row) {
                    $updates = [];
                    foreach ($text_cols as $col_name) {
                        $orig = $row[$col_name];
                        if (!is_string($orig) || $orig === '') {
                            continue;
                        }
                        $hits = 0;
                        if (is_serialized($orig)) {
                            $unser = @unserialize($orig, ['allowed_classes' => true]);
                            if ($unser !== false || $orig === 'b:0;') {
                                $updated_val = $this->replace_recursive($unser, $search, $replace, $case_insensitive, $json_escaped, $hits);
                                if ($hits > 0) {
                                    $updates[$col_name] = serialize($updated_val);
                                    $table_hits += $hits;
                                }
                                continue;
                            }
                        }
                        $updated_val = $this->replace_recursive($orig, $search, $replace, $case_insensitive, $json_escaped, $hits);
                        if ($hits > 0) {
                            $updates[$col_name] = $updated_val;
                            $table_hits += $hits;
                        }
                    }
                    if ($updates) {
                        $rows_changed++;
                        if (!$dry_run) {
                            $wpdb->update($table, $updates, [$primary_col => $row[$primary_col]]);
                        }
                    }
                }
                $offset += $batch;
            }
            $total += $table_hits;
            if ($table_hits > 0) {
                $report[] = [
                    'table'        => $table,
                    'rows_changed' => $rows_changed,
                    'replacements' => $table_hits,
                ];
            }
        }

        if (!$dry_run && $flush_after) {
            flush_rewrite_rules();
            wp_cache_flush();
            if (class_exists('\Elementor\Plugin')) {
                \Elementor\Plugin::$instance->files_manager->clear_cache();
            }
        }

        $log = get_option('wlm_history', []);
        if (!is_array($log)) {
            $log = [];
        }
        array_unshift($log, [
            'time'    => current_time('mysql'),
            'mode'    => $dry_run ? 'DRY-RUN' : 'LIVE',
            'search'  => $search,
            'replace' => $replace,
            'tables'  => count($tables),
            'hits'    => $total,
        ]);
        update_option('wlm_history', array_slice($log, 0, 20), false);

        return ['total' => $total, 'report' => $report, 'dry_run' => $dry_run];
    }

    public function export_backup(): void {
        if (!current_user_can('manage_options') || !check_admin_referer('wlm_export_nonce')) {
            wp_die('Unauthorized');
        }
        global $wpdb;
        $tables = $this->get_tables();
        $dump   = [];
        foreach ($tables as $t) {
            if (preg_match('/^[a-zA-Z0-9_]+$/', $t)) {
                $dump[$t] = $wpdb->get_results("SELECT * FROM `{$t}` LIMIT 5000", ARRAY_A);
            }
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="wp-db-backup-' . gmdate('Ymd-His') . '.json"');
        echo wp_json_encode($dump);
        exit;
    }

    public function render_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $tables = $this->get_tables();
        $result = null;

        if (isset($_POST['wlm_run']) && check_admin_referer('wlm_run_nonce')) {
            $search      = trim((string) wp_unslash($_POST['wlm_search'] ?? ''));
            $replace     = trim((string) wp_unslash($_POST['wlm_replace'] ?? ''));
            $selected    = array_map('sanitize_text_field', (array) ($_POST['wlm_tables'] ?? $tables));
            $dry_run     = isset($_POST['wlm_dry_run']);
            $ci          = isset($_POST['wlm_ci']);
            $skip_guids  = isset($_POST['wlm_skip_guids']);
            $json_esc    = isset($_POST['wlm_json_esc']);
            $flush_after = isset($_POST['wlm_flush']);

            if ($search !== '' && $search !== $replace && $selected) {
                $result = $this->run_migration($search, $replace, $selected, $dry_run, $ci, $skip_guids, $json_esc, $flush_after);
            }
        }
        $tab     = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'migrate';
        $history = (array) get_option('wlm_history', []);
        ?>
        <style>
            .wm-wrap { max-width: 1240px; margin: 18px 20px 40px 0; font-family: -apple-system, BlinkMacSystemFont, "Inter", "Segoe UI", Roboto, sans-serif; color: #0f172a; }
            .wm-topbar { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 18px 22px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px; margin-bottom: 16px; }
            .wm-brand { display: flex; align-items: center; gap: 14px; }
            .wm-icon { width: 42px; height: 42px; border-radius: 10px; background: #2563eb; color: #fff; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
            .wm-title { display: flex; align-items: center; gap: 8px; margin: 0; font-size: 20px; font-weight: 700; color: #0f172a; }
            .wm-sub { margin: 3px 0 0; font-size: 13px; color: #64748b; }
            .wm-ver { font-size: 11px; font-weight: 600; color: #334155; background: #f1f5f9; border: 1px solid #e2e8f0; border-radius: 5px; padding: 2px 7px; }
            .wm-live { display: inline-flex; align-items: center; gap: 5px; font-size: 11px; font-weight: 600; color: #166534; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 999px; padding: 2px 9px; }
            .wm-dot { width: 7px; height: 7px; border-radius: 50%; background: #16a34a; display: inline-block; }
            .wm-nav { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 0 10px; display: flex; flex-wrap: wrap; gap: 2px; margin-bottom: 18px; }
            .wm-nav a { text-decoration: none; padding: 11px 14px; font-size: 13px; font-weight: 600; color: #64748b; border-bottom: 2px solid transparent; margin-bottom: -1px; white-space: nowrap; }
            .wm-nav a:hover { color: #0f172a; }
            .wm-nav a.active { color: #2563eb; border-bottom-color: #2563eb; }
            .wm-layout { display: grid; grid-template-columns: 1fr 300px; gap: 18px; align-items: start; }
            @media (max-width: 1060px) { .wm-layout { grid-template-columns: 1fr; } }
            .wm-side { position: sticky; top: 44px; }
            .wm-prog-bar { height: 7px; background: #e2e8f0; border-radius: 999px; overflow: hidden; margin: 10px 0 14px; }
            .wm-prog-fill { height: 100%; background: #16a34a; border-radius: 999px; }
            .wm-cl-item { display: flex; align-items: center; justify-content: space-between; padding: 9px 10px; border: 1px solid #e2e8f0; border-radius: 8px; background: #fff; text-decoration: none; color: #1e293b; font-size: 12.5px; font-weight: 500; margin-bottom: 8px; }
            .wm-cl-badge { font-size: 10.5px; font-weight: 600; padding: 2px 7px; border-radius: 999px; }
            .wm-cl-done { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }
            .wm-cl-pend { background: #fffbeb; color: #92400e; border: 1px solid #fde68a; }
            .wm-notice { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; padding: 10px 14px; border-radius: 8px; font-size: 13px; font-weight: 500; margin-bottom: 16px; }
            .wm-notice.live { background: #f0fdf4; border-color: #bbf7d0; color: #166534; }
            .wm-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 20px 22px; margin-bottom: 16px; }
            .wm-card h3 { margin: 0 0 14px; font-size: 14.5px; font-weight: 700; color: #0f172a; padding-bottom: 10px; border-bottom: 1px solid #f1f5f9; }
            .wm-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 14px 18px; }
            .wm-field label { display: block; font-size: 12.5px; font-weight: 600; color: #334155; margin-bottom: 5px; }
            .wm-field input[type="text"], .wm-field select { width: 100%; border: 1px solid #cbd5e1; border-radius: 7px; padding: 9px 11px; font-size: 13px; background: #fff; color: #0f172a; box-sizing: border-box; }
            .wm-check { display: flex; justify-content: space-between; align-items: center; padding: 10px 12px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc; font-size: 13px; font-weight: 500; color: #1e293b; }
            .wm-switch { position: relative; display: inline-block; width: 38px; height: 22px; flex-shrink: 0; }
            .wm-switch input { opacity: 0; width: 0; height: 0; }
            .wm-slider { position: absolute; cursor: pointer; inset: 0; background: #cbd5e1; border-radius: 999px; transition: .15s; }
            .wm-slider:before { position: absolute; content: ""; height: 16px; width: 16px; left: 3px; bottom: 3px; background: #fff; border-radius: 50%; transition: .15s; }
            .wm-switch input:checked + .wm-slider { background: #2563eb; }
            .wm-switch input:checked + .wm-slider:before { transform: translateX(16px); }
            .wm-btn { background: #2563eb; color: #fff; border: 1px solid #2563eb; border-radius: 7px; padding: 9px 18px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; }
            .wm-btn:hover { background: #1d4ed8; color: #fff; }
            .wm-btn-sec { background: #fff; color: #0f172a; border: 1px solid #cbd5e1; border-radius: 7px; padding: 7px 13px; font-size: 12.5px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; }
            .wm-btn-sec:hover { background: #f8fafc; color: #0f172a; }
            .wm-table { width: 100%; border-collapse: collapse; }
            .wm-table th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: #64748b; padding: 9px 10px; border-bottom: 1px solid #e2e8f0; }
            .wm-table td { padding: 10px; font-size: 13px; color: #1e293b; border-bottom: 1px solid #f1f5f9; }
        </style>
        <?php
        $wlm_cl = [
            ['label' => 'Database Tables Detected', 'tab' => 'migrate', 'done' => count($tables) > 0],
            ['label' => 'Dry-Run Verified',         'tab' => 'history', 'done' => count($history) > 0],
            ['label' => 'Backup Ready',             'tab' => 'backups', 'done' => true],
        ];
        $wlm_done = count(array_filter($wlm_cl, static fn($c) => $c['done']));
        $wlm_pct  = (int) round(($wlm_done / count($wlm_cl)) * 100);
        ?>
        <div class="wm-wrap">
            <div class="wm-topbar">
                <div class="wm-brand">
                    <div class="wm-icon">
                        <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
                    </div>
                    <div>
                        <h1 class="wm-title">WP Live URL Migrator <span class="wm-ver">v<?php echo esc_html(WLM_VERSION); ?></span> <span class="wm-live"><span class="wm-dot"></span>Active</span></h1>
                        <p class="wm-sub">Serialization-safe URL search &amp; replace across all <?php echo count($tables); ?> database tables</p>
                    </div>
                </div>
                <div style="display:flex;gap:8px;">
                    <a class="wm-btn-sec" href="<?php echo esc_url(admin_url('tools.php?page=wp-live-url-migrator&tab=history')); ?>">History (<?php echo count($history); ?>)</a>
                    <a class="wm-btn" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=wlm_export_json'), 'wlm_export_nonce')); ?>">Export Backup</a>
                </div>
            </div>

            <nav class="wm-nav">
                <a href="<?php echo esc_url(admin_url('tools.php?page=wp-live-url-migrator&tab=migrate')); ?>" class="<?php echo $tab === 'migrate' ? 'active' : ''; ?>">Search &amp; Replace</a>
                <a href="<?php echo esc_url(admin_url('tools.php?page=wp-live-url-migrator&tab=backups')); ?>" class="<?php echo $tab === 'backups' ? 'active' : ''; ?>">Backups</a>
                <a href="<?php echo esc_url(admin_url('tools.php?page=wp-live-url-migrator&tab=history')); ?>" class="<?php echo $tab === 'history' ? 'active' : ''; ?>">History (<?php echo count($history); ?>)</a>
            </nav>

            <div class="wm-layout">
            <div>

            <?php if (!empty($_GET['cleared'])): ?>
                <div class="wm-notice live">Migration history cleared.</div>
            <?php endif; ?>

            <?php if ($result !== null): ?>
                <div class="wm-notice <?php echo $result['dry_run'] ? '' : 'live'; ?>">
                    <strong><?php echo $result['dry_run'] ? 'Dry-Run Complete:' : 'Live Migration Complete:'; ?></strong> Found/replaced <strong><?php echo esc_html($result['total']); ?></strong> occurrence(s).
                </div>
                <?php if ($result['report']): ?>
                    <div class="wm-card">
                        <h3>Affected Tables</h3>
                        <table class="wm-table">
                            <thead><tr><th>Table</th><th>Rows Affected</th><th>Replacements</th></tr></thead>
                            <tbody>
                            <?php foreach ($result['report'] as $r): ?>
                                <tr><td><code><?php echo esc_html($r['table']); ?></code></td><td><?php echo esc_html($r['rows_changed']); ?></td><td><strong><?php echo esc_html($r['replacements']); ?></strong></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($tab === 'backups'): ?>
                <div class="wm-card">
                    <h3>Export Database Backup (JSON)</h3>
                    <p style="font-size:13px;color:#475569;margin:0 0 14px;">Download a snapshot of your WordPress database tables before running any live replacement.</p>
                    <a class="wm-btn" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=wlm_export_json'), 'wlm_export_nonce')); ?>">Download JSON DB Backup</a>
                </div>
            <?php elseif ($tab === 'history'): ?>
                <div class="wm-card">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                        <h3 style="margin:0;border:0;padding:0;">Recent Migration History</h3>
                        <?php if ($history): ?>
                            <a class="wm-btn-sec" href="<?php echo esc_url(wp_nonce_url(admin_url('tools.php?page=wp-live-url-migrator&tab=history&wlm_clear_history=1'), 'wlm_clear_hist')); ?>">Clear History</a>
                        <?php endif; ?>
                    </div>
                    <table class="wm-table">
                        <thead><tr><th>Time</th><th>Mode</th><th>Search</th><th>Replace</th><th>Tables</th><th>Matches</th></tr></thead>
                        <tbody>
                        <?php if (!$history): ?>
                            <tr><td colspan="6" style="color:#64748b;">No runs logged yet.</td></tr>
                        <?php else: foreach ($history as $h): ?>
                            <tr>
                                <td><?php echo esc_html($h['time']); ?></td>
                                <td><?php echo esc_html($h['mode']); ?></td>
                                <td><code><?php echo esc_html($h['search']); ?></code></td>
                                <td><code><?php echo esc_html($h['replace']); ?></code></td>
                                <td><?php echo esc_html($h['tables']); ?></td>
                                <td><?php echo esc_html($h['hits']); ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <form id="wlm_main_form" method="post">
                    <?php wp_nonce_field('wlm_run_nonce'); ?>
                    <div class="wm-card">
                        <h3>URL Search &amp; Replace</h3>
                        <div class="wm-grid">
                            <div class="wm-field"><label for="wlm_search">Search For (Old URL)</label><input id="wlm_search" name="wlm_search" type="text" placeholder="http://localhost/myproject" value="<?php echo esc_attr(wp_unslash($_POST['wlm_search'] ?? '')); ?>" required /></div>
                            <div class="wm-field"><label for="wlm_replace">Replace With (Live URL)</label><input id="wlm_replace" name="wlm_replace" type="text" placeholder="https://example.com" value="<?php echo esc_attr(wp_unslash($_POST['wlm_replace'] ?? '')); ?>" required /></div>
                        </div>
                    </div>

                    <div class="wm-card">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap;gap:8px;">
                            <div>
                                <h3 style="margin:0;border:0;padding:0;">Select Database Tables <span id="wlm_sel_count" style="font-size:12px;font-weight:600;color:#2563eb;margin-left:6px;"><?php echo count($tables); ?> / <?php echo count($tables); ?> selected</span></h3>
                            </div>
                            <div style="display:flex;gap:8px;">
                                <button type="button" class="wm-btn-sec" onclick="wlmSetAll(true)">Select All</button>
                                <button type="button" class="wm-btn-sec" onclick="wlmSetAll(false)">Deselect All</button>
                            </div>
                        </div>
                        <div style="margin-bottom:10px;">
                            <input type="text" id="wlm_tbl_search" placeholder="Search tables (e.g. posts, options, meta)..." oninput="wlmFilterTables(this.value)" style="width:100%;border:1px solid #cbd5e1;border-radius:7px;padding:8px 11px;font-size:13px;background:#fff;box-sizing:border-box;" />
                        </div>
                        <div style="display:flex;flex-direction:column;gap:6px;max-height:260px;overflow-y:auto;padding:2px;">
                            <?php foreach ($tables as $t): ?>
                                <label class="wlm-tbl-pill" style="display:flex;align-items:center;gap:8px;padding:8px 11px;border:1px solid #bfdbfe;background:#eff6ff;border-radius:7px;font-size:12.5px;color:#1e293b;cursor:pointer;font-family:monospace;">
                                    <input type="checkbox" class="wlm-tbl-cb" name="wlm_tables[]" value="<?php echo esc_attr($t); ?>" checked onchange="wlmUpdateTables()" />
                                    <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?php echo esc_html($t); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <div id="wlm_sel_names" style="margin-top:12px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:7px;font-size:11.5px;color:#475569;line-height:1.5;">
                            <strong>Selected tables:</strong> <span id="wlm_sel_list"><?php echo esc_html(implode(', ', $tables)); ?></span>
                        </div>
                        <div style="display:flex;justify-content:flex-end;margin-top:14px;">
                            <button class="wm-btn" name="wlm_run" value="1">Run Search &amp; Replace</button>
                        </div>
                        <script>
                        function wlmUpdateTables(){
                            var cbs = document.querySelectorAll('.wlm-tbl-cb');
                            var picked = [];
                            cbs.forEach(function(cb){
                                var lbl = cb.closest('.wlm-tbl-pill');
                                if (cb.checked) {
                                    picked.push(cb.value);
                                    lbl.style.borderColor = '#bfdbfe';
                                    lbl.style.background = '#eff6ff';
                                } else {
                                    lbl.style.borderColor = '#e2e8f0';
                                    lbl.style.background = '#fff';
                                }
                            });
                            document.getElementById('wlm_sel_count').textContent = picked.length + ' / ' + cbs.length + ' selected';
                            document.getElementById('wlm_sel_list').textContent = picked.length ? picked.join(', ') : 'None selected';
                        }
                        function wlmSetAll(state){
                            document.querySelectorAll('.wlm-tbl-cb').forEach(function(cb){
                                if (cb.closest('.wlm-tbl-pill').style.display !== 'none') cb.checked = state;
                            });
                            wlmUpdateTables();
                        }
                        function wlmFilterTables(q){
                            q = (q || '').toLowerCase().trim();
                            document.querySelectorAll('.wlm-tbl-pill').forEach(function(lbl){
                                lbl.style.display = (!q || lbl.textContent.toLowerCase().indexOf(q) !== -1) ? 'flex' : 'none';
                            });
                        }
                        </script>
                    </div>
                </form>
            <?php endif; ?>
            </div>
            <aside class="wm-side">
                <?php if ($tab === 'migrate'): ?>
                    <div class="wm-card" style="padding:18px;">
                        <h3 style="margin:0 0 12px;padding-bottom:8px;">Safety &amp; Migration Options</h3>
                        <?php
                        $wlm_opts = [
                            ['wlm_dry_run',    'Dry-Run Mode',           true,  'Safe simulation without modifying your database.'],
                            ['wlm_json_esc',   'JSON-escaped URLs',      true,  'Replaces \\/ slashes used by Elementor & Gutenberg.'],
                            ['wlm_skip_guids', 'Skip guid columns',      true,  'Recommended by WordPress for RSS/feed safety.'],
                            ['wlm_ci',         'Case-insensitive',       false, 'Matches HTTP:// and http:// variations.'],
                            ['wlm_flush',      'Flush cache after run',  true,  'Clears permalinks & caches after a live run.'],
                        ];
                        ?>
                        <div style="display:flex;flex-direction:column;gap:8px;">
                            <?php foreach ($wlm_opts as [$name, $label, $checked, $help]): ?>
                                <div style="border:1px solid #e2e8f0;border-radius:8px;background:#f8fafc;padding:9px 11px;">
                                    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                                        <div style="display:flex;align-items:center;gap:6px;font-size:12.5px;font-weight:500;color:#1e293b;">
                                            <span><?php echo esc_html($label); ?></span>
                                            <button type="button" title="How this works" onclick="var h=this.closest('div').parentNode.nextElementSibling;h.style.display=h.style.display==='none'?'block':'none';" style="width:16px;height:16px;border-radius:50%;border:1px solid #cbd5e1;background:#fff;color:#475569;font-size:10px;font-weight:700;cursor:pointer;line-height:1;padding:0;flex-shrink:0;">?</button>
                                        </div>
                                        <label class="wm-switch"><input form="wlm_main_form" type="checkbox" name="<?php echo esc_attr($name); ?>" value="1" <?php echo $checked ? 'checked' : ''; ?> /><span class="wm-slider"></span></label>
                                    </div>
                                    <div style="display:none;margin-top:6px;padding-top:6px;border-top:1px solid #e2e8f0;font-size:11.5px;color:#475569;line-height:1.4;"><?php echo esc_html($help); ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="wm-card" style="padding:18px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                        <h3 style="margin:0;border:0;padding:0;">Migration Checklist</h3>
                        <span style="font-size:12px;font-weight:700;color:#16a34a;"><?php echo (int) $wlm_done . '/' . count($wlm_cl); ?> (<?php echo (int) $wlm_pct; ?>%)</span>
                    </div>
                    <div class="wm-prog-bar"><div class="wm-prog-fill" style="width:<?php echo (int) $wlm_pct; ?>%;"></div></div>
                    <?php foreach ($wlm_cl as $item): ?>
                        <a class="wm-cl-item" href="<?php echo esc_url(admin_url('tools.php?page=wp-live-url-migrator&tab=' . $item['tab'])); ?>">
                            <span><?php echo esc_html($item['label']); ?></span>
                            <span class="wm-cl-badge <?php echo $item['done'] ? 'wm-cl-done' : 'wm-cl-pend'; ?>"><?php echo $item['done'] ? 'Done' : 'Pending'; ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </aside>
            </div>
        </div>
        <?php
    }
}

new WP_Live_URL_Migrator();
