<?php

namespace Texty\Tests\Gateways;

use Texty\Gateways\FarazSMS;
use Texty\Tests\GatewayTestCase;

/**
 * @covers \Texty\Gateways\FarazSMS
 */
class FarazSMSTest extends GatewayTestCase {

    public function set_up() {
        parent::set_up();

        $this->set_credentials(
            'farazsms',
            [
                'api_key'     => 'faraz-test-api-key-1234',
                'line_number' => '90008361',
            ]
        );
    }

    public function test_successful_send() {
        $this->respond_with_fixture( 'farazsms', 'success' );

        $result = ( new FarazSMS() )->send_result( '+989123456789', 'Hello from Texty' );

        $this->assertTrue( $result->is_success() );
        $this->assertSame( '987654321', $result->get_reference_id() );
        $this->assertSame( 200, $result->get_http_status() );

        $this->assert_request( 'POST', 'https://api.iranpayamak.com/ws/v1/sms/simple' );
        $this->assert_request_is_safe();
        $this->assert_request_header( 'Api-Key', 'faraz-test-api-key-1234' );
        $this->assert_request_header( 'Content-Type', 'application/json' );
        $this->assert_request_header( 'Accept', 'application/json' );
        $this->assertSame(
            [
                'text'          => 'Hello from Texty',
                'recipients'    => [ '09123456789' ],
                'line_number'   => '90008361',
                'number_format' => 'english',
            ],
            $this->request_json()
        );
    }

    public function test_successful_send_with_object_message_id() {
        $this->respond_with_fixture( 'farazsms', 'success-object-id' );

        $result = ( new FarazSMS() )->send_result( '09123456789', 'Hello' );

        $this->assertTrue( $result->is_success() );
        $this->assertSame( 'msg-faraz-42', $result->get_reference_id() );
    }

    public function test_persian_digits_and_0098_prefix_are_normalized() {
        $this->respond_with_fixture( 'farazsms', 'success' );

        ( new FarazSMS() )->send_result( '0098 ۹۱۲-۳۴۵ ۶۷۸۹', 'سلام' );

        $this->assertSame( [ '09123456789' ], $this->request_json()['recipients'] );
    }

    public function test_from_option_overrides_saved_line_number() {
        $this->respond_with_fixture( 'farazsms', 'success' );

        ( new FarazSMS() )->send_result( '09123456789', 'Hello', [ 'from' => '3000505' ] );

        $this->assertSame( '3000505', $this->request_json()['line_number'] );
    }

    public function test_missing_credentials_fails_without_request() {
        $this->set_credentials( 'farazsms', [ 'api_key' => '', 'line_number' => '90008361' ] );

        $result = ( new FarazSMS() )->send_result( '09123456789', 'Hello' );

        $this->assertFalse( $result->is_success() );
        $this->assertSame( 'texty_missing_credentials', $result->get_error_code() );
        $this->assertEmpty( $this->requests );
    }

    public function test_invalid_number_fails_without_request() {
        $result = ( new FarazSMS() )->send_result( 'abc-123', 'Hello' );

        $this->assertFalse( $result->is_success() );
        $this->assertSame( 'farazsms_invalid_number', $result->get_error_code() );
        $this->assertEmpty( $this->requests );
    }

    public function test_invalid_credentials() {
        $this->respond_with_fixture( 'farazsms', 'invalid-credentials' );

        $result = ( new FarazSMS() )->send_result( '09123456789', 'Hello' );

        $this->assertFalse( $result->is_success() );
        $this->assertSame( 'farazsms_invalid_credentials', $result->get_error_code() );
        $this->assertSame( 'Unauthorized: invalid Api-Key', $result->get_error_message() );
        $this->assertSame( 401, $result->get_http_status() );
    }

    public function test_insufficient_balance() {
        $this->respond_with_fixture( 'farazsms', 'insufficient-balance' );

        $result = ( new FarazSMS() )->send_result( '09123456789', 'Hello' );

        $this->assertFalse( $result->is_success() );
        $this->assertSame( 'farazsms_insufficient_balance', $result->get_error_code() );
        $this->assertSame( 'Insufficient account balance', $result->get_error_message() );
    }

