<?php

namespace Texty\Models;

use Exception;
use Texty\Dependencies\WeDevs\WPKit\DataLayer\Contracts\ModelInterface;
use Texty\Dependencies\WeDevs\WPKit\DataLayer\DataStore\BaseDataStore;
use Texty\Migrations\Schema;

/**
 * SMS Statistics DataStore
 *
 * Handles all database operations for SMS statistics.
 *
 * @since 2.0.0
 */
class SmsStatStore extends BaseDataStore {

    /**
     * Whether the `channel` column exists, cached for the request.
     * Null until first checked.
     *
     * @var bool|null
     */
    private static $has_channel_column = null;

    /**
     * Create a row, then drop cached query results.
     *
     * BaseDataStore::create() only evicts the new row's own cache entry, so
     * with a persistent object cache every cached listing / metrics query
     * (e.g. the Logs "All" tab cached while empty) keeps returning the old
     * result until it expires.
     *
     * @param ModelInterface $model Model to persist.
     *
     * @return int Inserted ID.
     * @since 2.2.0
     */
    public function create( ModelInterface &$model ) {
        $inserted_id = parent::create( $model );

        $this->flush_query_cache();

        return $inserted_id;
    }

    /**
     * Update a row, then drop cached query results.
     *
     * @param ModelInterface $model Model to persist.
     *
     * @return int|false Rows affected, or false on failure.
     * @since 2.2.0
     */
    public function update( ModelInterface &$model ) {
        $result = parent::update( $model );

        $this->flush_query_cache();

        return $result;
    }

    /**
     * Flush this store's cache group, which holds the `query_*` results.
     *
     * @return void
     * @since 2.2.0
     */
    protected function flush_query_cache() {
        $cache = $this->get_cache();

        if ( $cache ) {
            $cache->flush();
        }
    }

    /**
     * Get the database table name (without prefix)
     *
     * @return string
     * @since 2.0.0
     */
    public function get_table_name(): string {
        return 'texty_sms_stat';
    }

    /**
     * Get field-to-format mapping for wpdb::prepare()
     *
     * @return array
     * @since 2.0.0
     */
    protected function get_fields_with_format(): array {
        $fields = [
            'receiver'           => '%s',
            'gateway'            => '%s',
            'status'             => '%s',
            'notification_id'    => '%s',
            'notification_group' => '%s',
            'message'            => '%s',
            'response'           => '%s',
            'created_at'         => '%s',
            'updated_at'         => '%s',
            'reference_id'       => '%s',
        ];

        // Until the merchant runs the database update, the table has no
        // channel column: leave it out so logging keeps working meanwhile.
        if ( self::has_channel_column() ) {
            $fields['channel'] = '%s';
        }

        return $fields;
    }

    /**
     * Whether the log table has the `channel` column (added by the
     * database update that ships with channel support).
     *
     * @return bool
     * @since TEXTY_VERSION
     */
    public static function has_channel_column(): bool {
        if ( null === self::$has_channel_column ) {
            global $wpdb;

            self::$has_channel_column = Schema::column_exists( $wpdb->prefix . 'texty_sms_stat', 'channel' );
        }

        return self::$has_channel_column;
    }

    /**
     * Forget the cached schema check, after the table changed.
     *
     * @return void
     * @since TEXTY_VERSION
     */
    public static function reset_schema_cache(): void {
        self::$has_channel_column = null;
    }

    /**
     * Find the newest log row with a provider message ID, so a later
     * delivery report can update it.
     *
     * @param string $reference_id Provider message ID, as stored in `reference_id`.
     * @param string $channel      Optional channel to match, for example 'sms'.
     *
     * @return SmsStat|null The row, or null when none matches.
     * @since TEXTY_VERSION
     */
    public function find_by_reference_id( string $reference_id, string $channel = '' ): ?SmsStat {
        if ( '' === $reference_id ) {
            return null;
        }

        $args = [
            'reference_id' => $reference_id,
            'per_page'     => 1,
            'orderby'      => 'id',
            'order'        => 'DESC',
            'no_cache'     => true,
            'count_total'  => false,
        ];

        $channel = sanitize_key( $channel );
        if ( '' !== $channel ) {
            if ( self::has_channel_column() ) {
                $args['channel'] = $channel;
            } elseif ( SmsStat::CHANNEL_SMS !== $channel ) {
                // Before the update every row is SMS.
                return null;
            }
        }

        $result = $this->query( $args );
        $items  = is_array( $result['items'] ?? null ) ? $result['items'] : [];

        if ( empty( $items ) ) {
            return null;
        }

        $row   = (array) $items[0];
        $model = new SmsStat();
        $model->set_id( (int) $row['id'] );

        try {
            $this->read( $model );
        } catch ( Exception $e ) {
            return null;
        }

        return $model;
    }

    /**
     * Get searchable fields for query operations
     *
     * @return array
     * @since 2.0.0
     */
    protected function get_searchable_fields(): array {
        return [
            'receiver',
            'gateway',
            'reference_id',
            'notification_id',
            'message',
        ];
    }

    /**
     * Get the primary key field name
     *
     * @return string
     * @since 2.0.0
     */
    public function get_id_field_name(): string {
        return 'id';
    }

    /**
     * Get the primary key field format
     *
     * @return string
     * @since 2.0.0
     */
    public function get_id_field_format(): string {
        return '%d';
    }

    /**
     * Get date format for specific fields
     *
     * @param string $field Field name
     *
     * @return string PHP date format
     * @since 2.0.0
     */
    public function get_date_format_for_field( string $field ): string {
        return 'Y-m-d H:i:s';
    }

    /**
     * Count rows per time bucket and status within a date range.
     *
     * Aggregates in SQL (served by `created_at_status_idx`) instead of
     * loading every row, message and response included, into PHP. Queued
     * (`pending`) rows are excluded — they aren't send attempts yet.
     *
     * @param string $start       Range start, `Y-m-d H:i:s` in site time.
     * @param string $end         Range end, `Y-m-d H:i:s` in site time.
     * @param string $granularity `day` or `month`.
     *
     * @return array<int, array{bucket:string,status:string,total:int}>
     * @since 2.2.0
     */
    public function count_by_bucket_and_status( string $start, string $end, string $granularity = 'day' ): array {
        global $wpdb;

        $table  = $this->get_table_name_with_prefix();
        $format = 'month' === $granularity ? '%Y-%m' : '%Y-%m-%d';

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is the store's own table name.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DATE_FORMAT(created_at, %s) AS bucket, status, COUNT(*) AS total
                FROM {$table}
                WHERE created_at BETWEEN %s AND %s
                AND status <> 'pending'
                GROUP BY bucket, status",
                $format,
                $start,
                $end
            ),
            ARRAY_A
        );
        // phpcs:enable

        if ( ! is_array( $rows ) ) {
            return [];
        }

        return array_map(
            static function ( $row ) {
                return [
                    'bucket' => (string) $row['bucket'],
                    'status' => (string) $row['status'],
                    'total'  => (int) $row['total'],
                ];
            },
            $rows
        );
    }
}
