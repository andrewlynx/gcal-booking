<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class UCU_Collegium_Plugin {
    private static $instance = null;

    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function run(): void {
        UCU_Collegium_Migrations::maybe_upgrade();
        UCU_Collegium_Settings::init();
        UCU_Collegium_Assets::init();
        UCU_Collegium_Shortcodes::init();
        UCU_Collegium_Ajax::init();
        UCU_Collegium_Google_Auth::init();

        add_action( 'ucu_collegium_sheets_full_sync', array( 'UCU_Collegium_Google_Sheets_Service', 'cron_full_sync' ) );

        if ( is_admin() ) {
            UCU_Collegium_Notices::init();
            UCU_Collegium_Admin_Menu::init();
        }
    }
}
