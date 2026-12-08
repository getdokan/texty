<?php
/**
 * SMS Logs REST controller.
 *
 * Routes:
 *   GET /texty/v1/logs           — paged listing for the SMS Logs UI.
 *   GET /texty/v1/logs/export    — CSV download of the (filtered) log set.
 *   GET /texty/v1/logs/{id}      — single row drill-in for the "View Log" panel.
 *
 * Storage: reads from `wp_texty_sms_stat` via the SmsStatStore data layer.
 *
 * @package Texty\Api
 * @since   2.0.0
 */

namespace Texty\Api;

use Texty\Models\SmsStat;
use Texty\Models\SmsStatStore;
use Texty\Dependencies\WeDevs\WPKit\DataLayer\DataLayerFactory;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Logs Class
 */
class Logs extends Base {

    const DEFAULT_PER_PAGE  = 10;
    const MAX_PER_PAGE      = 100;
    const EXPORT_BATCH_SIZE = 500;

    /**
     * Type labels already built this request, keyed by "id|group".
     *
     * @var array<string, string>
     */
    private $type_labels = [];

    /**
     * Channel labels for the current request, from SmsStat::channels().
     * Reset at the start of each route callback, since the controller
     * instance outlives a single request.
     *
     * @var array<string, string>|null
     */
    private $channel_labels = null;

    /**
     * Constructor.
     *
     * @since 2.0.0
     */
    public function __construct() {
        $this->namespace = 'texty/v1';
        $this->rest_base = 'logs';
    }

