<?php

namespace Texty\Models;

use Texty\Dependencies\WeDevs\WPKit\DataLayer\Model\BaseModel;
use Texty\Dependencies\WeDevs\WPKit\DataLayer\DataLayerFactory;

/**
 * SMS Statistics Model
 *
 * Represents a single SMS message transaction record with metadata.
 *
 * @since 2.0.0
 */
class SmsStat extends BaseModel {

    /**
     * Channel every row written by Lite's SMS pipeline carries. Rows logged
     * before the channel column existed count as SMS too.
     *
     * @since TEXTY_VERSION
     */
    const CHANNEL_SMS = 'sms';

    /**
     * Queued, not sent yet.
     *
     * @since TEXTY_VERSION
     */
    const STATUS_PENDING = 'pending';

    /**
     * Accepted by the provider.
     *
     * @since TEXTY_VERSION
     */
    const STATUS_SENT = 'sent';

    /**
     * Reported delivered by the provider (set by an add-on that receives delivery reports).
     *
     * @since TEXTY_VERSION
     */
    const STATUS_DELIVERED = 'delivered';

    /**
     * Reported read by the provider (set by an add-on that receives read reports).
     *
     * @since TEXTY_VERSION
     */
    const STATUS_READ = 'read';

    /**
     * Not sent, or reported failed by the provider.
     *
     * @since TEXTY_VERSION
     */
    const STATUS_FAILED = 'failed';

    /**
     * Object type identifier for hooks
     *
     * @var string
     */
    protected string $object_type = 'sms_stat';

    /**
     * Plugin hook prefix
     *
     * @var string
     */
    protected string $hook_prefix = 'texty_';

    /**
     * Cache group name
     *
     * @var string
     */
    protected string $cache_group = 'texty_sms_stats';

    /**
     * Default properties/schema
     *
     * @var array
     */
    protected array $data = [
        'receiver'           => '',
        'gateway'            => '',
        'status'             => 'pending',
        'notification_id'    => '',
        'notification_group' => '',
        'message'            => '',
        'response'           => '',
        'created_at'         => null,
        'updated_at'         => null,
        'reference_id'       => '',
        'channel'            => self::CHANNEL_SMS,
    ];

    /**
     * Type casting configuration
     *
     * @var array
     */
    protected array $casts = [
        'receiver'           => 'string',
        'gateway'            => 'string',
        'status'             => 'string',
        'notification_id'    => 'string',
        'notification_group' => 'string',
        'message'            => 'string',
        'response'           => 'string',
        'created_at'         => 'date',
        'updated_at'         => 'date',
        'reference_id'       => 'string',
        'channel'            => 'string',
    ];

    // --- Getters ---

    /**
     * Get receiver phone number
     *
     * @param string $context 'view' or 'edit'
     *
     * @return string
     * @since 2.0.0
     */
    public function get_receiver( string $context = 'view' ): string {
        return $this->get_prop( 'receiver', $context );
    }

    /**
     * Get SMS gateway name
     *
     * @param string $context 'view' or 'edit'
     *
     * @return string
     * @since 2.0.0
     */
    public function get_gateway( string $context = 'view' ): string {
        return $this->get_prop( 'gateway', $context );
    }

    /**
     * Get message status
     *
     * @param string $context 'view' or 'edit'
     *
     * @return string
     * @since 2.0.0
     */
    public function get_status( string $context = 'view' ): string {
        return $this->get_prop( 'status', $context );
    }

    /**
     * Get notification ID (e.g. 'registration', 'order_admin_processing')
     *
     * @param string $context 'view' or 'edit'
     *
     * @return string
     * @since 2.0.0
     */
    public function get_notification_id( string $context = 'view' ): string {
        return $this->get_prop( 'notification_id', $context );
    }

    /**
     * Get notification group ('wp', 'wc', 'dokan', or custom)
     *
     * @param string $context 'view' or 'edit'
     *
     * @return string
     * @since 2.0.0
     */
    public function get_notification_group( string $context = 'view' ): string {
        return $this->get_prop( 'notification_group', $context );
    }

