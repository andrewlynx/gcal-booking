<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Доступ до Google API у трьох режимах:
 *  - service_account      — сервісний акаунт без делегування. Може писати в календар, до якого його додано,
 *                           але Google НЕ дозволяє йому запрошувати учасників і створювати Meet.
 *  - service_account_dwd  — сервісний акаунт з Domain-Wide Delegation: діє від імені поштової скриньки
 *                           Колегіуму (impersonate_email). Запрошення учасникам і Meet працюють.
 *  - oauth                — одноразово підключаємо обліковий запис Колегіуму через OAuth (refresh token).
 *                           Запрошення і Meet працюють, адмін Google Workspace не потрібен.
 */
class UCU_Collegium_Google_Auth {
    public const OAUTH_OPTION = 'ucu_collegium_booking_oauth';
    public const SCOPE_CALENDAR = 'https://www.googleapis.com/auth/calendar';
    public const SCOPE_SHEETS   = 'https://www.googleapis.com/auth/spreadsheets';

    public static function init(): void {
        add_action( 'admin_post_ucu_collegium_oauth_start', array( __CLASS__, 'oauth_start' ) );
        add_action( 'admin_post_ucu_collegium_oauth_callback', array( __CLASS__, 'oauth_callback' ) );
        add_action( 'admin_post_ucu_collegium_oauth_disconnect', array( __CLASS__, 'oauth_disconnect' ) );
    }

    public static function mode(): string {
        return (string) UCU_Collegium_Settings::get( 'auth_mode', 'service_account' );
    }

    /** Чи може поточний режим запрошувати учасників і створювати Meet. */
    public static function supports_attendees(): bool {
        return in_array( self::mode(), array( 'service_account_dwd', 'oauth' ), true );
    }

    public static function mode_label( ?string $mode = null ): string {
        $labels = array(
            'service_account'     => 'Сервісний акаунт (без запрошень і Meet)',
            'service_account_dwd' => 'Сервісний акаунт + Domain-Wide Delegation',
            'oauth'               => 'OAuth — обліковий запис Колегіуму',
        );
        $mode = $mode ?? self::mode();
        return $labels[ $mode ] ?? $mode;
    }

    /** Email, від імені якого створюються події (для інформації в адмінці). */
    public static function acting_email(): string {
        switch ( self::mode() ) {
            case 'service_account_dwd':
                return (string) UCU_Collegium_Settings::get( 'impersonate_email' );
            case 'oauth':
                $oauth = self::oauth_data();
                return (string) ( $oauth['email'] ?? '' );
            default:
                $credentials = self::get_service_account_credentials();
                return is_wp_error( $credentials ) ? '' : (string) $credentials['client_email'];
        }
    }

    /**
     * @return string|WP_Error
     */
    public static function get_access_token( array $scopes ) {
        $mode      = self::mode();
        $cache_key = 'ucu_collegium_gtoken_' . md5( $mode . '|' . UCU_Collegium_Settings::get( 'impersonate_email' ) . '|' . implode( ' ', $scopes ) );
        $cached    = get_transient( $cache_key );
        if ( is_string( $cached ) && '' !== $cached ) {
            return $cached;
        }

        $result = 'oauth' === $mode ? self::oauth_access_token() : self::service_account_access_token( $scopes, 'service_account_dwd' === $mode );
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        set_transient( $cache_key, $result['token'], max( 60, (int) $result['expires_in'] - 300 ) );
        self::remember_cache_key( $cache_key );
        return $result['token'];
    }

    public static function flush_token_cache(): void {
        foreach ( (array) get_option( 'ucu_collegium_gtoken_keys', array() ) as $key ) {
            delete_transient( $key );
        }
        delete_option( 'ucu_collegium_gtoken_keys' );
    }

    private static function remember_cache_key( string $key ): void {
        $keys = (array) get_option( 'ucu_collegium_gtoken_keys', array() );
        if ( ! in_array( $key, $keys, true ) ) {
            $keys[] = $key;
            update_option( 'ucu_collegium_gtoken_keys', $keys, false );
        }
    }

    /* ------------------------------------------------------------------ */
    /* Service account (JWT)                                              */
    /* ------------------------------------------------------------------ */

