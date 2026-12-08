<?php

namespace Texty\Api;

use Texty\Notifications as TextyNotifications;
use Texty\Notifications\Notification;
use WP_Error;
use WP_REST_Server;
use WP_Rest_Response;
use WP_REST_Request;

class Notifications extends Base {

    /**
     * Stored notifications option, read once per request by saved_entry().
     *
     * @var array|null
     */
    private $saved = null;

    /**
     * Initialize
     *
     * @return void
     */
    public function __construct() {
        $this->namespace = 'texty/v1';
        $this->rest_base = 'notifications';
    }

    /**
     * Registers the routes for the objects of the controller.
     *
     * @return void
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
                    'args'                => [],
                ],
                [
                    'methods'             => WP_REST_Server::EDITABLE,
                    'callback'            => [ $this, 'update_items' ],
                    'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::EDITABLE ),
                    'permission_callback' => [ $this, 'admin_permissions_check' ],
                ],
                'schema' => [ $this, 'get_item_schema' ],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/schema',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [ $this, 'get_schema' ],
                    'permission_callback' => [ $this, 'admin_permissions_check' ],
                    'args'                => [
                        'group' => [
                            'description' => __( 'Notification group key.', 'texty' ),
                            'type'        => 'string',
                            'required'    => true,
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * Build a plugin-ui Settings schema (and values) for one notification group.
     *
     * One `page` → one `section` → a `collapsible_switch` field per notification,
     * with its recipients / message / variables attached as children via
     * `field_group_id`. The frontend renders this verbatim — no schema building
     * lives on the client.
     *
     * @since 2.0.0
     *
     * @param WP_REST_Request $request Request object.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function get_schema( $request ) {
        $group_id = sanitize_key( (string) $request->get_param( 'group' ) );
        $groups   = texty()->notifications()->get_groups();

        if ( '' === $group_id || ! isset( $groups[ $group_id ] ) ) {
            return new WP_Error(
                'texty_invalid_group',
                __( 'Invalid notification group.', 'texty' ),
                [ 'status' => 400 ]
            );
        }

        $group      = $groups[ $group_id ];
        $roles      = $this->get_roles();
        $section_id = $group_id . '_section';

        $schema = [
            [
                // Heading (icon + title + description) is rendered by the frontend,
                // since plugin-ui's built-in heading has no icon slot. Suppress its
                // heading; label/description/icon are still sent for the frontend.
                'id'           => $group_id,
                'type'         => 'page',
                'label'        => $group['title'],
                'description'  => isset( $group['description'] ) ? $group['description'] : '',
                'icon'         => $this->group_icon( $group_id ),
                'hide_heading' => true,
                'priority'     => 10,
            ],
            [
                // No header — the section is just the card wrapper for the rows;
                // title + description live on the page heading above.
                'id'       => $section_id,
                'type'     => 'section',
                'label'    => '',
                'page_id'  => $group_id,
                'priority' => 10,
            ],
        ];

        $values = [];

        foreach ( texty()->notifications()->all() as $class ) {
            $obj = new $class();

            if ( $obj->get_group() !== $group_id ) {
                continue;
            }

            $id      = $obj->get_id();
            $message = (string) $obj->get_message_raw();

            $schema[] = [
                'id'          => $id,
                'type'        => 'field',
                'variant'     => 'collapsible_switch',
                'section_id'  => $section_id,
                'title'       => $obj->get_title(),
                'description' => $message,
                'collapsed'   => true,
            ];
            $values[ $id ] = (bool) $obj->enabled();

            if ( $obj->get_type() === 'role' ) {
                $recipients = $obj->get_recipients_raw();

                $schema[] = [
                    'id'             => $id . '_recipients',
                    'type'           => 'field',
                    'variant'        => 'multicheck',
                    'field_group_id' => $id,
                    'title'          => __( 'Recipients', 'texty' ),
                    'options'        => $roles,
                ];
                $values[ $id . '_recipients' ] = is_array( $recipients ) ? array_values( $recipients ) : [];
            }

            $schema[] = [
                'id'             => $id . '_message',
                'type'           => 'field',
                'variant'        => 'textarea',
                'field_group_id' => $id,
                'title'          => __( 'Message Content', 'texty' ),
                'rows'           => 4,
            ];
            $values[ $id . '_message' ] = $message;

            // Filtered list, so third-party additions / removals show here too.
            $replacements = array_keys( $obj->placeholders() );

            if ( ! empty( $replacements ) ) {
                $tokens = array_map(
                    function ( $token ) {
                        return '{' . $token . '}';
                    },
                    $replacements
                );

                $schema[] = [
                    'id'             => $id . '_vars',
                    'type'           => 'field',
                    'variant'        => 'info',
                    'field_group_id' => $id,
                    'title'          => __( 'Available variables', 'texty' ),
                    'description'    => implode( ', ', $tokens ),
                ];
            }

            $saved = $this->saved_entry( $id );

            /**
             * Filter the extra settings fields shown inside one event's editor.
             *
             * Each field is a plugin-ui settings field. Give it
             * `'field_group_id' => $notification->get_id()` and an id of the
             * form `<event id>::<key>`: the editor then saves its value in the
             * event's stored entry under `<key>`, next to `enabled` and `message`.
             *
             * @since TEXTY_VERSION
             *
             * @param array        $fields       Extra fields, empty by default.
             * @param Notification $notification The event.
             * @param array        $saved        The event's stored entry (may hold the add-on's keys).
             * @param string       $group_id     Notification group key.
             */
            $extra_fields = apply_filters( 'texty_notification_schema_fields', [], $obj, $saved, $group_id );

