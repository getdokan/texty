<?php

namespace Texty\Tests\Channels;

use Texty\Admin\Menu;
use Texty\Models\SmsStat;
use Texty\Models\SmsStatStore;
use Texty\Dependencies\WeDevs\WPKit\DataLayer\DataLayerFactory;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Log rows record their channel, can be found by the provider's message ID
 * and updated, and accept Delivered and Read (T1 items 3, 4 and 5).
 *
 * @covers \Texty\Models\SmsStat
 * @covers \Texty\Models\SmsStatStore
 * @covers \Texty\Api\Logs
 * @covers \Texty\Dispatcher
 */
class LogChannelTest extends WP_UnitTestCase {

    /**
     * @var SmsStatStore
     */
    private $store;

    public function set_up() {
        parent::set_up();

        wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
        $this->store = DataLayerFactory::make_store( SmsStat::class );
        SmsStatStore::reset_schema_cache();
    }

    public function tear_down() {
        remove_all_filters( 'texty_log_channels' );

        parent::tear_down();
    }

    private function add_row( array $props ): int {
        $row = new SmsStat();
        $row->set_props(
            array_merge(
                [
                    'receiver'   => '+8801700000001',
                    'gateway'    => 'test',
                    'status'     => SmsStat::STATUS_SENT,
                    'message'    => 'Hello',
                    'created_at' => current_time( 'mysql' ),
                    'updated_at' => current_time( 'mysql' ),
                ],
                $props
            )
        );

        return (int) $this->store->create( $row );
    }

    private function get_logs( array $params ) {
        $request = new WP_REST_Request( 'GET', '/texty/v1/logs' );
        foreach ( $params as $key => $value ) {
            $request->set_param( $key, $value );
        }

        return rest_get_server()->dispatch( $request );
    }

