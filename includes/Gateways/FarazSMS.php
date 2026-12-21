<?php

namespace Texty\Gateways;

use Texty\Http\Response;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Faraz SMS Class
 *
 * Iranian SMS provider. Sends messages through the JSON REST API using an
 * Api-Key header.
 *
 * @since 2.2.2
 *
 * @see https://docs.farazsms.com
 */
class FarazSMS extends AbstractGateway implements HasDocLink {

    /**
     * Default API base URL
     */
    const BASE_URL = 'https://api.iranpayamak.com';

    /**
     * Registry key
     *
     * @var string
     */
    protected $key = 'farazsms';

    /**
     * Get the API documentation link
     *
     * @since 2.2.2
     *
     * @return string
     */
    public function doc_link() {
        return 'https://docs.farazsms.com';
    }

    /**
     * Gateway metadata
     *
     * @since 2.2.2
     *
     * @return array
     */
    protected function meta() {
        return [
            'status'            => Metadata::STATUS_STABLE,
            'regions'           => [ 'IR' ],
            'features'          => [
                'unicode'       => true,
                'sender_id'     => true,
                'template'      => false,
                'balance_check' => true,
            ],
            'validation'        => 'live',
            'template_required' => false,
            'sandbox'           => false,
        ];
    }

    /**
     * Get the name
     *
     * @return string
     */
    public function name() {
        return __( 'Faraz SMS', 'texty' );
    }

    /**
     * Get the description
     *
     * @return string
     */
    public function description() {
        return sprintf(
            /* translators: 1: URL to the Faraz SMS website, 2: URL to the Faraz SMS API documentation */
            __(
                'Send SMS with <a href="%1$s" target="_blank">Faraz SMS</a> (Iran). Create an API Key in your Faraz SMS panel under Web Service &rarr; Access Keys and enter your sender line number. See the <a href="%2$s" target="_blank">Faraz SMS documentation</a> for setup details.',
                'texty'
            ),
            'https://farazsms.com',
            'https://docs.farazsms.com'
        );
    }

    /**
     * Get the logo
     *
     * @return string
     */
    public function logo() {
        return TEXTY_URL . '/assets/images/gateways/common-sms.png';
    }

    /**
     * Get the settings
     *
     * @return array
     */
    public function get_settings() {
        $creds = $this->creds();

        return [
            'api_key'     => [
                'name'  => __( 'API Key', 'texty' ),
                'type'  => 'password',
                'value' => $this->cred( $creds, 'api_key' ),
                'help'  => __( 'Create an API Key in your Faraz SMS panel under Web Service → Access Keys.', 'texty' ),
            ],
            'line_number' => [
                'name'  => __( 'Line Number', 'texty' ),
                'type'  => 'text',
                'value' => $this->cred( $creds, 'line_number' ),
                'help'  => __( 'Your Faraz SMS sender line number, e.g. 3000505 or 90008361.', 'texty' ),
            ],
        ];
    }

    /**
     * Send SMS
     *
     * @since 2.2.2
     *
     * @param string $to
     * @param string $message
     * @param array  $options Per-message options, see SendOptions
     *
     * @return Result
     */
    public function send_result( $to, $message, $options = [] ) {
        $options     = SendOptions::normalize( $options );
        $creds       = $this->creds();
        $api_key     = $this->cred( $creds, 'api_key' );
        $line_number = '' !== $options['from'] ? $options['from'] : $this->cred( $creds, 'line_number' );

        if ( '' === $api_key || '' === $line_number ) {
            return Result::failure(
                'texty_missing_credentials',
                __( 'Faraz SMS API Key and Line Number are required.', 'texty' )
            );
        }

        $recipient = $this->normalize_number( $to );

        if ( '' === $recipient ) {
            return Result::failure(
                'farazsms_invalid_number',
                __( 'The phone number must be a valid mobile number, e.g. 09123456789 or +989123456789.', 'texty' )
            );
        }

        $response = $this->http()->post(
            $this->base_url( self::BASE_URL, $creds ) . '/ws/v1/sms/simple',
            [
                'headers' => $this->auth_headers( $api_key ),
                'json'    => [
                    'text'          => (string) $message,
                    'recipients'    => [ $recipient ],
                    'line_number'   => $line_number,
                    'number_format' => 'english',
                ],
            ]
        );

        $failure = $this->transport_failure( $response );

        if ( $failure ) {
            return $failure;
        }

        if ( ! $response->is_2xx() || $this->is_error_envelope( $response ) ) {
            return Result::failure(
                $this->error_code( $response ),
                $this->error_message( $response ),
                $response
            );
        }

        return Result::success( $this->extract_message_id( $response ), $response );
    }

    /**
     * Validate a REST API request
     *
     * Verifies the API Key against the account balance endpoint without
     * sending a message.
     *
     * @param WP_REST_Request $request
     *
     * @return WP_Error|array
     */
    public function validate( $request ) {
        $creds       = $this->request_creds( $request );
        $api_key     = trim( sanitize_text_field( $this->cred( $creds, 'api_key' ) ) );
        $line_number = trim( sanitize_text_field( $this->cred( $creds, 'line_number' ) ) );

        if ( '' === $api_key || '' === $line_number ) {
            return new WP_Error(
                'texty_missing_credentials',
                __( 'Faraz SMS API Key and Line Number are required.', 'texty' )
            );
        }

        $response = $this->http()->get(
            $this->base_url( self::BASE_URL, $creds ) . '/ws/v1/account/balance',
            [
                'headers' => $this->auth_headers( $api_key ),
            ]
        );

        if ( $response->is_transport_error() ) {
            return $response->get_error();
        }

        if ( ! $response->is_2xx() || $this->is_error_envelope( $response ) || null === $response->json() ) {
            return new WP_Error(
                $this->error_code( $response ),
                $this->error_message( $response ),
                $response->payload()
            );
        }

        return [
            'api_key'     => $api_key,
            'line_number' => $line_number,
        ];
    }

