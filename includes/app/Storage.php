<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use the active InnoDB connection for transactions, savepoints and advisory locks.
namespace ACF_VF\App;
defined('ABSPATH') || exit;
require_once __DIR__ . '/WorkBudget.php';

/** InnoDB transactions, savepoints and post-commit application events. */
final class Storage {
    private static $depth = 0;
    private static $callbacks = [];
    private static $marks = [];
    private static $touched = [];
    private static $locks = [];
    private static array $verified_engines = [];
    private static ?string $engine_cache_request = null;
    public const VERSION = '3';

    public static function table(string $name): string {
        global $wpdb;
        if (!in_array($name, ['audit', 'jobs', 'unique', 'index'], true)) { throw new \InvalidArgumentException('Unknown platform table.'); }
        return $wpdb->prefix . 'vf_app_' . $name;
    }

    public static function install(): void {
        self::reset_engine_cache();
        if (get_option('acf_vf_app_storage_version') === self::VERSION) { return; }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $audit = self::table('audit'); $jobs = self::table('jobs'); $unique = self::table('unique');
        dbDelta("CREATE TABLE $audit (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            record_id bigint(20) unsigned NOT NULL,
            object_key varchar(20) NOT NULL,
            actor_id bigint(20) unsigned NOT NULL,
            source varchar(40) NOT NULL,
            event varchar(40) NOT NULL,
            before_data longtext NOT NULL,
            after_data longtext NOT NULL,
            created_at datetime NOT NULL,
            bytes int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY record_id (record_id),
            KEY actor_bytes (actor_id,bytes),
            KEY created_at (created_at)
        ) ENGINE=InnoDB $charset;");
        dbDelta("CREATE TABLE $jobs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            kind varchar(40) NOT NULL,
            payload longtext NOT NULL,
            status varchar(20) NOT NULL,
            attempts int NOT NULL DEFAULT 0,
            available_at datetime NOT NULL,
            locked_at datetime NULL,
            completed_at datetime NULL,
            last_error text NOT NULL,
            idempotency_key varchar(191) NULL,
            actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            payload_bytes int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY due_jobs (status,available_at),
            KEY actor_jobs (actor_id,status,payload_bytes),
            KEY terminal_jobs (status,completed_at)
        ) ENGINE=InnoDB $charset;");
        dbDelta("CREATE TABLE $unique (
            key_hash char(64) NOT NULL,
            object_key varchar(20) NOT NULL,
            record_id bigint(20) unsigned NOT NULL,
            field_key varchar(191) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (key_hash),
            KEY record_id (record_id)
        ) ENGINE=InnoDB $charset;");
        $index = self::table('index');
        dbDelta("CREATE TABLE $index (
            object_key varchar(20) NOT NULL,
            record_id bigint(20) unsigned NOT NULL,
            field_key varchar(191) NOT NULL,
            schema_revision char(64) NOT NULL,
            value_type varchar(12) NOT NULL,
            value_text longblob NOT NULL,
            value_number double NULL,
            value_hash char(64) NOT NULL,
            PRIMARY KEY  (object_key,record_id,field_key),
            KEY text_value (object_key,field_key,value_hash,record_id),
            KEY number_value (object_key,field_key,value_number,record_id),
            KEY text_prefix (object_key,field_key,value_text(191),record_id)
        ) ENGINE=InnoDB $charset;");
        foreach ([$audit, $jobs, $unique, $index] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) { throw new \RuntimeException('Platform storage installation failed.'); }
        }
        // Version 3 moves admission metadata out of JSON payloads and timestamps
        // terminal failures so quotas and retention never parse retained bodies.
        $migrations = [
            "UPDATE $jobs SET actor_id=CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload,'$._actor')),'0') AS UNSIGNED),payload_bytes=OCTET_LENGTH(payload) WHERE payload_bytes=0",
            "UPDATE $jobs SET completed_at=available_at WHERE status='failed' AND completed_at IS NULL",
            "UPDATE $audit SET bytes=OCTET_LENGTH(before_data)+OCTET_LENGTH(after_data) WHERE bytes=0",
        ];
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Internal migration literals interpolate only fixed site table names.
        foreach ($migrations as $sql) { if ($wpdb->query($sql) === false) { throw new \RuntimeException('Platform storage migration failed.'); } }
        update_option('acf_vf_app_storage_version', self::VERSION, false);
    }

    public static function reset_engine_cache(): void { self::$verified_engines = []; }

    /**
     * Begin an InnoDB transaction, or a savepoint when nested; pair with commit()/rollback().
     *
     * @return true|\WP_Error Transaction readiness, including required table engines and locks.
     */
    public static function begin() {
        global $wpdb;
        if (!self::$depth) {
            $request = WorkBudget::request_id();
            if (self::$engine_cache_request !== $request) {
                self::reset_engine_cache();
                self::$engine_cache_request = $request;
            }
            if (get_option('acf_vf_app_storage_version') !== self::VERSION) { self::install(); }
            $domain = self::lock_domain() . '|' . self::VERSION;
            if (!isset(self::$verified_engines[$domain])) {
                foreach ([$wpdb->options, $wpdb->posts, $wpdb->postmeta, self::table('unique'), self::table('audit'), self::table('jobs'), self::table('index')] as $table) {
                    $engine = $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table));
                    if (strtoupper((string) $engine) !== 'INNODB') { return new \WP_Error('storage_engine', 'Transactional InnoDB storage is required.', ['status' => 503]); }
                }
                self::$verified_engines[$domain] = true;
            }
        }
        if (!self::$depth && $wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false) { return new \WP_Error('storage_isolation', 'Read-committed transactions are required.', ['status' => 503]); }
        $started = self::$depth
            ? $wpdb->query($wpdb->prepare('SAVEPOINT vfa_%d', self::$depth))
            : $wpdb->query('START TRANSACTION');
        if ($started === false) { return new \WP_Error('storage_transaction', 'Could not start transaction.', ['status' => 503]); }
        self::$marks[] = count(self::$callbacks);
        self::$depth++;
        if (self::$depth === 1) {
            $locked = self::lock('configuration');
            if (is_wp_error($locked)) { self::rollback(); return $locked; }
        }
        return true;
    }

    public static function in_transaction(): bool { return self::$depth > 0; }

    /**
     * Named locks are server-wide, so their names bind the database and table prefix. Independent
     * sites sharing a server and prefix no longer contend; one site still shares one lock name.
     */
    public static function lock_domain(): string {
        global $wpdb;
        return (string) ($wpdb->dbname ?? (defined('DB_NAME') ? DB_NAME : '')) . '|' . $wpdb->prefix;
    }

    /**
     * Raw text WordPress has cached for an option, so callers can reuse a decoded copy while that text
     * is unchanged. Null means get_option() must decide: cold cache, installation or an active filter.
     */
    public static function option_text(string $name): ?string {
        if (wp_installing() || has_filter('pre_option') || has_filter('pre_option_' . $name) || has_filter('option_' . $name)) { return null; }
        $text = wp_load_alloptions()[$name] ?? wp_cache_get($name, 'options');
        return is_string($text) ? $text : null;
    }

    public static function touch(int $id): void { self::$touched[$id] = true; }

    public static function lock(string $name) {
        global $wpdb;
        $name = 'vfa_' . substr(hash('sha256', self::lock_domain() . $name), 0, 56);
        if (isset(self::$locks[$name])) { return true; }
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $name)) !== 1) {
            return new \WP_Error('record_busy', 'Record is being changed; retry the request.', ['status' => 409]);
        }
        self::$locks[$name] = true;
        return true;
    }

    /** Defer side effects until the outer commit; runs immediately when no transaction is open. */
    public static function after_commit(callable $callback): void {
        if (self::$depth) { self::$callbacks[] = $callback; }
        else { $callback(); }
    }

    public static function commit(): bool {
        global $wpdb;
        if (!self::$depth) { return false; }
        $depth = self::$depth - 1;
        $committed = $depth
            ? $wpdb->query($wpdb->prepare('RELEASE SAVEPOINT vfa_%d', $depth))
            : $wpdb->query('COMMIT');
        if ($committed === false) { self::rollback(); return false; }
        self::$depth = $depth;
        array_pop(self::$marks);
        if (!self::$depth) {
            $callbacks = self::$callbacks;
            self::$callbacks = [];
            self::finish();
            // Post-commit hooks may launch fresh transactions. Their failures cannot undo this commit.
            foreach ($callbacks as $callback) {
                try { $callback(); }
                catch (\Throwable $error) {
                    // The database commit already succeeded; do not misreport it as a failed write.
                    // Durable audit/outbox work belongs to the precommit persisted hooks.
                    try { do_action('acf_vf/app/operation_error', new \WP_Error('after_commit', 'A postcommit handler failed.'), 'after_commit', 0); }
                    catch (\Throwable $ignored) {
                        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Report only when even the production error hook fails.
                        error_log('ACF application postcommit handler failed.');
                    }
                }
            }
        }
        return true;
    }

    public static function rollback(): void {
        global $wpdb;
        if (!self::$depth) { return; }
        self::$depth--;
        if (self::$depth) { $wpdb->query($wpdb->prepare('ROLLBACK TO SAVEPOINT vfa_%d', self::$depth)); }
        else { $wpdb->query('ROLLBACK'); }
        $mark = array_pop(self::$marks);
        self::$callbacks = array_slice(self::$callbacks, 0, $mark);
        foreach (self::$touched as $id => $_) { Records::flush_cache((int) $id); }
        if (!self::$depth) { self::finish(); }
    }

    private static function finish(): void {
        global $wpdb;
        foreach (self::$locks as $name => $_) { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name)); }
        self::$locks = []; self::$touched = [];
    }
}
