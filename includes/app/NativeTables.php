<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and compare authoritative metadata and observation rows inside the same transaction.
namespace ACF_VF\App;
defined('ABSPATH') || exit;

/** Opt-in tables reuse existing ACF identities without adopting the post type. */
final class NativeTables {
    private static $hooked = [];
    private static array $observing = [];
    private static array $failed_observation = [];
    private static ?string $failure_request = null;
    private static array $column_records = [];
    private static ?string $column_request = null;
    private static ?string $request_token = null;
    private const OBSERVATION = "_vf_native_observation";
    private const PENDING = "_vf_native_pending_";
    private static $bulk_meta = [];
    /** @var array{0:string,1:array}|null Stored option text and the configuration decoded from it. */
    private static ?array $decoded = null;
    /** @var array<string,array{0:array,1:array}> Inputs and resulting definition by post type. */
    private static array $definitions = [];
    /** @var array{0:array,1:array}|null ACF state and the field groups resolved from it, by post type. */
    private static ?array $groups = null;
    private static int $settled = 0;
    public static function boot(): void {
        foreach (array_keys(self::stored()) as $object) { self::register_hooks((string)$object); }
        add_action('registered_post_type',[self::class,'register_hooks'],50);
        add_action('add_post_meta',static function($id,$key,$value): void { self::changing_meta(null,$id,$key,$value); },PHP_INT_MIN,3);
        foreach (['update_post_meta','delete_post_meta'] as $event) { add_action($event,[self::class,'changing_meta'],PHP_INT_MIN,4); }
        foreach (['added_post_meta','updated_post_meta','deleted_post_meta'] as $event) { add_action($event,[self::class,'changed_meta'],PHP_INT_MIN,4); }
        add_action('pre_post_update',[self::class,'changing_post'],PHP_INT_MIN,2);
        add_filter('wp_insert_post_data',[self::class,'inserting_post'],PHP_INT_MAX,4);
        add_action('clean_object_term_cache',[self::class,'cleaned_terms'],PHP_INT_MIN,2);
        add_action('clean_post_cache',[self::class,'cleaned_post'],PHP_INT_MIN,2);
        add_action('before_delete_post',[self::class,'deleting_post'],PHP_INT_MIN,2);
        add_action('post_updated',[self::class,'updated_post'],PHP_INT_MIN,3);
        add_action('attachment_updated',[self::class,'changed_post'],PHP_INT_MIN,3);
        add_action('transition_post_status',[self::class,'transitioning_post'],PHP_INT_MIN,3);
        add_action('wp_insert_post',[self::class,'inserted_post'],PHP_INT_MIN,3);
        add_action('deleted_post',[self::class,'deleted_post'],PHP_INT_MIN,2);
        foreach (['record_saved','record_deleted'] as $event) {
            add_action('acf_vf/app/'.$event,static function(array $record): void { unset(self::$column_records[$record['id']]); },PHP_INT_MIN);
        }
        add_action('acf_vf/settings_sections',[self::class,'settings_section'],20);
        add_action('admin_init',static function (): void {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only redirect for the legacy settings URL; POST requests stay on their nonce-checked path.
            if (!is_string($_GET['page']??null) || wp_unslash($_GET['page'])!=='validated-field-tables' || !current_user_can('manage_options') || isset($_POST['vf_native_table_nonce'])) { return; }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only destination parameter.
            $object=is_string($_GET['object']??null)?sanitize_key(wp_unslash($_GET['object'])):'';
            wp_safe_redirect(add_query_arg(['page'=>'acf-validated-field','object'=>$object],admin_url('options-general.php')).'#vf-wordpress-tables'); exit;
        });
    }
    private static function stored(): array {
        $text=Storage::option_text('acf_vf_native_tables');
        if ($text!==null && self::$decoded && self::$decoded[0]===$text) { return self::$decoded[1]; }
        $value=get_option('acf_vf_native_tables',[]);
        $value=is_array($value)?$value:[];
        self::$decoded=$text===null?null:[$text,$value];
        return $value;
    }
    public static function enabled(string $object): bool { return isset(self::stored()[$object]) && !isset(Schema::objects()[$object]); }
    public static function objects(): array {
        $result=[];
        foreach (array_keys(self::stored()) as $object) { $definition=self::definition((string)$object); if ($definition) { $result[$object]=$definition; } }
        return $result;
    }
    public static function definition(string $object): ?array {
        if (!self::enabled($object) || !function_exists('acf_get_field')) { return null; }
        $type=get_post_type_object($object); $config=self::stored()[$object];
        if (!$type || !is_array($config) || !is_array($config['fields']??null)) { return null; }
        // ACF returns stored fields and groups unchanged until they are edited, so an unchanged
        // selection reuses its definition instead of matching and hashing every field again.
        $resolved=[];
        foreach ($config['fields'] as $key) {
            $field=is_string($key)?acf_get_field($key):false;
            if (!$field) { return null; }
            $resolved[]=$field;
        }
        $groups=$resolved?self::groups($object):[];
        $inputs=[$config,$resolved,$groups,$type->labels->name,$type->labels->singular_name,(bool)$type->public];
        if (isset(self::$definitions[$object]) && self::$definitions[$object][0]===$inputs) { return self::$definitions[$object][1]; }
        $fields=[];
        foreach ($resolved as $field) {
            if (!self::applicable($field,$object,$groups) || !is_string($field['name']??null) || !self::field_name($field['name']) || isset($fields[$field['name']])) { return null; }
            $fields[$field['name']]=$field;
        }
        $definition=['slug'=>$object,'label'=>$type->labels->name,'singular'=>$type->labels->singular_name,'fields'=>$fields,'native_table'=>true,'existing'=>true,'public'=>(bool)$type->public,'access'=>[],'rules'=>[],'relationships'=>[],'automation'=>[],'layout'=>[],'record_types'=>[]];
        if (($config['allow_unique_probe']??false)===true) { $definition['allow_unique_probe']=true; }
        $definition['_revision']=hash('sha256',(string)wp_json_encode(['observed-state-v1',$config,$fields]));
        self::$definitions[$object]=[$inputs,$definition];
        return $definition;
    }
    /** Field groups matching a post type, resolved again whenever ACF's own group state changes. */
    private static function groups(string $object): array {
        $state=self::group_state();
        if ($state['ids']!==false && self::$groups && self::$groups[0]===$state && isset(self::$groups[1][$object])) { return self::$groups[1][$object]; }
        $groups=acf_get_field_groups(['post_type'=>$object]);
        // Resolving may itself fill ACF's stores, so remember the state it left behind.
        $state=self::group_state();
        $known=self::$groups && self::$groups[0]===$state?self::$groups[1]:[];
        self::$groups=[$state,[$object=>$groups]+$known];
        return $groups;
    }
    private static function group_state(): array {
        $key=acf_cache_key('acf_get_field_group_posts');
        return ['request'=>WorkBudget::request_id(),'site'=>get_current_blog_id(),'user'=>get_current_user_id(),'key'=>$key,'ids'=>wp_cache_get($key,'acf'),'local'=>acf_get_local_store('groups')->get(),'loaded'=>acf_get_store('field-groups')->get()];
    }
    private static function applicable(array $field,string $object,array $groups): bool {
        $parent=$field['parent']??'';
        if (!is_string($parent) && !is_int($parent)) { return false; }
        $parent=(string)$parent;
        foreach ($groups as $group) {
            if (($group['key']??'')!==$parent && (string)($group['ID']??'')!==$parent) { continue; }
            // A table field must apply to the entire post type, not a conditional subset.
            foreach ($group['location']??[] as $or) {
                if (count($or)===1 && ($or[0]['param']??'')==='post_type' && ($or[0]['operator']??'')==='==' && ($or[0]['value']??'')===$object) { return true; }
            }
        }
        return false;
    }
    /**
     * Opt an existing post type into tables without replacing its native editor or visibility.
     *
     * @param string[] $keys One to 49 distinct top-level ACF field keys applicable to the post type.
     * @return array|\WP_Error Table definition; configuration requires manage_options.
     */
    public static function configure(string $object,array $keys,?bool $allow_unique_probe=null) {
        if (!current_user_can('manage_options')) { return Rest::error('native_tables_forbidden','Table configuration requires administrator access.',403); }
        $type=get_post_type_object($object);
        if (!$type || !$type->show_ui || in_array($object,['attachment','revision','nav_menu_item'],true) || isset(Schema::objects()[$object]) || !Rest::is_list($keys) || !$keys || count($keys)>49 || count(array_unique($keys,SORT_REGULAR))!==count($keys)) { return Rest::error('native_tables_definition','Select an existing post type and 1–49 distinct ACF fields.'); }
        $names=[]; $groups=self::groups($object);
        foreach ($keys as $key) {
            $field=is_string($key)?acf_get_field($key):false;
            if (!$field || !self::applicable($field,$object,$groups) || !self::field_name((string)($field['name']??''))) { return Rest::error('native_tables_field','Choose top-level ACF fields that apply to this entire post type.'); }
            if (isset($names[$field['name']])) { return Rest::error('native_tables_field','Table field names must be unique.'); }
            $names[$field['name']]=true;
        }
        $definition=['fields'=>$keys];
        if ($allow_unique_probe!==null) { $definition['allow_unique_probe']=$allow_unique_probe; }
        $written=self::persist($object,$definition);
        if (is_wp_error($written)) { return $written; }
        $definition=self::definition($object);
        if (!$definition) { return Rest::error('native_tables_definition','Field names must be unique.'); }
        self::register_hooks($object);
        return $definition;
    }
    public static function remove(string $object) {
        if (!current_user_can('manage_options')) { return Rest::error('native_tables_forbidden','Table configuration requires administrator access.',403); }
        return self::persist($object,null);
    }
    private static function persist(string $object,?array $definition) {
        $begin=Storage::begin(); if (is_wp_error($begin)) { return $begin; }
        try {
            $lock=Storage::lock('native-table-configuration'); if (is_wp_error($lock)) { Storage::rollback(); return $lock; }
            global $wpdb;
            $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",'acf_vf_native_tables'));
            if ($wpdb->last_error) { throw new \RuntimeException('Native table configuration could not be read.'); }
            $stored=maybe_unserialize($raw);
            $stored=is_array($stored)?$stored:[]; $next=$stored;
            if ($definition===null) { unset($next[$object]); }
            else {
                $allow_unique_probe=$definition['allow_unique_probe']??$stored[$object]['allow_unique_probe']??false;
                unset($definition['allow_unique_probe']);
                if ($allow_unique_probe===true) { $definition['allow_unique_probe']=true; }
                $next[$object]=$definition;
            }
            if ($next!==$stored) {
                $lock=Storage::lock('index:'.$object); if (is_wp_error($lock)) { Storage::rollback(); return $lock; }
                // Readiness belongs to this enablement lifecycle, even when A -> B
                // -> A restores the same field hash. Rebuild from authoritative data.
                if ($wpdb->delete(Storage::table('index'),['object_key'=>$object,'record_id'=>0])===false) { throw new \RuntimeException('Native table index readiness could not be reset.'); }
            }
            // Read under the shared lock so separate post types do not overwrite each other.
            wp_cache_delete('acf_vf_native_tables','options'); wp_cache_delete('alloptions','options'); wp_cache_delete('notoptions','options');
            if ($next!==$stored && !update_option('acf_vf_native_tables',$next,false)) { Storage::rollback(); return Rest::error('native_tables_storage','Table settings could not be saved.',503); }
            if (!Storage::commit()) {
                wp_cache_delete('acf_vf_native_tables','options'); wp_cache_delete('alloptions','options'); wp_cache_delete('notoptions','options');
                return Rest::error('native_tables_storage','Table settings could not be committed.',503);
            }
            return true;
        } catch (\Throwable $error) {
            Storage::rollback(); wp_cache_delete('acf_vf_native_tables','options'); wp_cache_delete('alloptions','options'); wp_cache_delete('notoptions','options');
            return Rest::error('native_tables_storage','Table settings could not be saved.',503);
        }
    }
    public static function assert_current(string $object) {
        global $wpdb;
        $cached=self::stored(); $stored=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",'acf_vf_native_tables'));
        $raw=is_string($stored) && $stored===Storage::option_text('acf_vf_native_tables')?$cached:maybe_unserialize($stored);
        return is_array($raw) && isset($raw[$object],$cached[$object]) && $raw===$cached && self::definition($object) ? true : Rest::error('schema_conflict','Table configuration changed. Reload and retry.',409);
    }
    /** Retain the native list's author, taxonomy, search and date constraints. */
    public static function query(string $object,array $args,\WP_Query $native) {
        $vars=$native->query_vars;
        $vars=array_replace($vars,['post_type'=>$object,'fields'=>'ids','posts_per_page'=>10001,'paged'=>1,'offset'=>0,'orderby'=>'ID','order'=>'ASC','no_found_rows'=>true,'nopaging'=>false]);
        // Lists calls this while its own recursion guard is active.
        $candidates=new \WP_Query($vars);
        if (count($candidates->posts)>10000) { return Rest::error('query_capacity','Native table selection exceeds 10,000 records. Narrow the query.',413); }
        $ids=array_map('intval',$candidates->posts);
        $restrict=static function (array $query_args,string $type) use($object,$ids): array {
            if ($type!==$object) { return $query_args; }
            $query_args['post__in']=isset($query_args['post__in'])?array_values(array_intersect($query_args['post__in'],$ids)):$ids;
            $query_args['post__in']=$query_args['post__in']?:[0];
            return $query_args;
        };
        add_filter('acf_vf/app/query_post_args',$restrict,10,2);
        try {
            // Native search already applied its own WordPress content semantics.
            unset($args['search']);
            return Query::list_page($object,$args,self::statuses(true));
        } finally { remove_filter('acf_vf/app/query_post_args',$restrict,10); }
    }
    /** Core chooses native list IDs; internal statuses are only eligible in that trusted context. */
    public static function statuses(bool $native_list=false): array {
        return array_values(get_post_stati($native_list?[]:['internal'=>false]));
    }
    /** A record-local journal; never enumerate records to make a query eligible. */
    private static function core(array $post): array {
        return array_map(static function($key) use($post): string { return (string)($post[$key]??''); },['post_type','post_title','post_status','post_content']);
    }
    private static function raw_post(int $id): ?array {
        global $wpdb;
        $row=$wpdb->get_row($wpdb->prepare("SELECT ID,post_type,post_title,post_status,post_content FROM {$wpdb->posts} WHERE ID=%d",$id),ARRAY_A);
        if ($wpdb->last_error) { throw new \RuntimeException('Native observation could not be read.'); }
        return $row?:null;
    }
    private static function raw_meta(int $id,string $key): ?array {
        global $wpdb;
        $value=$wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s ORDER BY meta_id LIMIT 1",$id,$key));
        if ($wpdb->last_error) { throw new \RuntimeException('Native observation could not be read.'); }
        return $value===null?null:json_decode($value,true);
    }
    private static function internal_key(string $key): bool {
        return $key==='_vf_app_version' || $key===self::OBSERVATION || strpos($key,self::PENDING)===0;
    }
    private static function field_name(string $name): bool {
        return (bool)preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$name) && !in_array($name,['id','object','title','status','version'],true) && !self::internal_key('_'.$name);
    }
    private static function selected(string $object,string $key): bool {
        if (self::internal_key($key)) { return false; }
        foreach (Schema::fields($object) as $name=>$field) {
            if ($key===$name || $key==='_'.$name || strpos($key,$name.'_')===0 || strpos($key,'_'.$name.'_')===0) { return true; }
        }
        return false;
    }
    /** Skip reading a post for metadata that no native table selects. */
    private static function selected_anywhere(string $key): bool {
        foreach (array_keys(self::stored()) as $object) { if (self::enabled((string)$object) && self::selected((string)$object,$key)) { return true; } }
        return false;
    }
    private static function signature(int $id,array $post,string $scope): string {
        global $wpdb;
        $clauses=[]; $args=[$id,'_vf_app_version',self::OBSERVATION,$wpdb->esc_like(self::PENDING).'%'];
        foreach (Schema::fields($scope) as $name=>$field) {
            $clauses[]='(meta_key=%s OR meta_key=%s OR meta_key LIKE %s OR meta_key LIKE %s)';
            array_push($args,$name,'_'.$name,$wpdb->esc_like($name.'_').'%',$wpdb->esc_like('_'.$name.'_').'%');
        }
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed placeholder templates form the clauses; metadata keys are prepared.
        $rows=$clauses?$wpdb->get_results($wpdb->prepare("SELECT meta_key,SHA2(meta_value,256) AS digest FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key NOT IN (%s,%s) AND meta_key NOT LIKE %s AND (".implode(' OR ',$clauses).') ORDER BY meta_key,meta_id LIMIT 10001',$args),ARRAY_A):[];
        if ($wpdb->last_error || count($rows)>10000) { throw new \RuntimeException('Native observation exceeds its storage capacity.'); }
        $terms = $wpdb->get_col($wpdb->prepare("SELECT term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id=%d ORDER BY term_taxonomy_id LIMIT 10001", $id));
        if ($wpdb->last_error || count($terms)>10000) { throw new \RuntimeException('Native taxonomy observation exceeds its storage capacity.'); }
        // Charge the observed rows to the request allowance. Exhaustion latches, so an enclosing
        // application read fails at its next charge while core WordPress writes are not interrupted.
        WorkBudget::consume(2+intdiv(count($rows)+count($terms),25));
        return hash('sha256',(string)wp_json_encode([self::core($post),$rows,$terms]));
    }
    private static function checked($result): void { if ($result===false) { throw new \RuntimeException('Native observation could not be persisted.'); } }
    private static function commit(bool &$active): void {
        $committed=Storage::commit(); $active=false;
        // Storage already rolls back this savepoint when COMMIT/RELEASE fails.
        if (!$committed) { throw new \RuntimeException('Native observation commit failed.'); }
    }
    private static function journal(int $id,array $state): void {
        global $wpdb;
        self::checked($wpdb->delete($wpdb->postmeta,['post_id'=>$id,'meta_key'=>self::OBSERVATION]));
        self::checked($wpdb->insert($wpdb->postmeta,['post_id'=>$id,'meta_key'=>self::OBSERVATION,'meta_value'=>wp_json_encode($state)]));
        wp_cache_delete($id,'post_meta');
    }
    private static function invalidate(string $object): void {
        global $wpdb;
        $lock=Storage::lock('index:'.$object); if (is_wp_error($lock)) { throw new \RuntimeException('Native index lock unavailable.'); }
        self::checked($wpdb->delete(Storage::table('index'),['object_key'=>$object,'record_id'=>0]));
        $name='acf_vf_native_generation_'.$object;
        self::checked($wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",$name,bin2hex(random_bytes(16)))));
        wp_cache_delete($name,'options');
    }
    private static ?string $token_request = null;
    /** A persistent worker ends the previous logical request's lease before any lease decision. */
    private static function rotate_token(): void {
        if (self::$request_token!==null && self::$token_request!==WorkBudget::request_id()) { self::release_token(); }
    }
    private static function token(): string {
        global $wpdb;
        self::rotate_token();
        if (self::$request_token===null) {
            // The token names the lock domain that granted it, so a lease cannot be confirmed
            // released by asking a different server or routed connection.
            $token='vfn_'.self::domain().'_'.substr(hash('sha256',$wpdb->prefix.random_bytes(32)),0,42);
            if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$token))!==1) { throw new \RuntimeException('Native observation lease unavailable.'); }
            // Deliberately connection-scoped, unlike Storage transaction locks.
            self::$request_token=$token; self::$token_request=WorkBudget::request_id();
            register_shutdown_function([self::class,'release_token']);
        }
        return self::$request_token;
    }
    /** End this request's lease at teardown so interrupted bulk markers become recoverable. */
    public static function release_token(): void {
        global $wpdb;
        if (self::$request_token===null) { return; }
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',self::$request_token));
        self::$request_token=null; self::$token_request=null;
    }
    private static function domain(): string {
        global $wpdb;
        return substr(hash('sha256',(string)$wpdb->get_var("SELECT CONCAT_WS(':',@@hostname,@@port,@@server_id)").'|'.Storage::lock_domain()),0,16);
    }
    /** A lease is treated as live unless its own lock domain reports it free. */
    private static function lease_active(string $token): bool {
        global $wpdb;
        // This process's own lock from an earlier request must not look like live work.
        self::rotate_token();
        if ($token==='') { return true; }
        if (preg_match('/^vfn_([a-f0-9]{16})_/',$token,$matches) && !hash_equals($matches[1],self::domain())) { return true; }
        return $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$token))!==null;
    }
    private static function affected(array &$objects,$object): void {
        if (is_string($object) && self::enabled($object)) { $objects[$object]=true; }
    }

    private static function reset_failures_for_request(): void {
        $request=WorkBudget::request_id();
        if (self::$failure_request!==$request) {
            self::$failure_request=$request;
            self::$failed_observation=[];
        }
    }

    private static function invalidate_after_failure(string $object): void {
        global $wpdb;
        self::reset_failures_for_request();
        self::$failed_observation[$object]=true;
        try { $wpdb->delete(Storage::table('index'),['object_key'=>$object,'record_id'=>0]); }
        catch (\Throwable $ignored) {} // The failed index remains ineligible in this request.
    }

    private static function hook_failure(\RuntimeException $error,?array $objects,?int $id=null): void {
        // Application writes must roll back if their native projection cannot be maintained.
        if (Storage::in_transaction() || Records::is_writing($id)) { throw $error; }
        // When the initial post read fails, its configured type may be unknown.
        foreach (array_unique($objects??array_keys(self::stored())) as $object) {
            if (is_string($object) && self::enabled($object)) { self::invalidate_after_failure($object); }
        }
    }

    private static function observe_hook(int $id,?array $before,?string $scope,bool $creation,array $post): void {
        try { self::observe($id,$before,$scope,$creation,$post); }
        catch (\RuntimeException $error) { self::hook_failure($error,[$before['post_type']??null,$post['post_type']??null],$id); }
    }
    /** Reconcile durable state before a Records write acquires its exact-ID guard. */
    public static function observe(int $id,?array $before=null,?string $scope=null,bool $creation=false,?array $context=null): void {
        if ($id<1 || isset(self::$observing[$id])) { return; }
        unset(self::$column_records[$id]);
        // Without a native table there is no projection to maintain, so ordinary writes stay untouched.
        if (!self::stored()) { return; }
        global $wpdb;
        self::$observing[$id]=true; $begun=false; $post=null; $affected=[];
        try {
            // Notification identities are recovery context, not a persisted-state
            // baseline. Cache notifications can carry a pre-write post snapshot.
            foreach ([$scope,$before['post_type']??null,$context['post_type']??null] as $object) { self::affected($affected,$object); }
            $post=self::raw_post($id); if (!$post) { return; }
            self::affected($affected,$post['post_type']);
            $scope=$scope??(isset($affected[$post['post_type']])?$post['post_type']:null);
            $known=self::raw_meta($id,self::OBSERVATION);
            self::affected($affected,$known['scope']??null);
            $scope=$scope??($known['scope']??'');
            if (!$scope || !self::definition($scope)) { return; }
            if (!self::enabled($post['post_type']) && !$before && (!$known || ($known['core'][0]??'')===$post['post_type'])) { return; }
            if ($known && self::unchanged($id,$post,$known,$scope)) { return; }
            $begin=Storage::begin(); if (is_wp_error($begin)) { throw new \RuntimeException('Native observation transaction unavailable.'); } $begun=true;
            $lock=Storage::lock('record:'.$id); if (is_wp_error($lock)) { throw new \RuntimeException('Native observation lock unavailable.'); }
            // Read again under the platform lock. No PHP memo survives rollback.
            $post=self::raw_post($id);
            if ($post) { self::affected($affected,$post['post_type']); }
            $known=self::raw_meta($id,self::OBSERVATION);
            self::affected($affected,$known['scope']??null);
            if (!$post) { self::commit($begun); return; }
            $revision=self::definition($scope)['_revision'];
            $signature=self::signature($id,$post,$scope); $core=self::core($post);
            $baseline=$known;
            if (!$baseline && $before) { $baseline=['signature'=>self::signature($id,$before,$scope),'core'=>self::core($before),'revision'=>$revision]; }
            $changed=$baseline && (($baseline['core'][0]??'')!==$core[0] || (($baseline['revision']??'')===$revision && $baseline['signature']!==$signature));
            $owned=Records::is_writing($id);
            if ($changed && !$owned && !$creation) {
                if ($wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_vf_app_version' LIMIT 1",$id))===null) { self::checked($wpdb->insert($wpdb->postmeta,['post_id'=>$id,'meta_key'=>'_vf_app_version','meta_value'=>'0'])); }
                self::checked($wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value=CAST(meta_value AS UNSIGNED)+1 WHERE post_id=%d AND meta_key='_vf_app_version'",$id)));
                wp_cache_delete($id,'post_meta');
                foreach (array_unique([$baseline['core'][0]??'', $core[0]]) as $object) { if (self::enabled($object)) { self::invalidate($object); } }
            } elseif ($creation && !$known && !$owned) { self::invalidate($scope); }
            if (!$known || $known['signature']!==$signature || ($known['revision']??'')!==$revision || ($known['scope']??'')!==$scope) { self::journal($id,['scope'=>$scope,'revision'=>$revision,'signature'=>$signature,'core'=>$core]); }
            // A core intent is settled only by its own expected persisted core state.
            $pending=$wpdb->get_results($wpdb->prepare("SELECT meta_id,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key LIKE %s LIMIT 101",$id,$wpdb->esc_like(self::PENDING).'%'),ARRAY_A);
            if ($wpdb->last_error || count($pending)>100) { throw new \RuntimeException('Native pending capacity exceeded.'); }
            foreach ($pending as $row) { $intent=json_decode($row['meta_value'],true); if (($intent['kind']??'')==='core' && ($intent['expected']??'')===hash('sha256',(string)wp_json_encode($core))) { self::checked($wpdb->delete($wpdb->postmeta,['meta_id'=>$row['meta_id']])); } }
            self::commit($begun);
        } catch (\Throwable $error) {
            if ($begun) { try { Storage::rollback(); } catch (\Throwable $rollback_error) {} }
            // Core may already have committed (notably wp_publish_post). A failed
            // journal transaction must not restore old completed readiness.
            if (!Records::is_writing($id) && $affected) {
                // Only a successful raw read supplies an expected persisted state.
                // Context-only recovery stays pending until explicit acknowledgement.
                $intent=$post?['kind'=>'core','expected'=>hash('sha256',(string)wp_json_encode(self::core($post)))]:['kind'=>'observation'];
                try { self::fence($id,array_keys($affected),$intent); }
                catch (\Throwable $fence_error) {
                    // A failed INSERT must not undo a successful readiness DELETE
                    // merely because both shared the failed fence's transaction.
                    // This remains part of an enclosing caller transaction, if any.
                    foreach (array_keys($affected) as $object) {
                        self::invalidate_after_failure($object);
                    }
                }
            }
            throw $error;
        }
        finally { unset(self::$observing[$id]); }
    }
    /** A matching journal entry with no pending write needs neither a transaction nor locks. */
    private static function unchanged(int $id,array $post,array $known,string $scope): bool {
        global $wpdb;
        if (($known['scope']??'')!==$scope || ($known['revision']??'')!==self::definition($scope)['_revision'] || ($known['core']??null)!==self::core($post)) { return false; }
        $pending=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key LIKE %s LIMIT 1",$id,$wpdb->esc_like(self::PENDING).'%'));
        if ($wpdb->last_error) { throw new \RuntimeException('Native pending state could not be read.'); }
        return $pending===null && ($known['signature']??'')===self::signature($id,$post,$scope);
    }
    private static function fence(int $id,array $objects,array $intent): void {
        global $wpdb;
        $begin=Storage::begin(); if (is_wp_error($begin)) { throw new \RuntimeException('Native barrier unavailable.'); } $active=true;
        try {
            $lock=Storage::lock('record:'.$id); if (is_wp_error($lock)) { throw new \RuntimeException('Native barrier lock unavailable.'); }
            $intent['token']=self::token();
            $count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key LIKE %s",$id,$wpdb->esc_like(self::PENDING).'%'));
            if ($wpdb->last_error || $count+count($objects)>100) { throw new \RuntimeException('Native pending capacity exceeded.'); }
            foreach (array_unique($objects) as $object) {
                if (!self::enabled($object)) { continue; }
                self::invalidate($object);
                self::checked($wpdb->insert($wpdb->postmeta,['post_id'=>$id,'meta_key'=>self::PENDING.$object,'meta_value'=>wp_json_encode($intent)]));
            }
            wp_cache_delete($id,'post_meta');
            self::commit($active);
        } catch (\Throwable $error) { if ($active) { Storage::rollback(); } throw $error; }
    }
    public static function changing_post(int $id,array $data): void {
        if (!self::stored()) { return; }
        $objects=null;
        try {
            $before=self::raw_post($id); if (!$before) { return; }
            $after=array_replace($before,$data); $objects=array_values(array_filter(array_unique([$before['post_type'],$after['post_type']]),[self::class,'enabled']));
            if (!$objects) { return; }
            self::observe($id,$before,$objects[0]);
            if (Records::is_writing($id) || self::core($before)===self::core($after)) { return; }
            self::fence($id,$objects,['kind'=>'core','expected'=>hash('sha256',(string)wp_json_encode(self::core($after)))]);
        } catch (\RuntimeException $error) { self::hook_failure($error,$objects,$id); }
    }
    public static function inserting_post(array $data,array $postarr,array $original,bool $update): array {
        if ($update || !self::enabled((string)$data['post_type'])) { return $data; }
        global $wpdb;
        $object=(string)$data['post_type'];
        $active=false;
        try {
            $name='acf_vf_native_insert_'.$object.'_'.bin2hex(random_bytes(12));
            $begin=Storage::begin(); if (is_wp_error($begin)) { throw new \RuntimeException('Native insert barrier unavailable.'); } $active=true;
            $count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",$wpdb->esc_like('acf_vf_native_insert_'.$object.'_').'%'));
            if ($wpdb->last_error || $count>=100) { throw new \RuntimeException('Native insert capacity exceeded.'); }
            self::invalidate($object);
            self::checked($wpdb->insert($wpdb->options,['option_name'=>$name,'option_value'=>wp_json_encode(['token'=>self::token(),'expected'=>hash('sha256',(string)wp_json_encode(self::core(wp_unslash($data))))]),'autoload'=>'no']));
            self::commit($active);
        } catch (\Throwable $error) {
            if ($active) { Storage::rollback(); }
            if (!$error instanceof \RuntimeException) { throw $error; }
            self::hook_failure($error,[$object]);
        }
        return $data;
    }
    public static function changing_meta($meta_id,$id,$key,$value=null): void {
        if (!(int)$id) { self::bulk_metadata((string)$key, false); return; }
        $id=(int)$id; $post=null;
        if (!self::selected_anywhere((string)$key)) { return; }
        try {
            $post=self::raw_post($id);
            if (!$post || !self::enabled($post['post_type']) || !self::selected($post['post_type'],(string)$key)) { return; }
            self::observe($id);
            if (!Records::is_writing($id)) { self::fence($id,[$post['post_type']],['kind'=>'meta','event'=>current_filter(),'key'=>$key,'value'=>hash('sha256',serialize($value))]); }
        } catch (\RuntimeException $error) { self::hook_failure($error,$post?[$post['post_type']]:null,$id); }
    }
    public static function changed_meta($meta_id,$id,$key,$value=null): void {
        if (!(int)$id) { self::bulk_metadata((string)$key, true); return; }
        if (!self::selected_anywhere((string)$key)) { return; }
        global $wpdb;
        $id=(int)$id; $post=null;
        try {
            $post=self::raw_post($id);
            if (!$post || !self::enabled($post['post_type']) || !self::selected($post['post_type'],(string)$key)) { return; }
            self::observe($id);
            $event=['added_post_meta'=>'add_post_meta','updated_post_meta'=>'update_post_meta','deleted_post_meta'=>'delete_post_meta'][current_filter()]??'';
            $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_id,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s LIMIT 101",$id,self::PENDING.$post['post_type']),ARRAY_A);
            if ($wpdb->last_error || count($rows)>100) { throw new \RuntimeException('Native pending capacity exceeded.'); }
            // The post-action acknowledges completion, including a genuine SQL no-op.
            foreach (array_reverse($rows) as $row) { $intent=json_decode($row['meta_value'],true); if (($intent['token']??'')===self::$request_token && ($intent['event']??'')===$event && ($intent['key']??'')===$key && ($intent['value']??'')===hash('sha256',serialize($value))) { self::checked($wpdb->delete($wpdb->postmeta,['meta_id'=>$row['meta_id']])); break; } }
            wp_cache_delete($id,'post_meta');
        } catch (\RuntimeException $error) { self::hook_failure($error,$post?[$post['post_type']]:null,$id); }
    }
    public static function cleaned_terms($ids,string $object): void {
        $ids=(array)$ids;
        if (count($ids)>50) { return; } // Public single-record core mutations use one ID.
        foreach ($ids as $id) { if ((int)$id===self::$settled) { continue; } self::observe_hook((int)$id,null,null,false,['post_type'=>$object]); }
    }

    /** A delete-all notification has no record ID; fence every selected native projection. */
    private static function bulk_metadata(string $key, bool $completed): void {
        global $wpdb;
        if ($completed && empty(self::$bulk_meta[$key])) { return; }
        // Each start pushes one frame (possibly empty) and each completion pops its own frame.
        $objects = $completed ? array_pop(self::$bulk_meta[$key]) : [];
        if ($completed && !self::$bulk_meta[$key]) { unset(self::$bulk_meta[$key]); }
        if (!$completed) {
            foreach (array_keys(self::stored()) as $object) {
                if (self::enabled($object) && self::selected($object, $key)) {
                    $objects[$object] = 'acf_vf_native_insert_'.$object.'_bulk_'.bin2hex(random_bytes(12));
                }
            }
        }
        if (!$objects) { if (!$completed) { self::$bulk_meta[$key][] = []; } return; }
        $active = false;
        try {
            $begin = Storage::begin(); if (is_wp_error($begin)) { throw new \RuntimeException('Native bulk metadata barrier unavailable.'); }
            $active = true;
            foreach ($objects as $object=>$name) {
                self::invalidate($object);
                if ($completed) { self::checked($wpdb->delete($wpdb->options, ['option_name'=>$name])); }
                else { self::checked($wpdb->insert($wpdb->options, ['option_name'=>$name,'option_value'=>wp_json_encode(['token'=>self::token(),'kind'=>'bulk_metadata']),'autoload'=>'no'])); }
            }
            self::commit($active);
            if (!$completed) { self::$bulk_meta[$key][] = $objects; }
        } catch (\Throwable $error) {
            if ($active) { Storage::rollback(); }
            if (!$error instanceof \RuntimeException) { throw $error; }
            self::hook_failure($error,array_keys($objects));
            if (!$completed) { self::$bulk_meta[$key][] = []; }
        }
    }
    public static function cleaned_post(int $id,$post): void { if ($id!==self::$settled) { self::observe_hook($id,null,null,false,(array)$post); } }
    /** Observe persisted state once, then clear caches without observing it again per notification. */
    public static function refresh(int $id): void {
        self::observe($id);
        $previous=self::$settled; self::$settled=$id;
        try { clean_post_cache($id); } finally { self::$settled=$previous; }
    }
    public static function transitioning_post(string $new,string $old,$post): void {
        $before=(array)$post; $before['post_status']=$old;
        self::observe_hook((int)$post->ID,$old==='new'?null:$before,null,$old==='new',(array)$post);
    }
    public static function updated_post(int $id,$after,$before): void { self::changed_post($id,$after,$before); }
    /**
     * Notify VF after a post-type change made with bare set_post_type(), which emits no save hook.
     *
     * wp_update_post() is observed automatically. Capture the old post before changing its type.
     *
     * @param int $id Native post ID.
     * @param \WP_Post $after Post snapshot after persistence.
     * @param \WP_Post $before Post snapshot before persistence.
     */
    public static function changed_post(int $id,$after,$before): void {
        $objects=array_values(array_filter([(string)$before->post_type,(string)$after->post_type],[self::class,'enabled']));
        if ($objects) { self::observe_hook($id,(array)$before,self::enabled((string)$after->post_type)?(string)$after->post_type:$objects[0],false,(array)$after); }
    }
    public static function inserted_post(int $id,$post,bool $update): void {
        global $wpdb;
        try {
            self::observe($id,null,null,!$update,(array)$post);
            if ($update || !self::enabled((string)$post->post_type)) { return; }
            $rows=$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 101",$wpdb->esc_like('acf_vf_native_insert_'.$post->post_type.'_').'%'),ARRAY_A);
            if ($wpdb->last_error || count($rows)>100) { throw new \RuntimeException('Native insert capacity exceeded.'); }
            foreach ($rows as $row) { $intent=json_decode($row['option_value'],true); if (($intent['token']??'')===self::$request_token && ($intent['expected']??'')===hash('sha256',(string)wp_json_encode(self::core((array)$post)))) { self::checked($wpdb->delete($wpdb->options,['option_name'=>$row['option_name']])); break; } }
        } catch (\RuntimeException $error) { self::hook_failure($error,[(string)$post->post_type],$id); }
    }
    public static function deleting_post(int $id,$post): void {
        $object=(string)$post->post_type;
        if (Records::is_writing($id) || !self::enabled($object)) { return; }
        try {
            self::observe($id,null,null,false,(array)$post);
            self::fence($id,[$object],['kind'=>'delete']);
        } catch (\RuntimeException $error) { self::hook_failure($error,[$object],$id); }
    }
    public static function deleted_post(int $id,$post): void {
        unset(self::$column_records[$id]);
        if (self::enabled((string)$post->post_type)) {
            global $wpdb;
            $active=false;
            try {
                $begin=Storage::begin(); if (is_wp_error($begin)) { throw new \RuntimeException('Native deletion barrier unavailable.'); } $active=true;
                // Core snapshots metadata IDs before deleting them. Observing a
                // selected-meta deletion can replace the journal with a newer ID.
                self::checked($wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id=%d AND (meta_key=%s OR meta_key LIKE %s)",$id,self::OBSERVATION,$wpdb->esc_like(self::PENDING).'%')));
                wp_cache_delete($id,'post_meta');
                if (!Records::is_writing($id)) { self::invalidate((string)$post->post_type); }
                self::commit($active);
            }
            catch (\Throwable $error) {
                if ($active) { Storage::rollback(); }
                if (!$error instanceof \RuntimeException) { throw $error; }
                self::hook_failure($error,[(string)$post->post_type],$id);
            }
        }
    }
    /** O(1) object eligibility checks; pending records are reconciled only by backfill. */
    public static function generation(string $object): string {
        global $wpdb;
        $value=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",'acf_vf_native_generation_'.$object));
        if ($wpdb->last_error) { throw new \RuntimeException('Native generation could not be read.'); }
        return (string)$value;
    }
    public static function pending(string $object): bool {
        global $wpdb;
        self::reset_failures_for_request();
        if (isset(self::$failed_observation[$object])) { return true; }
        $meta=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key=%s LIMIT 1",self::PENDING.$object));
        if ($wpdb->last_error) { return true; }
        $insert=$wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1",$wpdb->esc_like('acf_vf_native_insert_'.$object.'_').'%'));
        return $wpdb->last_error || $meta!==null || $insert!==null;
    }
    /** Explicit, bounded acknowledgement of abandoned public-API operations. */
    public static function prepare_backfill(string $object) {
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_id,post_id,meta_value FROM {$wpdb->postmeta} WHERE meta_key=%s ORDER BY meta_id LIMIT 500",self::PENDING.$object),ARRAY_A);
        $inserts=$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 101",$wpdb->esc_like('acf_vf_native_insert_'.$object.'_').'%'),ARRAY_A);
        if ($wpdb->last_error || count($inserts)>100) { return Rest::error('native_pending_capacity','Too many pending native writes. Retry smaller batches.',503); }
        foreach ($rows as $row) {
            self::observe((int)$row['post_id']);
            if ($wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_id=%d",$row['meta_id']))===null) { continue; }
            $intent=json_decode($row['meta_value'],true); $token=$intent['token']??'';
            if (self::lease_active((string)$token)) { return Rest::error('native_write_pending','A native write has not completed. Retry after its request ends.',409); }
            self::checked($wpdb->delete($wpdb->postmeta,['meta_id'=>$row['meta_id']])); self::invalidate($object);
        }
        foreach ($inserts as $row) {
            $intent=json_decode($row['option_value'],true); $token=$intent['token']??'';
            if (self::lease_active((string)$token)) { return Rest::error('native_write_pending','A native insertion has not completed. Retry after its request ends.',409); }
            self::checked($wpdb->delete($wpdb->options,['option_name'=>$row['option_name']])); self::invalidate($object);
        }
        return true;
    }
    public static function register_hooks(string $object): void {
        if (isset(self::$hooked[$object]) || !self::definition($object)) { return; }
        self::$hooked[$object]=true;
        add_filter('manage_'.$object.'_posts_columns',static function(array $columns) use($object): array {
            $configured=Lists::columns($object);
            if (is_wp_error($configured)) { return $columns; }
            foreach ($configured as $column) { if (!in_array($column['field'],['id','title','status','version'],true)) { $columns['vf_'.$column['field']]=$column['label']; } }
            return $columns;
        });
        add_filter('manage_edit-'.$object.'_sortable_columns',static function(array $columns) use($object): array {
            $configured=Lists::columns($object);
            if (!is_wp_error($configured)) { foreach ($configured as $column) { if ($column['sortable']) { $columns['vf_'.$column['field']]='vf_'.$column['field']; } } }
            return $columns;
        });
        add_action('manage_'.$object.'_posts_custom_column',static function($key,$id) use($object): void {
            if (strpos((string)$key,'vf_')!==0) { return; }
            $columns=Lists::columns($object);
            if (is_wp_error($columns)) { return; }
            $request=WorkBudget::request_id();
            if (self::$column_request!==$request) { self::$column_request=$request; self::$column_records=[]; }
            $id=(int)$id; $actor=get_current_user_id();
            $record=self::$column_records[$id][$actor]??=Records::read($id);
            if (is_wp_error($record) || $record['object']!==$object) { return; }
        foreach ($columns as $column) { if ($key==='vf_'.$column['field']) { echo wp_kses(Lists::format_value($object,$record,$column,true), ['a' => ['href' => true]]); } }
        },10,2);
        add_action('restrict_manage_posts',static function($type,$which) use($object): void {
            if ($type!==$object || $which!=='top' || !Permissions::can('read',$object)) { return; }
            echo '<a class="button" href="'.esc_url(admin_url('admin.php?page=validated-field-workspace&object='.$object)).'">'.esc_html__('Open table workspace','validated-field-for-acf').'</a> ';
        },30,2);
    }
    private static function eligible_fields(string $object): array {
        $fields=[]; $groups=self::groups($object);
        foreach ($groups as $group) {
            foreach (acf_get_fields($group) ?: [] as $field) {
                $name=$field['name']??''; $key=$field['key']??'';
                if (!is_string($key) || !is_string($name) || !self::field_name($name) || !self::applicable($field,$object,$groups)) { continue; }
                $fields[$key]=$field;
            }
        }
        return $fields;
    }
    public static function settings(): void {
        if (!current_user_can('manage_options')) { return; }
        echo '<div class="wrap"><h1>'.esc_html__('Validated Field','validated-field-for-acf').'</h1>';
        self::settings_section();
        echo '</div>';
    }
    public static function settings_section(): void {
        if (!current_user_can('manage_options')) { return; }
        $notice=''; $types=[];
        foreach (get_post_types(['show_ui'=>true],'objects') as $slug=>$type) {
            if (!isset(Schema::objects()[$slug]) && !in_array($slug,['attachment','revision','nav_menu_item','acf-field-group','acf-field','acf-post-type','acf-taxonomy'],true)) { $types[$slug]=$type; }
        }
        if (isset($_POST['vf_native_table_nonce'])) {
            check_admin_referer('vf_native_tables','vf_native_table_nonce');
            $object=is_string($_POST['object']??null)?sanitize_key(wp_unslash($_POST['object'])):'';
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- configure() validates exact field keys against the eligible ACF fields.
            $keys=isset($_POST['fields']) && is_array($_POST['fields'])?wp_unslash($_POST['fields']):[];
            $allow_unique_probe=is_string($_POST['allow_unique_probe']??null) && sanitize_key(wp_unslash($_POST['allow_unique_probe']))==='1';
            $result=!isset($types[$object])?Rest::error('native_tables_definition','Choose an available post type.'):(isset($_POST['remove'])?self::remove($object):self::configure($object,$keys,$allow_unique_probe));
            $notice=is_wp_error($result)?$result->get_error_message():__('Table settings saved.','validated-field-for-acf');
        } else {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Viewing the settings for a post type does not change them.
            $object=is_string($_GET['object']??null)?sanitize_key(wp_unslash($_GET['object'])):'';
        }
        if (!isset($types[$object])) { $object=(string)array_key_first($types); }
        echo '<section id="vf-wordpress-tables" class="vf-settings-card vf-native-tables-card"><h2>'.esc_html__('WordPress tables','validated-field-for-acf').'</h2><p>'.esc_html__('Add existing ACF fields to posts, pages and custom post types. Native editors, visibility and field storage stay in place. Choose a post type to see fields that apply to all its records.','validated-field-for-acf').'</p>';
        if ($notice) { echo '<div class="notice notice-info"><p>'.esc_html($notice).'</p></div>'; }
        echo '<form method="get"><input type="hidden" name="page" value="acf-validated-field"><p><label for="vf-native-object">'.esc_html__('Post type','validated-field-for-acf').' </label><select id="vf-native-object" name="object">';
        foreach ($types as $slug=>$type) { echo '<option value="'.esc_attr($slug).'"'.selected($object,$slug,false).'>'.esc_html($type->labels->name).'</option>'; }
        echo '</select> '; submit_button(__('Choose post type','validated-field-for-acf'),'secondary','choose',false); echo '</p></form>';
        if ($object!=='') {
            $fields=self::eligible_fields($object); $config=self::stored()[$object]??[]; $selected=$config['fields']??[];
            echo '<form method="post"><input type="hidden" name="object" value="'.esc_attr($object).'">'; wp_nonce_field('vf_native_tables','vf_native_table_nonce');
            echo '<fieldset><legend><strong>'.esc_html__('Fields for this table','validated-field-for-acf').'</strong></legend>';
            foreach ($fields as $key=>$field) {
                echo '<p><label><input type="checkbox" name="fields[]" value="'.esc_attr($key).'"'.checked(in_array($key,$selected,true),true,false).'> '.esc_html($field['label']?:$field['name']).' <code>'.esc_html($field['name']).'</code></label></p>';
            }
            if (!$fields) { echo '<p>'.esc_html__('No eligible ACF fields. Add a field group whose location applies to this entire post type.','validated-field-for-acf').'</p>'; }
            echo '</fieldset>';
            if ($fields) {
                echo '<p><label><input type="checkbox" name="allow_unique_probe" value="1"'.checked(($config['allow_unique_probe']??false)===true,true,false).'> '.esc_html__('Allow non-administrators to check unique values across all records','validated-field-for-acf').'</label></p>';
            }
            if ($fields) { submit_button(__('Save table','validated-field-for-acf'),'primary','save',false); echo ' '; }
            if (self::enabled($object)) { submit_button(__('Remove table settings','validated-field-for-acf'),'secondary','remove',false); }
            echo '</form>';
        }
        echo '<h2>'.esc_html__('Configured tables','validated-field-for-acf').'</h2><ul>';
        foreach (self::stored() as $slug=>$config) {
            $names=[];
            foreach ((array)($config['fields']??[]) as $key) { $field=is_string($key)?acf_get_field($key):false; $names[]=$field?($field['label']?:$field['name']):__('Unavailable field','validated-field-for-acf'); }
            echo '<li><a href="'.esc_url(add_query_arg(['page'=>'acf-validated-field','object'=>$slug],admin_url('options-general.php')).'#vf-wordpress-tables').'">'.esc_html($types[$slug]->labels->name??$slug).'</a>: '.esc_html(implode(', ',$names)).'</li>';
        }
        echo '</ul></section>';
    }
}
