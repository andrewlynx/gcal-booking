<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class UCU_Collegium_Booking_Service {
    public function submit( array $post, array $files ): array {
        $session_token = sanitize_text_field( wp_unslash( $post['session_token'] ?? '' ) );
        $slot_id       = absint( $post['slot_id'] ?? 0 );
        $form_data     = UCU_Collegium_Form_Validator::sanitize_form_data( $post );
        $errors        = UCU_Collegium_Form_Validator::validate( $form_data );

        if ( '' === $session_token ) {
            $errors['session_token'] = 'Сесія форми недійсна. Оновіть сторінку.';
        }

        $blocking_messages = UCU_Collegium_Blocking_Rules::evaluate( $form_data );
        if ( empty( $blocking_messages ) && ! $slot_id ) {
            $errors['slot_id'] = 'Оберіть слот співбесіди.';
        }

        if ( ! empty( $errors ) ) {
            return array( 'ok' => false, 'message' => 'Перевірте заповнення форми.', 'errors' => $errors );
        }

        $photo_id = $this->handle_photo_upload( $files, $form_data );
        if ( is_wp_error( $photo_id ) ) {
            return array( 'ok' => false, 'message' => $photo_id->get_error_message(), 'errors' => array( 'photo' => $photo_id->get_error_message() ) );
        }

        $scoring    = new UCU_Collegium_Scoring_Service();
        $score_data = $scoring->calculate_auto_score( $form_data );

        if ( ! empty( $blocking_messages ) ) {
            $booking_id = $this->create_booking(
                array(
                    'slot_id'             => null,
                    'form_data'           => $form_data,
                    'photo_attachment_id' => $photo_id,
                    'auto_score'          => $score_data['score'],
                    'manual_score'        => 0,
                    'interview_score'     => 0,
                    'total_score'         => $score_data['score'],
                    'status'              => 'blocked_by_answer',
                    'error_message'       => implode( ' ', $blocking_messages ),
                    'is_current'          => 0,
                )
            );
            if ( $slot_id ) {
                ( new UCU_Collegium_Hold_Service() )->release_hold( $slot_id, $session_token );
            }
            return array( 'ok' => true, 'blocked' => true, 'booking_id' => $booking_id, 'message' => UCU_Collegium_Settings::get( 'blocked_message' ) );
        }

        $slot_service = new UCU_Collegium_Slot_Service();
        $hold_service = new UCU_Collegium_Hold_Service();

        if ( ! $hold_service->has_valid_hold( $slot_id, $session_token ) && $slot_service->get_available_capacity( $slot_id ) <= 0 ) {
            return array( 'ok' => false, 'message' => UCU_Collegium_Settings::get( 'slot_unavailable_message' ), 'errors' => array( 'slot_id' => UCU_Collegium_Settings::get( 'slot_unavailable_message' ) ) );
        }

        if ( ! $slot_service->atomic_book( $slot_id ) ) {
            return array( 'ok' => false, 'message' => UCU_Collegium_Settings::get( 'slot_unavailable_message' ), 'errors' => array( 'slot_id' => UCU_Collegium_Settings::get( 'slot_unavailable_message' ) ) );
        }

        $this->replace_previous_current( $form_data['email'] );
        $booking_id = $this->create_booking(
            array(
                'slot_id'             => $slot_id,
                'form_data'           => $form_data,
                'photo_attachment_id' => $photo_id,
                'auto_score'          => $score_data['score'],
                'manual_score'        => 0,
                'interview_score'     => 0,
                'total_score'         => $score_data['score'],
                'status'              => 'pending_calendar',
                'error_message'       => '',
                'is_current'          => 1,
            )
        );
        $hold_service->release_hold( $slot_id, $session_token );

        $this->run_integrations( $booking_id );

        return array( 'ok' => true, 'booking_id' => $booking_id, 'message' => UCU_Collegium_Settings::get( 'success_message' ) );
    }

    public function create_booking( array $data ): int {
        global $wpdb;
        $form = $data['form_data'];
        $wpdb->insert(
            UCU_Collegium_Activator::bookings_table(),
            array(
                'slot_id'             => $data['slot_id'],
                'email'               => sanitize_email( $form['email'] ?? '' ),
                'first_name'          => sanitize_text_field( $form['first_name'] ?? '' ),
                'last_name'           => sanitize_text_field( $form['last_name'] ?? '' ),
                'middle_name'         => sanitize_text_field( $form['middle_name'] ?? '' ),
                'phone'               => sanitize_text_field( $form['phone'] ?? '' ),
                'form_data'           => wp_json_encode( $form, JSON_UNESCAPED_UNICODE ),
                'photo_attachment_id' => $data['photo_attachment_id'] ?: null,
                'auto_score'          => (float) $data['auto_score'],
                'manual_score'        => (float) $data['manual_score'],
                'interview_score'     => (float) $data['interview_score'],
                'total_score'         => (float) $data['total_score'],
                'status'              => sanitize_key( $data['status'] ),
                'error_message'       => sanitize_textarea_field( $data['error_message'] ?? '' ),
                'is_current'          => (int) $data['is_current'],
                'created_at'          => current_time( 'mysql' ),
            )
        );
        return (int) $wpdb->insert_id;
    }

    public function get_booking( int $booking_id ): ?array {
        global $wpdb;
        $booking = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . UCU_Collegium_Activator::bookings_table() . ' WHERE id = %d', $booking_id ), ARRAY_A );
        if ( ! $booking ) {
            return null;
        }
        $booking['form_data_array'] = json_decode( $booking['form_data'], true ) ?: array();
        return $booking;
    }

    public function update_status( int $booking_id, string $status, string $error_message = '' ): void {
        global $wpdb;
        $wpdb->update(
            UCU_Collegium_Activator::bookings_table(),
            array( 'status' => sanitize_key( $status ), 'error_message' => $error_message, 'updated_at' => current_time( 'mysql' ) ),
            array( 'id' => $booking_id )
        );
    }

    /** Зворотна сумісність з 1.x: ручне встановлення балів (використовується лише якщо оцінок ще немає). */
    public function update_scores( int $booking_id, float $manual_score, float $interview_score ): bool {
        global $wpdb;
        $booking = $this->get_booking( $booking_id );
        if ( ! $booking ) {
            return false;
        }
        $total = (float) $booking['auto_score'] + $manual_score + $interview_score;
        return false !== $wpdb->update(
            UCU_Collegium_Activator::bookings_table(),
            array( 'manual_score' => $manual_score, 'interview_score' => $interview_score, 'total_score' => $total, 'updated_at' => current_time( 'mysql' ) ),
            array( 'id' => $booking_id )
        );
    }

    public function move_to_slot( int $booking_id, int $new_slot_id ): bool {
        global $wpdb;
        $booking = $this->get_booking( $booking_id );
        if ( ! $booking || ! $new_slot_id || (int) $booking['slot_id'] === $new_slot_id ) {
            return false;
        }
        $slot_service = new UCU_Collegium_Slot_Service();
        if ( ! $slot_service->atomic_book( $new_slot_id ) ) {
            return false;
        }
        if ( ! empty( $booking['slot_id'] ) && ! in_array( $booking['status'], array( 'cancelled', 'replaced', 'blocked_by_answer' ), true ) ) {
            $slot_service->decrement_booked_count( (int) $booking['slot_id'] );
        }
        $updated = false !== $wpdb->update(
            UCU_Collegium_Activator::bookings_table(),
            array( 'slot_id' => $new_slot_id, 'updated_at' => current_time( 'mysql' ) ),
            array( 'id' => $booking_id )
        );
        if ( ! $updated ) {
            $slot_service->decrement_booked_count( $new_slot_id );
            return false;
        }
        $slot_service->recount( array_filter( array( (int) $booking['slot_id'], $new_slot_id ) ) );

        // Переносимо подію в календарі (новий час і нові відповідальні отримають оновлення від Google).
        $sync = ( new UCU_Collegium_Google_Calendar_Service() )->sync_event_for_booking( $booking_id );
        $this->store_calendar_result( $booking_id, $sync, false );
        if ( empty( $sync['error'] ) && 'email_sent' === $booking['status'] ) {
            ( new UCU_Collegium_Mailer_Service() )->send_user_confirmation( $booking_id );
        }
        ( new UCU_Collegium_Google_Sheets_Service() )->sync_booking( $booking_id );
        return true;
    }

    public function cancel( int $booking_id ): bool {
        global $wpdb;
        $booking = $this->get_booking( $booking_id );
        if ( ! $booking ) {
            return false;
        }
        $error = '';
        if ( ! empty( $booking['calendar_event_id'] ) && UCU_Collegium_Settings::is_on( 'delete_event_on_cancel' ) ) {
            $deleted = ( new UCU_Collegium_Google_Calendar_Service() )->delete_event_for_booking( $booking_id );
            $error   = ! empty( $deleted['error'] ) ? 'Подію в календарі не видалено: ' . $deleted['error'] : '';
        }
        $ok = false !== $wpdb->update( UCU_Collegium_Activator::bookings_table(), array( 'status' => 'cancelled', 'is_current' => 0, 'error_message' => $error, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $booking_id ) );
        if ( ! empty( $booking['slot_id'] ) ) {
            ( new UCU_Collegium_Slot_Service() )->release_place( (int) $booking['slot_id'] );
        }
        ( new UCU_Collegium_Google_Sheets_Service() )->sync_booking( $booking_id );
        return $ok;
    }

    /**
     * Календар → листи → Google Sheets. Повторний виклик не дублює подію: наявна подія оновлюється.
     */
    public function run_integrations( int $booking_id ): void {
        $result = ( new UCU_Collegium_Google_Calendar_Service() )->sync_event_for_booking( $booking_id );
        if ( $this->store_calendar_result( $booking_id, $result, true ) ) {
            $mailer = new UCU_Collegium_Mailer_Service();
            if ( $mailer->send_user_confirmation( $booking_id ) ) {
                $mailer->send_admin_notification( $booking_id );
                $booking_after_sync = $this->get_booking( $booking_id );
                $this->update_status( $booking_id, 'email_sent', $booking_after_sync['error_message'] ?? '' );
            } else {
                $this->update_status( $booking_id, 'failed_email', 'Не вдалося надіслати лист вступнику.' );
            }
        }
        ( new UCU_Collegium_Google_Sheets_Service() )->sync_booking( $booking_id );
    }

    /** Лише оновити подію в календарі (без повторних листів) — для вже підтверджених заявок. */
    public function resync_calendar( int $booking_id ): bool {
        $booking = $this->get_booking( $booking_id );
        if ( ! $booking ) {
            return false;
        }
        if ( ! in_array( $booking['status'], array( 'email_sent', 'calendar_created' ), true ) ) {
            $this->run_integrations( $booking_id );
            return true;
        }
        $result = ( new UCU_Collegium_Google_Calendar_Service() )->sync_event_for_booking( $booking_id );
        $ok     = $this->store_calendar_result( $booking_id, $result, false );
        ( new UCU_Collegium_Google_Sheets_Service() )->sync_booking( $booking_id );
        return $ok;
    }

    /**
     * Зберігає результат синхронізації з календарем.
     *
     * @param bool $set_status true — виставити calendar_created / failed_calendar (перший запуск інтеграцій).
     */
    public function store_calendar_result( int $booking_id, array $result, bool $set_status ): bool {
        global $wpdb;
        if ( empty( $result['calendar_event_id'] ) ) {
            $message = $result['error'] ?? 'Google Calendar не створено.';
            if ( $set_status ) {
                $this->update_status( $booking_id, 'failed_calendar', $message );
            } else {
                $wpdb->update( UCU_Collegium_Activator::bookings_table(), array( 'error_message' => 'Calendar: ' . $message, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $booking_id ) );
            }
            return false;
        }
        $data = array(
            'calendar_event_id' => $result['calendar_event_id'],
            'meet_link'         => $result['meet_link'] ?? '',
            'error_message'     => '',
            'updated_at'        => current_time( 'mysql' ),
        );
        if ( $set_status ) {
            $data['status'] = 'calendar_created';
        } else {
            $booking = $this->get_booking( $booking_id );
            if ( $booking && in_array( $booking['status'], array( 'failed_calendar', 'pending_calendar', 'pending_calendar_update' ), true ) ) {
                $data['status'] = 'calendar_created';
            }
        }
        $wpdb->update( UCU_Collegium_Activator::bookings_table(), $data, array( 'id' => $booking_id ) );
        return true;
    }

    private function replace_previous_current( string $email ): void {
        global $wpdb;
        $previous = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, slot_id, status, calendar_event_id FROM ' . UCU_Collegium_Activator::bookings_table() . ' WHERE email = %s AND is_current = 1',
                sanitize_email( $email )
            ),
            ARRAY_A
        );

        $slot_service = new UCU_Collegium_Slot_Service();
        $calendar     = new UCU_Collegium_Google_Calendar_Service();
        foreach ( $previous as $booking ) {
            if ( ! empty( $booking['slot_id'] ) && ! in_array( $booking['status'], array( 'cancelled', 'replaced', 'blocked_by_answer' ), true ) ) {
                $slot_service->decrement_booked_count( (int) $booking['slot_id'] );
            }
            // Повторна анкета з тим самим email замінює попередню — стару подію прибираємо з календаря.
            if ( ! empty( $booking['calendar_event_id'] ) && UCU_Collegium_Settings::is_on( 'delete_event_on_cancel' ) ) {
                $calendar->delete_event_for_booking( (int) $booking['id'] );
            }
        }

        $wpdb->update(
            UCU_Collegium_Activator::bookings_table(),
            array( 'status' => 'replaced', 'is_current' => 0, 'updated_at' => current_time( 'mysql' ) ),
            array( 'email' => sanitize_email( $email ), 'is_current' => 1 )
        );

        $slot_ids = array_filter( array_map( 'intval', wp_list_pluck( $previous, 'slot_id' ) ) );
        if ( $slot_ids ) {
            $slot_service->recount( $slot_ids );
        }
        foreach ( $previous as $booking ) {
            ( new UCU_Collegium_Google_Sheets_Service() )->sync_booking( (int) $booking['id'] );
        }
    }

    /**
     * Вибірка заявок для адмінки / звіту / експорту.
     *
     * @param array $filters status, slot_date, slot_id, search, interviewer_id (лише слоти цієї людини),
     *                       not_reviewed_by (user_id — без оцінки адміністрації від цієї людини),
     *                       include_inactive (bool — показувати замінені/скасовані), orderby, order, limit.
     */
    public function query( array $filters = array() ): array {
        global $wpdb;
        $b     = UCU_Collegium_Activator::bookings_table();
        $s     = UCU_Collegium_Activator::slots_table();
        $e     = UCU_Collegium_Activator::evaluations_table();
        $where = array( '1=1' );
        $args  = array();

        if ( ! empty( $filters['status'] ) ) {
            $where[] = 'b.status = %s';
            $args[]  = $filters['status'];
        } elseif ( empty( $filters['include_inactive'] ) ) {
            $where[] = "b.status NOT IN ('replaced','cancelled')";
        }
        if ( ! empty( $filters['slot_date'] ) ) {
            $where[] = 's.slot_date = %s';
            $args[]  = $filters['slot_date'];
        }
        if ( ! empty( $filters['slot_id'] ) ) {
            $where[] = 'b.slot_id = %d';
            $args[]  = (int) $filters['slot_id'];
        }
        if ( ! empty( $filters['search'] ) ) {
            $like    = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
            $where[] = "(b.email LIKE %s OR b.phone LIKE %s OR CONCAT_WS(' ', b.last_name, b.first_name, b.middle_name) LIKE %s OR b.id = %d)";
            array_push( $args, $like, $like, $like, (int) $filters['search'] );
        }
        if ( ! empty( $filters['interviewer_id'] ) ) {
            $where[] = '(s.curator_user_id = %d OR s.student_curator_user_id = %d)';
            $args[]  = (int) $filters['interviewer_id'];
            $args[]  = (int) $filters['interviewer_id'];
        }
        if ( ! empty( $filters['not_reviewed_by'] ) ) {
            $where[] = "NOT EXISTS (SELECT 1 FROM $e e WHERE e.booking_id = b.id AND e.eval_type = 'admin' AND e.user_id = %d)";
            $args[]  = (int) $filters['not_reviewed_by'];
        }

        $orderby_map = array(
            'created_at' => 'b.created_at',
            'slot'       => 's.slot_date %1$s, s.start_time',
            'name'       => 'b.last_name %1$s, b.first_name',
            'total'      => 'b.total_score',
            'auto'       => 'b.auto_score',
            'admin'      => 'b.manual_score',
            'id'         => 'b.id',
        );
        $order   = ( isset( $filters['order'] ) && 'asc' === strtolower( (string) $filters['order'] ) ) ? 'ASC' : 'DESC';
        $orderby = $orderby_map[ $filters['orderby'] ?? 'created_at' ] ?? $orderby_map['created_at'];
        $orderby = sprintf( $orderby, $order ) . ' ' . $order;
        $limit   = max( 1, min( 5000, (int) ( $filters['limit'] ?? 1000 ) ) );

        $sql = "SELECT b.*, s.slot_date, s.start_time, s.end_time, s.curator_user_id, s.student_curator_user_id FROM $b b LEFT JOIN $s s ON b.slot_id = s.id WHERE " . implode( ' AND ', $where ) . " ORDER BY $orderby LIMIT $limit";
        return $args ? $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A );
    }

    public static function status_labels(): array {
        return array(
            'pending_calendar'        => 'Створюється подія',
            'pending_calendar_update' => 'Потрібне оновлення календаря',
            'calendar_created'        => 'Подію створено',
            'email_sent'              => 'Підтверджено (лист надіслано)',
            'failed_calendar'         => 'Помилка календаря',
            'failed_email'            => 'Помилка листа',
            'blocked_by_answer'       => 'Заблоковано відповідями',
            'replaced'                => 'Замінено новішою анкетою',
            'cancelled'               => 'Скасовано',
        );
    }

    public static function status_label( string $status ): string {
        $labels = self::status_labels();
        return $labels[ $status ] ?? $status;
    }

    private function handle_photo_upload( array $files, array $form_data = array() ) {
        $attachment_fields = array_filter(
            UCU_Collegium_Form_Fields::get_fields(),
            static function ( $field ) {
                return 'attachment' === $field['type'];
            }
        );

        $field = reset( $attachment_fields );
        $key   = $field['key'] ?? 'photo';
        $upload_key = $key;
        $file       = $this->get_uploaded_file_from_request( $files, $key, $upload_key );

        if ( empty( $file ) || empty( $file['name'] ) ) {
            return new WP_Error( 'photo_required', 'Фото є обов’язковим.' );
        }
        if ( isset( $file['error'] ) && UPLOAD_ERR_OK !== (int) $file['error'] ) {
            return new WP_Error( 'photo_upload_error', $this->upload_error_message( (int) $file['error'] ) );
        }
        if ( (int) $file['size'] > 5 * MB_IN_BYTES ) {
            return new WP_Error( 'photo_size', 'Максимальний розмір фото — 5 MB.' );
        }
        $allowed = array( 'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' );
        $check   = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], $allowed );
        if ( empty( $check['type'] ) ) {
            return new WP_Error( 'photo_type', 'Дозволені формати фото: jpg, jpeg, png, webp.' );
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        // Файл називаємо за ПІБ (латиницею + випадковий суфікс, щоб URL не можна було вгадати)
        // і кладемо в окрему папку uploads/ucu-collegium/<рік>/ — так фото легко знайти й почистити.
        if ( isset( $_FILES[ $upload_key ]['name'] ) ) {
            $_FILES[ $upload_key ]['name'] = UCU_Collegium_Photo_Export::upload_file_name( $form_data, (string) $_FILES[ $upload_key ]['name'] );
        }
        add_filter( 'upload_dir', array( 'UCU_Collegium_Photo_Export', 'upload_dir' ) );
        $attachment_id = media_handle_upload( $upload_key, 0, array( 'post_title' => UCU_Collegium_Photo_Export::person_name( $form_data ) ) );
        remove_filter( 'upload_dir', array( 'UCU_Collegium_Photo_Export', 'upload_dir' ) );
        return is_wp_error( $attachment_id ) ? $attachment_id : (int) $attachment_id;
    }

    private function get_uploaded_file_from_request( array $files, string $key, string &$upload_key ): ?array {
        if ( isset( $files[ $key ] ) && is_array( $files[ $key ] ) ) {
            $upload_key = $key;
            return $files[ $key ];
        }

        if ( 'photo' !== $key && isset( $files['photo'] ) && is_array( $files['photo'] ) ) {
            $upload_key = 'photo';
            return $files['photo'];
        }

        foreach ( $files as $candidate_key => $file ) {
            if ( is_array( $file ) && ! empty( $file['name'] ) && isset( $file['tmp_name'] ) ) {
                $upload_key = (string) $candidate_key;
                return $file;
            }
        }

        return null;
    }

    private function upload_error_message( int $error_code ): string {
        switch ( $error_code ) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return 'Файл фото завеликий для налаштувань сервера.';
            case UPLOAD_ERR_PARTIAL:
                return 'Фото було завантажено лише частково. Спробуйте ще раз.';
            case UPLOAD_ERR_NO_FILE:
                return 'Фото є обов’язковим.';
            case UPLOAD_ERR_NO_TMP_DIR:
                return 'На сервері не налаштована тимчасова папка для upload.';
            case UPLOAD_ERR_CANT_WRITE:
                return 'Сервер не зміг записати файл фото.';
            case UPLOAD_ERR_EXTENSION:
                return 'Завантаження фото зупинено PHP-розширенням.';
            default:
                return 'Не вдалося завантажити фото. Код помилки: ' . $error_code;
        }
    }
}
