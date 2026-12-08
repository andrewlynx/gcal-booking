<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * «Мої співбесіди»: одна сторінка для всіх інтерв'юерів — кожен під своїм обліковим записом бачить лише
 * свої слоти по днях: які вільні, хто записаний, посилання на анкету і чи вже виставлено оцінку.
 */
class UCU_Collegium_Admin_Interviews {
    public static function render(): void {
        if ( ! UCU_Collegium_Roles::can_interview() ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        $user_id = get_current_user_id();
        // Адміністратор сайту може подивитися сторінку очима конкретного інтерв'юера.
        if ( UCU_Collegium_Roles::can_manage() && ! empty( $_GET['as_user'] ) ) {
            $user_id = absint( $_GET['as_user'] );
        }
        $show_past = ! empty( $_GET['show_past'] );
        $service   = new UCU_Collegium_Slot_Service();
        $slots     = $service->query_slots( array( 'user_id' => $user_id, 'upcoming' => ! $show_past ) );

        $bookings_by_slot = array();
        $evaluated        = array();
        if ( $slots ) {
            global $wpdb;
            $ids  = implode( ',', array_map( 'intval', wp_list_pluck( $slots, 'id' ) ) );
            $rows = $wpdb->get_results( 'SELECT * FROM ' . UCU_Collegium_Activator::bookings_table() . " WHERE slot_id IN ($ids) AND status NOT IN ('cancelled','replaced','blocked_by_answer') ORDER BY created_at", ARRAY_A );
            foreach ( $rows as $row ) {
                $bookings_by_slot[ (int) $row['slot_id'] ][] = $row;
            }
            if ( $rows ) {
                $booking_ids = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
                foreach ( $wpdb->get_results( 'SELECT booking_id, eval_type FROM ' . UCU_Collegium_Activator::evaluations_table() . " WHERE booking_id IN ($booking_ids) AND eval_type != 'admin'", ARRAY_A ) as $row ) {
                    $evaluated[ (int) $row['booking_id'] ][ $row['eval_type'] ] = true;
                }
            }
        }
        $grouped = array();
        foreach ( $slots as $slot ) {
            $grouped[ $slot['slot_date'] ][] = $slot;
        }
        $viewed_user = get_user_by( 'id', $user_id );
        include UCU_COLLEGIUM_BOOKING_PATH . 'admin/views/my-interviews.php';
    }
}
