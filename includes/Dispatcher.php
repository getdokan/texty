<?php

namespace Texty;

use Texty\Integrations\Dokan;
use Texty\Integrations\WooCommerce;
use Texty\Models\SmsStat;
use Texty\Dependencies\WeDevs\WPKit\DataLayer\DataLayerFactory;
use Texty\Gateways\GatewayInterface;
use Texty\Gateways\Secrets;
use WP_Comment;
use WP_Error;

/**
 * Dispatcher Class
 */
class Dispatcher {

    /**
     * Initialize
     */
    public function __construct() {

        // WordPress Events
        add_action( 'user_register', [ $this, 'user_register' ] );
        add_action( 'comment_post', [ $this, 'new_comment' ] );

        // SMS Logging via gateway hooks
        add_action( 'texty_after_send_sms', [ $this, 'log_sms' ], 10, 4 );
        add_action( 'texty_send_sms_no_gateway', [ $this, 'log_no_gateway' ], 10, 3 );

        // Load integrations
        $this->register_integrations();
    }

    /**
     * Register integrations via hook for extensibility.
     *
     * @return void
     */
    private function register_integrations() {
        /**
         * Fires to allow registration of custom integrations.
         *
         * Default handler loads WooCommerce and Dokan integrations
         * when their respective plugins are active.
         */
        do_action( 'texty_register_integrations' );

        // Load built-in integrations conditionally
        if ( class_exists( 'WooCommerce' ) ) {
            new WooCommerce();
        }

        if ( class_exists( 'WeDevs_Dokan' ) ) {
            new Dokan();
        }
    }

    /**
     * Send message upon user registration
     *
     * @param int $user_id
     *
     * @return void
     */
    public function user_register( $user_id ) {
        texty()->queue()->push( 'registration', [ 'user_id' => (int) $user_id ] );
    }

    /**
     * Send message upon a new comment
     *
     * @param int $comment_id
     *
     * @return void
     */
    public function new_comment( $comment_id ) {
        // The comment may have been deleted, trashed, or flagged as spam
        // (e.g. by an anti-spam plugin hooked on `comment_post`) before this
        // runs. Bail so we don't render and bill an SMS for a comment that no
        // longer exists.
        if ( ! get_comment( $comment_id ) instanceof WP_Comment ) {
            return;
        }

        texty()->queue()->push( 'comment', [ 'comment_id' => (int) $comment_id ] );
    }

    /**
     * Log SMS message to database via gateway hook
     *
     * Uses DataLayer for type-safe, cached, and hookable SMS logging.
     *
     * @param mixed                  $result  The send result (bool, array, or WP_Error)
     * @param string                 $to      Recipient phone number
     * @param string                 $message The message body
     * @param GatewayInterface|false $gateway The gateway instance or false
     *
     * @return void
     */
    public function log_sms( $result, $to, $message, $gateway ) {
        $store = DataLayerFactory::make_store( SmsStat::class );

        if ( null === $store ) {
            return;
        }

        $gateway_name = $gateway ? $gateway->name() : texty()->settings()->gateway();

        // Determine status based on result
        $status = is_wp_error( $result ) ? 'failed' : 'sent';

        // Extract reference_id from gateway response
        $reference_id = $this->extract_reference_id( $result );
        if ( null === $reference_id ) {
            $reference_id = '';
        }

        // Pull notification context off the registry — set by
        // `Notification::send()` around its `$gateway->send()` loop.
        $notification       = texty()->notifications()->get_active();
        $notification_id    = $notification ? (string) $notification->get_id() : '';
        $notification_group = $notification ? (string) $notification->get_group() : '';

        // Create and save SMS record using DataLayer.
        // `set_receiver` is typed `string`; coerce defensively so a failed
        // send with a null/missing recipient still logs instead of fatalling.
        $sms = new SmsStat();
        $sms->set_props(
            [
                'receiver'           => is_string( $to ) ? $to : '',
                'gateway'            => $gateway_name ? $gateway_name : '',
                'status'             => $status,
                'notification_id'    => $notification_id,
                'notification_group' => $notification_group,
                'message'            => is_string( $message ) ? $message : '',
                'response'           => $this->encode_response( $result, $gateway ),
                'reference_id'       => is_scalar( $reference_id ) ? (string) $reference_id : '',
                'channel'            => SmsStat::CHANNEL_SMS,
                'created_at'         => current_time( 'mysql' ),
                'updated_at'         => current_time( 'mysql' ),
            ]
        );

        $store->create( $sms );
    }

    /**
     * Log a message that couldn't be sent because no gateway is active.
     *
     * Written as a failed row (with the `texty_no_gateway` reason), so the
     * order note's "details in Texty → Logs" has an entry to point to.
     *
     * @since 2.2.0
     *
     * @param WP_Error $error   The `texty_no_gateway` error
     * @param string   $to      Recipient phone number
     * @param string   $message The message body
     *
     * @return void
     */
    public function log_no_gateway( $error, $to, $message ) {
        $this->log_sms( $error, $to, $message, false );
    }

    /**
     * Normalize the gateway result into a JSON-friendly payload for the
     * `response` column. WP_Error gets unpacked into code/message/data so
     * the failure is human-readable; arrays/objects are passed through;
     * scalars are JSON-encoded as-is.
     *
     * The gateway's saved secrets (its `password` fields) are scrubbed from
     * the payload, since some providers echo credentials back in responses.
     *
     * @param mixed                  $result  The send result (bool, array, or WP_Error).
     * @param GatewayInterface|false $gateway The gateway that sent it.
     *
     * @return array|string|null
     */
    private function encode_response( $result, $gateway ) {
        if ( is_wp_error( $result ) ) {
            $result = [
                'code'    => $result->get_error_code(),
                'message' => $result->get_error_message(),
                'data'    => $result->get_error_data(),
            ];
        }

        if ( $gateway instanceof GatewayInterface ) {
            $result = Secrets::redact( $result, Secrets::values( $gateway ) );
        }

        return $result;
    }

    private function extract_reference_id( $result ) {
        if ( ! is_array( $result ) ) {
            return null;
        }

        $id_keys = [ 'sid', 'message-id', 'message_uuid', 'apiMsgId', 'reference_id' ];

        foreach ( $id_keys as $key ) {
            if ( ! empty( $result[ $key ] ) ) {
                $value = $result[ $key ];

                // Plivo wraps message_uuid in an array — flatten to the first id.
                if ( is_array( $value ) ) {
                    $value = reset( $value );
                }

                return $value;
            }
        }

        return null;
    }
}
