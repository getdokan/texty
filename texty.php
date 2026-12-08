<?php
/**
 * Plugin Name: Texty
 * Description: SMS Notification for WordPress
 * Plugin URI: https://wordpress.org/plugins/texty/
 * Author: weDevs
 * Author URI: https://wptexty.com/
 * Version: 2.2.1
 * License: GPL2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: texty
 * Requires at least: 6.8
 * Requires PHP: 7.4
 */
defined( 'ABSPATH' ) || exit;

require __DIR__ . '/vendor/autoload.php';

use Texty\Dependencies\WeDevs\WPKit\DataLayer\DataLayerFactory;

/**
 * Texty Class
 */
final class Texty {

    /**
     * Plugin version
     *
     * @var string
     */
    private $version = '2.2.1';

    /**
     * Instances array
     *
     * @var array
     */
    private $instances = [];

    /**
     * Initialize
     */
    public function __construct() {
        $this->define_constants();
        $this->appsero_init();

        // run the installer
        register_activation_hook( __FILE__, [ $this, 'activate' ] );

        // load the plugin
        add_action( 'plugins_loaded', [ $this, 'init_plugin' ] );
    }

    /**
     * Initializes the Texty class
     *
     * Checks for an existing Texty instance
     * and if it doesn't find one, creates it.
     */
    public static function instance() {
        static $instance = false;

        if ( ! $instance ) {
            $instance = new self();
        }

        return $instance;
    }

    /**
     * Initialize the plugin
     *
     * @return void
     */
    public function init_plugin() {
        // Initialize DataLayerFactory for SmsStat model
        $this->init_datalayer();

        // Instantiate the notices + migrations bootstraps so their
        // rest_api_init hooks are wired before WP fires them. Notices first,
        // because Migrations registers its NoticeProvider into Notices.
        $this->notices();
        $this->migrations();

        if ( is_admin() ) {
            new Texty\Admin();
        }

        new Texty\Assets();
        new Texty\Api();
        new Texty\Dispatcher();
        new Texty\Compliance();

        // Registers the background-send worker on every request, including
        // the Action Scheduler runner that executes queued sends.
        $this->queue();

        /**
         * Fires after the Texty plugin is fully initialized.
         *
         * @param Texty $texty The main plugin instance
         */
        do_action( 'texty_loaded', $this );
    }

    /**
     * Initialize DataLayerFactory for SmsStat model
     *
     * @return void
     */
    private function init_datalayer() {

        try {
            // Initialize the factory with plugin prefix
            DataLayerFactory::init( 'texty' );

            // Register the SmsStat model and store
            DataLayerFactory::register_store(
                Texty\Models\SmsStat::class,
                Texty\Models\SmsStatStore::class
            );

            /**
             * Fires after the DataLayerFactory is initialized and Texty's own
             * stores are registered. Add-ons should register their DataLayer
             * models/stores here (via DataLayerFactory::register_store) so the
             * factory is guaranteed ready and prefixed. Runs before texty_loaded.
             *
             * @param Texty $texty The main plugin instance.
             */
            do_action( 'texty_datalayer_init', $this );
        } catch ( \Exception $e ) {
            error_log( 'Texty DataLayer Init Error: ' . $e->getMessage() );
        }
    }

    /**
     * Define constants
     *
     * @return void
     */
    private function define_constants() {
        define( 'TEXTY_VERSION', $this->version );
        define( 'TEXTY_DIR', __DIR__ );
        define( 'TEXTY_FILE', __FILE__ );
        define( 'TEXTY_URL', plugins_url( '', __FILE__ ) );
    }

    /**
     * Run the installer
     *
     * @return void
     */
    public function activate() {
        $installer = new Texty\Install();
        $installer->run();
    }

    /**
     * Access to gateway manager
     *
     * @return Texty\Gateways
     */
    public function gateways() {
        if ( ! isset( $this->instances['gateway'] ) ) {
            $this->instances['gateway'] = new \Texty\Gateways();
        }

        return $this->instances['gateway'];
    }

    /**
     * Access to gateway manager
     *
     * @return Texty\Settings
     */
    public function settings() {
        if ( ! isset( $this->instances['settings'] ) ) {
            $this->instances['settings'] = new \Texty\Settings();
        }

        return $this->instances['settings'];
    }

    /**
     * Access to gateway manager
     *
     * @return Texty\Notifications
     */
    public function notifications() {
        if ( ! isset( $this->instances['notification'] ) ) {
            $this->instances['notification'] = new \Texty\Notifications();
        }

        return $this->instances['notification'];
    }

    /**
     * Access to the background notification queue.
     *
     * @since 2.2.0
     *
     * @return Texty\Queue
     */
    public function queue() {
        if ( ! isset( $this->instances['queue'] ) ) {
            $this->instances['queue'] = new \Texty\Queue();
        }

        return $this->instances['queue'];
    }

    /**
     * Access to the outgoing-IP detector used for gateway IP whitelisting.
     *
     * @since 2.2.0
     *
     * @return Texty\EgressIp
     */
    public function egress_ip() {
        if ( ! isset( $this->instances['egress_ip'] ) ) {
            $this->instances['egress_ip'] = new \Texty\EgressIp();
        }

        return $this->instances['egress_ip'];
    }

    /**
     * Access to the manual order SMS service.
     *
     * @since 2.2.0
     *
     * @return Texty\OrderSms
     */
    public function order_sms() {
        if ( ! isset( $this->instances['order_sms'] ) ) {
            $this->instances['order_sms'] = new \Texty\OrderSms();
        }

        return $this->instances['order_sms'];
    }

    /**
     * Access to the migrations bootstrap.
     *
     * @return Texty\Migrations
     */
    public function migrations() {
        if ( ! isset( $this->instances['migrations'] ) ) {
            $this->instances['migrations'] = new \Texty\Migrations();
        }

        return $this->instances['migrations'];
    }

    /**
     * Access to the admin-notice bootstrap.
     *
     * @return Texty\Notices
     */
    public function notices() {
        if ( ! isset( $this->instances['notices'] ) ) {
            $this->instances['notices'] = new \Texty\Notices();
        }

        return $this->instances['notices'];
    }

    /**
     * Access to global notification settings.
     *
     * @since 2.0.0
     *
     * @return Texty\NotificationSettings
     */
    public function notification_settings() {
        if ( ! isset( $this->instances['notification_settings'] ) ) {
            $this->instances['notification_settings'] = new \Texty\NotificationSettings();
        }

        return $this->instances['notification_settings'];
    }

    /**
     * Whether "Pause All Notifications" is on. The one shared answer for every
     * channel: Lite's SMS pipeline reads it, and add-ons sending on another
     * channel should too.
     *
     * @since TEXTY_VERSION
     *
     * @return bool
     */
    public function is_paused() {
        $paused = ! empty( $this->notification_settings()->get( 'pause_all' ) );

        /**
         * Filter whether all outgoing notifications are paused.
         *
         * @since TEXTY_VERSION
         *
         * @param bool $paused Whether "Pause All Notifications" is on.
         */
        return (bool) apply_filters( 'texty_is_paused', $paused );
    }

    /**
     * Initialize the plugin tracker
     *
     * @return void
     */
    public function appsero_init() {
        $client = new Texty\Dependencies\Appsero\Client( 'd4c17b0f-8f01-4b95-a8de-42b0641eec9a', 'Texty', __FILE__ );

        // Active insights
        $client->insights()->init();
    }
}

/**
 * Return the instance
 *
 * @return \Texty
 */
function texty() { // phpcs:ignore
    return Texty::instance();
}

// take off
texty();
