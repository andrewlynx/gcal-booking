<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class UCU_Collegium_Activator {
    public const DB_VERSION        = '2.0.0';
    public const DB_VERSION_OPTION = 'ucu_collegium_booking_db_version';

    public static function activate(): void {
        self::install_schema();
        UCU_Collegium_Settings::add_defaults();
        UCU_Collegium_Migrations::migrate_settings();
        UCU_Collegium_Roles::install_caps();
        self::schedule_events();
        update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
    }

    public static function install_schema(): void {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset     = $wpdb->get_charset_collate();
        $slots       = self::slots_table();
        $bookings    = self::bookings_table();
        $holds       = self::holds_table();
        $evaluations = self::evaluations_table();

        dbDelta( "CREATE TABLE $slots (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            slot_date DATE NOT NULL,
            start_time TIME NOT NULL,
            end_time TIME NOT NULL,
            capacity TINYINT UNSIGNED NOT NULL DEFAULT 5,
            booked_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            curator_user_id BIGINT UNSIGNED NULL,
            student_curator_user_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            PRIMARY KEY  (id),
            KEY slot_date (slot_date),
            KEY status (status),
            KEY curator_user_id (curator_user_id),
            KEY student_curator_user_id (student_curator_user_id)
        ) $charset;" );

        dbDelta( "CREATE TABLE $bookings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            slot_id BIGINT UNSIGNED NULL,
            email VARCHAR(190) NOT NULL,
            first_name VARCHAR(190) NULL,
            last_name VARCHAR(190) NULL,
            middle_name VARCHAR(190) NULL,
            phone VARCHAR(100) NULL,
            form_data LONGTEXT NOT NULL,
            photo_attachment_id BIGINT UNSIGNED NULL,
            auto_score DECIMAL(10,2) NOT NULL DEFAULT 0,
            manual_score DECIMAL(10,2) NOT NULL DEFAULT 0,
            interview_score DECIMAL(10,2) NOT NULL DEFAULT 0,
            total_score DECIMAL(10,2) NOT NULL DEFAULT 0,
            admin_reviews_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            curator_score DECIMAL(10,2) NULL,
            student_curator_score DECIMAL(10,2) NULL,
            calendar_event_id VARCHAR(255) NULL,
            meet_link TEXT NULL,
            sheet_row_id VARCHAR(255) NULL,
            status VARCHAR(50) NOT NULL DEFAULT 'new',
            error_message TEXT NULL,
            is_current TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            PRIMARY KEY  (id),
            KEY email (email),
            KEY slot_id (slot_id),
            KEY status (status),
            KEY is_current (is_current)
        ) $charset;" );

        dbDelta( "CREATE TABLE $holds (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            slot_id BIGINT UNSIGNED NOT NULL,
            session_token VARCHAR(190) NOT NULL,
            email VARCHAR(190) NULL,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY slot_id (slot_id),
            KEY session_token (session_token),
            KEY expires_at (expires_at)
        ) $charset;" );

        // eval_type: admin | curator | student_curator.
        dbDelta( "CREATE TABLE $evaluations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            booking_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            eval_type VARCHAR(30) NOT NULL,
            score DECIMAL(10,2) NOT NULL DEFAULT 0,
            comment TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            PRIMARY KEY  (id),
            KEY booking_id (booking_id),
            KEY user_id (user_id),
            KEY eval_type (eval_type)
        ) $charset;" );
    }

    public static function schedule_events(): void {
        if ( ! wp_next_scheduled( 'ucu_collegium_cleanup_holds' ) ) {
            wp_schedule_event( time() + 300, 'hourly', 'ucu_collegium_cleanup_holds' );
        }
        if ( ! wp_next_scheduled( 'ucu_collegium_sheets_full_sync' ) ) {
            wp_schedule_event( time() + 600, 'hourly', 'ucu_collegium_sheets_full_sync' );
        }
    }

    public static function slots_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'ucu_collegium_slots';
    }

    public static function bookings_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'ucu_collegium_bookings';
    }

    public static function holds_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'ucu_collegium_slot_holds';
    }

    public static function evaluations_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'ucu_collegium_evaluations';
    }
}
