<?php

namespace Texty\Tests\Channels;

use Texty\Install;
use Texty\Migrations\TextyMigration;
use Texty\Models\SmsStat;
use Texty\Models\SmsStatStore;
use Texty\Dependencies\WeDevs\WPKit\DataLayer\DataLayerFactory;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * An older log table gets its channel column through Lite's existing
 * "Update database" notice, without losing rows (T1 acceptance).
 *
 * The test drops the column to recreate a 2.2.1 table. DDL commits the test
 * transaction, so tear_down restores the schema and empties the table itself.
 *
 * @covers \Texty\Migrations\V_2_3_0
 * @covers \Texty\Models\SmsStatStore
 */
class LogTableUpdateTest extends WP_UnitTestCase {

    private function table(): string {
        global $wpdb;

        return $wpdb->prefix . 'texty_sms_stat';
    }

    private function has_index( string $name ): bool {
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM {$this->table()} WHERE Key_name = %s", $name ) );
    }

    public function set_up() {
        parent::set_up();
        global $wpdb;

        wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
        if ( is_multisite() ) {
            grant_super_admin( get_current_user_id() );
        }

        // Recreate the table as Lite 2.2.1 left it.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
        $wpdb->query( "ALTER TABLE {$this->table()} DROP INDEX channel_created_at_idx" );
        $wpdb->query( "ALTER TABLE {$this->table()} DROP INDEX reference_id_idx" );
        $wpdb->query( "ALTER TABLE {$this->table()} DROP COLUMN channel" );
        // phpcs:enable
        SmsStatStore::reset_schema_cache();
        update_option( TextyMigration::get_db_version_key(), '2.2.1' );
    }

    public function tear_down() {
        global $wpdb;

        ( new Install() )->create_tables();
        $wpdb->query( "TRUNCATE TABLE {$this->table()}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        SmsStatStore::reset_schema_cache();
        delete_option( TextyMigration::get_db_version_key() );

        parent::tear_down();
    }

    private function add_row( string $reference_id, string $status ): void {
        $row = new SmsStat();
        $row->set_props(
            [
                'receiver'     => '+8801700000020',
                'gateway'      => 'test',
                'status'       => $status,
                'message'      => 'Before update',
                'reference_id' => $reference_id,
                'created_at'   => current_time( 'mysql' ),
                'updated_at'   => current_time( 'mysql' ),
            ]
        );
        DataLayerFactory::make_store( SmsStat::class )->create( $row );
    }

    public function test_logging_keeps_working_before_the_update() {
        $this->assertFalse( SmsStatStore::has_channel_column() );

        do_action( 'texty_after_send_sms', [ 'sid' => 'pre-update' ], '+8801700000021', 'Hi', false );

        $row = DataLayerFactory::make_store( SmsStat::class )->find_by_reference_id( 'pre-update', 'sms' );
        $this->assertInstanceOf( SmsStat::class, $row );
        $this->assertSame( 'sms', $row->get_channel() );

        $logs = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/texty/v1/logs' ) );
        $this->assertSame( 200, $logs->get_status() );
        $this->assertSame( 1, $logs->get_data()['total'] );
    }

    public function test_update_notice_adds_channel_and_keeps_rows() {
        global $wpdb;

        $this->add_row( 'old-1', 'sent' );
        $this->add_row( 'old-2', 'failed' );
        $this->add_row( 'old-3', 'pending' );

        $this->assertTrue( texty()->migrations()->is_upgrade_required(), 'The notice shows on an older table.' );

        // The "Update database" button.
        $response = rest_get_server()->dispatch( new WP_REST_Request( 'POST', '/texty/v1/migration/upgrade' ) );
        $this->assertSame( 201, $response->get_status() );
        $this->assertSame( [ 'success' => true ], $response->get_data() );

        SmsStatStore::reset_schema_cache();
        $this->assertTrue( SmsStatStore::has_channel_column() );
        $this->assertTrue( $this->has_index( 'channel_created_at_idx' ) );
        $this->assertTrue( $this->has_index( 'reference_id_idx' ) );
        $this->assertFalse( texty()->migrations()->is_upgrade_required(), 'The notice goes away.' );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( "SELECT reference_id, status, message, channel FROM {$this->table()} ORDER BY id", ARRAY_A );
        $this->assertSame(
            [
                [ 'reference_id' => 'old-1', 'status' => 'sent', 'message' => 'Before update', 'channel' => 'sms' ],
                [ 'reference_id' => 'old-2', 'status' => 'failed', 'message' => 'Before update', 'channel' => 'sms' ],
                [ 'reference_id' => 'old-3', 'status' => 'pending', 'message' => 'Before update', 'channel' => 'sms' ],
            ],
            $rows
        );
    }

    public function test_update_runs_safely_twice() {
        $this->add_row( 'twice-1', 'sent' );

        texty()->migrations()->get_manager()->do_upgrade();
        update_option( TextyMigration::get_db_version_key(), '2.2.1' );
        texty()->migrations()->get_manager()->do_upgrade();

        SmsStatStore::reset_schema_cache();
        $this->assertTrue( SmsStatStore::has_channel_column() );
        $this->assertSame( 'sms', DataLayerFactory::make_store( SmsStat::class )->find_by_reference_id( 'twice-1' )->get_channel() );
    }
}