            /**
             * Filter the values of one event's extra settings fields, keyed by field id.
             *
             * @since TEXTY_VERSION
             *
             * @param array        $extra_values Field id => value, empty by default.
             * @param Notification $notification The event.
             * @param array        $saved        The event's stored entry.
             * @param string       $group_id     Notification group key.
             */
            $extra_values = apply_filters( 'texty_notification_schema_values', [], $obj, $saved, $group_id );

            if ( is_array( $extra_fields ) ) {
                foreach ( $extra_fields as $field ) {
                    if ( is_array( $field ) && ! empty( $field['id'] ) ) {
                        $schema[] = $field;
                    }
                }
            }

            if ( is_array( $extra_values ) ) {
                foreach ( $extra_values as $field_id => $value ) {
                    $values[ (string) $field_id ] = $value;
                }
            }
        }

        return rest_ensure_response(
            [
                'schema' => $schema,
                'values' => $values,
            ]
        );
    }

    /**
     * Map a notification group to a plugin-ui (lucide) icon name.
     *
     * @since 2.0.0
     *
     * @param string $group_id Group key.
     *
     * @return string
     */
    private function group_icon( $group_id ) {
        $icons = [
            'wp'    => 'Globe',
            'wc'    => 'ShoppingCart',
            'dokan' => 'Store',
        ];

        return isset( $icons[ $group_id ] ) ? $icons[ $group_id ] : 'Bell';
    }

    /**
     * Retrieves a list of items.
     *
     * @param WP_Rest_Request $request
     *
     * @return WP_Rest_Response|WP_Error
     */
    public function get_items( $request ) {
        if ( isset( $request['context'] ) && $request['context'] === 'edit' ) {
            $notifications = texty()->notifications()->all();

            $response = [
                'groups'        => texty()->notifications()->get_groups(),
                'roles'         => $this->get_roles(),
                'notifications' => array_map( function ( $notifier ) { // phpcs:ignore
                    $obj = new $notifier();

                    return [
                        'id'           => $obj->get_id(),
                        'enabled'      => $obj->enabled(),
                        'title'        => $obj->get_title(),
                        'type'         => $obj->get_type(),
                        'message'      => $obj->get_message_raw(),
                        'route'        => 'sms',
                        'group'        => $obj->get_group(),
                        'recipients'   => $obj->get_recipients_raw(),
                        // Token keys (unchanged shape) and token => label, both
                        // after `texty_notification_placeholders`.
                        'replacements' => array_keys( $obj->placeholders() ),
                        'placeholders' => array_map(
                            static function ( $placeholder ) {
                                return $placeholder['label'];
                            },
                            $obj->placeholders()
                        ),
                    ];
                }, $notifications ), // phpcs:ignore
            ];
        } else {
            $response = texty()->notifications()->settings();
        }

        return rest_ensure_response( $response );
    }

    /**
     * Updates item from the collection.
     *
     * @param WP_REST_Request $request
     *
     * @return WP_Error|WP_REST_Response
     */
    public function update_items( $request ) {
        // Merge over the stored option so a partial (single-group) save does not
        // wipe the notifications that weren't included in this request.
        $settings = get_option( TextyNotifications::OPTION_KEY, [] );
        if ( ! is_array( $settings ) ) {
            $settings = [];
        }

        $notifications = texty()->notifications()->all();

        foreach ( $notifications as $class ) {
            $obj = new $class();
            $id  = $obj->get_id();

            if ( ! $request->has_param( $id ) ) {
                continue;
            }

            $previous = isset( $settings[ $id ] ) && is_array( $settings[ $id ] ) ? $settings[ $id ] : [];
            $incoming = $request->get_param( $id );

            // Merge over the stored entry so keys this request doesn't carry
            // (for example an add-on's own settings) survive the save.
            $entry = is_array( $incoming ) ? array_merge( $previous, $incoming ) : $incoming;

            /**
             * Filter one event's entry before it is saved. Return a WP_Error to
             * stop the whole save; its message is shown to the merchant.
             *
             * @since TEXTY_VERSION
             *
             * @param mixed           $entry    Entry about to be saved (stored entry merged with the request).
             * @param string          $id       Event id.
             * @param array           $previous The stored entry before this save.
             * @param WP_REST_Request $request  The save request.
             */
            $entry = apply_filters( 'texty_notification_before_save', $entry, $id, $previous, $request );

            if ( is_wp_error( $entry ) ) {
                $data = $entry->get_error_data();
                if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
                    $entry->add_data( [ 'status' => 400 ] );
                }

                return $entry;
            }

            $settings[ $id ] = $entry;
        }

        update_option( TextyNotifications::OPTION_KEY, $settings, false );

        $request->set_param( 'context', 'edit' );

        return $this->get_items( $request );
    }

    /**
     * One event's stored entry from the notifications option.
     *
     * @param string $id Event id.
     *
     * @return array
     * @since TEXTY_VERSION
     */
    private function saved_entry( $id ) {
        if ( null === $this->saved ) {
            $option      = get_option( TextyNotifications::OPTION_KEY, [] );
            $this->saved = is_array( $option ) ? $option : [];
        }

        return isset( $this->saved[ $id ] ) && is_array( $this->saved[ $id ] ) ? $this->saved[ $id ] : [];
    }

    /**
     * Get user roles
     *
     * @return array
     */
    public function get_roles() {
        $roles = [];

        foreach ( wp_roles()->get_names() as $value => $label ) {
            $roles[] = [
                'label' => $label,
                'value' => $value,
            ];
        }

        return $roles;
    }
}
