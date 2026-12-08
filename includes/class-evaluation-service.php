<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Оцінки заявки:
 *  - admin           — кожен член адміністрації ставить власну оцінку + коментар; рахується середнє арифметичне
 *                      з наявних оцінок (необхідна кількість — у налаштуваннях, 1–6; якщо оцінок менше,
 *                      середнє все одно рахується, а в списку видно «2/3»);
 *  - curator         — оцінка куратора за співбесіду;
 *  - student_curator — оцінка студента-куратора за співбесіду.
 * Сумарний бал = автоматичний + середній адміністрації + куратор + студент-куратор.
 */
class UCU_Collegium_Evaluation_Service {
    public const TYPE_ADMIN = 'admin';

    public static function types(): array {
        return array_merge( array( self::TYPE_ADMIN => 'Адміністрація' ), UCU_Collegium_Roles::interview_roles() );
    }

    public function get_for_booking( int $booking_id ): array {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare( 'SELECT * FROM ' . UCU_Collegium_Activator::evaluations_table() . ' WHERE booking_id = %d ORDER BY eval_type ASC, created_at ASC', $booking_id ),
            ARRAY_A
        );
    }

    public function get_user_evaluation( int $booking_id, int $user_id, string $type ): ?array {
        global $wpdb;
        if ( self::TYPE_ADMIN === $type ) {
            $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . UCU_Collegium_Activator::evaluations_table() . ' WHERE booking_id = %d AND user_id = %d AND eval_type = %s', $booking_id, $user_id, $type ), ARRAY_A );
        } else {
            // Оцінка за співбесіду одна на роль (якщо адміністратор вніс її замість інтерв'юера — перезаписується).
            $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . UCU_Collegium_Activator::evaluations_table() . ' WHERE booking_id = %d AND eval_type = %s', $booking_id, $type ), ARRAY_A );
        }
        return $row ?: null;
    }

    /**
     * @return true|WP_Error
     */
    public function save( int $booking_id, int $user_id, string $type, $score, string $comment ) {
        global $wpdb;
        if ( ! array_key_exists( $type, self::types() ) ) {
            return new WP_Error( 'eval_type', 'Невідомий тип оцінки.' );
        }
        $score = str_replace( ',', '.', trim( (string) $score ) );
        if ( '' === $score || ! is_numeric( $score ) ) {
            return new WP_Error( 'eval_score', 'Вкажіть оцінку числом.' );
        }

        $data     = array(
            'booking_id' => $booking_id,
            'user_id'    => $user_id,
            'eval_type'  => $type,
            'score'      => round( (float) $score, 2 ),
            'comment'    => sanitize_textarea_field( $comment ),
        );
        $existing = $this->get_user_evaluation( $booking_id, $user_id, $type );
        if ( $existing ) {
            $data['updated_at'] = current_time( 'mysql' );
            $wpdb->update( UCU_Collegium_Activator::evaluations_table(), $data, array( 'id' => (int) $existing['id'] ) );
        } else {
            $data['created_at'] = current_time( 'mysql' );
            $wpdb->insert( UCU_Collegium_Activator::evaluations_table(), $data );
        }

        $this->recalculate( $booking_id );
        ( new UCU_Collegium_Google_Sheets_Service() )->sync_booking( $booking_id );
        return true;
    }

    public function delete( int $booking_id, int $user_id, string $type ): void {
        global $wpdb;
        $existing = $this->get_user_evaluation( $booking_id, $user_id, $type );
        if ( $existing ) {
            $wpdb->delete( UCU_Collegium_Activator::evaluations_table(), array( 'id' => (int) $existing['id'] ) );
            $this->recalculate( $booking_id );
            ( new UCU_Collegium_Google_Sheets_Service() )->sync_booking( $booking_id );
        }
    }

    /** Перераховує manual_score (= середнє адміністрації), interview_score (= куратор + студент) і total_score. */
    public function recalculate( int $booking_id ): void {
        global $wpdb;
        $booking = ( new UCU_Collegium_Booking_Service() )->get_booking( $booking_id );
        if ( ! $booking ) {
            return;
        }
        $summary = $this->summarize( $this->get_for_booking( $booking_id ) );
        $curator = $summary['curator'];
        $student = $summary['student_curator'];

        if ( $summary['has_any'] ) {
            $admin_avg = (float) $summary['admin_avg'];
            $interview = (float) $curator + (float) $student;
        } else {
            // Оцінок ще немає — залишаємо бали, внесені вручну у версії 1.x.
            $admin_avg = (float) $booking['manual_score'];
            $interview = (float) $booking['interview_score'];
        }

        $wpdb->update(
            UCU_Collegium_Activator::bookings_table(),
            array(
                'manual_score'          => round( $admin_avg, 2 ),
                'admin_reviews_count'   => $summary['admin_count'],
                'curator_score'         => $curator,
                'student_curator_score' => $student,
                'interview_score'       => round( $interview, 2 ),
                'total_score'           => round( (float) $booking['auto_score'] + $admin_avg + $interview, 2 ),
                'updated_at'            => current_time( 'mysql' ),
            ),
            array( 'id' => $booking_id )
        );
    }

    /**
     * @return array{admin_avg:?float, admin_count:int, curator:?float, student_curator:?float, has_any:bool, admin:array, comments:array}
     */
    public function summarize( array $evaluations ): array {
        $admin    = array();
        $result   = array( 'admin_avg' => null, 'admin_count' => 0, 'curator' => null, 'student_curator' => null, 'has_any' => ! empty( $evaluations ), 'admin' => array(), 'comments' => array() );
        $types    = self::types();
        foreach ( $evaluations as $evaluation ) {
            $type  = $evaluation['eval_type'];
            $score = (float) $evaluation['score'];
            if ( self::TYPE_ADMIN === $type ) {
                $admin[] = $score;
            } elseif ( array_key_exists( $type, $result ) ) {
                $result[ $type ] = $score;
            }
            $line = ( $types[ $type ] ?? $type ) . ' — ' . UCU_Collegium_Roles::user_name( (int) $evaluation['user_id'] ) . ': ' . self::format_score( $score );
            if ( '' !== trim( (string) $evaluation['comment'] ) ) {
                $line .= ' — ' . trim( (string) $evaluation['comment'] );
            }
            $result['comments'][] = $line;
        }
        if ( $admin ) {
            $result['admin_avg']   = round( array_sum( $admin ) / count( $admin ), 2 );
            $result['admin_count'] = count( $admin );
            $result['admin']       = $admin;
        }
        return $result;
    }

    /** Коментарі до кількох заявок одним запитом (для звіту / експорту). */
    public function comments_for_bookings( array $booking_ids ): array {
        global $wpdb;
        $booking_ids = array_filter( array_map( 'intval', $booking_ids ) );
        if ( ! $booking_ids ) {
            return array();
        }
        $rows   = $wpdb->get_results( 'SELECT * FROM ' . UCU_Collegium_Activator::evaluations_table() . ' WHERE booking_id IN (' . implode( ',', $booking_ids ) . ') ORDER BY eval_type ASC, created_at ASC', ARRAY_A );
        $groups = array();
        foreach ( $rows as $row ) {
            $groups[ (int) $row['booking_id'] ][] = $row;
        }
        $result = array();
        foreach ( $groups as $booking_id => $evaluations ) {
            $result[ $booking_id ] = $this->summarize( $evaluations )['comments'];
        }
        return $result;
    }

    public static function format_score( $score ): string {
        if ( null === $score || '' === $score ) {
            return '—';
        }
        $value = round( (float) $score, 2 );
        return rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
    }

    /** «Прохідний» / «Непрохідний» / '' якщо поріг не задано. */
    public static function pass_label( $total ): string {
        $threshold = UCU_Collegium_Settings::passing_score();
        if ( null === $threshold ) {
            return '';
        }
        return (float) $total >= $threshold ? 'Прохідний' : 'Непрохідний';
    }
}