    public function test_invalid_line_number() {
        $this->respond_with_fixture( 'farazsms', 'invalid-line' );

        $result = ( new FarazSMS() )->send_result( '09123456789', 'Hello' );

        $this->assertFalse( $result->is_success() );
        $this->assertSame( 'farazsms_invalid_sender', $result->get_error_code() );
        $this->assertSame( 'Line number is not accessible for this account', $result->get_error_message() );
    }

    public function test_error_envelope_inside_200_is_a_failure() {
        $this->respond_with_fixture( 'farazsms', 'error-envelope' );

        $result = ( new FarazSMS() )->send_result( '09123456789', 'Hello' );

        $this->assertFalse( $result->is_success() );
        $this->assertSame( 'farazsms_error', $result->get_error_code() );
        $this->assertSame( 'Message rejected by operator', $result->get_error_message() );
        $this->assertSame( 200, $result->get_http_status() );
    }

    public function test_2xx_without_message_id_is_a_failure() {
        $this->respond_with( 200, [ 'status' => 'success' ] );

        $result = ( new FarazSMS() )->send_result( '09123456789', 'Hello' );

        $this->assertFalse( $result->is_success() );
        $this->assertSame( 'texty_missing_message_id', $result->get_error_code() );
    }

    public function test_server_error() {
        $this->respond_with_fixture( 'farazsms', 'server-error' );

        $result = ( new FarazSMS() )->send_result( '09123456789', 'Hello' );

        $this->assertFalse( $result->is_success() );
        $this->assertSame( 'farazsms_503', $result->get_error_code() );
        $this->assertSame( 'Service Unavailable', $result->get_error_message() );
    }

    public function test_transport_error() {
        $this->respond_with_transport_error();

        $result = ( new FarazSMS() )->send_result( '09123456789', 'Hello' );

        $this->assertFalse( $result->is_success() );
        $this->assertSame( 'http_request_failed', $result->get_error_code() );
    }

    public function test_validate_success() {
        $this->respond_with_fixture( 'farazsms', 'validate-ok' );

        $result = ( new FarazSMS() )->validate(
            $this->validate_request(
                'farazsms',
                [
                    'api_key'     => 'faraz-test-api-key-1234',
                    'line_number' => '90008361',
                ]
            )
        );

        $this->assertSame(
            [
                'api_key'     => 'faraz-test-api-key-1234',
                'line_number' => '90008361',
            ],
            $result
        );
        $this->assert_request( 'GET', 'https://api.iranpayamak.com/ws/v1/account/balance' );
        $this->assert_request_header( 'Api-Key', 'faraz-test-api-key-1234' );
    }

    public function test_validate_invalid_credentials() {
        $this->respond_with_fixture( 'farazsms', 'validate-fail' );

        $result = ( new FarazSMS() )->validate(
            $this->validate_request(
                'farazsms',
                [
                    'api_key'     => 'bad-key',
                    'line_number' => '90008361',
                ]
            )
        );

        $this->assertWPError( $result );
        $this->assertSame( 'farazsms_invalid_credentials', $result->get_error_code() );
        $this->assertSame( 'Unauthorized: invalid Api-Key', $result->get_error_message() );
    }

    public function test_validate_transport_error() {
        $this->respond_with_transport_error();

        $result = ( new FarazSMS() )->validate(
            $this->validate_request(
                'farazsms',
                [
                    'api_key'     => 'faraz-test-api-key-1234',
                    'line_number' => '90008361',
                ]
            )
        );

        $this->assertWPError( $result );
        $this->assertSame( 'http_request_failed', $result->get_error_code() );
    }

    public function test_validate_requires_api_key_and_line_number() {
        $result = ( new FarazSMS() )->validate(
            $this->validate_request(
                'farazsms',
                [
                    'api_key'     => 'faraz-test-api-key-1234',
                    'line_number' => '',
                ]
            )
        );

        $this->assertWPError( $result );
        $this->assertSame( 'texty_missing_credentials', $result->get_error_code() );
        $this->assertEmpty( $this->requests );
    }
}