    /**
     * @return array|WP_Error
     */
    private static function service_account_access_token( array $scopes, bool $delegate ) {
        $credentials = self::get_service_account_credentials();
        if ( is_wp_error( $credentials ) ) {
            return $credentials;
        }

        $now    = time();
        $claims = array(
            'iss'   => $credentials['client_email'],
            'scope' => implode( ' ', $scopes ),
            'aud'   => 'https://oauth2.googleapis.com/token',
            'exp'   => $now + 3600,
            'iat'   => $now,
        );
        if ( $delegate ) {
            $subject = (string) UCU_Collegium_Settings::get( 'impersonate_email' );
            if ( ! is_email( $subject ) ) {
                return new WP_Error( 'google_dwd_subject', 'Для Domain-Wide Delegation вкажіть email скриньки, від імені якої створюються події.' );
            }
            $claims['sub'] = $subject;
        }

        $unsigned = self::base64url( (string) wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) ) . '.' . self::base64url( (string) wp_json_encode( $claims ) );
        $pkey     = openssl_pkey_get_private( $credentials['private_key'] );
        if ( false === $pkey ) {
            return new WP_Error( 'google_jwt_key', 'Не вдалося прочитати private_key із credentials JSON (OpenSSL: ' . ( openssl_error_string() ?: 'невідома помилка' ) . '). Вставте JSON-ключ ще раз.' );
        }
        $signature = '';
        if ( ! openssl_sign( $unsigned, $signature, $pkey, OPENSSL_ALGO_SHA256 ) ) {
            return new WP_Error( 'google_jwt_sign', 'openssl_sign failed: ' . ( openssl_error_string() ?: 'no error' ) );
        }

