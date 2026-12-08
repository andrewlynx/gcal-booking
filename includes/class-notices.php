<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Флеш-повідомлення в адмінці після admin-post редіректів. */
class UCU_Collegium_Notices {
    public static function init(): void {
        add_action( 'admin_notices', array( __CLASS__, 'render' ) );
    }

    public static function add( string $type, string $message ): void {
        $key      = 'ucu_collegium_notice_' . get_current_user_id();
        $notices  = (array) get_transient( $key );
        $notices[] = array( 'type' => in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info', 'message' => $message );
        set_transient( $key, array_values( array_filter( $notices ) ), 120 );
    }

    public static function render(): void {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( $screen && false === strpos( (string) $screen->id, 'ucu-collegium-booking' ) ) {
            return;
        }
        $key     = 'ucu_collegium_notice_' . get_current_user_id();
        $notices = get_transient( $key );
        if ( empty( $notices ) || ! is_array( $notices ) ) {
            return;
        }
        delete_transient( $key );
        foreach ( $notices as $notice ) {
            if ( empty( $notice['message'] ) ) {
                continue;
            }
            printf(
                '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
                esc_attr( $notice['type'] ),
                nl2br( esc_html( $notice['message'] ) )
            );
        }
    }
}
