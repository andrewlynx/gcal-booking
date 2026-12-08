<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Фото вступників:
 *  - при завантаженні файл отримує назву за ПІБ (латиницею) + випадковий суфікс і кладеться в
 *    uploads/ucu-collegium/<рік>/ — окрема папка, яку легко переглянути або почистити;
 *  - адміністрація може завантажити ZIP з фото, де кожен файл названо «Прізвище Імʼя По батькові (ID).jpg».
 */
class UCU_Collegium_Photo_Export {
    private const TRANSLIT = array(
        'А' => 'A', 'Б' => 'B', 'В' => 'V', 'Г' => 'H', 'Ґ' => 'G', 'Д' => 'D', 'Е' => 'E', 'Є' => 'Ye', 'Ж' => 'Zh', 'З' => 'Z', 'И' => 'Y', 'І' => 'I', 'Ї' => 'Yi', 'Й' => 'Y',
        'К' => 'K', 'Л' => 'L', 'М' => 'M', 'Н' => 'N', 'О' => 'O', 'П' => 'P', 'Р' => 'R', 'С' => 'S', 'Т' => 'T', 'У' => 'U', 'Ф' => 'F', 'Х' => 'Kh', 'Ц' => 'Ts', 'Ч' => 'Ch',
        'Ш' => 'Sh', 'Щ' => 'Shch', 'Ь' => '', 'Ю' => 'Yu', 'Я' => 'Ya', 'Ы' => 'Y', 'Э' => 'E', 'Ё' => 'Yo', 'Ъ' => '',
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'h', 'ґ' => 'g', 'д' => 'd', 'е' => 'e', 'є' => 'ie', 'ж' => 'zh', 'з' => 'z', 'и' => 'y', 'і' => 'i', 'ї' => 'i', 'й' => 'i',
        'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch',
        'ш' => 'sh', 'щ' => 'shch', 'ь' => '', 'ю' => 'iu', 'я' => 'ia', 'ы' => 'y', 'э' => 'e', 'ё' => 'io', 'ъ' => '', 'ʼ' => '', '’' => '', "'" => '',
    );

    public static function person_name( array $form_data ): string {
        return trim( preg_replace( '/\s+/u', ' ', ( $form_data['last_name'] ?? '' ) . ' ' . ( $form_data['first_name'] ?? '' ) . ' ' . ( $form_data['middle_name'] ?? '' ) ) );
    }

    public static function transliterate( string $value ): string {
        $value = strtr( $value, self::TRANSLIT );
        $value = preg_replace( '/[^A-Za-z0-9]+/', '_', $value );
        return trim( (string) $value, '_' );
    }

    public static function upload_file_name( array $form_data, string $original_name ): string {
        $extension = strtolower( pathinfo( $original_name, PATHINFO_EXTENSION ) );
        $extension = in_array( $extension, array( 'jpg', 'jpeg', 'jpe', 'png', 'webp' ), true ) ? $extension : 'jpg';
        $base      = self::transliterate( self::person_name( $form_data ) ) ?: 'photo';
        return substr( $base, 0, 80 ) . '_' . strtolower( wp_generate_password( 6, false ) ) . '.' . $extension;
    }

    /** Фільтр upload_dir на час завантаження фото: uploads/ucu-collegium/<рік>. */
    public static function upload_dir( array $dirs ): array {
        $sub            = '/ucu-collegium/' . current_time( 'Y' );
        $dirs['subdir'] = $sub;
        $dirs['path']   = $dirs['basedir'] . $sub;
        $dirs['url']    = $dirs['baseurl'] . $sub;
        return $dirs;
    }

    /** admin-post: ZIP з фото за поточними фільтрами списку заявок. */
    public static function output_zip(): void {
        if ( ! UCU_Collegium_Roles::can_review() ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'ucu-collegium-booking' ) );
        }
        check_admin_referer( 'ucu_collegium_export_photos' );
        if ( ! class_exists( 'ZipArchive' ) ) {
            wp_die( 'На сервері немає PHP-розширення zip (ZipArchive). Попросіть адміністратора сервера його увімкнути.' );
        }

        $bookings = ( new UCU_Collegium_Booking_Service() )->query( UCU_Collegium_CSV_Export::filters_from_request() + array( 'limit' => 5000 ) );
        $tmp      = wp_tempnam( 'ucu-collegium-photos.zip' );
        $zip      = new ZipArchive();
        if ( true !== $zip->open( $tmp, ZipArchive::OVERWRITE ) ) {
            wp_die( 'Не вдалося створити ZIP-архів.' );
        }

        $added = 0;
        foreach ( $bookings as $booking ) {
            if ( empty( $booking['photo_attachment_id'] ) ) {
                continue;
            }
            $file = get_attached_file( (int) $booking['photo_attachment_id'] );
            if ( ! $file || ! file_exists( $file ) ) {
                continue;
            }
            $name  = trim( $booking['last_name'] . ' ' . $booking['first_name'] . ' ' . $booking['middle_name'] );
            $name  = preg_replace( '/[\\\\\/:*?"<>|]+/u', '', $name ) ?: 'photo';
            $entry = $name . ' (' . (int) $booking['id'] . ').' . strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
            $zip->addFile( $file, $entry ); // libzip сам ставить UTF-8 прапорець для кириличних назв.
            ++$added;
        }
        if ( 0 === $added ) {
            $zip->addFromString( 'README.txt', 'Для вибраних заявок фото не знайдено.' );
        }
        $zip->close();

        nocache_headers();
        header( 'Content-Type: application/zip' );
        header( 'Content-Disposition: attachment; filename=ucu-collegium-photos-' . gmdate( 'Y-m-d' ) . '.zip' );
        header( 'Content-Length: ' . filesize( $tmp ) );
        readfile( $tmp );
        wp_delete_file( $tmp );
        exit;
    }
}
