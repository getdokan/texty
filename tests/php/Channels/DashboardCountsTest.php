<?php

namespace Texty\Tests\Channels;

use Texty\Models\SmsStat;
use Texty\Dependencies\WeDevs\WPKit\DataLayer\DataLayerFactory;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Sent, Delivered and Read all count as sent on the Dashboard, so a message
 * moving to Delivered or Read never lowers the numbers (T1 item 7).
 *
 * @covers \Texty\Api\Metrics
 */
class DashboardCountsTest extends WP_UnitTestCase {

    public function set_up() {
        parent::set_up();

        wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
    }

    private function add_rows( array $statuses ): void {
        $store = DataLayerFactory::make_store( SmsStat::class );

        foreach ( $statuses as $i => $status ) {
            $row = new SmsStat();
            $row->set_props(
                [
                    'receiver'     => '+880170000001' . $i,
                    'gateway'      => 'test',
                    'status'       => $status,
                    'reference_id' => 'dash-' . $i,
                    'created_at'   => current_time( 'mysql' ),
                    'updated_at'   => current_time( 'mysql' ),
                ]
            );
            $store->create( $row );
        }
    }

    private function metrics(): array {
        $request = new WP_REST_Request( 'GET', '/texty/v1/metrics' );
        $request->set_param( 'period', 'this_month' );

        $response = rest_get_server()->dispatch( $request );
        $this->assertSame( 200, $response->get_status() );

        return $response->get_data();
    }

    private function chart_total( array $data ): int {
        return (int) array_sum( wp_list_pluck( $data['volume_chart'], 'count' ) );
    }

    public function test_delivered_and_read_count_as_sent() {
        $this->add_rows( [ 'sent', 'delivered', 'read', 'failed', 'pending' ] );

        $data = $this->metrics();

        $this->assertSame( 4, $data['sms_sent'], 'Every attempt counts; queued rows do not.' );
        $this->assertSame( 3, $data['delivered'] );
        $this->assertSame( 1, $data['failed'] );
        $this->assertEquals( 75.0, $data['delivery_rate'] );
        $this->assertSame( 3, $this->chart_total( $data ) );
    }

    public function test_numbers_do_not_drop_when_rows_move_to_delivered_and_read() {
        $this->add_rows( [ 'sent', 'sent', 'failed' ] );
        $before = $this->metrics();

        $store = DataLayerFactory::make_store( SmsStat::class );
        $first = $store->find_by_reference_id( 'dash-0' );
        $first->set_status( 'delivered' );
        $store->update( $first );
        $second = $store->find_by_reference_id( 'dash-1' );
        $second->set_status( 'read' );
        $store->update( $second );

        $after = $this->metrics();

        $this->assertSame( $before['sms_sent'], $after['sms_sent'] );
        $this->assertSame( $before['delivered'], $after['delivered'] );
        $this->assertEquals( $before['delivery_rate'], $after['delivery_rate'] );
        $this->assertSame( $this->chart_total( $before ), $this->chart_total( $after ) );
    }
}
