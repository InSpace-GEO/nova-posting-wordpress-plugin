<?php
/** Row-per-option delivery journal for new installations without CREATE TABLE access. */
defined( 'ABSPATH' ) || exit;

final class Nova_Bridge_Suite_Option_Journal {
    // Separate from the native schema version so earlier releases never mistake options for tables.
    public const MODE = 'options-v1';
    private const JOB = 'nova-delivery-job-';
    private const DISCOVERY = 'nova-delivery-discovery-';
    private const ARCHIVE = 'nova-delivery-archive-';
    public const JOB_FIELDS = [
        'id', 'identity', 'site_id', 'content_id', 'version', 'protocol', 'identity_conflict', 'state', 'phase',
        'target_id', 'operation_id', 'attempts', 'next_attempt', 'lease_token', 'lease_until', 'journal_revision',
        'last_error', 'payload', 'created_at', 'updated_at',
    ];
    private const NUMERIC = [ 'version', 'identity_conflict', 'target_id', 'attempts', 'next_attempt', 'lease_until', 'journal_revision', 'created_at', 'updated_at', 'wake_sequence' ];
    private $db;

    public function __construct( $db ) { $this->db = $db; }

    public static function active(): bool {
        return self::MODE === get_option( 'nova_bridge_posting_schema_version', 0 );
    }