    public function test_new_table_has_channel_column_and_indexes() {
        global $wpdb;

        $table = $wpdb->prefix . 'texty_sms_stat';

        $this->assertTrue( SmsStatStore::has_channel_column() );
        $this->assertNotEmpty( $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", 'reference_id_idx' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $this->assertNotEmpty( $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", 'channel_created_at_idx' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public function test_sms_pipeline_logs_channel_sms() {
        do_action( 'texty_after_send_sms', [ 'sid' => 'SM-channel-test' ], '+8801700000002', 'Order shipped', false );

        $row = $this->store->find_by_reference_id( 'SM-channel-test' );

        $this->assertInstanceOf( SmsStat::class, $row );
        $this->assertSame( 'sms', $row->get_channel() );
        $this->assertSame( SmsStat::STATUS_SENT, $row->get_status() );
    }

    public function test_row_without_a_channel_counts_as_sms() {
        global $wpdb;

        // A row written the way Lite 2.2.1 wrote them: no channel value given.
        $wpdb->insert(
            $wpdb->prefix . 'texty_sms_stat',
            [
                'receiver'     => '+8801700000003',
                'gateway'      => 'test',
                'status'       => 'sent',
                'created_at'   => current_time( 'mysql' ),
                'updated_at'   => current_time( 'mysql' ),
                'reference_id' => 'legacy-1',
            ]
        );
        wp_cache_flush();

        $row = $this->store->find_by_reference_id( 'legacy-1', 'sms' );
        $this->assertSame( 'sms', $row->get_channel() );

        $items = $this->get_logs( [ 'search' => 'legacy-1' ] )->get_data()['items'];
        $this->assertSame( 'sms', $items[0]['channel'] );
        $this->assertSame( 'SMS', $items[0]['channel_label'] );

        // An empty stored value (not the column default) also reads as SMS.
        $row = new SmsStat();
        $row->set_channel( '' );
        $this->assertSame( 'sms', $row->get_channel() );
    }

    public function test_row_found_by_reference_id_and_updated_to_delivered_then_read() {
        $id = $this->add_row( [ 'reference_id' => 'msg-abc-123', 'channel' => 'test_channel' ] );
        $this->add_row( [ 'reference_id' => 'msg-other' ] );

        $row = $this->store->find_by_reference_id( 'msg-abc-123', 'test_channel' );
        $this->assertSame( $id, $row->get_id() );

        $row->set_status( SmsStat::STATUS_DELIVERED );
        $row->set_updated_at( current_time( 'mysql' ) );
        $this->store->update( $row );

        $this->assertSame( 'delivered', $this->store->find_by_reference_id( 'msg-abc-123' )->get_status() );

        $row = $this->store->find_by_reference_id( 'msg-abc-123' );
        $row->set_status( SmsStat::STATUS_READ );
        $this->store->update( $row );

        $reloaded = $this->store->find_by_reference_id( 'msg-abc-123' );
        $this->assertSame( 'read', $reloaded->get_status() );
        $this->assertSame( 'test_channel', $reloaded->get_channel(), 'Updating keeps the channel.' );
        $this->assertSame( 'Hello', $reloaded->get_message(), 'Updating keeps the other fields.' );
    }

    public function test_find_by_reference_id_misses() {
        $this->add_row( [ 'reference_id' => 'msg-sms-only' ] );

        $this->assertNull( $this->store->find_by_reference_id( 'msg-sms-only', 'test_channel' ), 'Wrong channel.' );
        $this->assertNull( $this->store->find_by_reference_id( 'no-such-id' ) );
        $this->assertNull( $this->store->find_by_reference_id( '' ) );
    }

    public function test_status_filter_accepts_delivered_and_read() {
        $this->add_row( [ 'status' => 'sent', 'reference_id' => 's1' ] );
        $this->add_row( [ 'status' => 'delivered', 'reference_id' => 'd1' ] );
        $this->add_row( [ 'status' => 'read', 'reference_id' => 'r1' ] );

        $delivered = $this->get_logs( [ 'status' => 'delivered' ] );
        $this->assertSame( 200, $delivered->get_status() );
        $this->assertSame( [ 'd1' ], wp_list_pluck( $delivered->get_data()['items'], 'reference_id' ) );

        $read = $this->get_logs( [ 'status' => 'read' ] );
        $this->assertSame( [ 'r1' ], wp_list_pluck( $read->get_data()['items'], 'reference_id' ) );

        $this->assertSame( 400, $this->get_logs( [ 'status' => 'bogus' ] )->get_status() );
    }

    public function test_channel_filter_and_channel_list() {
        add_filter(
            'texty_log_channels',
            function ( $channels ) {
                $channels['test_channel'] = [
                    'label'            => 'Test channel',
                    'reports_delivery' => true,
                ];
                return $channels;
            }
        );

        $this->add_row( [ 'reference_id' => 'sms-row' ] );
        $this->add_row( [ 'reference_id' => 'other-row', 'channel' => 'test_channel' ] );

        $all = $this->get_logs( [] )->get_data();
        $this->assertSame( 2, $all['total'] );
        $this->assertSame(
            [
                [ 'value' => 'sms', 'label' => 'SMS', 'reports_delivery' => false ],
                [ 'value' => 'test_channel', 'label' => 'Test channel', 'reports_delivery' => true ],
            ],
            $all['channels']
        );

        $sms = $this->get_logs( [ 'channel' => 'sms' ] )->get_data();
        $this->assertSame( [ 'sms-row' ], wp_list_pluck( $sms['items'], 'reference_id' ) );

        $other = $this->get_logs( [ 'channel' => 'test_channel' ] )->get_data();
        $this->assertSame( [ 'other-row' ], wp_list_pluck( $other['items'], 'reference_id' ) );
        $this->assertSame( 'Test channel', $other['items'][0]['channel_label'] );
    }

    public function test_lite_alone_registers_only_sms() {
        $this->assertSame(
            [
                'sms' => [
                    'label'            => 'SMS',
                    'reports_delivery' => false,
                ],
            ],
            SmsStat::channels()
        );
        $this->assertFalse( SmsStat::has_multiple_channels(), 'No Channel column or filter.' );
        $this->assertFalse( SmsStat::has_delivery_reports(), 'No Delivered or Read tabs.' );

        $this->assertSame(
            [ [ 'value' => 'sms', 'label' => 'SMS', 'reports_delivery' => false ] ],
            $this->get_logs( [] )->get_data()['channels']
        );
    }

    public function test_second_channel_turns_on_the_channel_screen() {
        add_filter(
            'texty_log_channels',
            function ( $channels ) {
                $channels['test_channel'] = [
                    'label'            => 'Test channel',
                    'reports_delivery' => true,
                ];
                return $channels;
            }
        );

        $this->assertTrue( SmsStat::has_multiple_channels() );
        $this->assertTrue( SmsStat::has_delivery_reports() );
    }

    public function test_second_channel_without_delivery_reports_keeps_tabs_off() {
        add_filter(
            'texty_log_channels',
            function ( $channels ) {
                $channels['test_channel'] = [ 'label' => 'Test channel' ];
                return $channels;
            }
        );

        $this->assertTrue( SmsStat::has_multiple_channels() );
        $this->assertFalse( SmsStat::has_delivery_reports() );
    }

    public function test_channel_registration_is_cleaned() {
        add_filter(
            'texty_log_channels',
            function () {
                return [
                    // Replacing SMS is not allowed.
                    'sms'          => [
                        'label'            => 'Changed',
                        'reports_delivery' => true,
                    ],
                    'Test Channel' => [ 'label' => 'Test channel' ],
                    'no_label'     => [ 'reports_delivery' => 1 ],
                    'not_an_array' => 'Text only',
                    ''             => [ 'label' => 'No key' ],
                ];
            }
        );

        $this->assertSame(
            [
                'sms'         => [
                    'label'            => 'SMS',
                    'reports_delivery' => false,
                ],
                'testchannel' => [
                    'label'            => 'Test channel',
                    'reports_delivery' => false,
                ],
                'no_label'    => [
                    'label'            => 'no_label',
                    'reports_delivery' => true,
                ],
            ],
            SmsStat::channels()
        );
    }

    public function test_page_load_data_carries_the_channels() {
        $data = ( new Menu() )->localize_script();

        $this->assertSame(
            [ [ 'value' => 'sms', 'label' => 'SMS', 'reports_delivery' => false ] ],
            $data['log_channels']
        );
    }

    public function test_statuses_list() {
        $this->assertSame( [ 'pending', 'sent', 'delivered', 'read', 'failed' ], SmsStat::statuses() );
        $this->assertSame( [ 'sent', 'delivered', 'read' ], SmsStat::sent_statuses() );
    }
}
