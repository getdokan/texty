<?php

namespace Texty\Tests\Channels;

use Texty\NotificationSettings;
use WP_Error;
use WP_UnitTestCase;

/**
 * One shared way to ask whether "Pause All Notifications" is on (T1 item 8).
 *
 * @covers \Texty::is_paused
 * @covers \Texty\Compliance
 */
class PauseAllTest extends WP_UnitTestCase {

    public function tear_down() {
        delete_option( NotificationSettings::OPTION_KEY );
        remove_all_filters( 'texty_is_paused' );

        parent::tear_down();
    }

    public function test_off_by_default() {
        $this->assertFalse( texty()->is_paused() );
    }

    public function test_follows_the_pause_all_setting() {
        update_option( NotificationSettings::OPTION_KEY, [ 'pause_all' => true ] );
        $this->assertTrue( texty()->is_paused() );

        update_option( NotificationSettings::OPTION_KEY, [ 'pause_all' => false ] );
        $this->assertFalse( texty()->is_paused() );
    }

    public function test_sms_pipeline_uses_the_shared_answer() {
        add_filter( 'texty_is_paused', '__return_true' );

        $result = apply_filters( 'texty_pre_send_sms', null, '+8801700000009', 'Hi', false );

        $this->assertInstanceOf( WP_Error::class, $result );
        $this->assertSame( 'texty_paused', $result->get_error_code() );
    }

    public function test_sms_pipeline_sends_when_not_paused() {
        $this->assertNull( apply_filters( 'texty_pre_send_sms', null, '+8801700000009', 'Hi', false ) );
    }
}