    /** Called under the schema lock, following a failed native install. Never abandon existing records. */
    public static function eligible( $db, array $errors ): bool {
        if ( get_option( 'nova_bridge_posting_schema_version', 0 ) ) { return false; }
        $denied = false;
        foreach ( $errors as $error ) {
            if ( preg_match( '/^CREATE TABLE\s/i', $error['query'] ?? '' ) && stripos( $error['error_str'] ?? '', 'CREATE command denied' ) !== false ) { $denied = true; break; }
        }
        if ( ! $denied ) { return false; }
        foreach ( [ 'nova_posting_jobs', 'nova_posting_discovery', 'nova_posting_archive' ] as $suffix ) {
            $name = $db->prefix . $suffix;
            $existing = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $name ) ) );
            if ( null !== $existing || $db->last_error ) { return false; }
        }
        $engine = $db->get_var( $db->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $db->options ) );
        return 'INNODB' === strtoupper( (string) $engine );
    }

    private static function field( string $name ): string {
        if ( 'id' === $name ) { return 'option_id'; }
        $value = "JSON_UNQUOTE(JSON_EXTRACT(option_value,'$.$name'))";
        return in_array( $name, self::NUMERIC, true ) ? "CAST($value AS UNSIGNED)" : $value;
    }

    private function rows( string $prefix, array $fields, bool $exact = false ): string {
        $columns = [];
        foreach ( $fields as $field ) { $columns[] = self::field( $field ) . " AS $field"; }
        $columns = implode( ',', $columns );
        $where = $exact ? 'option_name=%s' : "option_name LIKE '{$prefix}%%'";
        return "(SELECT $columns FROM {$this->db->options} WHERE $where) AS nova_rows";
    }

    public function jobs(): string { return $this->rows( self::JOB, self::JOB_FIELDS ); }
    public function discovery(): string { return $this->rows( self::DISCOVERY, [ 'site_id', 'wake_sequence', 'payload', 'updated_at' ] ); }

    /** Match the unique name used by insert_job before projecting the journal fields. */
    public function job_by_identity( string $identity ) {
        $rows = $this->rows( self::JOB, self::JOB_FIELDS, true );
        return $this->db->get_row( $this->db->prepare( "SELECT * FROM $rows", self::JOB . $identity ), ARRAY_A );
    }

    /** The name index alone proves there is room until total history reaches the limit. */
    public function admission_count( int $limit ) {
        $sql = "SELECT COUNT(*) FROM {$this->db->options} WHERE option_name LIKE '" . self::JOB . "%'";
        $total = $this->db->get_var( $sql );
        if ( ! is_numeric( $total ) || ! empty( $this->db->last_error ) || (int) $total < $limit ) { return $total; }
        // The fallback has no state index. Read only the state field and count missing states conservatively.
        $state = self::field( 'state' );
        return $this->db->get_var( "$sql AND COALESCE($state,'')<>'complete'" );
    }

    /** Only static @column references are expanded. Values are bound by wpdb after building the SQL. */
    public static function columns( bool $options ): array {
        $columns = [];
        foreach ( self::JOB_FIELDS as $field ) { $columns[ '@' . $field ] = $options ? self::field( $field ) : $field; }
        return $columns;
    }

    public function update_sql( array $changes, string $where ): string {
        $pairs = [];
        foreach ( $changes as $field => $expression ) { $pairs[] = "'$.$field',$expression"; }
        $values = implode( ',', $pairs );
        return "UPDATE {$this->db->options} SET option_value=JSON_SET(option_value,$values) WHERE option_name LIKE '" . self::JOB . "%%' AND $where";
    }

    public function insert_job( array $row ) {
        $row += [ 'identity_conflict' => 0, 'target_id' => 0, 'attempts' => 0, 'next_attempt' => 0, 'lease_token' => '', 'lease_until' => 0, 'journal_revision' => 0, 'last_error' => '' ];
        $value = wp_json_encode( $row, JSON_UNESCAPED_SLASHES );
        if ( false === $value ) { return false; }
        // option_id supplies the durable job ID and option_name enforces unique delivery identity.
        return $this->db->query( $this->db->prepare( "INSERT INTO {$this->db->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_id=option_id", self::JOB . $row['identity'], $value ) );
    }

    public function save_discovery( string $site, ?string $payload ) {
        $now = time();
        $row = wp_json_encode( [ 'site_id' => $site, 'wake_sequence' => null === $payload ? 1 : 0, 'payload' => $payload ?? '{}', 'updated_at' => $now ], JSON_UNESCAPED_SLASHES );
        if ( false === $row ) { return false; }
        // Update just the cursor or the wake counter atomically, even when the other changes concurrently.
        $set = null === $payload ? "'$.wake_sequence'," . self::field( 'wake_sequence' ) . '+1' : "'$.payload',%s";
        $args = [ self::DISCOVERY . $site, $row ];
        if ( null !== $payload ) { $args[] = $payload; }
        $args[] = $now;
        $sql = "INSERT INTO {$this->db->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=JSON_SET(option_value,$set,'$.updated_at',%d)";
        return $this->db->query( $this->db->prepare( $sql, ...$args ) );
    }

    public function archived( string $site, string $origin, string $delivery ) {
        $prefix = self::ARCHIVE . hash( 'sha256', $site . '|' . $origin . '|' . $delivery ) . '-';
        return $this->db->get_var( $this->db->prepare( "SELECT option_id FROM {$this->db->options} WHERE option_name LIKE %s LIMIT 1", $prefix . '%' ) );
    }

    /** Rename active private rows in the connection-switch transaction, retaining exact data and IDs. */
    public function archive( array $previous ): int {
        $jobs = $this->jobs();
        $count = $this->db->get_var( "SELECT COUNT(*) FROM $jobs WHERE state<>'complete'" );
        if ( null === $count || $this->db->last_error ) { throw new RuntimeException( 'archive_storage' ); }
        $site = self::field( 'site_id' );
        $content = self::field( 'content_id' );
        $origin = "CASE WHEN $site=%s THEN %s ELSE '' END";
        $sql = "UPDATE {$this->db->options} SET option_name=CONCAT(%s,SHA2(CONCAT_WS('|',$site,$origin,$content),256),'-',option_id),option_value=JSON_SET(option_value,'$.source_origin',$origin,'$.archived_at',%d) WHERE option_name LIKE %s";
        if ( false === $this->db->query( $this->db->prepare( $sql, self::ARCHIVE, $previous['site_id'], $previous['base_url'], $previous['site_id'], $previous['base_url'], time(), self::JOB . '%' ) ) ) { throw new RuntimeException( 'archive_storage' ); }
        $sql = "UPDATE {$this->db->options} SET option_name=CONCAT(%s,option_id),option_value=JSON_SET(option_value,'$.source_origin',%s,'$.archived_at',%d) WHERE option_name LIKE %s";
        if ( false === $this->db->query( $this->db->prepare( $sql, self::ARCHIVE . 'discovery-', $previous['base_url'], time(), self::DISCOVERY . '%' ) ) ) { throw new RuntimeException( 'archive_storage' ); }
        return (int) $count;
    }
}
