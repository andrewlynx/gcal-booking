<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Дзеркало заявок у Google Sheets. Кожна заявка — один рядок, ключ — booking_id у колонці A.
 * Рядок оновлюється при кожній зміні (нова заявка, перенос, скасування, оцінки), тож таблицю
 * не треба щоразу вивантажувати заново. «Повна синхронізація» перезаписує аркуш цілком.
 */
class UCU_Collegium_Google_Sheets_Service {
    private const API = 'https://sheets.googleapis.com/v4/spreadsheets/';

    public static function enabled(): bool {
        return UCU_Collegium_Settings::is_on( 'enable_sheets' ) && '' !== (string) UCU_Collegium_Settings::get( 'spreadsheet_id' ) && '' !== (string) UCU_Collegium_Settings::get( 'sheet_name' );
    }

    public static function cron_full_sync(): void {
        if ( self::enabled() && UCU_Collegium_Settings::is_on( 'sheets_hourly_sync' ) ) {
            ( new self() )->full_sync();
        }
    }

    /** Оновлює або дописує рядок заявки. Повертає діапазон рядка (напр. Applications!A12) або null. */
    public function sync_booking( int $booking_id ): ?string {
        if ( ! UCU_Collegium_Settings::is_on( 'enable_sheets' ) ) {
            return null;
        }
        if ( ! self::enabled() ) {
            $this->record_error( $booking_id, 'Google Sheets налаштування неповні.' );
            return null;
        }
        $booking = ( new UCU_Collegium_Booking_Service() )->get_booking( $booking_id );
        if ( ! $booking ) {
            return null;
        }
        $token = UCU_Collegium_Google_Auth::get_access_token( array( UCU_Collegium_Google_Auth::SCOPE_SHEETS ) );
        if ( is_wp_error( $token ) ) {
            $this->record_error( $booking_id, $token->get_error_message() );
            return null;
        }

        $column = $this->request( 'GET', '/values/' . rawurlencode( $this->range( 'A:A' ) ), $token );
        if ( ! empty( $column['error'] ) && $this->is_missing_sheet( $column ) ) {
            $created = $this->create_sheet( $token );
            if ( true !== $created ) {
                $this->record_error( $booking_id, $created );
                return null;
            }
            $column = array( 'json' => array() );
        }
        if ( ! empty( $column['error'] ) ) {
            $this->record_error( $booking_id, $column['error'] );
            return null;
        }

        $values = (array) ( $column['json']['values'] ?? array() );
        if ( empty( $values ) || '' === (string) ( $values[0][0] ?? '' ) ) {
            $this->request( 'PUT', '/values/' . rawurlencode( $this->range( 'A1' ) ) . '?valueInputOption=RAW', $token, array( 'values' => array( $this->header() ) ) );
            if ( empty( $values ) ) {
                $values = array( array( 'booking_id' ) );
            }
        }

        $row_number = null;
        foreach ( $values as $index => $cells ) {
            if ( $index > 0 && (string) ( $cells[0] ?? '' ) === (string) $booking_id ) {
                $row_number = $index + 1;
                break;
            }
        }

        $row = $this->build_row( $booking );
        if ( $row_number ) {
            $range    = $this->range( 'A' . $row_number );
            $response = $this->request( 'PUT', '/values/' . rawurlencode( $range ) . '?valueInputOption=RAW', $token, array( 'values' => array( $row ) ) );
        } else {
            $response = $this->request( 'POST', '/values/' . rawurlencode( $this->range( 'A1' ) ) . ':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS', $token, array( 'values' => array( $row ) ) );
            $range    = $response['json']['updates']['updatedRange'] ?? null;
        }
        if ( ! empty( $response['error'] ) ) {
            $this->record_error( $booking_id, $response['error'] );
            return null;
        }

        $data = array();
        if ( $range && $range !== $booking['sheet_row_id'] ) {
            $data['sheet_row_id'] = $range;
        }
        if ( false !== strpos( (string) $booking['error_message'], 'Sheets sync:' ) ) {
            $data['error_message'] = trim( preg_replace( '/^Sheets sync:.*$/m', '', (string) $booking['error_message'] ) );
        }
        if ( $data ) {
            global $wpdb;
            $wpdb->update( UCU_Collegium_Activator::bookings_table(), $data, array( 'id' => $booking_id ) );
        }
        return $range;
    }

