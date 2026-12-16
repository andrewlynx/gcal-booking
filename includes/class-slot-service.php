<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class UCU_Collegium_Slot_Service {
    private const STATUSES = array( 'active', 'inactive', 'full' );

    public function create_slot( array $data ): int {
        global $wpdb;
        $capacity = isset( $data['capacity'] ) ? (int) $data['capacity'] : (int) UCU_Collegium_Settings::get( 'default_slot_capacity', 1 );
        $wpdb->insert(
            UCU_Collegium_Activator::slots_table(),
            array(
                'slot_date'               => sanitize_text_field( $data['slot_date'] ?? '' ),
                'start_time'              => sanitize_text_field( $data['start_time'] ?? '' ),
                'end_time'                => sanitize_text_field( $data['end_time'] ?? '' ),
                'capacity'                => max( 1, min( 50, $capacity ) ),
                'booked_count'            => 0,
                'status'                  => in_array( $data['status'] ?? 'active', self::STATUSES, true ) ? ( $data['status'] ?? 'active' ) : 'active',
                'curator_user_id'         => ! empty( $data['curator_user_id'] ) ? (int) $data['curator_user_id'] : null,
                'student_curator_user_id' => ! empty( $data['student_curator_user_id'] ) ? (int) $data['student_curator_user_id'] : null,
                'created_at'              => current_time( 'mysql' ),
            ),
            array( '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%s' )
        );
        return (int) $wpdb->insert_id;
    }

    public function update_slot( int $slot_id, array $data ): bool {
        global $wpdb;
        $current = $this->get_slot( $slot_id );
        if ( ! $current ) {
            return false;
        }

        $update = array( 'updated_at' => current_time( 'mysql' ) );
        if ( isset( $data['status'] ) && in_array( $data['status'], self::STATUSES, true ) ) {
            $update['status'] = $data['status'];
        }
        if ( isset( $data['capacity'] ) ) {
            // Ліміт не може бути меншим за вже зайняті місця.
            $update['capacity'] = max( 1, (int) $current['booked_count'], min( 50, (int) $data['capacity'] ) );
            if ( ! isset( $update['status'] ) && 'full' === $current['status'] && $update['capacity'] > (int) $current['booked_count'] ) {
                $update['status'] = 'active';
            }
        }

        if ( ! $this->has_bookings( $slot_id ) && 0 === (int) $current['booked_count'] ) {
            foreach ( array( 'slot_date', 'start_time', 'end_time' ) as $key ) {
                if ( isset( $data[ $key ] ) && '' !== $data[ $key ] ) {
                    $update[ $key ] = sanitize_text_field( $data[ $key ] );
                }
            }
        }

        $ok = false !== $wpdb->update( UCU_Collegium_Activator::slots_table(), $update, array( 'id' => $slot_id ) );

        $assign = array();
        foreach ( array_keys( UCU_Collegium_Roles::interview_roles() ) as $role ) {
            $column = UCU_Collegium_Roles::slot_column( $role );
            if ( array_key_exists( $column, $data ) ) {
                $assign[ $role ] = (int) $data[ $column ];
            }
        }
        if ( $assign ) {
            $this->assign_interviewers( array( $slot_id ), $assign );
        }

        return $ok;
    }

    /**
     * Видаляє слот. Якщо на нього записані студенти — їхні заявки скасовуються (подія в календарі видаляється,
     * Google надсилає учасникам скасування), а потім слот прибирається.
     *
     * @return int Скільки заявок скасовано.
     */
    public function delete_slot( int $slot_id ): int {
        global $wpdb;
        $cancelled = 0;
        $booking_service = new UCU_Collegium_Booking_Service();
        foreach ( $this->get_slot_bookings( $slot_id ) as $booking ) {
            $booking_service->cancel( (int) $booking['id'] );
            ++$cancelled;
        }
        $wpdb->delete( UCU_Collegium_Activator::holds_table(), array( 'slot_id' => $slot_id ) );
        $wpdb->update( UCU_Collegium_Activator::slots_table(), array( 'status' => 'deleted', 'booked_count' => 0, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $slot_id ) );
        return $cancelled;
    }

    /**
     * Перераховує зайняті місця з реальних заявок (а не з лічильника), щоб слот не лишався «заповненим»
     * після збоїв, ручних правок у БД чи даних з версії 1.0.
     *
     * @param int[] $slot_ids Порожній масив — усі не видалені слоти.
     */
    public function recount( array $slot_ids = array() ): void {
        global $wpdb;
        $slots    = UCU_Collegium_Activator::slots_table();
        $bookings = UCU_Collegium_Activator::bookings_table();
        $ids      = array_filter( array_map( 'intval', $slot_ids ) );
        $where    = $ids ? 's.id IN (' . implode( ',', $ids ) . ')' : "s.status != 'deleted'";
        $wpdb->query(
            "UPDATE $slots s
             LEFT JOIN (SELECT slot_id, COUNT(*) AS cnt FROM $bookings WHERE slot_id IS NOT NULL AND status NOT IN ('cancelled','replaced','blocked_by_answer') GROUP BY slot_id) b ON b.slot_id = s.id
             SET s.booked_count = COALESCE(b.cnt, 0),
                 s.status = CASE
                     WHEN s.status IN ('inactive','deleted') THEN s.status
                     WHEN COALESCE(b.cnt, 0) >= s.capacity THEN 'full'
                     ELSE 'active' END
             WHERE $where"
        );
    }

    public function get_slot( int $slot_id ): ?array {
        global $wpdb;
        $slot = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . UCU_Collegium_Activator::slots_table() . ' WHERE id = %d', $slot_id ), ARRAY_A );
        return $slot ?: null;
    }

    public function get_available_slots(): array {
        global $wpdb;
        UCU_Collegium_Hold_Service::cleanup_expired_holds_static();
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM ' . UCU_Collegium_Activator::slots_table() . " WHERE status = 'active' AND booked_count < capacity AND CONCAT(slot_date, ' ', end_time) >= %s ORDER BY slot_date ASC, start_time ASC",
                current_time( 'mysql' )
            ),
            ARRAY_A
        );

        return array_values(
            array_filter(
                $rows,
                function ( $slot ) {
                    return $this->get_available_capacity( (int) $slot['id'] ) > 0;
                }
            )
        );
    }

    /**
     * Список слотів для адмінки з фільтрами.
     *
     * @param array $filters date_from, date_to, unassigned (bool), user_id (int — лише слоти цієї людини), upcoming (bool).
     */
    public function query_slots( array $filters = array() ): array {
        global $wpdb;
        $where = array( "status != 'deleted'" );
        $args  = array();

        if ( ! empty( $filters['date_from'] ) ) {
            $where[] = 'slot_date >= %s';
            $args[]  = $filters['date_from'];
        }
        if ( ! empty( $filters['date_to'] ) ) {
            $where[] = 'slot_date <= %s';
            $args[]  = $filters['date_to'];
        }
        if ( ! empty( $filters['upcoming'] ) ) {
            $where[] = 'slot_date >= %s';
            $args[]  = current_time( 'Y-m-d' );
        }
        if ( ! empty( $filters['unassigned'] ) ) {
            $where[] = '(curator_user_id IS NULL OR curator_user_id = 0 OR student_curator_user_id IS NULL OR student_curator_user_id = 0)';
        }
        if ( ! empty( $filters['user_id'] ) ) {
            $where[] = '(curator_user_id = %d OR student_curator_user_id = %d)';
            $args[]  = (int) $filters['user_id'];
            $args[]  = (int) $filters['user_id'];
        }

        $order = ! empty( $filters['order'] ) && 'desc' === $filters['order'] ? 'DESC' : 'ASC';
        $sql   = 'SELECT * FROM ' . UCU_Collegium_Activator::slots_table() . ' WHERE ' . implode( ' AND ', $where ) . " ORDER BY slot_date $order, start_time $order";
        return $args ? $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A );
    }

    /** Активні (не скасовані/замінені) заявки слота. */
    public function get_slot_bookings( int $slot_id ): array {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM ' . UCU_Collegium_Activator::bookings_table() . " WHERE slot_id = %d AND status NOT IN ('cancelled','replaced','blocked_by_answer') ORDER BY created_at ASC",
                $slot_id
            ),
            ARRAY_A
        );
    }

    /**
     * Масове призначення відповідальних.
     *
     * @param int[] $slot_ids
     * @param array $assign [ 'curator' => user_id|0 (0 = зняти), 'student_curator' => ... ]; відсутній ключ = не змінювати.
     * @return array{updated:int, bookings:int[]} — змінені слоти та заявки, яким треба оновити подію в календарі.
     */
    public function assign_interviewers( array $slot_ids, array $assign ): array {
        global $wpdb;
        $update = array();
        foreach ( UCU_Collegium_Roles::interview_roles() as $role => $label ) {
            if ( array_key_exists( $role, $assign ) ) {
                $update[ UCU_Collegium_Roles::slot_column( $role ) ] = (int) $assign[ $role ] > 0 ? (int) $assign[ $role ] : null;
            }
        }
        $result = array( 'updated' => 0, 'bookings' => array() );
        if ( ! $update ) {
            return $result;
        }

        foreach ( array_unique( array_map( 'intval', $slot_ids ) ) as $slot_id ) {
            $slot = $this->get_slot( $slot_id );
            if ( ! $slot || 'deleted' === $slot['status'] ) {
                continue;
            }
            $changed = false;
            foreach ( $update as $column => $value ) {
                if ( (int) $slot[ $column ] !== (int) $value ) {
                    $changed = true;
                }
            }
            if ( ! $changed ) {
                continue;
            }
            $wpdb->update( UCU_Collegium_Activator::slots_table(), array_merge( $update, array( 'updated_at' => current_time( 'mysql' ) ) ), array( 'id' => $slot_id ) );
            ++$result['updated'];
            foreach ( $this->get_slot_bookings( $slot_id ) as $booking ) {
                $result['bookings'][] = (int) $booking['id'];
            }
        }

        if ( $result['bookings'] && UCU_Collegium_Settings::is_on( 'update_event_on_reassign' ) ) {
            $calendar = new UCU_Collegium_Google_Calendar_Service();
            $errors   = array();
            foreach ( $result['bookings'] as $booking_id ) {
                $sync = $calendar->sync_event_for_booking( $booking_id );
                ( new UCU_Collegium_Booking_Service() )->store_calendar_result( $booking_id, $sync, false );
                if ( ! empty( $sync['error'] ) ) {
                    $errors[] = '#' . $booking_id . ': ' . $sync['error'];
                }
            }
            $result['calendar_errors'] = $errors;
        }
        foreach ( $result['bookings'] as $booking_id ) {
            ( new UCU_Collegium_Google_Sheets_Service() )->sync_booking( $booking_id );
        }

        return $result;
    }

    /**
     * Генерує слоти на діапазон дат.
     *
     * @param array $args date_from, date_to, weekdays (int[] 1-7), day_start (H:i), day_end (H:i), duration (min), gap (min), capacity, curator_user_id, student_curator_user_id
     * @return array{created:int, skipped:int}
     */
    public function generate_slots( array $args ): array {
        $result   = array( 'created' => 0, 'skipped' => 0 );
        $tz       = wp_timezone();
        $from     = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) ( $args['date_from'] ?? '' ), $tz );
        $to       = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) ( $args['date_to'] ?? '' ), $tz );
        $duration = max( 5, (int) ( $args['duration'] ?? 30 ) );
        $gap      = max( 0, (int) ( $args['gap'] ?? 0 ) );
        $weekdays = array_map( 'intval', (array) ( $args['weekdays'] ?? array( 1, 2, 3, 4, 5 ) ) );

        if ( ! $from || ! $to || $to < $from || ! preg_match( '/^\d{2}:\d{2}$/', (string) ( $args['day_start'] ?? '' ) ) || ! preg_match( '/^\d{2}:\d{2}$/', (string) ( $args['day_end'] ?? '' ) ) ) {
            return $result;
        }
        if ( $from->diff( $to )->days > 62 ) {
            $to = $from->modify( '+62 days' ); // Захист від випадкового генерування на роки.
        }

        for ( $day = $from; $day <= $to; $day = $day->modify( '+1 day' ) ) {
            if ( ! in_array( (int) $day->format( 'N' ), $weekdays, true ) ) {
                continue;
            }
            $cursor = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $day->format( 'Y-m-d' ) . ' ' . $args['day_start'], $tz );
            $end    = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $day->format( 'Y-m-d' ) . ' ' . $args['day_end'], $tz );
            while ( $cursor && $end && $cursor->modify( "+{$duration} minutes" ) <= $end ) {
                $slot_end = $cursor->modify( "+{$duration} minutes" );
                if ( $this->slot_exists( $day->format( 'Y-m-d' ), $cursor->format( 'H:i:s' ) ) ) {
                    ++$result['skipped'];
                } else {
                    $this->create_slot(
                        array(
                            'slot_date'               => $day->format( 'Y-m-d' ),
                            'start_time'              => $cursor->format( 'H:i:s' ),
                            'end_time'                => $slot_end->format( 'H:i:s' ),
                            'capacity'                => $args['capacity'] ?? null,
                            'status'                  => 'active',
                            'curator_user_id'         => $args['curator_user_id'] ?? 0,
                            'student_curator_user_id' => $args['student_curator_user_id'] ?? 0,
                        )
                    );
                    ++$result['created'];
                }
                $cursor = $slot_end->modify( "+{$gap} minutes" );
            }
        }
        return $result;
    }

    public function slot_exists( string $date, string $start_time ): bool {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . UCU_Collegium_Activator::slots_table() . " WHERE slot_date = %s AND start_time = %s AND status != 'deleted'", $date, $start_time ) ) > 0;
    }

    /** Email-и відповідальних за слот (для запрошень у календар). */
    public function get_interviewer_emails( array $slot ): array {
        $emails = array();
        foreach ( array_keys( UCU_Collegium_Roles::interview_roles() ) as $role ) {
            $user_id = (int) ( $slot[ UCU_Collegium_Roles::slot_column( $role ) ] ?? 0 );
            $user    = $user_id ? get_user_by( 'id', $user_id ) : null;
            if ( $user && is_email( $user->user_email ) ) {
                $emails[] = strtolower( $user->user_email );
            }
        }
        return array_values( array_unique( $emails ) );
    }

    public function interviewers_label( ?array $slot ): string {
        if ( ! $slot ) {
            return '';
        }
        $parts = array();
        foreach ( UCU_Collegium_Roles::interview_roles() as $role => $label ) {
            $user_id = (int) ( $slot[ UCU_Collegium_Roles::slot_column( $role ) ] ?? 0 );
            if ( $user_id ) {
                $parts[] = $label . ': ' . UCU_Collegium_Roles::user_name( $user_id );
            }
        }
        return implode( '; ', $parts );
    }

    public static function slot_label( ?array $slot ): string {
        if ( ! $slot ) {
            return '—';
        }
        return mysql2date( 'd.m.Y', $slot['slot_date'] ) . ' ' . substr( $slot['start_time'], 0, 5 ) . '–' . substr( $slot['end_time'], 0, 5 );
    }

    public function has_bookings( int $slot_id ): bool {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . UCU_Collegium_Activator::bookings_table() . " WHERE slot_id = %d AND status NOT IN ('cancelled','replaced','blocked_by_answer')", $slot_id ) ) > 0;
    }

    public function get_active_holds_count( int $slot_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . UCU_Collegium_Activator::holds_table() . ' WHERE slot_id = %d AND expires_at > %s', $slot_id, current_time( 'mysql' ) ) );
    }

    public function get_available_capacity( int $slot_id ): int {
        $slot = $this->get_slot( $slot_id );
        if ( ! $slot || 'active' !== $slot['status'] ) {
            return 0;
        }
        return max( 0, (int) $slot['capacity'] - (int) $slot['booked_count'] - $this->get_active_holds_count( $slot_id ) );
    }

    public function atomic_book( int $slot_id ): bool {
        global $wpdb;
        // MySQL виконує SET зліва направо: у виразі status booked_count вже збільшено на 1.
        $updated = $wpdb->query( $wpdb->prepare( 'UPDATE ' . UCU_Collegium_Activator::slots_table() . " SET booked_count = booked_count + 1, status = IF(booked_count >= capacity, 'full', status), updated_at = %s WHERE id = %d AND status = 'active' AND booked_count < capacity", current_time( 'mysql' ), $slot_id ) );
        return 1 === (int) $updated;
    }

    public function decrement_booked_count( int $slot_id ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( 'UPDATE ' . UCU_Collegium_Activator::slots_table() . " SET booked_count = IF(booked_count > 0, booked_count - 1, 0), status = IF(status = 'full', 'active', status), updated_at = %s WHERE id = %d", current_time( 'mysql' ), $slot_id ) );
    }

    /** Звільнити місце після скасування / переносу: перераховуємо з реальних заявок. */
    public function release_place( int $slot_id ): void {
        $this->recount( array( $slot_id ) );
    }
}
