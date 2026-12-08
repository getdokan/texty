<?php
/**
 * 2.3.0 — adds the `channel` column to `wp_texty_sms_stat` (existing rows
 * become 'sms') plus the indexes for the Logs channel filter and for finding
 * a row by the provider's message ID.
 *
 * The version key is the first release that can ship this change; the
 * docblock tags use the TEXTY_VERSION placeholder like all new code.
 *
 * @package Texty\Migrations
 * @since   TEXTY_VERSION
 */

namespace Texty\Migrations;

use Texty\Install;
use Texty\Models\SmsStatStore;

defined( 'ABSPATH' ) || exit;

/**
 * Schema migration for log channels.
 *
 * Public static methods are auto-discovered and executed by
 * `BaseMigration::run()` in declaration order.
 */
class V_2_3_0 extends TextyMigration {

    /**
     * Sync `wp_texty_sms_stat` with the canonical schema: adds `channel`
     * (default 'sms', so no row changes meaning), `channel_created_at_idx`
     * and `reference_id_idx` if missing. `dbDelta` only adds, never drops.
     *
     * @return void
     * @since TEXTY_VERSION
     */
    public static function add_log_channel(): void {
        ( new Install() )->create_tables();

        SmsStatStore::reset_schema_cache();
    }
}
