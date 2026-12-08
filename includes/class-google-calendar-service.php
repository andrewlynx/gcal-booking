<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class UCU_Collegium_Google_Calendar_Service {
    private const API = 'https://www.googleapis.com/calendar/v3/calendars/';

    /** Зворотна сумісність: старий код брав токен звідси. */
    public function get_access_token( array $scopes ) {
        return UCU_Collegium_Google_Auth::get_access_token( $scopes );
    }

    /** Зворотна сумісність із 1.x. */
    public function create_event_for_booking( int $booking_id ): array {
        return $this->sync_event_for_booking( $booking_id );
    }

    /**
     * Створює подію для заявки або оновлює наявну (час, відповідальні, учасники).
     *
     * @return array{calendar_event_id?:string, meet_link?:string, error?:string}
     */
    public function sync_event_for_booking( int $booking_id ): array {
        $booking = ( new UCU_Collegium_Booking_Service() )->get_booking( $booking_id );
        if ( ! $booking ) {
            return array( 'error' => 'Заявку не знайдено.' );
        }
        $calendar_id = (string) UCU_Collegium_Settings::get( 'calendar_id' );
        if ( '' === $calendar_id ) {
            return array( 'error' => 'Google Calendar ID не налаштовано.' );
        }
        $slot = ! empty( $booking['slot_id'] ) ? ( new UCU_Collegium_Slot_Service() )->get_slot( (int) $booking['slot_id'] ) : null;
        if ( ! $slot ) {
            return array( 'error' => 'Слот не знайдено: slot_id=' . (int) $booking['slot_id'] );
        }
        $token = UCU_Collegium_Google_Auth::get_access_token( array( UCU_Collegium_Google_Auth::SCOPE_CALENDAR ) );
        if ( is_wp_error( $token ) ) {
            return array( 'error' => 'Токен: ' . $token->get_error_message() );
        }

        $existing = null;
        if ( ! empty( $booking['calendar_event_id'] ) ) {
            $get = $this->request( 'GET', $calendar_id, '/events/' . rawurlencode( $booking['calendar_event_id'] ), $token );
            if ( empty( $get['error'] ) && ( $get['json']['status'] ?? '' ) !== 'cancelled' ) {
                $existing = $get['json'];
            } elseif ( ! empty( $get['error'] ) && ! in_array( (int) $get['code'], array( 404, 410 ), true ) ) {
                return array( 'error' => $get['error'] );
            }
        }

        $body  = $this->build_event_body( $booking, $slot, $existing );
        $query = array(
            'conferenceDataVersion' => 1,
            'sendUpdates'           => $this->send_updates(),
        );

        if ( $existing ) {
            $response = $this->request( 'PATCH', $calendar_id, '/events/' . rawurlencode( $existing['id'] ), $token, $body, $query );
        } else {
            $response = $this->request( 'POST', $calendar_id, '/events', $token, $body, $query );
        }
        if ( ! empty( $response['error'] ) ) {
            return array( 'error' => $response['error'] );
        }

        $event     = $response['json'];
        $meet_link = $this->extract_meet_link( $event );

        // Посилання на автоматичний Meet відоме лише після створення — підставляємо його в опис.
        if ( $meet_link && false !== strpos( (string) UCU_Collegium_Settings::get( 'event_description_template' ), '{meet_link}' ) && false === strpos( (string) ( $event['description'] ?? '' ), $meet_link ) ) {
            $booking['meet_link'] = $meet_link;
            $this->request(
                'PATCH',
                $calendar_id,
                '/events/' . rawurlencode( $event['id'] ),
                $token,
                array( 'description' => $this->replace_template( (string) UCU_Collegium_Settings::get( 'event_description_template' ), $booking, $slot ) ),
                array( 'sendUpdates' => 'none' )
            );
        }

        return array(
            'calendar_event_id' => (string) ( $event['id'] ?? '' ),
            'meet_link'         => $meet_link,
        );
    }

    public function delete_event_for_booking( int $booking_id ): array {
        $booking = ( new UCU_Collegium_Booking_Service() )->get_booking( $booking_id );
        if ( ! $booking || empty( $booking['calendar_event_id'] ) ) {
            return array( 'ok' => true );
        }
        $calendar_id = (string) UCU_Collegium_Settings::get( 'calendar_id' );
        $token       = UCU_Collegium_Google_Auth::get_access_token( array( UCU_Collegium_Google_Auth::SCOPE_CALENDAR ) );
        if ( '' === $calendar_id || is_wp_error( $token ) ) {
            return array( 'error' => is_wp_error( $token ) ? $token->get_error_message() : 'Google Calendar ID не налаштовано.' );
        }
        $response = $this->request( 'DELETE', $calendar_id, '/events/' . rawurlencode( $booking['calendar_event_id'] ), $token, null, array( 'sendUpdates' => $this->send_updates() ) );
        if ( ! empty( $response['error'] ) && ! in_array( (int) $response['code'], array( 404, 410 ), true ) ) {
            return array( 'error' => $response['error'] );
        }
        return array( 'ok' => true );
    }

    /* ------------------------------------------------------------------ */
    /* Перевірка налаштувань                                              */
    /* ------------------------------------------------------------------ */

    /** @return array{ok:bool, messages:string[]} */
    public function test_connection(): array {
        $messages = array( 'Режим доступу: ' . UCU_Collegium_Google_Auth::mode_label() );
        $acting   = UCU_Collegium_Google_Auth::acting_email();
        if ( $acting ) {
            $messages[] = 'Діє від імені: ' . $acting;
        }
        $calendar_id = (string) UCU_Collegium_Settings::get( 'calendar_id' );
        if ( '' === $calendar_id ) {
            $messages[] = '✗ Не вказано Google Calendar ID.';
            return array( 'ok' => false, 'messages' => $messages );
        }
        UCU_Collegium_Google_Auth::flush_token_cache();
        $token = UCU_Collegium_Google_Auth::get_access_token( array( UCU_Collegium_Google_Auth::SCOPE_CALENDAR ) );
        if ( is_wp_error( $token ) ) {
            $messages[] = '✗ ' . $token->get_error_message();
            return array( 'ok' => false, 'messages' => $messages );
        }
        $messages[] = '✓ Токен Google отримано.';

        $calendar = $this->request( 'GET', $calendar_id, '', $token );
        if ( ! empty( $calendar['error'] ) ) {
            $messages[] = '✗ Календар недоступний: ' . $calendar['error'];
            if ( 404 === (int) $calendar['code'] ) {
                $messages[] = 'Поділіться календарем з ' . ( $acting ?: 'обліковим записом' ) . ' з правом «Вносити зміни в події».';
            }
            return array( 'ok' => false, 'messages' => $messages );
        }
        $messages[] = '✓ Календар: ' . ( $calendar['json']['summary'] ?? $calendar_id ) . ' (часовий пояс календаря: ' . ( $calendar['json']['timeZone'] ?? '—' ) . ').';
        $messages[] = UCU_Collegium_Google_Auth::supports_attendees()
            ? '✓ Запрошення вступникам і відповідальним: доступні в цьому режимі.'
            : '! Запрошення учасникам і автоматичний Meet недоступні для сервісного акаунта без Domain-Wide Delegation. Події створюватимуться без учасників.';
        return array( 'ok' => true, 'messages' => $messages );
    }

    /** Створює і одразу видаляє тестову подію (перевіряє запис і створення Meet). */
    public function test_event(): array {
        $check = $this->test_connection();
        if ( ! $check['ok'] ) {
            return $check;
        }
        $messages    = $check['messages'];
        $calendar_id = (string) UCU_Collegium_Settings::get( 'calendar_id' );
        $token       = UCU_Collegium_Google_Auth::get_access_token( array( UCU_Collegium_Google_Auth::SCOPE_CALENDAR ) );
        $tz          = $this->timezone();
        $start       = new DateTimeImmutable( 'tomorrow 07:00', $tz );
        $body        = array(
            'summary'     => 'Тест плагіна Колегіуму (буде видалено)',
            'description' => 'Технічна перевірка доступу. Подію видалено автоматично.',
            'start'       => array( 'dateTime' => $start->format( DATE_RFC3339 ), 'timeZone' => $tz->getName() ),
            'end'         => array( 'dateTime' => $start->modify( '+15 minutes' )->format( DATE_RFC3339 ), 'timeZone' => $tz->getName() ),
        );
        $meet_wanted = 'auto' === UCU_Collegium_Settings::get( 'meet_mode' ) && UCU_Collegium_Google_Auth::supports_attendees();
        if ( $meet_wanted ) {
            $body['conferenceData'] = array( 'createRequest' => array( 'requestId' => 'ucu-test-' . wp_generate_password( 10, false ), 'conferenceSolutionKey' => array( 'type' => 'hangoutsMeet' ) ) );
        }
        $created = $this->request( 'POST', $calendar_id, '/events', $token, $body, array( 'conferenceDataVersion' => 1, 'sendUpdates' => 'none' ) );
        if ( ! empty( $created['error'] ) ) {
            $messages[] = '✗ Не вдалося створити подію: ' . $created['error'];
            return array( 'ok' => false, 'messages' => $messages );
        }
        $messages[] = '✓ Тестову подію створено.';
        if ( $meet_wanted ) {
            $link       = $this->extract_meet_link( $created['json'] );
            $messages[] = $link ? '✓ Google Meet створено: ' . $link : '! Подію створено, але Meet не повернувся (можливо, ще генерується або Meet вимкнено в домені).';
        }
        $this->request( 'DELETE', $calendar_id, '/events/' . rawurlencode( (string) $created['json']['id'] ), $token, null, array( 'sendUpdates' => 'none' ) );
        $messages[] = '✓ Тестову подію видалено.';
        return array( 'ok' => true, 'messages' => $messages );
    }

    /* ------------------------------------------------------------------ */

    private function build_event_body( array $booking, array $slot, ?array $existing ): array {
        $tz        = $this->timezone();
        $start     = new DateTimeImmutable( $slot['slot_date'] . ' ' . $slot['start_time'], $tz );
        $end       = new DateTimeImmutable( $slot['slot_date'] . ' ' . $slot['end_time'], $tz );
        $meet_mode = $this->meet_mode();
        $fixed     = (string) UCU_Collegium_Settings::get( 'meet_link' );

        if ( 'fixed' === $meet_mode && $fixed ) {
            $booking['meet_link'] = $fixed;
        } elseif ( $existing ) {
            $booking['meet_link'] = $this->extract_meet_link( $existing ) ?: (string) $booking['meet_link'];
        }

        $body = array(
            'summary'                 => $this->replace_template( (string) UCU_Collegium_Settings::get( 'event_title_template' ), $booking, $slot ),
            'description'             => $this->replace_template( (string) UCU_Collegium_Settings::get( 'event_description_template' ), $booking, $slot ),
            'start'                   => array( 'dateTime' => $start->format( DATE_RFC3339 ), 'timeZone' => $tz->getName() ),
            'end'                     => array( 'dateTime' => $end->format( DATE_RFC3339 ), 'timeZone' => $tz->getName() ),
            'guestsCanInviteOthers'   => false,
            'guestsCanModify'         => false,
            'extendedProperties'      => array( 'private' => array( 'ucu_booking_id' => (string) $booking['id'] ) ),
        );

        if ( 'fixed' === $meet_mode && $fixed ) {
            $body['location'] = $fixed;
        }

        if ( 'auto' === $meet_mode && empty( $existing['conferenceData'] ) ) {
            $body['conferenceData'] = array(
                'createRequest' => array(
                    'requestId'             => 'ucu-booking-' . (int) $booking['id'] . '-' . time(),
                    'conferenceSolutionKey' => array( 'type' => 'hangoutsMeet' ),
                ),
            );
        }

        if ( UCU_Collegium_Google_Auth::supports_attendees() ) {
            $managed                                              = $this->managed_attendees( $booking, $slot );
            $body['attendees']                                    = $this->merge_attendees( $existing, $managed );
            $body['extendedProperties']['private']['ucu_attendees'] = implode( ',', array_keys( $managed ) );
        }

        return $body;
    }

    /** @return array<string,string> email => displayName */
    private function managed_attendees( array $booking, array $slot ): array {
        $list = array();
        if ( UCU_Collegium_Settings::is_on( 'invite_student' ) && is_email( $booking['email'] ) ) {
            $list[ strtolower( $booking['email'] ) ] = trim( $booking['last_name'] . ' ' . $booking['first_name'] );
        }
        if ( UCU_Collegium_Settings::is_on( 'invite_interviewers' ) ) {
            foreach ( UCU_Collegium_Roles::interview_roles() as $role => $label ) {
                $user_id = (int) ( $slot[ UCU_Collegium_Roles::slot_column( $role ) ] ?? 0 );
                $user    = $user_id ? get_user_by( 'id', $user_id ) : null;
                if ( $user && is_email( $user->user_email ) ) {
                    $list[ strtolower( $user->user_email ) ] = UCU_Collegium_Roles::user_name( $user ) . ' (' . $label . ')';
                }
            }
        }
        foreach ( preg_split( '/[\s,;]+/', (string) UCU_Collegium_Settings::get( 'extra_attendees' ) ) as $email ) {
            if ( is_email( $email ) ) {
                $list[ strtolower( $email ) ] = '';
            }
        }
        // Організатора (скриньку Колегіуму) не дублюємо в учасниках.
        unset( $list[ strtolower( UCU_Collegium_Google_Auth::acting_email() ) ] );
        return $list;
    }

    /**
     * Залишає учасників, яких додали вручну в Google Calendar, прибирає тих, кого раніше додав плагін
     * і хто вже не відповідає за слот, і зберігає статуси відповіді («Так/Ні») наявних учасників.
     */
    private function merge_attendees( ?array $existing, array $managed ): array {
        $previous_managed = array();
        if ( ! empty( $existing['extendedProperties']['private']['ucu_attendees'] ) ) {
            $previous_managed = array_filter( explode( ',', strtolower( (string) $existing['extendedProperties']['private']['ucu_attendees'] ) ) );
        }

        $result = array();
        foreach ( (array) ( $existing['attendees'] ?? array() ) as $attendee ) {
            $email = strtolower( (string) ( $attendee['email'] ?? '' ) );
            if ( '' === $email ) {
                continue;
            }
            if ( isset( $managed[ $email ] ) || ! empty( $attendee['organizer'] ) || ! empty( $attendee['resource'] ) ) {
                $result[ $email ] = $attendee;
                continue;
            }
            if ( ! in_array( $email, $previous_managed, true ) ) {
                $result[ $email ] = $attendee; // Додано вручну — не чіпаємо.
            }
        }
        foreach ( $managed as $email => $name ) {
            if ( ! isset( $result[ $email ] ) ) {
                $result[ $email ] = array_filter( array( 'email' => $email, 'displayName' => $name ) );
            }
        }
        return array_values( $result );
    }

    /** Режим Meet з урахуванням можливостей доступу: «авто» без DWD/OAuth неможливий — тоді фіксоване посилання (якщо є). */
    private function meet_mode(): string {
        $mode = (string) UCU_Collegium_Settings::get( 'meet_mode' );
        if ( 'auto' === $mode && ! UCU_Collegium_Google_Auth::supports_attendees() ) {
            return '' !== (string) UCU_Collegium_Settings::get( 'meet_link' ) ? 'fixed' : 'none';
        }
        return $mode;
    }

    private function send_updates(): string {
        if ( ! UCU_Collegium_Google_Auth::supports_attendees() ) {
            return 'none';
        }
        $value = (string) UCU_Collegium_Settings::get( 'send_updates', 'all' );
        return in_array( $value, array( 'all', 'externalOnly', 'none' ), true ) ? $value : 'all';
    }

    private function timezone(): DateTimeZone {
        try {
            return new DateTimeZone( (string) UCU_Collegium_Settings::get( 'timezone' ) );
        } catch ( Exception $e ) {
            return new DateTimeZone( 'Europe/Kiev' );
        }
    }

    private function extract_meet_link( array $event ): string {
        if ( ! empty( $event['hangoutLink'] ) ) {
            return (string) $event['hangoutLink'];
        }
        foreach ( (array) ( $event['conferenceData']['entryPoints'] ?? array() ) as $entry ) {
            if ( 'video' === ( $entry['entryPointType'] ?? '' ) && ! empty( $entry['uri'] ) ) {
                return (string) $entry['uri'];
            }
        }
        if ( 'fixed' === $this->meet_mode() ) {
            return (string) UCU_Collegium_Settings::get( 'meet_link', '' );
        }
        return '';
    }

    /**
     * @return array{code:int, json:array, error?:string}
     */
    private function request( string $method, string $calendar_id, string $path, string $token, ?array $body = null, array $query = array() ): array {
        $url = self::API . rawurlencode( $calendar_id ) . $path;
        if ( $query ) {
            $url .= '?' . http_build_query( $query );
        }
        $args = array(
            'method'  => $method,
            'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
            'timeout' => 20,
        );
        if ( null !== $body ) {
            $args['body'] = wp_json_encode( $body, JSON_UNESCAPED_UNICODE );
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
            if ( false !== stripos( (string) $message, 'Domain-Wide Delegation' ) ) {
                $message .= ' — увімкніть режим «Сервісний акаунт + Domain-Wide Delegation» або «OAuth» у налаштуваннях.';
            }
            return array( 'code' => $code, 'json' => $json, 'error' => 'Google API ' . $code . ': ' . $message );
        }
        return array( 'code' => $code, 'json' => $json );
    }

    private function replace_template( string $template, array $booking, array $slot ): string {
        $full_name = trim( $booking['last_name'] . ' ' . $booking['first_name'] . ' ' . $booking['middle_name'] );
        return trim(
            strtr(
                $template,
                array(
                    '{first_name}'   => (string) $booking['first_name'],
                    '{last_name}'    => (string) $booking['last_name'],
                    '{middle_name}'  => (string) $booking['middle_name'],
                    '{full_name}'    => $full_name,
                    '{email}'        => (string) $booking['email'],
                    '{phone}'        => (string) $booking['phone'],
                    '{booking_id}'   => (string) $booking['id'],
                    '{booking_url}'  => admin_url( 'admin.php?page=ucu-collegium-booking-bookings&action=view&booking_id=' . (int) $booking['id'] ),
                    '{date}'         => mysql2date( 'd.m.Y', $slot['slot_date'] ),
                    '{time}'         => substr( $slot['start_time'], 0, 5 ) . '-' . substr( $slot['end_time'], 0, 5 ),
                    '{meet_link}'    => (string) ( $booking['meet_link'] ?? '' ),
                    '{interviewers}' => ( new UCU_Collegium_Slot_Service() )->interviewers_label( $slot ),
                )
            )
        );
    }
}
