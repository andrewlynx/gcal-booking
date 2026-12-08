<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class UCU_Collegium_Admin_Bookings {
    public static function render(): void {
        if ( ! UCU_Collegium_Roles::can_access() ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        if ( 'view' === sanitize_key( $_GET['action'] ?? '' ) ) {
            self::render_view( absint( $_GET['booking_id'] ?? 0 ) );
            return;
        }
        self::render_list( false );
    }

    public static function render_report(): void {
        if ( ! UCU_Collegium_Roles::can_review() ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        self::render_list( true );
    }

    private static function render_list( bool $report ): void {
        $filters      = UCU_Collegium_CSV_Export::filters_from_request();
        $bookings     = ( new UCU_Collegium_Booking_Service() )->query( $filters );
        $comments     = $report ? ( new UCU_Collegium_Evaluation_Service() )->comments_for_bookings( wp_list_pluck( $bookings, 'id' ) ) : array();
        $can_review   = UCU_Collegium_Roles::can_review();
        $can_manage   = UCU_Collegium_Roles::can_manage();
        $required     = UCU_Collegium_Settings::admin_reviewers_required();
        $interviewers = $can_review ? UCU_Collegium_Roles::get_interviewers() : array();
        $page_slug    = $report ? 'ucu-collegium-booking-report' : 'ucu-collegium-booking-bookings';
        include UCU_COLLEGIUM_BOOKING_PATH . 'admin/views/bookings-list.php';
    }

    private static function render_view( int $booking_id ): void {
        $service = new UCU_Collegium_Booking_Service();
        $booking = $service->get_booking( $booking_id );
        if ( $booking && ! UCU_Collegium_Roles::can_view_booking( $booking ) ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        $slot_service    = new UCU_Collegium_Slot_Service();
        $slot            = $booking && $booking['slot_id'] ? $slot_service->get_slot( (int) $booking['slot_id'] ) : null;
        $can_manage      = UCU_Collegium_Roles::can_manage();
        $can_review      = UCU_Collegium_Roles::can_review();
        $my_roles        = $booking ? UCU_Collegium_Roles::interview_roles_for_booking( $booking ) : array();
        $evaluation      = new UCU_Collegium_Evaluation_Service();
        $evaluations     = $booking ? $evaluation->get_for_booking( $booking_id ) : array();
        $summary         = $evaluation->summarize( $evaluations );
        $required        = UCU_Collegium_Settings::admin_reviewers_required();
        $available_slots = $can_manage ? $slot_service->get_available_slots() : array();
        $navigation      = $booking ? self::neighbours( $booking_id ) : array();
        include UCU_COLLEGIUM_BOOKING_PATH . 'admin/views/booking-view.php';
    }

    /** Попередня / наступна заявка в межах того, що бачить користувач (для швидкого читання анкет поспіль). */
    private static function neighbours( int $booking_id ): array {
        $filters = array( 'orderby' => 'id', 'order' => 'asc', 'limit' => 5000 );
        if ( ! UCU_Collegium_Roles::can_review() ) {
            $filters['interviewer_id'] = get_current_user_id();
        }
        $ids   = array_map( 'intval', wp_list_pluck( ( new UCU_Collegium_Booking_Service() )->query( $filters ), 'id' ) );
        $index = array_search( $booking_id, $ids, true );
        if ( false === $index ) {
            return array();
        }
        return array(
            'prev'     => $ids[ $index - 1 ] ?? 0,
            'next'     => $ids[ $index + 1 ] ?? 0,
            'position' => $index + 1,
            'total'    => count( $ids ),
        );
    }

    public static function handle_action(): void {
        if ( ! UCU_Collegium_Roles::can_manage() ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        check_admin_referer( 'ucu_collegium_booking_action' );
        $booking_id = absint( $_POST['booking_id'] ?? $_GET['booking_id'] ?? 0 );
        $do         = sanitize_key( $_POST['do'] ?? $_GET['do'] ?? '' );
        $service    = new UCU_Collegium_Booking_Service();

        switch ( $do ) {
            case 'move':
                $ok = $service->move_to_slot( $booking_id, absint( $_POST['new_slot_id'] ?? 0 ) );
                UCU_Collegium_Notices::add( $ok ? 'success' : 'error', $ok ? 'Заявку перенесено, подію в календарі оновлено.' : 'Не вдалося перенести заявку (слот зайнятий або той самий).' );
                break;
            case 'cancel':
                $service->cancel( $booking_id );
                UCU_Collegium_Notices::add( 'success', 'Заявку скасовано.' );
                break;
            case 'retry_calendar':
                $service->resync_calendar( $booking_id );
                UCU_Collegium_Notices::add( 'info', 'Синхронізацію з календарем виконано — перевірте статус і помилки нижче.' );
                break;
            case 'retry_sheets':
                $range = ( new UCU_Collegium_Google_Sheets_Service() )->sync_booking( $booking_id );
                UCU_Collegium_Notices::add( $range ? 'success' : 'error', $range ? 'Рядок у Google Sheets оновлено: ' . $range : 'Google Sheets не оновлено — див. помилку в заявці.' );
                break;
            case 'resend_user':
                $ok = ( new UCU_Collegium_Mailer_Service() )->send_user_confirmation( $booking_id );
                UCU_Collegium_Notices::add( $ok ? 'success' : 'error', $ok ? 'Лист вступнику надіслано.' : 'Лист вступнику не надіслано.' );
                break;
            case 'resend_admin':
                ( new UCU_Collegium_Mailer_Service() )->send_admin_notification( $booking_id );
                UCU_Collegium_Notices::add( 'success', 'Лист адміністратору надіслано.' );
                break;
        }

        wp_safe_redirect( admin_url( 'admin.php?page=ucu-collegium-booking-bookings&action=view&booking_id=' . $booking_id ) );
        exit;
    }

    public static function save_evaluation(): void {
        check_admin_referer( 'ucu_collegium_evaluation_save' );
        $booking_id = absint( $_POST['booking_id'] ?? 0 );
        $type       = sanitize_key( $_POST['eval_type'] ?? '' );
        $booking    = ( new UCU_Collegium_Booking_Service() )->get_booking( $booking_id );
        if ( ! $booking || ! self::can_evaluate( $booking, $type ) ) {
            UCU_Collegium_Admin_Menu::deny();
        }

        $service = new UCU_Collegium_Evaluation_Service();
        if ( ! empty( $_POST['delete_evaluation'] ) ) {
            $service->delete( $booking_id, get_current_user_id(), $type );
            UCU_Collegium_Notices::add( 'success', 'Оцінку видалено.' );
        } else {
            $result = $service->save( $booking_id, get_current_user_id(), $type, wp_unslash( $_POST['score'] ?? '' ), (string) wp_unslash( $_POST['comment'] ?? '' ) );
            UCU_Collegium_Notices::add( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : 'Оцінку збережено.' );
        }

        $redirect = admin_url( 'admin.php?page=ucu-collegium-booking-bookings&action=view&booking_id=' . $booking_id );
        if ( ! empty( $_POST['go_next'] ) && absint( $_POST['go_next'] ) ) {
            $redirect = admin_url( 'admin.php?page=ucu-collegium-booking-bookings&action=view&booking_id=' . absint( $_POST['go_next'] ) );
        }
        wp_safe_redirect( $redirect );
        exit;
    }

    /** Хто може ставити оцінку певного типу для заявки. */
    public static function can_evaluate( array $booking, string $type ): bool {
        if ( UCU_Collegium_Evaluation_Service::TYPE_ADMIN === $type ) {
            return UCU_Collegium_Roles::can_review();
        }
        if ( ! array_key_exists( $type, UCU_Collegium_Roles::interview_roles() ) ) {
            return false;
        }
        // Оцінку за співбесіду ставить призначений на слот інтерв'юер цієї ролі; адміністратор сайту — за потреби замість нього.
        return UCU_Collegium_Roles::can_manage() || in_array( $type, UCU_Collegium_Roles::interview_roles_for_booking( $booking ), true );
    }
}
