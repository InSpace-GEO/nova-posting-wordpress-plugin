<?php
/** A failed native upgrade must never hide an existing delivery journal. */
define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-option-journal.php';

function get_option( $key, $default ) { return $GLOBALS['schema_version'] ?? $default; }

class Option_Journal_Eligibility_DB {
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $last_error = '';
    public $tables = [];
    public $engine = 'InnoDB';

    public function esc_like( $name ) { return $name; }
    public function prepare( $query, $name ) { return [ $query, $name ]; }
    public function get_var( $prepared ) {
        [ $query, $name ] = $prepared;
        if ( str_starts_with( $query, 'SHOW TABLES LIKE ' ) ) {
            return in_array( $name, $this->tables, true ) ? $name : null;
        }
        if ( str_starts_with( $query, 'SELECT ENGINE FROM ' ) && $name === $this->options ) { return $this->engine; }
        throw new RuntimeException( 'Unexpected schema query' );
    }
}

$db = new Option_Journal_Eligibility_DB();
$denied = [ [ 'query' => 'CREATE TABLE wp_nova_posting_jobs (id bigint)', 'error_str' => 'CREATE command denied to user' ] ];
function check_eligibility( $expected, $errors ) {
    global $db;
    if ( $expected !== Nova_Bridge_Suite_Option_Journal::eligible( $db, $errors ) ) { throw new RuntimeException( 'Unexpected storage selection' ); }
}

check_eligibility( true, $denied );
check_eligibility( false, [] );
check_eligibility( false, [ [ 'query' => 'CREATE TABLE wp_nova_posting_jobs (id bigint)', 'error_str' => 'Disk full' ] ] );
foreach ( [ 'jobs', 'discovery', 'archive' ] as $suffix ) {
    $db->tables = [ 'wp_nova_posting_' . $suffix ];
    check_eligibility( false, $denied );
}
$db->tables = [];
$db->last_error = 'metadata unavailable';
check_eligibility( false, $denied );
$db->last_error = '';
$db->engine = 'MyISAM';
check_eligibility( false, $denied );
$db->engine = 'InnoDB';
$GLOBALS['schema_version'] = 3;
check_eligibility( false, $denied );
echo "PASS fresh and partial journal selection\n";
