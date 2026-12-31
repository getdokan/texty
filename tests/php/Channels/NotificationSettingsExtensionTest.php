<?php

namespace Texty\Tests\Channels;

use Texty\Notifications as TextyNotifications;
use Texty\Notifications\Notification;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Add-ons can add their own fields to an event's settings, and saving an
 * event keeps fields Lite does not know about (T1 items 1 and 2).
 *
 * @covers \Texty\Api\Notifications
 */
class NotificationSettingsExtensionTest extends WP_UnitTestCase {

    public function set_up() {
        parent::set_up();

        wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
        delete_option( TextyNotifications::OPTION_KEY );
    }

    public function tear_down() {
        remove_all_filters( 'texty_notification_schema_fields' );
        remove_all_filters( 'texty_notification_schema_values' );
        remove_all_filters( 'texty_notification_before_save' );

        parent::tear_down();
    }

    private function get_schema(): array {
        $request = new WP_REST_Request( 'GET', '/texty/v1/notifications/schema' );
        $request->set_param( 'group', 'wp' );

        $response = rest_get_server()->dispatch( $request );
        $this->assertSame( 200, $response->get_status() );

        return $response->get_data();
    }

    private function save( array $body ) {
        $request = new WP_REST_Request( 'POST', '/texty/v1/notifications' );
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_body( wp_json_encode( $body ) );

        return rest_get_server()->dispatch( $request );
    }

    public function test_addon_can_add_a_field_and_its_value_to_one_event() {
        update_option( TextyNotifications::OPTION_KEY, [ 'registration' => [ 'enabled' => true, 'addon' => [ 'on' => true ] ] ] );

        $seen_saved = null;

        add_filter(
            'texty_notification_schema_fields',
            function ( $fields, Notification $notification, $saved ) use ( &$seen_saved ) {
                if ( 'registration' !== $notification->get_id() ) {
                    return $fields;
                }
                $seen_saved = $saved;
                $fields[]   = [
                    'id'             => 'registration::addon',
                    'type'           => 'field',
                    'variant'        => 'switch',
                    'field_group_id' => 'registration',
                    'title'          => 'Add-on switch',
                ];
                return $fields;
            },
            10,
            3
        );
        add_filter(
            'texty_notification_schema_values',
            function ( $values, Notification $notification, $saved ) {
                if ( 'registration' === $notification->get_id() ) {
                    $values['registration::addon'] = ! empty( $saved['addon']['on'] );
                }
                return $values;
            },
            10,
            3
        );

        $data   = $this->get_schema();
        $fields = wp_list_filter( $data['schema'], [ 'id' => 'registration::addon' ] );
        $field  = reset( $fields );

        $this->assertNotFalse( $field, 'The add-on field is in the schema.' );
        $this->assertSame( 'registration', $field['field_group_id'] );
        $this->assertTrue( $data['values']['registration::addon'] );
        $this->assertSame( [ 'on' => true ], $seen_saved['addon'], 'The filter receives the stored entry.' );

        // Fields come after the event's own fields, and only for that event.
        $ids = wp_list_pluck( $data['schema'], 'id' );
        $this->assertGreaterThan( array_search( 'registration_message', $ids, true ), array_search( 'registration::addon', $ids, true ) );
        $this->assertCount( 1, array_keys( $ids, 'registration::addon', true ) );
    }

    public function test_schema_is_unchanged_without_an_addon() {
        $data = $this->get_schema();
        $ids  = wp_list_pluck( $data['schema'], 'id' );

        $this->assertContains( 'registration', $ids );
        $this->assertContains( 'registration_message', $ids );
        $this->assertSame( [], preg_grep( '/::/', $ids ) );
    }

    public function test_saving_an_event_keeps_keys_lite_does_not_know() {
        update_option(
            TextyNotifications::OPTION_KEY,
            [
                'registration' => [
                    'enabled'    => true,
                    'message'    => 'Old message',
                    'recipients' => [ 'administrator' ],
                    'addon'      => [ 'on' => true, 'template' => 'order_update' ],
                ],
            ]
        );

        // Exactly what Lite's editor posts: enabled, message, recipients.
        $response = $this->save(
            [
                'registration' => [
                    'enabled'    => false,
                    'message'    => 'New message',
                    'recipients' => [ 'administrator', 'editor' ],
                ],
            ]
        );

        $this->assertSame( 200, $response->get_status() );

        $saved = get_option( TextyNotifications::OPTION_KEY );
        $this->assertFalse( $saved['registration']['enabled'] );
        $this->assertSame( 'New message', $saved['registration']['message'] );
        $this->assertSame( [ 'administrator', 'editor' ], $saved['registration']['recipients'] );
        $this->assertSame( [ 'on' => true, 'template' => 'order_update' ], $saved['registration']['addon'], 'The add-on key survives an SMS save.' );
    }

    public function test_saving_an_addon_key_keeps_lite_keys() {
        update_option( TextyNotifications::OPTION_KEY, [ 'registration' => [ 'enabled' => true, 'message' => 'Keep me' ] ] );

        $this->save( [ 'registration' => [ 'addon' => [ 'on' => false ] ] ] );

        $saved = get_option( TextyNotifications::OPTION_KEY );
        $this->assertTrue( $saved['registration']['enabled'] );
        $this->assertSame( 'Keep me', $saved['registration']['message'] );
        $this->assertSame( [ 'on' => false ], $saved['registration']['addon'] );
    }

    public function test_before_save_filter_can_adjust_an_entry() {
        add_filter(
            'texty_notification_before_save',
            function ( $entry, $id, $previous ) {
                if ( 'registration' === $id && is_array( $entry ) ) {
                    $entry['addon_checked'] = isset( $previous['enabled'] ) ? 'had-previous' : 'fresh';
                }
                return $entry;
            },
            10,
            3
        );

        $this->save( [ 'registration' => [ 'enabled' => true, 'message' => 'Hi' ] ] );

        $saved = get_option( TextyNotifications::OPTION_KEY );
        $this->assertSame( 'fresh', $saved['registration']['addon_checked'] );
    }

    public function test_before_save_filter_can_block_the_save() {
        update_option( TextyNotifications::OPTION_KEY, [ 'registration' => [ 'enabled' => true, 'message' => 'Untouched' ] ] );

        add_filter(
            'texty_notification_before_save',
            function ( $entry, $id ) {
                return 'registration' === $id ? new WP_Error( 'addon_invalid', 'Pick a template first.' ) : $entry;
            },
            10,
            2
        );

        $response = $this->save( [ 'registration' => [ 'enabled' => false, 'message' => 'Changed' ] ] );

        $this->assertSame( 400, $response->get_status() );
        $this->assertSame( 'addon_invalid', $response->get_data()['code'] );
        $this->assertSame( 'Untouched', get_option( TextyNotifications::OPTION_KEY )['registration']['message'] );
    }
}