    /**
     * Get the final, token-replaced message body that was sent
     *
     * @param string $context 'view' or 'edit'
     *
     * @return string
     * @since 2.0.0
     */
    public function get_message( string $context = 'view' ): string {
        return $this->get_prop( 'message', $context );
    }

    /**
     * Get the gateway response payload (JSON-encoded). For failed sends this
     * holds the WP_Error message + data; for successful sends it holds the
     * raw gateway response array.
     *
     * @param string $context 'view' or 'edit'
     *
     * @return string
     * @since 2.0.0
     */
    public function get_response( string $context = 'view' ): string {
        return $this->get_prop( 'response', $context );
    }

    /**
     * Get creation timestamp
     *
     * @param string $context 'view' or 'edit'
     *
     * @return \DateTimeInterface|null
     * @since 2.0.0
     */
    public function get_created_at( string $context = 'view' ) {
        return $this->get_prop( 'created_at', $context );
    }

    /**
     * Get last updated timestamp
     *
     * @param string $context 'view' or 'edit'
     *
     * @return \DateTimeInterface|null
     * @since 2.0.0
     */
    public function get_updated_at( string $context = 'view' ) {
        return $this->get_prop( 'updated_at', $context );
    }

    /**
     * Get external gateway reference ID
     *
     * @param string $context 'view' or 'edit'
     *
     * @return string|null
     * @since 2.0.0
     */
    public function get_reference_id( string $context = 'view' ): ?string {
        return $this->get_prop( 'reference_id', $context );
    }

    /**
     * Get the channel the message went out on ('sms' unless an add-on wrote another).
     *
     * @param string $context 'view' or 'edit'
     *
     * @return string
     * @since TEXTY_VERSION
     */
    public function get_channel( string $context = 'view' ): string {
        $channel = (string) $this->get_prop( 'channel', $context );

        return '' !== $channel ? $channel : self::CHANNEL_SMS;
    }

    // --- Setters ---

    /**
     * Set receiver phone number
     *
     * @param string $receiver
     *
     * @return void
     * @since 2.0.0
     */
    public function set_receiver( string $receiver ): void {
        $this->set_prop( 'receiver', $receiver );
    }

    /**
     * Set SMS gateway name
     *
     * @param string $gateway
     *
     * @return void
     * @since 2.0.0
     */
    public function set_gateway( string $gateway ): void {
        $this->set_prop( 'gateway', $gateway );
    }

    /**
     * Set message status
     *
     * @param string $status
     *
     * @return void
     * @since 2.0.0
     */
    public function set_status( string $status ): void {
        $this->set_prop( 'status', $status );
    }

    /**
     * Set notification ID
     *
     * @param string|null $notification_id
     *
     * @return void
     * @since 2.0.0
     */
    public function set_notification_id( ?string $notification_id ): void {
        $this->set_prop( 'notification_id', null === $notification_id ? '' : $notification_id );
    }

    /**
     * Set notification group
     *
     * @param string|null $notification_group
     *
     * @return void
     * @since 2.0.0
     */
    public function set_notification_group( ?string $notification_group ): void {
        $this->set_prop( 'notification_group', null === $notification_group ? '' : $notification_group );
    }

    /**
     * Set the final, token-replaced message body
     *
     * @param string|null $message
     *
     * @return void
     * @since 2.0.0
     */
    public function set_message( ?string $message ): void {
        $this->set_prop( 'message', null === $message ? '' : $message );
    }

    /**
     * Set the gateway response payload. Arrays/objects are JSON-encoded;
     * strings are stored as-is.
     *
     * @param mixed $response
     *
     * @return void
     * @since 2.0.0
     */
    public function set_response( $response ): void {
        if ( null === $response ) {
            $this->set_prop( 'response', '' );
            return;
        }
        if ( is_string( $response ) ) {
            $this->set_prop( 'response', $response );
            return;
        }
        $this->set_prop( 'response', wp_json_encode( $response ) ?? '' );
    }

