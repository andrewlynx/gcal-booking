<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Доступи команди Колегіуму. Права видаються конкретним користувачам WordPress (без зміни їхньої ролі):
 *  - ucu_collegium_access    — бачити меню «Колегіум»;
 *  - ucu_collegium_review    — адміністрація: читати всі анкети й ставити оцінку адміністрації;
 *  - ucu_collegium_interview — інтерв'юер (куратор / студент-куратор): бачити свої слоти, анкети своїх
 *                              студентів і ставити оцінку за співбесіду.
 * Адміністратори сайту (manage_options) мають усе.
 */
class UCU_Collegium_Roles {
    public const CAP_ACCESS    = 'ucu_collegium_access';
    public const CAP_REVIEW    = 'ucu_collegium_review';
    public const CAP_INTERVIEW = 'ucu_collegium_interview';

    public const ROLE_CURATOR         = 'curator';
    public const ROLE_STUDENT_CURATOR = 'student_curator';

    public static function interview_roles(): array {
        return array(
            self::ROLE_CURATOR         => 'Куратор',
            self::ROLE_STUDENT_CURATOR => 'Студент-куратор',
        );
    }

    public static function slot_column( string $role ): string {
        return self::ROLE_STUDENT_CURATOR === $role ? 'student_curator_user_id' : 'curator_user_id';
    }

    public static function install_caps(): void {
        $admin = get_role( 'administrator' );
        if ( $admin ) {
            foreach ( array( self::CAP_ACCESS, self::CAP_REVIEW, self::CAP_INTERVIEW ) as $cap ) {
                $admin->add_cap( $cap );
            }
        }
    }

    public static function can_manage( ?int $user_id = null ): bool {
        return $user_id ? user_can( $user_id, 'manage_options' ) : current_user_can( 'manage_options' );
    }

    public static function can_review( ?int $user_id = null ): bool {
        return self::can_manage( $user_id ) || ( $user_id ? user_can( $user_id, self::CAP_REVIEW ) : current_user_can( self::CAP_REVIEW ) );
    }

    public static function can_interview( ?int $user_id = null ): bool {
        return self::can_manage( $user_id ) || ( $user_id ? user_can( $user_id, self::CAP_INTERVIEW ) : current_user_can( self::CAP_INTERVIEW ) );
    }

    public static function can_access(): bool {
        return self::can_manage() || current_user_can( self::CAP_ACCESS ) || current_user_can( self::CAP_REVIEW ) || current_user_can( self::CAP_INTERVIEW );
    }

    /** Ролі користувача у слоті заявки: ['curator'] / ['student_curator'] / обидві / []. */
    public static function interview_roles_for_booking( array $booking, ?int $user_id = null ): array {
        $user_id = $user_id ?: get_current_user_id();
        if ( ! $user_id || empty( $booking['slot_id'] ) ) {
            return array();
        }
        $slot = ( new UCU_Collegium_Slot_Service() )->get_slot( (int) $booking['slot_id'] );
        if ( ! $slot ) {
            return array();
        }
        $roles = array();
        foreach ( array_keys( self::interview_roles() ) as $role ) {
            if ( (int) ( $slot[ self::slot_column( $role ) ] ?? 0 ) === $user_id ) {
                $roles[] = $role;
            }
        }
        return $roles;
    }

    public static function can_view_booking( array $booking, ?int $user_id = null ): bool {
        $user_id = $user_id ?: get_current_user_id();
        if ( self::can_review( $user_id ) ) {
            return true;
        }
        return self::can_interview( $user_id ) && ! empty( self::interview_roles_for_booking( $booking, $user_id ) );
    }

    /** Користувачі з доступом до Колегіуму (без адміністраторів сайту, якщо їм окремо не видано прав). */
    public static function get_team(): array {
        $users = get_users(
            array(
                'capability__in' => array( self::CAP_REVIEW, self::CAP_INTERVIEW ),
                'orderby'        => 'display_name',
                'order'          => 'ASC',
                'fields'         => 'all',
            )
        );
        return array_values(
            array_filter(
                $users,
                static function ( $user ) {
                    // Лише ті, кому доступ видано явно (адміністратори сайту мають права через роль).
                    return ! empty( $user->caps[ self::CAP_REVIEW ] ) || ! empty( $user->caps[ self::CAP_INTERVIEW ] );
                }
            )
        );
    }

    /** Кого можна призначати на слоти: команда з правом інтерв'ю + адміністратори сайту. */
    public static function get_interviewers(): array {
        $users = get_users(
            array(
                'capability__in' => array( self::CAP_INTERVIEW, 'manage_options' ),
                'orderby'        => 'display_name',
                'order'          => 'ASC',
            )
        );
        return array_values( $users );
    }

    public static function get_reviewers(): array {
        return get_users(
            array(
                'capability__in' => array( self::CAP_REVIEW, 'manage_options' ),
                'orderby'        => 'display_name',
                'order'          => 'ASC',
            )
        );
    }

    public static function set_user_access( int $user_id, bool $review, bool $interview ): bool {
        $user = get_user_by( 'id', $user_id );
        if ( ! $user ) {
            return false;
        }
        $review ? $user->add_cap( self::CAP_REVIEW ) : $user->remove_cap( self::CAP_REVIEW );
        $interview ? $user->add_cap( self::CAP_INTERVIEW ) : $user->remove_cap( self::CAP_INTERVIEW );
        ( $review || $interview ) ? $user->add_cap( self::CAP_ACCESS ) : $user->remove_cap( self::CAP_ACCESS );
        return true;
    }

    public static function user_label( $user_or_id ): string {
        $user = $user_or_id instanceof WP_User ? $user_or_id : ( $user_or_id ? get_user_by( 'id', (int) $user_or_id ) : null );
        if ( ! $user ) {
            return '';
        }
        $name = trim( $user->display_name );
        return $name && $name !== $user->user_email ? $name . ' <' . $user->user_email . '>' : $user->user_email;
    }

    public static function user_name( $user_or_id ): string {
        $user = $user_or_id instanceof WP_User ? $user_or_id : ( $user_or_id ? get_user_by( 'id', (int) $user_or_id ) : null );
        if ( ! $user ) {
            return '';
        }
        return trim( $user->display_name ) ?: $user->user_email;
    }
}