    /**
     * Build the Api-Key auth headers
     *
     * The Api-Key header is case-sensitive on the Faraz SMS web service.
     *
     * @param string $api_key
     *
     * @return array
     */
    private function auth_headers( $api_key ) {
        return [
            'Api-Key' => $api_key,
            'Accept'  => 'application/json',
        ];
    }

    /**
     * Normalize a recipient phone number
     *
     * Converts Persian and Arabic-Indic digits to ASCII, strips formatting
     * characters, and normalizes Iranian mobile numbers (+98 / 0098 / 98 / 9)
     * to the 09xxxxxxxxx format expected by Faraz SMS.
     *
     * @param string $to
     *
     * @return string Empty string when the number is not valid
     */
    private function normalize_number( $to ) {
        $persian = [ '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ];
        $arabic  = [ '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' ];
        $english = [ '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' ];

        $number = str_replace( $persian, $english, (string) $to );
        $number = str_replace( $arabic, $english, $number );
        $number = (string) preg_replace( '/[\s\-\.\(\)]+/', '', $number );

        if ( 1 === preg_match( '/^(?:\+98|0098|98)(9\d{9})$/', $number, $matches ) ) {
            return '0' . $matches[1];
        }

        if ( 1 === preg_match( '/^(9\d{9})$/', $number, $matches ) ) {
            return '0' . $matches[1];
        }

        if ( 1 === preg_match( '/^(09\d{9})$/', $number, $matches ) ) {
            return $matches[1];
        }

        if ( 1 === preg_match( '/^\+?[1-9]\d{7,14}$/', $number ) ) {
            return $number;
        }

        return '';
    }

    /**
     * Whether the JSON response uses the API's error envelope
     *
     * @param Response $response
     *
     * @return bool
     */
    private function is_error_envelope( Response $response ) {
        $status = $response->get( 'status' );

        return is_string( $status ) && 'error' === strtolower( trim( $status ) );
    }

    /**
     * Extract the message ID from a successful send response
     *
     * @param Response $response
     *
     * @return string
     */
    private function extract_message_id( Response $response ) {
        $data = $response->get( 'data' );

        if ( is_scalar( $data ) && ! is_bool( $data ) ) {
            return trim( (string) $data );
        }

        foreach ( [ 'data.id', 'data.message_id', 'data.bulk_id', 'id', 'message_id' ] as $path ) {
            $value = $response->get( $path );

            if ( is_scalar( $value ) && ! is_bool( $value ) && '' !== trim( (string) $value ) ) {
                return trim( (string) $value );
            }
        }

        return '';
    }

    /**
     * Derive an error code from a Faraz SMS error response
     *
     * @param Response $response
     *
     * @return string
     */
    private function error_code( Response $response ) {
        $status = $response->status();

        if ( 401 === $status || 403 === $status ) {
            return 'farazsms_invalid_credentials';
        }

        $message = $this->raw_error_text( $response );

        $map = [
            'unauthorized'   => 'farazsms_invalid_credentials',
            'api key'        => 'farazsms_invalid_credentials',
            'api-key'        => 'farazsms_invalid_credentials',
            'balance'        => 'farazsms_insufficient_balance',
            'credit'         => 'farazsms_insufficient_balance',
            'line'           => 'farazsms_invalid_sender',
            'sender'         => 'farazsms_invalid_sender',
            'recipient'      => 'farazsms_invalid_number',
            'mobile'         => 'farazsms_invalid_number',
            'phone'          => 'farazsms_invalid_number',
        ];

        if ( '' !== $message ) {
            foreach ( $map as $needle => $code ) {
                if ( false !== stripos( $message, $needle ) ) {
                    return $code;
                }
            }
        }

        if ( $response->is_2xx() ) {
            return 'farazsms_error';
        }

        return 'farazsms_' . $status;
    }

    /**
     * Pull a readable error message from a Faraz SMS response
     *
     * @param Response $response
     *
     * @return string Falls back to the HTTP reason phrase
     */
    private function error_message( Response $response ) {
        $message = $this->raw_error_text( $response );

        if ( '' !== $message ) {
            return $message;
        }

        $phrase = get_status_header_desc( $response->status() );

        if ( '' !== $phrase ) {
            return $phrase;
        }

        return __( 'Unknown Faraz SMS API error.', 'texty' );
    }

    /**
     * Read the provider's error text from a JSON response
     *
     * @param Response $response
     *
     * @return string
     */
    private function raw_error_text( Response $response ) {
        foreach ( [ 'message', 'error' ] as $key ) {
            $value = $response->get( $key );

            if ( is_string( $value ) && '' !== trim( $value ) ) {
                return trim( $value );
            }
        }

        return '';
    }
}
