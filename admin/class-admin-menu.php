<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class UCU_Collegium_Admin_Menu {
    public static function init(): void {
        add_action( 'admin_menu', array( __CLASS__, 'register' ) );

        // Слоти.
        add_action( 'admin_post_ucu_collegium_slot_save', array( 'UCU_Collegium_Admin_Slots', 'save' ) );
        add_action( 'admin_post_ucu_collegium_slot_delete', array( 'UCU_Collegium_Admin_Slots', 'delete' ) );
        add_action( 'admin_post_ucu_collegium_slots_bulk', array( 'UCU_Collegium_Admin_Slots', 'bulk' ) );
        add_action( 'admin_post_ucu_collegium_slots_generate', array( 'UCU_Collegium_Admin_Slots', 'generate' ) );

        // Заявки, оцінки, експорт.
        add_action( 'admin_post_ucu_collegium_booking_action', array( 'UCU_Collegium_Admin_Bookings', 'handle_action' ) );
        add_action( 'admin_post_ucu_collegium_evaluation_save', array( 'UCU_Collegium_Admin_Bookings', 'save_evaluation' ) );
        add_action( 'admin_post_ucu_collegium_export_csv', array( 'UCU_Collegium_CSV_Export', 'output' ) );
        add_action( 'admin_post_ucu_collegium_export_photos', array( 'UCU_Collegium_Photo_Export', 'output_zip' ) );

        // Команда.
        add_action( 'admin_post_ucu_collegium_team_save', array( 'UCU_Collegium_Admin_Team', 'save' ) );

        // Налаштування: перевірки Google.
        add_action( 'admin_post_ucu_collegium_google_test', array( 'UCU_Collegium_Admin_Settings', 'google_test' ) );
        add_action( 'admin_post_ucu_collegium_sheets_full_sync', array( 'UCU_Collegium_Admin_Settings', 'sheets_full_sync' ) );
    }

    public static function register(): void {
        $parent = 'ucu-collegium-booking-bookings';
        add_menu_page( 'Колегіум', 'Колегіум', UCU_Collegium_Roles::CAP_ACCESS, $parent, array( 'UCU_Collegium_Admin_Bookings', 'render' ), 'dashicons-calendar-alt', 26 );
        add_submenu_page( $parent, 'Заявки', 'Заявки', UCU_Collegium_Roles::CAP_ACCESS, $parent, array( 'UCU_Collegium_Admin_Bookings', 'render' ) );
        add_submenu_page( $parent, 'Мої співбесіди', 'Мої співбесіди', UCU_Collegium_Roles::CAP_INTERVIEW, 'ucu-collegium-booking-my-interviews', array( 'UCU_Collegium_Admin_Interviews', 'render' ) );
        add_submenu_page( $parent, 'Зведений звіт', 'Зведений звіт', UCU_Collegium_Roles::CAP_REVIEW, 'ucu-collegium-booking-report', array( 'UCU_Collegium_Admin_Bookings', 'render_report' ) );
        add_submenu_page( $parent, 'Слоти', 'Слоти', 'manage_options', 'ucu-collegium-booking-slots', array( 'UCU_Collegium_Admin_Slots', 'render' ) );
        add_submenu_page( $parent, 'Команда', 'Команда', 'manage_options', 'ucu-collegium-booking-team', array( 'UCU_Collegium_Admin_Team', 'render' ) );
        add_submenu_page( $parent, 'Налаштування', 'Налаштування', 'manage_options', 'ucu-collegium-booking-settings', array( 'UCU_Collegium_Admin_Settings', 'render' ) );
    }

    /** Права перевіряє сама сторінка; ця обгортка лише зупиняє виконання, якщо доступу немає. */
    public static function deny(): void {
        wp_die( esc_html__( 'Insufficient permissions.', 'ucu-collegium-booking' ), '', array( 'response' => 403 ) );
    }
}