    /**
     * Register routes.
     *
     * @return void
     * @since 2.0.0
     */
    public function register_routes() {
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base,
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [ $this, 'get_items' ],
                    'permission_callback' => [ $this, 'admin_permissions_check' ],
                    'args'                => [
                        'page'     => [
                            'description' => __( 'Current page number.', 'texty' ),
                            'type'        => 'integer',
                            'default'     => 1,
                        ],
                        'per_page' => [
                            'description' => __( 'Items per page.', 'texty' ),
                            'type'        => 'integer',
                            'default'     => self::DEFAULT_PER_PAGE,
                        ],
                        'status'   => [
                            'description' => __( 'Filter by status.', 'texty' ),
                            'type'        => 'string',
                            'enum'        => array_merge( [ '' ], SmsStat::statuses() ),
                            'default'     => '',
                        ],
                        'channel'  => [
                            'description' => __( 'Filter by channel, for example sms.', 'texty' ),
                            'type'        => 'string',
                            'default'     => '',
                        ],
                        'type'     => [
                            'description' => __( 'Filter by notification id.', 'texty' ),
                            'type'        => 'string',
                            'default'     => '',
                        ],
                        'search'   => [
                            'description' => __( 'Free-text search.', 'texty' ),
                            'type'        => 'string',
                            'default'     => '',
                        ],
                        'orderby'  => [
                            'description' => __( 'Sort field.', 'texty' ),
                            'type'        => 'string',
                            'default'     => 'created_at',
                        ],
                        'order'    => [
                            'description' => __( 'Sort direction.', 'texty' ),
                            'type'        => 'string',
                            'enum'        => [ 'asc', 'desc' ],
                            'default'     => 'desc',
                        ],
                    ],
                ],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/export',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [ $this, 'export' ],
                    'permission_callback' => [ $this, 'admin_permissions_check' ],
                    'args'                => [
                        'status' => [
                            'description' => __( 'Filter by status.', 'texty' ),
                            'type'        => 'string',
                            'enum'        => array_merge( [ '' ], SmsStat::statuses() ),
                            'default'     => '',
                        ],
                        'channel' => [
                            'description' => __( 'Filter by channel, for example sms.', 'texty' ),
                            'type'        => 'string',
                            'default'     => '',
                        ],
                        'type'   => [
                            'description' => __( 'Filter by notification id.', 'texty' ),
                            'type'        => 'string',
                            'default'     => '',
                        ],
                        'search' => [
                            'description' => __( 'Free-text search.', 'texty' ),
                            'type'        => 'string',
                            'default'     => '',
                        ],
                    ],
                ],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/(?P<id>\d+)',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [ $this, 'get_item' ],
                    'permission_callback' => [ $this, 'admin_permissions_check' ],
                    'args'                => [
                        'id' => [
                            'description' => __( 'Log entry ID.', 'texty' ),
                            'type'        => 'integer',
                            'required'    => true,
                        ],
                    ],
                ],
                [
                    'methods'             => WP_REST_Server::DELETABLE,
                    'callback'            => [ $this, 'cancel_pending' ],
                    'permission_callback' => [ $this, 'admin_permissions_check' ],
                    'args'                => [
                        'id' => [
                            'description' => __( 'Pending log entry ID.', 'texty' ),
                            'type'        => 'integer',
                            'required'    => true,
                        ],
                    ],
                ],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/(?P<id>\d+)/send',
            [
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [ $this, 'send_now' ],
                    'permission_callback' => [ $this, 'admin_permissions_check' ],
                    'args'                => [
                        'id' => [
                            'description' => __( 'Pending log entry ID.', 'texty' ),
                            'type'        => 'integer',
                            'required'    => true,
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * POST /logs/{id}/send — send a queued (pending) notification right now
     * instead of waiting for the background worker.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return WP_REST_Response|WP_Error
     * @since 2.2.0
     */
    public function send_now( $request ) {
        $result = texty()->queue()->send_now( (int) $request->get_param( 'id' ) );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return rest_ensure_response( [ 'success' => true ] );
    }

    /**
     * DELETE /logs/{id} — cancel a queued (pending) notification without
     * sending it. Only pending rows can be deleted; sent/failed history stays.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return WP_REST_Response|WP_Error
     * @since 2.2.0
     */
    public function cancel_pending( $request ) {
        $result = texty()->queue()->cancel( (int) $request->get_param( 'id' ) );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return rest_ensure_response( [ 'success' => true ] );
    }

    /**
     * GET /logs — paged listing.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return WP_REST_Response
     * @since 2.0.0
     */
    public function get_items( $request ) {
        $this->channel_labels = null; // Read the add-on channels afresh for each request.

        $store = DataLayerFactory::make_store( SmsStat::class );
        if ( ! $store ) {
            return rest_ensure_response(
                [
                    'items'        => [],
                    'total'        => 0,
                    'per_page'     => self::DEFAULT_PER_PAGE,
                    'current_page' => 1,
                    'total_pages'  => 0,
                    'channels'     => $this->present_channels(),
                ]
            );
        }

        $per_page = max( 1, min( (int) $request->get_param( 'per_page' ), self::MAX_PER_PAGE ) );
        $page     = max( 1, (int) $request->get_param( 'page' ) );
        $status   = sanitize_key( (string) $request->get_param( 'status' ) );
        $channel  = sanitize_key( (string) $request->get_param( 'channel' ) );
        $type     = sanitize_key( (string) $request->get_param( 'type' ) );
        $search   = sanitize_text_field( (string) $request->get_param( 'search' ) );
        $orderby  = sanitize_key( (string) $request->get_param( 'orderby' ) );
        $order    = strtoupper( (string) $request->get_param( 'order' ) ) === 'ASC' ? 'ASC' : 'DESC';

        // BaseDataStore::query falls back to the id column when orderby
        // isn't a known field, so unknown values silently degrade to the
        // closest analogue (id DESC ≈ created_at DESC) instead of erroring.
        $args = [
            'per_page' => $per_page,
            'page'     => $page,
            'orderby'  => '' !== $orderby ? $orderby : 'created_at',
            'order'    => $order,
        ];
        if ( '' !== $status ) {
            $args['status'] = $status;
        }
        if ( '' !== $type ) {
            $args['notification_id'] = $type;
        }
        if ( '' !== $search ) {
            $args['search'] = $search;
        }

        if ( $this->add_channel_arg( $args, $channel ) ) {
            $result = $store->query( $args );
        } else {
            $result = [];
        }
        $items = is_array( $result['items'] ?? null ) ? $result['items'] : [];

        $payload = [
            'items'        => array_map( [ $this, 'present_row' ], $items ),
            'total'        => (int) ( $result['total'] ?? 0 ),
            'per_page'     => (int) ( $result['per_page'] ?? $per_page ),
            'current_page' => (int) ( $result['current_page'] ?? $page ),
            'total_pages'  => (int) ( $result['total_pages'] ?? 0 ),
            'channels'     => $this->present_channels(),
        ];

        return rest_ensure_response( $payload );
    }

    /**
     * GET /logs/{id} — single row.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return WP_REST_Response|WP_Error
     * @since 2.0.0
     */
    public function get_item( $request ) {
        $this->channel_labels = null; // Read the add-on channels afresh for each request.

        $id    = (int) $request->get_param( 'id' );
        $store = DataLayerFactory::make_store( SmsStat::class );
        if ( ! $store ) {
            return new WP_Error( 'texty_no_store', __( 'Logs store unavailable.', 'texty' ), [ 'status' => 500 ] );
        }

        // BaseDataStore::read() takes a hydrated model by reference and throws
        // when the row is missing, so it can't be fed a bare id. Query by the
        // id column instead — it returns the same raw row shape present_row()
        // already consumes for the listing, and an empty set on not-found.
        $result = $store->query(
            [
                'id'          => $id,
                'per_page'    => 1,
                'count_total' => false,
            ]
        );
        $items  = is_array( $result['items'] ?? null ) ? $result['items'] : [];

        if ( empty( $items ) ) {
            return new WP_Error( 'texty_log_not_found', __( 'Log entry not found.', 'texty' ), [ 'status' => 404 ] );
        }

        return rest_ensure_response( $this->present_row( $items[0] ) );
    }

    /**
     * GET /logs/export — stream the (optionally filtered) log set as a CSV
     * download. Honours the same `status` / `type` / `search` filters as the
     * listing so the export matches what the user sees.
     *
     * Opened directly in a browser tab (not via apiFetch), so the frontend must
     * pass `_wpnonce` on the query string for REST cookie auth to succeed.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return WP_Error|void Streams CSV and exits on success.
     * @since 2.0.0
     */
    public function export( $request ) {
        $this->channel_labels = null; // Read the add-on channels afresh for each request.

        $store = DataLayerFactory::make_store( SmsStat::class );
        if ( ! $store ) {
            return new WP_Error( 'texty_no_store', __( 'Logs store unavailable.', 'texty' ), [ 'status' => 500 ] );
        }

        $status  = sanitize_key( (string) $request->get_param( 'status' ) );
        $channel = sanitize_key( (string) $request->get_param( 'channel' ) );
        $type    = sanitize_key( (string) $request->get_param( 'type' ) );
        $search  = sanitize_text_field( (string) $request->get_param( 'search' ) );

        // Streamed in batches instead of one per_page => -1 query, so a large
        // log table never sits in memory (or in the object cache) all at once.
        //
        // Keyset pagination on the primary key (id DESC, then id < last id)
        // instead of LIMIT/OFFSET: rows sharing a created_at second can't be
        // skipped or repeated across batches, and rows inserted (new SMS) or
        // deleted (claimed pending rows) mid-export can't shift later batches.
        // Capping at the highest id at export start keeps new rows out.
        $newest = $store->query(
            [
                'per_page'    => 1,
                'orderby'     => 'id',
                'order'       => 'DESC',
                'no_cache'    => true,
                'count_total' => false,
            ]
        );
        $max_id = isset( $newest['items'][0] ) ? (int) ( (array) $newest['items'][0] )['id'] : 0;

        $args = [
            'per_page'    => self::EXPORT_BATCH_SIZE,
            'orderby'     => 'id',
            'order'       => 'DESC',
            'no_cache'    => true,
            'count_total' => false,
            'id__lte'     => $max_id,
        ];
        if ( '' !== $status ) {
            $args['status'] = $status;
        }
        if ( '' !== $type ) {
            $args['notification_id'] = $type;
        }
        if ( '' !== $search ) {
            $args['search'] = $search;
        }

        // A channel no row can have (before the database update, anything but
        // SMS) exports just the header row.
        if ( ! $this->add_channel_arg( $args, $channel ) ) {
            $max_id = 0;
        }

        $filename = 'texty-sms-logs-' . gmdate( 'Y-m-d-His' ) . '.csv';

        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=' . $filename );

        $output = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

        // UTF-8 BOM so Excel renders multibyte (e.g. Arabic) message bodies.
        fwrite( $output, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

        // The Channel column joins the end of the file only once an add-on
        // registers a second channel; with SMS alone the file is unchanged.
        $with_channel = SmsStat::has_multiple_channels();

        $header = [
            __( 'ID', 'texty' ),
            __( 'Date', 'texty' ),
            __( 'Type', 'texty' ),
            __( 'Gateway', 'texty' ),
            __( 'Recipient', 'texty' ),
            __( 'Message', 'texty' ),
            __( 'Status', 'texty' ),
            __( 'Reference ID', 'texty' ),
            __( 'Response', 'texty' ),
        ];
        if ( $with_channel ) {
            $header[] = __( 'Channel', 'texty' );
        }

        fputcsv( $output, $header );

        $batch_count = 0;

        // An empty table (max id 0) just writes the header row.
        while ( $max_id > 0 ) {
            $result = $store->query( $args );
            $items  = is_array( $result['items'] ?? null ) ? $result['items'] : [];

            $batch_count = count( $items );

            foreach ( $items as $row ) {
                $data = $this->present_row( $row );
                $line = [
                    $data['id'],
                    $data['created_at'],
                    $data['type_label'],
                    $data['gateway'],
                    $data['receiver'],
                    $data['message'],
                    $data['status'],
                    $data['reference_id'],
                    $data['response'],
                ];
                if ( $with_channel ) {
                    $line[] = $data['channel_label'];
                }

                fputcsv( $output, $line );
            }

            if ( self::EXPORT_BATCH_SIZE !== $batch_count ) {
                break;
            }

            $last          = (array) end( $items );
            $args['id__lt'] = (int) $last['id'];
        }

        fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

    /**
     * Shape a raw DB row for the API. Adds derived `type_label` so the frontend
     * doesn't need to look up the notification registry.
     *
     * @param mixed $row Raw row (object or array).
     *
     * @return array
     * @since 2.0.0
     */
    private function present_row( $row ): array {
        $row = is_object( $row ) ? (array) $row : (array) $row;

        $notification_id    = (string) ( $row['notification_id'] ?? '' );
        $notification_group = (string) ( $row['notification_group'] ?? '' );
        $channel            = sanitize_key( (string) ( $row['channel'] ?? '' ) );
        if ( '' === $channel ) {
            // Rows from before the database update have no channel column.
            $channel = SmsStat::CHANNEL_SMS;
        }

        return [
            'id'                 => (int) ( $row['id'] ?? 0 ),
            'receiver'           => (string) ( $row['receiver'] ?? '' ),
            'gateway'            => (string) ( $row['gateway'] ?? '' ),
            'status'             => (string) ( $row['status'] ?? '' ),
            'notification_id'    => $notification_id,
            'notification_group' => $notification_group,
            'type_label'         => $this->build_type_label( $notification_id, $notification_group ),
            'message'            => (string) ( $row['message'] ?? '' ),
            'response'           => (string) ( $row['response'] ?? '' ),
            'reference_id'       => (string) ( $row['reference_id'] ?? '' ),
            'created_at'         => (string) ( $row['created_at'] ?? '' ),
            'created_at_formatted' => $this->format_datetime( (string) ( $row['created_at'] ?? '' ) ),
            'updated_at'         => (string) ( $row['updated_at'] ?? '' ),
            'channel'            => $channel,
            'channel_label'      => $this->channel_label( $channel ),
        ];
    }

    /**
     * Add the channel filter to query args.
     *
     * Before the database update there is no channel column and every row is
     * SMS, so 'sms' needs no filter and any other channel matches nothing.
     *
     * @param array  $args    Query args, changed in place.
     * @param string $channel Sanitized channel key, '' for all.
     *
     * @return bool False when no row can match.
     * @since TEXTY_VERSION
     */
    private function add_channel_arg( array &$args, string $channel ): bool {
        if ( '' === $channel ) {
            return true;
        }

        if ( SmsStatStore::has_channel_column() ) {
            $args['channel'] = $channel;

            return true;
        }

        return SmsStat::CHANNEL_SMS === $channel;
    }

    /**
     * Channels for the Logs channel filter, in display order.
     *
     * @return array<int, array{value:string,label:string,reports_delivery:bool}>
     * @since TEXTY_VERSION
     */
    private function present_channels(): array {
        return self::channel_list( SmsStat::channels() );
    }

    /**
     * Channels as a list for the admin app, in display order. Shared with the
     * page-load data so the Logs screen knows its columns before it fetches.
     *
     * @param array<string, array{label: string, reports_delivery: bool}> $channels Result of SmsStat::channels().
     *
     * @return array<int, array{value:string,label:string,reports_delivery:bool}>
     * @since TEXTY_VERSION
     */
    public static function channel_list( array $channels ): array {
        $out = [];

        foreach ( $channels as $value => $details ) {
            $out[] = [
                'value'            => (string) $value,
                'label'            => (string) $details['label'],
                'reports_delivery' => (bool) $details['reports_delivery'],
            ];
        }

        return $out;
    }

    /**
     * Label for a stored channel key; unknown keys show as stored.
     *
     * @param string $channel Channel key.
     *
     * @return string
     * @since TEXTY_VERSION
     */
    private function channel_label( string $channel ): string {
        if ( null === $this->channel_labels ) {
            $this->channel_labels = SmsStat::channel_labels();
        }

        return isset( $this->channel_labels[ $channel ] ) ? $this->channel_labels[ $channel ] : $channel;
    }

    /**
     * Format a stored MySQL datetime using the site's date & time settings
     * (Settings → General).
     *
     * Rows are written with current_time( 'mysql' ) — already site-local —
     * so mysql2date is the right tool: it localizes month/day names without
     * applying a second timezone shift.
     *
     * @param string $datetime MySQL datetime string (site-local).
     *
     * @return string
     * @since 2.0.0
     */
    private function format_datetime( string $datetime ): string {
        if ( '' === $datetime ) {
            return '';
        }

        $format    = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
        $formatted = mysql2date( $format, $datetime );

        return $formatted ? $formatted : $datetime;
    }

    /**
     * Build the human "Type" string shown in the table — e.g. "Dokan -
     * Vendor User Registration" or just the notification's title for the
     * `wp` group. Falls back to the raw notification id when the
     * notification class isn't registered (legacy rows).
     *
     * @param string $notification_id    Stored notification id.
     * @param string $notification_group Stored group key.
     *
     * @return string
     * @since 2.0.0
     */
    private function build_type_label( string $notification_id, string $notification_group ): string {
        if ( '' === $notification_id ) {
            return '';
        }

        // Rows repeat a handful of notification types; build each label once
        // instead of instantiating the notification class for every row.
        $cache_key = $notification_id . '|' . $notification_group;

        if ( ! isset( $this->type_labels[ $cache_key ] ) ) {
            $this->type_labels[ $cache_key ] = $this->resolve_type_label( $notification_id, $notification_group );
        }

        return $this->type_labels[ $cache_key ];
    }

    /**
     * Resolve the "Type" label for one notification id/group pair.
     *
     * @param string $notification_id    Stored notification id.
     * @param string $notification_group Stored group key.
     *
     * @return string
     * @since 2.2.0
     */
    private function resolve_type_label( string $notification_id, string $notification_group ): string {
        $notifications = texty()->notifications()->all();
        $title         = '';

        if ( isset( $notifications[ $notification_id ] ) ) {
            $class = $notifications[ $notification_id ];
            $obj   = new $class();
            if ( method_exists( $obj, 'get_title' ) ) {
                $title = (string) $obj->get_title();
            }
        }

        if ( '' === $title ) {
            /**
             * Filter the log "Type" title for a notification id that isn't in
             * the notifications registry (e.g. manual order SMS, or a
             * notification removed since the row was logged).
             *
             * @since 2.2.0
             *
             * @param string $title              Title; empty falls back to the raw id.
             * @param string $notification_id    Stored notification id.
             * @param string $notification_group Stored group key.
             */
            $title = (string) apply_filters( 'texty_log_type_title', '', $notification_id, $notification_group );
        }

        if ( '' === $title ) {
            $title = $notification_id;
        }

        $groups = texty()->notifications()->get_groups();
        if ( 'wp' !== $notification_group && isset( $groups[ $notification_group ]['title'] ) ) {
            return sprintf( '%s - %s', (string) $groups[ $notification_group ]['title'], $title );
        }

        return $title;
    }
}
