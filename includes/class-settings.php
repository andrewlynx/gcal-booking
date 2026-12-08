<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class UCU_Collegium_Settings {
    public const OPTION = 'ucu_collegium_booking_settings';

    /** Ключі-чекбокси: якщо в POST приходить "0" (hidden) або нічого — вимкнено. */
    private const BOOLEAN_KEYS = array( 'enable_sheets', 'sheets_hourly_sync', 'invite_student', 'invite_interviewers', 'delete_event_on_cancel', 'update_event_on_reassign' );

    /** Ключі, значення яких не показуємо в адмінці й не перезаписуємо порожнім полем. */
    private const SECRET_KEYS = array( 'credentials_json', 'oauth_client_secret' );

    public static function init(): void {
        add_action( 'admin_init', array( __CLASS__, 'register' ) );
    }

    public static function register(): void {
        register_setting(
            'ucu_collegium_booking_settings',
            self::OPTION,
            array(
                'sanitize_callback' => array( __CLASS__, 'sanitize' ),
                'default'           => self::defaults(),
            )
        );
    }

    public static function defaults(): array {
        return array(
            // Google доступ.
            'auth_mode'                  => 'service_account', // service_account | service_account_dwd | oauth
            'impersonate_email'          => '',
            'credentials_json'           => '',
            'credentials_path'           => '',
            'oauth_client_id'            => '',
            'oauth_client_secret'        => '',

            // Календар.
            'calendar_id'                => '',
            'timezone'                   => self::default_timezone(),
            'meet_mode'                  => 'fixed', // auto | fixed | none
            'meet_link'                  => '',
            'invite_student'             => '1',
            'invite_interviewers'        => '1',
            'extra_attendees'            => '',
            'send_updates'               => 'all', // all | externalOnly | none
            'update_event_on_reassign'   => '1',
            'delete_event_on_cancel'     => '1',
            'event_title_template'       => 'Співбесіда Колегіуму — {full_name}',
            'event_description_template' => "Співбесіда до Колегіуму УКУ\nВступник: {full_name}\nДата: {date}\nЧас: {time}\nMeet: {meet_link}\nВідповідальні: {interviewers}",

            // Google Sheets.
            'spreadsheet_id'             => '',
            'sheet_name'                 => 'Applications',
            'enable_sheets'              => '0',
            'sheets_hourly_sync'         => '0',

            // Оцінювання.
            'admin_reviewers_required'   => '3',
            'passing_score'              => '',

            // Слоти.
            'default_slot_capacity'      => '1',

            // Листи та повідомлення.
            'admin_email'                => get_option( 'admin_email' ),
            'from_email'                 => get_option( 'admin_email' ),
            'from_name'                  => get_bloginfo( 'name' ),
            'user_subject'               => 'Підтвердження заявки до Колегіуму',
            'admin_subject'              => 'Нова заявка до Колегіуму',
            'success_message'            => 'Дякуємо! Вашу заявку прийнято. Перевірте пошту для деталей співбесіди.',
            'slot_unavailable_message'   => 'Вибачте, на жаль цей час вже недоступний, спробуйте вибрати інший час.',
            'blocked_message'            => 'Дякуємо. Вашу анкету збережено, але вона не може бути прийнята через відповіді в обов’язкових згодах.',
            'generic_error_message'      => 'Сталася помилка. Спробуйте ще раз або зверніться до адміністратора.',
        );
    }

    public static function default_timezone(): string {
        $tz = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : '';
        // Google Calendar приймає лише IANA-назви (Europe/Kiev), а не зсув "+02:00".
        return ( $tz && false !== strpos( $tz, '/' ) ) ? $tz : 'Europe/Kiev';
    }

    public static function add_defaults(): void {
        if ( false === get_option( self::OPTION, false ) ) {
            add_option( self::OPTION, self::defaults() );
        }
    }

    public static function get( ?string $key = null, $default = null ) {
        $settings = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
        if ( null === $key ) {
            return $settings;
        }
        return array_key_exists( $key, $settings ) ? $settings[ $key ] : $default;
    }

    public static function is_on( string $key ): bool {
        return '1' === (string) self::get( $key );
    }

    public static function update( array $values ): void {
        $settings = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
        update_option( self::OPTION, array_merge( $settings, $values ) );
    }

    public static function admin_reviewers_required(): int {
        return max( 1, min( 6, (int) self::get( 'admin_reviewers_required', 3 ) ) );
    }

    public static function passing_score(): ?float {
        $value = trim( (string) self::get( 'passing_score', '' ) );
        return '' === $value ? null : (float) str_replace( ',', '.', $value );
    }

    /**
     * Ключі, яких немає у формі, зберігають поточне значення (а не скидаються до дефолту),
     * тож налаштування можна розносити по секціях і не втрачати секрети.
     */
    public static function sanitize( $input ): array {
        $input   = (array) $input;
        $current = self::get();
        $clean   = $current;

        foreach ( self::defaults() as $key => $default ) {
            if ( in_array( $key, self::BOOLEAN_KEYS, true ) ) {
                if ( array_key_exists( $key, $input ) ) {
                    $clean[ $key ] = '1' === (string) $input[ $key ] ? '1' : '0';
                }
                continue;
            }

            if ( ! array_key_exists( $key, $input ) ) {
                continue;
            }

            $raw = $input[ $key ];

            if ( in_array( $key, self::SECRET_KEYS, true ) ) {
                if ( ! empty( $input[ 'clear_' . $key ] ) ) {
                    $clean[ $key ] = '';
                    continue;
                }
                if ( '' === trim( (string) $raw ) ) {
                    continue; // Порожнє поле = залишити збережене значення.
                }
                $clean[ $key ] = 'credentials_json' === $key ? self::sanitize_credentials_json( (string) $raw ) : trim( wp_unslash( (string) $raw ) );
                continue;
            }

            switch ( $key ) {
                case 'auth_mode':
                    $clean[ $key ] = in_array( $raw, array( 'service_account', 'service_account_dwd', 'oauth' ), true ) ? $raw : 'service_account';
                    break;
                case 'meet_mode':
                    $clean[ $key ] = in_array( $raw, array( 'auto', 'fixed', 'none' ), true ) ? $raw : 'fixed';
                    break;
                case 'send_updates':
                    $clean[ $key ] = in_array( $raw, array( 'all', 'externalOnly', 'none' ), true ) ? $raw : 'all';
                    break;
                case 'timezone':
                    $tz = sanitize_text_field( wp_unslash( $raw ) );
                    $clean[ $key ] = in_array( $tz, timezone_identifiers_list( DateTimeZone::ALL_WITH_BC ), true ) ? $tz : self::default_timezone();
                    break;
                case 'admin_reviewers_required':
                    $clean[ $key ] = (string) max( 1, min( 6, absint( $raw ) ) );
                    break;
                case 'default_slot_capacity':
                    $clean[ $key ] = (string) max( 1, min( 50, absint( $raw ) ) );
                    break;
                case 'passing_score':
                    $value = trim( str_replace( ',', '.', sanitize_text_field( wp_unslash( $raw ) ) ) );
                    $clean[ $key ] = ( '' === $value || is_numeric( $value ) ) ? $value : '';
                    break;
                case 'extra_attendees':
                    $emails = array_filter( array_map( 'sanitize_email', preg_split( '/[\s,;]+/', (string) wp_unslash( $raw ) ) ) );
                    $clean[ $key ] = implode( ', ', array_unique( $emails ) );
                    break;
                case 'event_description_template':
                    $clean[ $key ] = sanitize_textarea_field( wp_unslash( $raw ) );
                    break;
                case 'meet_link':
                    $clean[ $key ] = esc_url_raw( wp_unslash( $raw ) );
                    break;
                case 'impersonate_email':
                case 'admin_email':
                case 'from_email':
                    $clean[ $key ] = sanitize_email( wp_unslash( $raw ) );
                    break;
                default:
                    $clean[ $key ] = sanitize_text_field( wp_unslash( $raw ) );
            }
        }

        // Зміна облікових даних — скидаємо кеш токенів.
        if ( class_exists( 'UCU_Collegium_Google_Auth' ) ) {
            UCU_Collegium_Google_Auth::flush_token_cache();
        }

        return $clean;
    }

    private static function sanitize_credentials_json( string $raw ): string {
        $decoded = json_decode( $raw, true );
        if ( ! $decoded ) {
            $decoded = json_decode( wp_unslash( $raw ), true );
            if ( $decoded ) {
                $raw = wp_unslash( $raw );
            }
        }
        if ( ! $decoded || empty( $decoded['private_key'] ) ) {
            add_settings_error( self::OPTION, 'credentials_json', 'Google credentials JSON некоректний — збережено як є, перевірте вміст.', 'warning' );
            return trim( $raw );
        }
        $decoded['private_key'] = self::normalize_private_key( (string) $decoded['private_key'] );
        return (string) wp_json_encode( $decoded );
    }

    /** Відновлює PEM з реальними переносами рядків (WordPress часто зберігає "\n" як два символи). */
    public static function normalize_private_key( string $key ): string {
        $key = str_replace( array( '\\n', '\n' ), "\n", $key );
        if ( substr_count( $key, "\n" ) < 3 && preg_match( '/-----BEGIN ([A-Z ]+)-----(.*?)-----END ([A-Z ]+)-----/s', $key, $m ) ) {
            $body = preg_replace( '/[^A-Za-z0-9+\/=]/', '', $m[2] );
            $key  = "-----BEGIN {$m[1]}-----\n" . chunk_split( $body, 64, "\n" ) . "-----END {$m[3]}-----\n";
        }
        return $key;
    }

    public static function messages(): array {
        return array(
            'success'         => self::get( 'success_message' ),
            'slotUnavailable' => self::get( 'slot_unavailable_message' ),
            'blocked'         => self::get( 'blocked_message' ),
            'genericError'    => self::get( 'generic_error_message' ),
        );
    }
}
