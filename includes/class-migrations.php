<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Плагін оновлюють заміною файлів, тому activation hook не спрацьовує.
 * Схему БД, права й налаштування доводимо до актуальної версії тут.
 */
class UCU_Collegium_Migrations {
    public static function maybe_upgrade(): void {
        $installed = (string) get_option( UCU_Collegium_Activator::DB_VERSION_OPTION, '1.0.0' );
        if ( version_compare( $installed, UCU_Collegium_Activator::DB_VERSION, '>=' ) ) {
            return;
        }
        UCU_Collegium_Activator::activate();
    }

    /** Переносить налаштування версії 1.x у нові ключі. */
    public static function migrate_settings(): void {
        $saved = get_option( UCU_Collegium_Settings::OPTION, false );
        if ( ! is_array( $saved ) ) {
            return;
        }
        $changed = false;

        if ( ! isset( $saved['meet_mode'] ) ) {
            // У 1.x Meet не створювався (обмеження service account) — використовувалось фіксоване посилання.
            $saved['meet_mode'] = ! empty( $saved['meet_link'] ) ? 'fixed' : 'none';
            $changed            = true;
        }
        if ( ! isset( $saved['auth_mode'] ) ) {
            $saved['auth_mode'] = 'service_account';
            $changed            = true;
        }
        if ( ! isset( $saved['default_slot_capacity'] ) ) {
            // Зберігаємо стару поведінку (у 1.x ліміт слота був жорстко 5).
            $saved['default_slot_capacity'] = '5';
            $changed                        = true;
        }
        if ( ! isset( $saved['timezone'] ) ) {
            $saved['timezone'] = UCU_Collegium_Settings::default_timezone();
            $changed           = true;
        }

        if ( $changed ) {
            // Пишемо напряму в БД без sanitize-колбека, щоб не зачепити секрети.
            remove_all_filters( 'sanitize_option_' . UCU_Collegium_Settings::OPTION );
            update_option( UCU_Collegium_Settings::OPTION, $saved );
            if ( did_action( 'admin_init' ) ) {
                UCU_Collegium_Settings::register();
            }
        }
    }
}
