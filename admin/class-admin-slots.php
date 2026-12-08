<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class UCU_Collegium_Admin_Slots {
    public static function render(): void {
        if ( ! UCU_Collegium_Roles::can_manage() ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        $service      = new UCU_Collegium_Slot_Service();
        $interviewers = UCU_Collegium_Roles::get_interviewers();
        $roles        = UCU_Collegium_Roles::interview_roles();

        if ( 'edit' === sanitize_key( $_GET['action'] ?? '' ) ) {
            $slot = $service->get_slot( absint( $_GET['slot_id'] ?? 0 ) );
            include UCU_COLLEGIUM_BOOKING_PATH . 'admin/views/slot-edit.php';
            return;
        }

        $filters = array(
            'date_from'  => self::date_param( 'date_from' ),
            'date_to'    => self::date_param( 'date_to' ),
            'unassigned' => ! empty( $_GET['unassigned'] ),
            'user_id'    => absint( $_GET['person'] ?? 0 ),
            'upcoming'   => ! isset( $_GET['date_from'] ) && empty( $_GET['show_past'] ),
        );
        $slots = $service->query_slots( $filters );
        include UCU_COLLEGIUM_BOOKING_PATH . 'admin/views/slots-list.php';
    }

    public static function save(): void {
        self::guard( 'ucu_collegium_slot_save' );
        $slot_id = absint( $_POST['slot_id'] ?? 0 );
        $data    = array(
            'slot_date'               => sanitize_text_field( wp_unslash( $_POST['slot_date'] ?? '' ) ),
            'start_time'              => sanitize_text_field( wp_unslash( $_POST['start_time'] ?? '' ) ),
            'end_time'                => sanitize_text_field( wp_unslash( $_POST['end_time'] ?? '' ) ),
            'status'                  => sanitize_key( $_POST['status'] ?? 'active' ),
            'capacity'                => absint( $_POST['capacity'] ?? 0 ) ?: null,
            'curator_user_id'         => absint( $_POST['curator_user_id'] ?? 0 ),
            'student_curator_user_id' => absint( $_POST['student_curator_user_id'] ?? 0 ),
        );
        if ( null === $data['capacity'] ) {
            unset( $data['capacity'] );
        }
        $service = new UCU_Collegium_Slot_Service();
        if ( $slot_id ) {
            $service->update_slot( $slot_id, $data );
            UCU_Collegium_Notices::add( 'success', 'Слот збережено. Якщо змінилися відповідальні — записаним студентам оновлено подію в календарі.' );
        } else {
            $service->create_slot( $data );
            UCU_Collegium_Notices::add( 'success', 'Слот створено.' );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=ucu-collegium-booking-slots' ) );
        exit;
    }

    public static function delete(): void {
        self::guard( 'ucu_collegium_slot_delete' );
        $slot_id = absint( $_GET['slot_id'] ?? 0 );
        $service = new UCU_Collegium_Slot_Service();
        if ( $service->has_bookings( $slot_id ) ) {
            UCU_Collegium_Notices::add( 'error', 'На слот уже записані студенти — спершу перенесіть або скасуйте їхні заявки.' );
        } else {
            $service->delete_slot( $slot_id );
            UCU_Collegium_Notices::add( 'success', 'Слот видалено.' );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=ucu-collegium-booking-slots' ) );
        exit;
    }

    /** Масові дії над вибраними галочками слотами: призначити відповідальних, змінити статус, видалити. */
    public static function bulk(): void {
        self::guard( 'ucu_collegium_slots_bulk' );
        $slot_ids = array_filter( array_map( 'absint', (array) ( $_POST['slot_ids'] ?? array() ) ) );
        $redirect = esc_url_raw( wp_unslash( $_POST['redirect_to'] ?? '' ) ) ?: admin_url( 'admin.php?page=ucu-collegium-booking-slots' );
        if ( ! $slot_ids ) {
            UCU_Collegium_Notices::add( 'warning', 'Не вибрано жодного слота.' );
            wp_safe_redirect( $redirect );
            exit;
        }
        $service = new UCU_Collegium_Slot_Service();
        $bulk    = sanitize_key( $_POST['bulk_action'] ?? 'assign' );

        if ( 'assign' === $bulk ) {
            $assign = array();
            foreach ( array_keys( UCU_Collegium_Roles::interview_roles() ) as $role ) {
                $value = sanitize_text_field( wp_unslash( $_POST[ 'assign_' . $role ] ?? 'keep' ) );
                if ( 'keep' === $value ) {
                    continue;
                }
                $assign[ $role ] = 'clear' === $value ? 0 : absint( $value );
            }
            if ( ! $assign ) {
                UCU_Collegium_Notices::add( 'warning', 'Оберіть, кого призначити (або «зняти»).' );
            } else {
                $result  = $service->assign_interviewers( $slot_ids, $assign );
                $message = sprintf( 'Оновлено слотів: %d. Оновлено подій у календарі: %d.', $result['updated'], count( $result['bookings'] ) );
                UCU_Collegium_Notices::add( 'success', $message );
                if ( ! empty( $result['calendar_errors'] ) ) {
                    UCU_Collegium_Notices::add( 'error', "Не всі події оновлено:\n" . implode( "\n", array_slice( $result['calendar_errors'], 0, 10 ) ) );
                }
            }
        } elseif ( in_array( $bulk, array( 'active', 'inactive' ), true ) ) {
            foreach ( $slot_ids as $slot_id ) {
                $service->update_slot( $slot_id, array( 'status' => $bulk ) );
            }
            UCU_Collegium_Notices::add( 'success', 'Статус змінено для слотів: ' . count( $slot_ids ) . '.' );
        } elseif ( 'delete' === $bulk ) {
            $deleted = 0;
            $kept    = 0;
            foreach ( $slot_ids as $slot_id ) {
                if ( $service->has_bookings( $slot_id ) ) {
                    ++$kept;
                    continue;
                }
                $service->delete_slot( $slot_id );
                ++$deleted;
            }
            UCU_Collegium_Notices::add( $kept ? 'warning' : 'success', sprintf( 'Видалено слотів: %d.%s', $deleted, $kept ? sprintf( ' Не видалено %d — на них уже записані студенти.', $kept ) : '' ) );
        }

        wp_safe_redirect( $redirect );
        exit;
    }

    public static function generate(): void {
        self::guard( 'ucu_collegium_slots_generate' );
        $result = ( new UCU_Collegium_Slot_Service() )->generate_slots(
            array(
                'date_from'               => sanitize_text_field( wp_unslash( $_POST['gen_date_from'] ?? '' ) ),
                'date_to'                 => sanitize_text_field( wp_unslash( $_POST['gen_date_to'] ?? '' ) ),
                'weekdays'                => array_map( 'absint', (array) ( $_POST['gen_weekdays'] ?? array() ) ),
                'day_start'               => sanitize_text_field( wp_unslash( $_POST['gen_day_start'] ?? '' ) ),
                'day_end'                 => sanitize_text_field( wp_unslash( $_POST['gen_day_end'] ?? '' ) ),
                'duration'                => absint( $_POST['gen_duration'] ?? 30 ),
                'gap'                     => absint( $_POST['gen_gap'] ?? 0 ),
                'capacity'                => absint( $_POST['gen_capacity'] ?? 0 ) ?: null,
                'curator_user_id'         => absint( $_POST['gen_curator_user_id'] ?? 0 ),
                'student_curator_user_id' => absint( $_POST['gen_student_curator_user_id'] ?? 0 ),
            )
        );
        if ( 0 === $result['created'] && 0 === $result['skipped'] ) {
            UCU_Collegium_Notices::add( 'error', 'Слоти не створено — перевірте дати, дні тижня і час.' );
        } else {
            UCU_Collegium_Notices::add( 'success', sprintf( 'Створено слотів: %d. Пропущено (вже існували): %d.', $result['created'], $result['skipped'] ) );
        }
        wp_safe_redirect( add_query_arg( array( 'page' => 'ucu-collegium-booking-slots', 'date_from' => rawurlencode( sanitize_text_field( wp_unslash( $_POST['gen_date_from'] ?? '' ) ) ), 'date_to' => rawurlencode( sanitize_text_field( wp_unslash( $_POST['gen_date_to'] ?? '' ) ) ) ), admin_url( 'admin.php' ) ) );
        exit;
    }

    private static function guard( string $nonce ): void {
        if ( ! UCU_Collegium_Roles::can_manage() ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        check_admin_referer( $nonce );
    }

    private static function date_param( string $key ): string {
        $value = (string) ( $_GET[ $key ] ?? '' );
        return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
    }

    /** Випадаючий список людей для призначення. */
    public static function people_select( string $name, int $selected, array $people, array $extra_options = array( '' => '— не призначено —' ), string $id = '' ): string {
        $html = '<select name="' . esc_attr( $name ) . '"' . ( $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>';
        foreach ( $extra_options as $value => $label ) {
            $html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $selected, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
        }
        foreach ( $people as $user ) {
            $html .= '<option value="' . (int) $user->ID . '"' . selected( $selected, (int) $user->ID, false ) . '>' . esc_html( UCU_Collegium_Roles::user_label( $user ) ) . '</option>';
        }
        return $html . '</select>';
    }
}