    /**
     * Перезаписує аркуш: заголовок + усі заявки (включно із заміненими/скасованими — їх видно за статусом).
     *
     * @return int|WP_Error Кількість рядків.
     */
    public function full_sync() {
        if ( ! self::enabled() ) {
            return new WP_Error( 'sheets_disabled', 'Синхронізацію з Google Sheets вимкнено або не заповнено Spreadsheet ID / назву аркуша.' );
        }
        $token = UCU_Collegium_Google_Auth::get_access_token( array( UCU_Collegium_Google_Auth::SCOPE_SHEETS ) );
        if ( is_wp_error( $token ) ) {
            return $token;
        }

        $bookings = ( new UCU_Collegium_Booking_Service() )->query( array( 'include_inactive' => true, 'orderby' => 'id', 'order' => 'asc', 'limit' => 5000 ) );
        $comments = ( new UCU_Collegium_Evaluation_Service() )->comments_for_bookings( wp_list_pluck( $bookings, 'id' ) );
        $rows     = array( $this->header() );
        foreach ( $bookings as $booking ) {
            $booking['form_data_array'] = json_decode( (string) $booking['form_data'], true ) ?: array();
            $rows[]                     = $this->build_row( $booking, $comments[ (int) $booking['id'] ] ?? array() );
        }

        $clear = $this->request( 'POST', '/values/' . rawurlencode( $this->range( '' ) ) . ':clear', $token, array() );
        if ( ! empty( $clear['error'] ) && $this->is_missing_sheet( $clear ) ) {
            $created = $this->create_sheet( $token );
            if ( true !== $created ) {
                return new WP_Error( 'sheets_create', $created );
            }
        } elseif ( ! empty( $clear['error'] ) ) {
            return new WP_Error( 'sheets_clear', $clear['error'] );
        }

        $response = $this->request( 'PUT', '/values/' . rawurlencode( $this->range( 'A1' ) ) . '?valueInputOption=RAW', $token, array( 'values' => $rows ) );
        if ( ! empty( $response['error'] ) ) {
            return new WP_Error( 'sheets_update', $response['error'] );
        }
        update_option( 'ucu_collegium_sheets_last_full_sync', current_time( 'mysql' ), false );
        return count( $rows ) - 1;
    }

    public function header(): array {
        $header = array(
            'booking_id', 'Статус', 'Подано', 'Оновлено', 'Прізвище', 'Імʼя', 'По батькові', 'ПІБ', 'Email', 'Телефон',
            'Дата співбесіди', 'Початок', 'Кінець', 'Куратор', 'Студент-куратор', 'Meet',
            'Авто бал', 'Адміністрація (середнє)', 'Оцінок адміністрації', 'Куратор (бал)', 'Студент-куратор (бал)', 'Сумарний бал', 'Прохід', 'Коментарі', 'Фото',
        );
        foreach ( UCU_Collegium_Form_Fields::get_fields() as $field ) {
            if ( 'attachment' !== $field['type'] ) {
                $header[] = wp_strip_all_tags( (string) $field['label'] );
            }
        }
        $header[] = 'calendar_event_id';
        return $header;
    }

    private function build_row( array $booking, ?array $comments = null ): array {
        $form = $booking['form_data_array'] ?? ( json_decode( (string) $booking['form_data'], true ) ?: array() );
        $slot = ! empty( $booking['slot_id'] ) ? ( new UCU_Collegium_Slot_Service() )->get_slot( (int) $booking['slot_id'] ) : null;
        if ( null === $comments ) {
            $comments = ( new UCU_Collegium_Evaluation_Service() )->comments_for_bookings( array( (int) $booking['id'] ) )[ (int) $booking['id'] ] ?? array();
        }
        $required = UCU_Collegium_Settings::admin_reviewers_required();

        $row = array(
            (string) $booking['id'],
            UCU_Collegium_Booking_Service::status_label( (string) $booking['status'] ),
            (string) $booking['created_at'],
            (string) $booking['updated_at'],
            (string) $booking['last_name'],
            (string) $booking['first_name'],
            (string) $booking['middle_name'],
            trim( $booking['last_name'] . ' ' . $booking['first_name'] . ' ' . $booking['middle_name'] ),
            (string) $booking['email'],
            (string) $booking['phone'],
            $slot ? mysql2date( 'd.m.Y', $slot['slot_date'] ) : '',
            $slot ? substr( $slot['start_time'], 0, 5 ) : '',
            $slot ? substr( $slot['end_time'], 0, 5 ) : '',
            $slot ? UCU_Collegium_Roles::user_name( (int) $slot['curator_user_id'] ) : '',
            $slot ? UCU_Collegium_Roles::user_name( (int) $slot['student_curator_user_id'] ) : '',
            (string) $booking['meet_link'],
            (float) $booking['auto_score'],
            (float) $booking['manual_score'],
            (int) $booking['admin_reviews_count'] . '/' . $required,
            null === $booking['curator_score'] ? '' : (float) $booking['curator_score'],
            null === $booking['student_curator_score'] ? '' : (float) $booking['student_curator_score'],
            (float) $booking['total_score'],
            UCU_Collegium_Evaluation_Service::pass_label( $booking['total_score'] ),
            implode( "\n", $comments ),
            $booking['photo_attachment_id'] ? (string) wp_get_attachment_url( (int) $booking['photo_attachment_id'] ) : '',
        );
        foreach ( UCU_Collegium_Form_Fields::get_fields() as $field ) {
            if ( 'attachment' === $field['type'] ) {
                continue;
            }
            $row[] = UCU_Collegium_Form_Fields::format_value( $field, $form[ $field['key'] ] ?? '' );
        }
        $row[] = (string) $booking['calendar_event_id'];
        return $row;
    }

