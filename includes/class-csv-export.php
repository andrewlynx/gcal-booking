<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Експорт у CSV (відкривається в Excel), з урахуванням фільтрів списку заявок. */
class UCU_Collegium_CSV_Export {
    /** Фільтри зі списку заявок (GET), спільні для списку, звіту, CSV і ZIP з фото. */
    public static function filters_from_request(): array {
        $filters = array(
            'status'           => sanitize_key( $_GET['status'] ?? '' ),
            'slot_date'        => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $_GET['slot_date'] ?? '' ) ) ? (string) $_GET['slot_date'] : '',
            'search'           => sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ),
            'include_inactive' => ! empty( $_GET['include_inactive'] ),
            'orderby'          => sanitize_key( $_GET['orderby'] ?? 'created_at' ),
            'order'            => sanitize_key( $_GET['order'] ?? 'desc' ),
        );
        if ( ! empty( $_GET['not_reviewed'] ) ) {
            $filters['not_reviewed_by'] = get_current_user_id();
        }
        if ( ! empty( $_GET['interviewer'] ) ) {
            $filters['interviewer_id'] = absint( $_GET['interviewer'] );
        }
        // Інтерв'юер без прав адміністрації бачить лише заявки своїх слотів.
        if ( ! UCU_Collegium_Roles::can_review() ) {
            $filters['interviewer_id'] = get_current_user_id();
        }
        return $filters;
    }

    public static function output(): void {
        if ( ! UCU_Collegium_Roles::can_review() ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'ucu-collegium-booking' ) );
        }
        check_admin_referer( 'ucu_collegium_export_csv' );

        $rows     = ( new UCU_Collegium_Booking_Service() )->query( self::filters_from_request() + array( 'limit' => 5000 ) );
        $comments = ( new UCU_Collegium_Evaluation_Service() )->comments_for_bookings( wp_list_pluck( $rows, 'id' ) );
        $fields   = UCU_Collegium_Form_Fields::get_fields();
        $required = UCU_Collegium_Settings::admin_reviewers_required();

        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=ucu-collegium-bookings-' . gmdate( 'Y-m-d' ) . '.csv' );
        $out = fopen( 'php://output', 'w' );
        fprintf( $out, chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) );

        $header = array( 'ID', 'Статус', 'Подано', 'Email', 'Телефон', 'Прізвище', 'Імʼя', 'По батькові', 'Дата співбесіди', 'Початок', 'Кінець', 'Куратор', 'Студент-куратор', 'Meet', 'Авто бал', 'Адміністрація (середнє)', 'Оцінок адміністрації', 'Куратор (бал)', 'Студент-куратор (бал)', 'Сумарний бал', 'Прохід', 'Коментарі' );
        foreach ( $fields as $field ) {
            if ( 'attachment' !== $field['type'] ) {
                $header[] = wp_strip_all_tags( (string) $field['label'] );
            }
        }
        $header[] = 'Фото';
        fputcsv( $out, $header );

        foreach ( $rows as $row ) {
            $form = json_decode( (string) $row['form_data'], true ) ?: array();
            $line = array(
                $row['id'],
                UCU_Collegium_Booking_Service::status_label( (string) $row['status'] ),
                $row['created_at'],
                $row['email'],
                $row['phone'],
                $row['last_name'],
                $row['first_name'],
                $row['middle_name'],
                $row['slot_date'] ? mysql2date( 'd.m.Y', $row['slot_date'] ) : '',
                $row['start_time'] ? substr( $row['start_time'], 0, 5 ) : '',
                $row['end_time'] ? substr( $row['end_time'], 0, 5 ) : '',
                UCU_Collegium_Roles::user_name( (int) $row['curator_user_id'] ),
                UCU_Collegium_Roles::user_name( (int) $row['student_curator_user_id'] ),
                $row['meet_link'],
                self::num( $row['auto_score'] ),
                self::num( $row['manual_score'] ),
                (int) $row['admin_reviews_count'] . '/' . $required,
                null === $row['curator_score'] ? '' : self::num( $row['curator_score'] ),
                null === $row['student_curator_score'] ? '' : self::num( $row['student_curator_score'] ),
                self::num( $row['total_score'] ),
                UCU_Collegium_Evaluation_Service::pass_label( $row['total_score'] ),
                implode( "\n", $comments[ (int) $row['id'] ] ?? array() ),
            );
            foreach ( $fields as $field ) {
                if ( 'attachment' === $field['type'] ) {
                    continue;
                }
                $line[] = UCU_Collegium_Form_Fields::format_value( $field, $form[ $field['key'] ] ?? '' );
            }
            $line[] = $row['photo_attachment_id'] ? wp_get_attachment_url( (int) $row['photo_attachment_id'] ) : '';
            fputcsv( $out, array_map( array( __CLASS__, 'cell' ), $line ) );
        }
        fclose( $out );
        exit;
    }

    private static function num( $value ): string {
        return UCU_Collegium_Evaluation_Service::format_score( $value );
    }

    /** Захист від CSV-ін'єкцій формул в Excel (значення, що починаються з = + - @). */
    private static function cell( $value ): string {
        $value = (string) $value;
        if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@' ), true ) && ! is_numeric( $value ) && ! preg_match( '/^\+[\d\s()\-]+$/', $value ) ) {
            return "'" . $value;
        }
        return $value;
    }
}