        $response = wp_remote_post(
            'https://oauth2.googleapis.com/token',
            array(
                'body'    => array(
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion'  => $unsigned . '.' . self::base64url( $signature ),
                ),
                'timeout' => 20,
            )
        );
        return self::parse_token_response( $response, $delegate );
    }

    /**
     * @return array|WP_Error
     */
    public static function get_service_account_credentials() {
        $json = (string) UCU_Collegium_Settings::get( 'credentials_json' );
        $path = (string) UCU_Collegium_Settings::get( 'credentials_path' );
        if ( $path && file_exists( $path ) && is_readable( $path ) ) {
            $json = (string) file_get_contents( $path );
        }
        $credentials = json_decode( $json, true );
        if ( empty( $credentials['client_email'] ) || empty( $credentials['private_key'] ) ) {
            return new WP_Error( 'google_credentials', 'Google credentials сервісного акаунта не налаштовано або некоректні.' );
        }
        $credentials['private_key'] = UCU_Collegium_Settings::normalize_private_key( (string) $credentials['private_key'] );
        return $credentials;
    }

    /* ------------------------------------------------------------------ */
    /* OAuth (обліковий запис Колегіуму)                                  */
    /* ------------------------------------------------------------------ */

    public static function oauth_data(): array {
        return (array) get_option( self::OAUTH_OPTION, array() );
    }

    public static function oauth_connected(): bool {
        $data = self::oauth_data();
        return ! empty( $data['refresh_token'] );
    }

    public static function oauth_redirect_uri(): string {
        return admin_url( 'admin-post.php?action=ucu_collegium_oauth_callback' );
    }

    /**
     * @return array|WP_Error
     */
    private static function oauth_access_token() {
        $data          = self::oauth_data();
        $client_id     = (string) UCU_Collegium_Settings::get( 'oauth_client_id' );
        $client_secret = (string) UCU_Collegium_Settings::get( 'oauth_client_secret' );
        if ( empty( $data['refresh_token'] ) ) {
            return new WP_Error( 'google_oauth_not_connected', 'Обліковий запис Google не підключено (Налаштування → Google доступ → «Підключити Google»).' );
        }
        if ( '' === $client_id || '' === $client_secret ) {
            return new WP_Error( 'google_oauth_client', 'Не заповнено OAuth Client ID / Client Secret.' );
        }
        $response = wp_remote_post(
            'https://oauth2.googleapis.com/token',
            array(
                'body'    => array(
                    'grant_type'    => 'refresh_token',
                    'refresh_token' => $data['refresh_token'],
                    'client_id'     => $client_id,
                    'client_secret' => $client_secret,
                ),
                'timeout' => 20,
            )
        );
        return self::parse_token_response( $response, false );
    }

    public static function oauth_start(): void {
        self::require_manage();
        check_admin_referer( 'ucu_collegium_oauth_start' );

        $client_id = (string) UCU_Collegium_Settings::get( 'oauth_client_id' );
        if ( '' === $client_id || '' === (string) UCU_Collegium_Settings::get( 'oauth_client_secret' ) ) {
            self::redirect_to_settings( 'oauth_error', 'Спершу збережіть OAuth Client ID і Client Secret.' );
        }

        $state = wp_generate_password( 32, false );
        set_transient( 'ucu_collegium_oauth_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );

        $url = add_query_arg(
            array(
                'client_id'              => rawurlencode( $client_id ),
                'redirect_uri'           => rawurlencode( self::oauth_redirect_uri() ),
                'response_type'          => 'code',
                'scope'                  => rawurlencode( implode( ' ', array( 'openid', 'email', self::SCOPE_CALENDAR, self::SCOPE_SHEETS ) ) ),
                'access_type'            => 'offline',
                'prompt'                 => 'consent',
                'include_granted_scopes' => 'true',
                'state'                  => rawurlencode( $state ),
            ),
            'https://accounts.google.com/o/oauth2/v2/auth'
        );
        wp_redirect( $url ); // Зовнішній домен — wp_safe_redirect не підходить.
        exit;
    }

    public static function oauth_callback(): void {
        self::require_manage();

        $expected = get_transient( 'ucu_collegium_oauth_state_' . get_current_user_id() );
        delete_transient( 'ucu_collegium_oauth_state_' . get_current_user_id() );
        $state = sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) );
        if ( ! $expected || ! hash_equals( (string) $expected, $state ) ) {
            self::redirect_to_settings( 'oauth_error', 'Сесія підключення застаріла. Спробуйте ще раз.' );
        }
        if ( ! empty( $_GET['error'] ) ) {
            self::redirect_to_settings( 'oauth_error', 'Google відхилив доступ: ' . sanitize_text_field( wp_unslash( $_GET['error'] ) ) );
        }

        $response = wp_remote_post(
            'https://oauth2.googleapis.com/token',
            array(
                'body'    => array(
                    'grant_type'    => 'authorization_code',
                    'code'          => sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) ),
                    'client_id'     => (string) UCU_Collegium_Settings::get( 'oauth_client_id' ),
                    'client_secret' => (string) UCU_Collegium_Settings::get( 'oauth_client_secret' ),
                    'redirect_uri'  => self::oauth_redirect_uri(),
                ),
                'timeout' => 20,
            )
        );
        if ( is_wp_error( $response ) ) {
            self::redirect_to_settings( 'oauth_error', $response->get_error_message() );
        }
        $json = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $json['refresh_token'] ) ) {
            $msg = $json['error_description'] ?? ( $json['error'] ?? 'Google не повернув refresh token.' );
            self::redirect_to_settings( 'oauth_error', 'Не вдалося підключити: ' . $msg );
        }

        $email = '';
        if ( ! empty( $json['id_token'] ) ) {
            $parts = explode( '.', (string) $json['id_token'] );
            if ( isset( $parts[1] ) ) {
                $payload = json_decode( (string) base64_decode( strtr( $parts[1], '-_', '+/' ) ), true );
                $email   = sanitize_email( $payload['email'] ?? '' );
            }
        }

        update_option(
            self::OAUTH_OPTION,
            array(
                'refresh_token' => (string) $json['refresh_token'],
                'email'         => $email,
                'scope'         => (string) ( $json['scope'] ?? '' ),
                'connected_at'  => current_time( 'mysql' ),
                'connected_by'  => get_current_user_id(),
            ),
            false
        );
        self::flush_token_cache();
        self::redirect_to_settings( 'oauth_ok', 'Google підключено' . ( $email ? ': ' . $email : '' ) . '.' );
    }

    public static function oauth_disconnect(): void {
        self::require_manage();
        check_admin_referer( 'ucu_collegium_oauth_disconnect' );
        $data = self::oauth_data();
        if ( ! empty( $data['refresh_token'] ) ) {
            wp_remote_post( 'https://oauth2.googleapis.com/revoke', array( 'body' => array( 'token' => $data['refresh_token'] ), 'timeout' => 10 ) );
        }
        delete_option( self::OAUTH_OPTION );
        self::flush_token_cache();
        self::redirect_to_settings( 'oauth_ok', 'Google відключено.' );
    }

    /* ------------------------------------------------------------------ */

    /**
     * @param array|WP_Error $response
     * @return array|WP_Error
     */
    private static function parse_token_response( $response, bool $delegate ) {
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $json = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $json['access_token'] ) ) {
            $error = (string) ( $json['error'] ?? '' );
            $desc  = (string) ( $json['error_description'] ?? wp_remote_retrieve_body( $response ) );
            if ( $delegate && 'unauthorized_client' === $error ) {
                $desc .= ' — Domain-Wide Delegation не дозволено для цього Client ID або для цих scopes (Google Admin → Security → API controls → Domain-wide delegation).';
            }
            if ( 'invalid_grant' === $error && 'oauth' === self::mode() ) {
                $desc .= ' — підключіть Google ще раз (refresh token відкликано або протерміновано).';
            }
            return new WP_Error( 'google_token', 'Не вдалося отримати Google access token: ' . trim( $error . ' ' . $desc ) );
        }
        return array( 'token' => (string) $json['access_token'], 'expires_in' => (int) ( $json['expires_in'] ?? 3600 ) );
    }

    private static function require_manage(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'ucu-collegium-booking' ) );
        }
    }

    private static function redirect_to_settings( string $type, string $message ): void {
        UCU_Collegium_Notices::add( 'oauth_ok' === $type ? 'success' : 'error', $message );
        wp_safe_redirect( admin_url( 'admin.php?page=ucu-collegium-booking-settings' ) );
        exit;
    }

    private static function base64url( string $value ): string {
        return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
    }
}
