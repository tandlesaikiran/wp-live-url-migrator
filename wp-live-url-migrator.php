<?php
/**
 * Plugin Name: WP Live URL Migrator — Serialization-Safe DB Search & Replace
 * Plugin URI:  https://github.com/tandlesaikiran/wp-live-url-migrator
 * Description: Safely replace localhost/staging URLs with live domain URLs across all WordPress database tables (including serialized PHP data, widgets, theme mods, Elementor/Divi JSON) with Dry-Run preview, case/protocol options, backup export, GUID safety, and cache flush.
 * Version:     1.0.0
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

define('WLM_VERSION', '1.0.0');

final class WP_Live_URL_Migrator {
    public function __construct() {
        if (is_admin()) {
            add_action('admin_menu', [$this, 'menu']);
            add_action('admin_post_wlm_export_json', [$this, 'export_backup']);
        }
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
        $history = (array) get_option('wlm_history', []);
        ?>
        <div class="wrap">
            <h1>WP Live URL Migrator <small style="font-size:13px;color:#64748b;">v<?php echo esc_html(WLM_VERSION); ?> — Serialization-Safe DB URL Replacement</small></h1>
            <p>Safely move your site from <code>http://localhost/mysite</code> to <code>https://livedomain.com</code> across all database tables, serialized PHP options, widgets, and Elementor/JSON fields.</p>

            <p><a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=wlm_export_json'), 'wlm_export_nonce')); ?>">Download JSON Database Backup First</a></p>

            <?php if ($result !== null): ?>
                <div class="notice <?php echo $result['dry_run'] ? 'notice-info' : 'notice-success'; ?>">
                    <p><strong><?php echo $result['dry_run'] ? 'Dry-Run Preview Complete:' : 'Live Migration Complete:'; ?></strong> Found/replaced <strong><?php echo esc_html($result['total']); ?></strong> occurrence(s).</p>
                </div>
                <?php if ($result['report']): ?>
                    <table class="widefat striped" style="max-width:760px;margin-bottom:20px;">
                        <thead><tr><th>Table</th><th>Rows Affected</th><th>Replacements</th></tr></thead>
                        <tbody>
                        <?php foreach ($result['report'] as $r): ?>
                            <tr><td><code><?php echo esc_html($r['table']); ?></code></td><td><?php echo esc_html($r['rows_changed']); ?></td><td><?php echo esc_html($r['replacements']); ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            <?php endif; ?>

            <form method="post">
                <?php wp_nonce_field('wlm_run_nonce'); ?>
                <table class="form-table">
                    <tr>
                        <th><label for="wlm_search">Search For (Old URL)</label></th>
                        <td><input id="wlm_search" name="wlm_search" type="text" class="regular-text" placeholder="http://localhost/myproject" value="<?php echo esc_attr(wp_unslash($_POST['wlm_search'] ?? '')); ?>" required /></td>
                    </tr>
                    <tr>
                        <th><label for="wlm_replace">Replace With (Live URL)</label></th>
                        <td><input id="wlm_replace" name="wlm_replace" type="text" class="regular-text" placeholder="https://example.com" value="<?php echo esc_attr(wp_unslash($_POST['wlm_replace'] ?? home_url())); ?>" required /></td>
                    </tr>
                    <tr>
                        <th>Options</th>
                        <td>
                            <label><input type="checkbox" name="wlm_dry_run" value="1" checked /> <strong>Dry-Run Mode</strong> (preview only, no DB changes)</label><br />
                            <label><input type="checkbox" name="wlm_json_esc" value="1" checked /> Also replace JSON-escaped URLs (<code>http:\/\/localhost</code>)</label><br />
                            <label><input type="checkbox" name="wlm_skip_guids" value="1" checked /> Skip <code>guid</code> columns (recommended by WordPress)</label><br />
                            <label><input type="checkbox" name="wlm_ci" value="1" /> Case-insensitive search</label><br />
                            <label><input type="checkbox" name="wlm_flush" value="1" checked /> Flush permalinks, object cache &amp; Elementor CSS after live run</label>
                        </td>
                    </tr>
                    <tr>
                        <th>Select Tables (<?php echo count($tables); ?>)</th>
                        <td>
                            <select name="wlm_tables[]" multiple size="10" style="min-width:340px;">
                                <?php foreach ($tables as $t): ?>
                                    <option value="<?php echo esc_attr($t); ?>" selected><?php echo esc_html($t); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">All WordPress &amp; custom plugin tables are selected by default.</p>
                        </td>
                    </tr>
                </table>
                <p><button class="button button-primary button-large" name="wlm_run" value="1">Run Search &amp; Replace</button></p>
            </form>

            <?php if ($history): ?>
                <h3>Recent Migration History</h3>
                <table class="widefat striped" style="max-width:860px;">
                    <thead><tr><th>Time</th><th>Mode</th><th>Search</th><th>Replace</th><th>Tables</th><th>Matches</th></tr></thead>
                    <tbody>
                    <?php foreach ($history as $h): ?>
                        <tr>
                            <td><?php echo esc_html($h['time']); ?></td>
                            <td><strong><?php echo esc_html($h['mode']); ?></strong></td>
                            <td><code><?php echo esc_html($h['search']); ?></code></td>
                            <td><code><?php echo esc_html($h['replace']); ?></code></td>
                            <td><?php echo esc_html($h['tables']); ?></td>
                            <td><?php echo esc_html($h['hits']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }
}

new WP_Live_URL_Migrator();