    /**
     * Set creation timestamp
     *
     * @param string|int|\DateTimeInterface|null $date
     *
     * @return void
     * @since 2.0.0
     */
    public function set_created_at( $date ): void {
        $this->set_date_prop( 'created_at', $date );
    }

    /**
     * Set last updated timestamp
     *
     * @param string|int|\DateTimeInterface|null $date
     *
     * @return void
     * @since 2.0.0
     */
    public function set_updated_at( $date ): void {
        $this->set_date_prop( 'updated_at', $date );
    }

    /**
     * Set external gateway reference ID
     *
     * Safety net: converts null to empty string to prevent type errors
     *
     * @param string|null $reference_id
     *
     * @return void
     * @since 2.0.0
     */
    public function set_reference_id( ?string $reference_id ): void {
        // Safety net: convert null to empty string
        if ( null === $reference_id ) {
            $reference_id = '';
        }
        $this->set_prop( 'reference_id', $reference_id );
    }

    /**
     * Set the channel. Empty or null falls back to SMS.
     *
     * @param string|null $channel Channel key, for example 'sms'.
     *
     * @return void
     * @since TEXTY_VERSION
     */
    public function set_channel( ?string $channel ): void {
        $channel = null === $channel ? '' : sanitize_key( $channel );

        $this->set_prop( 'channel', '' !== $channel ? $channel : self::CHANNEL_SMS );
    }

    /**
     * Every status a log row can hold.
     *
     * @return string[]
     * @since TEXTY_VERSION
     */
    public static function statuses(): array {
        return [
            self::STATUS_PENDING,
            self::STATUS_SENT,
            self::STATUS_DELIVERED,
            self::STATUS_READ,
            self::STATUS_FAILED,
        ];
    }

    /**
     * Statuses that count as "sent" in the dashboard tiles and delivery rate.
     * Delivered and Read are later stages of a sent message, so moving a row
     * there never lowers the numbers.
     *
     * @return string[]
     * @since TEXTY_VERSION
     */
    public static function sent_statuses(): array {
        return [ self::STATUS_SENT, self::STATUS_DELIVERED, self::STATUS_READ ];
    }

    /**
     * Channels the Logs screen can show and filter by, keyed by the stored
     * value. Lite registers SMS itself; an add-on that writes rows on another
     * channel registers it through the `texty_log_channels` filter.
     *
     * With SMS alone the Logs screen looks as it did before channels existed:
     * no Channel column or filter, and no Delivered or Read tabs.
     *
     * @return array<string, array{label: string, reports_delivery: bool}> Channel key => details.
     * @since TEXTY_VERSION
     */
    public static function channels(): array {
        $sms = [
            self::CHANNEL_SMS => [
                'label'            => __( 'SMS', 'texty' ),
                'reports_delivery' => false,
            ],
        ];

        /**
         * Register a log channel.
         *
         * Add an entry keyed by the value your add-on stores in the log row's
         * `channel` column:
         *
         *     $channels['my_channel'] = [
         *         'label'            => __( 'My channel', 'my-addon' ),
         *         'reports_delivery' => true, // It reports Delivered and Read.
         *     ];
         *
         * Lite's own SMS entry cannot be replaced.
         *
         * @since TEXTY_VERSION
         *
         * @param array<string, array{label: string, reports_delivery: bool}> $channels Channel key => details.
         */
        $filtered = apply_filters( 'texty_log_channels', $sms );

        $channels = $sms;

        if ( ! is_array( $filtered ) ) {
            return $channels;
        }

        foreach ( $filtered as $key => $details ) {
            $key = sanitize_key( (string) $key );

            if ( '' === $key || isset( $channels[ $key ] ) || ! is_array( $details ) ) {
                continue;
            }

            $label = isset( $details['label'] ) ? trim( (string) $details['label'] ) : '';

            $channels[ $key ] = [
                'label'            => '' !== $label ? $label : $key,
                'reports_delivery' => ! empty( $details['reports_delivery'] ),
            ];
        }

        return $channels;
    }

