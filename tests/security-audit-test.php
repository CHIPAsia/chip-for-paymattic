<?php
/**
 * Standalone regression tests for the security-audit fixes.
 *
 * Run with: php tests/security-audit-test.php
 */

namespace {
    define( 'ABSPATH', '/tmp/' );
    define( 'MINUTE_IN_SECONDS', 60 );

    $GLOBALS['test_api_calls']     = 0;
    $GLOBALS['test_api']           = new class() {
        public function get_payment( $id ) {
            $GLOBALS['test_api_calls']++;
            return array( 'reference' => '1', 'status' => 'pending' );
        }
    };
    $GLOBALS['test_submission']    = (object) array( 'id' => 11, 'form_id' => 1, 'submission_hash' => 'abc123' );
    $GLOBALS['test_transaction']   = (object) array( 'id' => 1, 'status' => 'paid', 'charge_id' => 'p1' );

    function add_filter() {}
    function add_action() {}
    function status_header( $c ) {}
    function wp_die( $m = '', $t = '', $a = array() ) { throw new RuntimeException( 'wp_die' ); }
    function wp_redirect( $u ) {}
    function esc_url( $u ) { return $u; }
    function esc_html__( $s, $d = '' ) { return $s; }
    function __( $s, $d = '' ) { return $s; }
    function absint( $v ) { return abs( (int) $v ); }
    function sanitize_key( $v ) { return $v; }
    function wp_unslash( $v ) { return $v; }
    function get_option( $k, $d = false ) { return $d; }
    function update_option( $k, $v ) { return true; }
    function wp_cache_delete( $k, $g = '' ) { return true; }
    function site_url( $p = '' ) { return 'https://example.test/' . $p; }
}

namespace WPPayForm\Framework\Support {
    class Arr {}
}

namespace WPPayForm\App\Models {
    class Transaction {
        public function where( $k, $v ) { return $this; }
        public function first() { return $GLOBALS['test_transaction']; }
    }
    class Submission {
        public function getSubmission( $id ) { return $GLOBALS['test_submission']; }
    }
    class Form {
        public static function getForm( $id ) { return new \stdClass(); }
    }
}

namespace WPPayForm\App\Services {
    class ConfirmationHelper {}
    class PlaceholderParser {}
}

namespace {
    class Test_Option_WPDB {
        public $options = 'wp_options';
        public $rows = array();
        public $last_insert_id = 0;
        public $get_var_value = '1';
        private $args = array();

        public function prepare( $query, ...$args ) {
            $this->args = $args;
            return $query;
        }

        public function esc_like( $text ) {
            return addcslashes( $text, '_%\\' );
        }

        public function query( $sql ) {
            if ( false !== strpos( $sql, 'INSERT INTO' ) ) {
                $name = (string) $this->args[0];
                if ( ! isset( $this->rows[ $name ] ) ) {
                    $this->rows[ $name ] = 1;
                    $this->last_insert_id = 1;
                    return 1;
                }
                $this->rows[ $name ]++;
                $this->last_insert_id = $this->rows[ $name ];
                return 2;
            }
            if ( false !== strpos( $sql, 'DELETE FROM' ) ) {
                $prefix = rtrim( str_replace( array( '\\_', '\\%', '\\\\' ), array( '_', '%', '\\' ), (string) $this->args[0] ), '%' );
                $keep = (string) $this->args[1];
                $changed = 0;
                foreach ( array_keys( $this->rows ) as $name ) {
                    if ( $name !== $keep && 0 === strpos( $name, $prefix ) ) {
                        unset( $this->rows[ $name ] );
                        $changed++;
                    }
                }
                return $changed;
            }
            return 0;
        }

        public function get_var( $sql ) {
            if ( false !== strpos( $sql, 'LAST_INSERT_ID' ) ) {
                return (string) $this->last_insert_id;
            }
            return $this->get_var_value;
        }
    }

    class ChipSettings { public function init() {} }
    class Chip_Paymattic_API {
        public static function get_instance( $k, $b ) { return $GLOBALS['test_api']; }
    }

    require_once dirname( __DIR__ ) . '/includes/class-processor.php';

    $failures = 0;
    function check( $condition, $label ) {
        global $failures;
        if ( $condition ) {
            echo "ok - {$label}\n";
        } else {
            echo "FAIL - {$label}\n";
            $failures++;
        }
    }

    $GLOBALS['wpdb'] = new Test_Option_WPDB();
    $reflection = new ReflectionClass( Chip_Paymattic_Processor::class );
    $processor = $reflection->newInstanceWithoutConstructor();

    $success_callback = $reflection->getMethod( 'success_callback' );
    $success_callback->setAccessible( true );
    $success_callback->invoke( $processor, 11 );
    check( 0 === $GLOBALS['test_api_calls'], 'paid transaction skips outbound get_payment' );

    $redirect = $reflection->getMethod( 'redirect' );
    $redirect->setAccessible( true );
    $redirect->invoke( $processor, array(
        'wppayform_payment' => 11,
        'payment_method'    => 'chip',
        'submission_hash'   => 'wrong',
    ) );
    check( 0 === $GLOBALS['test_api_calls'], 'redirect rejects a wrong submission_hash' );

    $acquire = $reflection->getMethod( 'acquire_payment_lock' );
    $acquire->setAccessible( true );
    $GLOBALS['wpdb']->get_var_value = '1';
    check( true === $acquire->invoke( $processor, 11 ), 'lock acquired when GET_LOCK returns 1' );
    $GLOBALS['wpdb']->get_var_value = '0';
    check( false === $acquire->invoke( $processor, 11 ), 'lock busy when GET_LOCK returns 0' );

    $rate = $reflection->getMethod( 'callback_rate_allowed' );
    $rate->setAccessible( true );
    $allowed = 0;
    for ( $i = 0; $i < 20; $i++ ) {
        if ( $rate->invoke( $processor, 11 ) ) {
            $allowed++;
        }
    }
    $twenty_first = $rate->invoke( $processor, 11 );
    check( 20 === $allowed && false === $twenty_first, 'callback throttle allows 20 per window and refuses the 21st' );

    if ( $failures > 0 ) {
        echo "\n{$failures} failure(s)\n";
        exit( 1 );
    }
    echo "\nAll security audit tests passed\n";
}