    /** Діапазон з назвою аркуша в лапках — інакше назва з пробілами ламає запит. */
    private function range( string $cells ): string {
        $sheet = "'" . str_replace( "'", "''", (string) UCU_Collegium_Settings::get( 'sheet_name' ) ) . "'";
        return '' === $cells ? $sheet : $sheet . '!' . $cells;
    }

    private function is_missing_sheet( array $response ): bool {
        return 400 === (int) ( $response['code'] ?? 0 ) && false !== stripos( (string) $response['error'], 'Unable to parse range' );
    }

    /** @return true|string */
    private function create_sheet( string $token ) {
        $response = $this->request( 'POST', ':batchUpdate', $token, array( 'requests' => array( array( 'addSheet' => array( 'properties' => array( 'title' => (string) UCU_Collegium_Settings::get( 'sheet_name' ) ) ) ) ) ) );
        return empty( $response['error'] ) ? true : 'Не вдалося створити аркуш: ' . $response['error'];
    }

    private function request( string $method, string $path, string $token, ?array $body = null ): array {
        $url  = self::API . rawurlencode( (string) UCU_Collegium_Settings::get( 'spreadsheet_id' ) ) . $path;
        $args = array(
            'method'  => $method,
            'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
            'timeout' => 30,
        );
        if ( null !== $body ) {
            $args['body'] = wp_json_encode( $body ?: new stdClass(), JSON_UNESCAPED_UNICODE );
        }
        $response = wp_remote_request( $url, $args );
        if ( is_wp_error( $response ) ) {
            return array( 'code' => 0, 'json' => array(), 'error' => 'HTTP: ' . $response->get_error_message() );
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $raw  = wp_remote_retrieve_body( $response );
        $json = json_decode( $raw, true );
        $json = is_array( $json ) ? $json : array();
        if ( $code < 200 || $code >= 300 ) {
            $message = $json['error']['message'] ?? $raw;
            if ( 403 === $code ) {
                $message .= ' — поділіться таблицею з ' . ( UCU_Collegium_Google_Auth::acting_email() ?: 'сервісним акаунтом' ) . ' з правом редагування.';
            }
            return array( 'code' => $code, 'json' => $json, 'error' => 'Google Sheets ' . $code . ': ' . $message );
        }
        return array( 'code' => $code, 'json' => $json );
    }

    private function record_error( int $booking_id, string $message ): void {
        global $wpdb;
        $booking = ( new UCU_Collegium_Booking_Service() )->get_booking( $booking_id );
        if ( ! $booking ) {
            return;
        }
        $existing = (string) $booking['error_message'];
        $line     = 'Sheets sync: ' . $message;
        if ( false !== strpos( $existing, $line ) ) {
            return;
        }
        // Попередні помилки Sheets замінюємо, щоб не накопичувати однакові рядки.
        $existing = trim( preg_replace( '/^Sheets sync:.*$/m', '', $existing ) );
        $wpdb->update(
            UCU_Collegium_Activator::bookings_table(),
            array( 'error_message' => trim( $existing . "\n" . $line ) ),
            array( 'id' => $booking_id )
        );
    }
}
