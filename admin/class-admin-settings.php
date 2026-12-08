<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class UCU_Collegium_Admin_Settings {
    public static function render(): void {
        if ( ! UCU_Collegium_Roles::can_manage() ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        include UCU_COLLEGIUM_BOOKING_PATH . 'admin/views/settings.php';
    }

    /** Кнопки «Перевірити підключення» / «Створити тестову подію». */
    public static function google_test(): void {
        if ( ! UCU_Collegium_Roles::can_manage() ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        check_admin_referer( 'ucu_collegium_google_test' );
        $calendar = new UCU_Collegium_Google_Calendar_Service();
        $result   = 'event' === sanitize_key( $_POST['test'] ?? '' ) ? $calendar->test_event() : $calendar->test_connection();
        UCU_Collegium_Notices::add( $result['ok'] ? 'success' : 'error', implode( "\n", $result['messages'] ) );
        wp_safe_redirect( admin_url( 'admin.php?page=ucu-collegium-booking-settings' ) );
        exit;
    }

    public static function sheets_full_sync(): void {
        if ( ! UCU_Collegium_Roles::can_manage() ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        check_admin_referer( 'ucu_collegium_sheets_full_sync' );
        $result = ( new UCU_Collegium_Google_Sheets_Service() )->full_sync();
        if ( is_wp_error( $result ) ) {
            UCU_Collegium_Notices::add( 'error', 'Google Sheets: ' . $result->get_error_message() );
        } else {
            UCU_Collegium_Notices::add( 'success', 'Google Sheets оновлено повністю. Рядків: ' . (int) $result . '.' );
        }
        $page = sanitize_key( $_POST['redirect'] ?? '' );
        $page = in_array( $page, array( 'ucu-collegium-booking-bookings', 'ucu-collegium-booking-report' ), true ) ? $page : 'ucu-collegium-booking-settings';
        wp_safe_redirect( admin_url( 'admin.php?page=' . $page ) );
        exit;
    }
}