    /**
     * Channel key => label, for display.
     *
     * @return array<string, string>
     * @since TEXTY_VERSION
     */
    public static function channel_labels(): array {
        return wp_list_pluck( self::channels(), 'label' );
    }

    /**
     * Whether an add-on has registered a channel besides SMS. Only then does
     * the Logs screen show the Channel column and filter.
     *
     * @param array|null $channels Result of channels(), when the caller has it.
     *
     * @return bool
     * @since TEXTY_VERSION
     */
    public static function has_multiple_channels( ?array $channels = null ): bool {
        return count( null === $channels ? self::channels() : $channels ) > 1;
    }

    /**
     * Whether any registered channel reports Delivered and Read. Only then
     * does the Logs screen show the Delivered and Read tabs.
     *
     * @param array|null $channels Result of channels(), when the caller has it.
     *
     * @return bool
     * @since TEXTY_VERSION
     */
    public static function has_delivery_reports( ?array $channels = null ): bool {
        foreach ( null === $channels ? self::channels() : $channels as $details ) {
            if ( ! empty( $details['reports_delivery'] ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bulk set properties
     *
     * @param array $props
     *
     * @return void
     * @since 2.0.0
     */
    public function set_props( array $props ): void {
        foreach ( $props as $key => $value ) {
            $method = 'set_' . $key;
            if ( method_exists( $this, $method ) ) {
                $this->$method( $value );
            }
        }
    }

    /**
     * Get sent SMS records between two dates (for volume chart)
     *
     * @param string $start_date Date in 'Y-m-d' format
     * @param string $end_date   Date in 'Y-m-d' format
     *
     * @return array Array with 'total' and 'items' keys
     * @since 2.0.0
     */
    public static function get_sent_sms_between_dates( string $start_date, string $end_date ): array {
        $store = DataLayerFactory::make_store( self::class );
        if ( ! $store ) {
            error_log( sprintf( 'Texty SmsStat error: Failed to create data store for %s.', self::class ) );

            return [
                'total' => 0,
                'items' => [],
            ];
        }

        $start_datetime = $start_date . ' 00:00:00';
        $end_datetime   = $end_date . ' 23:59:59';

        $result = $store->query(
            [
				'per_page'   => -1,
				'date_query' => [
					'column' => 'created_at',
					'after'  => $start_datetime,
					'before' => $end_datetime,
				],
			]
        );

        // Ensure result is an array with proper structure
        if ( ! is_array( $result ) ) {
            return [
                'total' => 0,
                'items' => [],
            ];
        }

        return $result;
    }
        /**
     * Get sent SMS records between two dates (for volume chart)
     *
     * @param string $start_date Date in 'Y-m-d' format
     * @param string $end_date   Date in 'Y-m-d' format
     *
     * @return array Array with 'total' and 'items' keys
     * @since 2.0.0
     */
    public static function get_successful_sent_sms_between_dates( string $start_date, string $end_date ): array {
        $store = DataLayerFactory::make_store( self::class );
        if ( ! $store ) {
            error_log( sprintf( 'Texty SmsStat error: Failed to create data store for %s.', self::class ) );

            return [
                'total' => 0,
                'items' => [],
            ];
        }

        $start_datetime = $start_date . ' 00:00:00';
        $end_datetime   = $end_date . ' 23:59:59';

        $result = $store->query(
            [
				'per_page'   => -1,
				'date_query' => [
					'column' => 'created_at',
					'status' => 'sent',
					'after'  => $start_datetime,
					'before' => $end_datetime,
				],
			]
        );

        // Ensure result is an array with proper structure
        if ( ! is_array( $result ) ) {
            return [
                'total' => 0,
                'items' => [],
            ];
        }

        return $result;
    }
}
