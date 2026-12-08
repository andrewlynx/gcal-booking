<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** «Команда»: кому з зареєстрованих користувачів WordPress видати доступ (адміністрація / інтерв'юер). */
class UCU_Collegium_Admin_Team {
    public static function render(): void {
        if ( ! UCU_Collegium_Roles::can_manage() ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        $team     = UCU_Collegium_Roles::get_team();
        $required = UCU_Collegium_Settings::admin_reviewers_required();
        include UCU_COLLEGIUM_BOOKING_PATH . 'admin/views/team.php';
    }

    public static function save(): void {
        if ( ! UCU_Collegium_Roles::can_manage() ) {
            UCU_Collegium_Admin_Menu::deny();
        }
        check_admin_referer( 'ucu_collegium_team_save' );

        // Оновити права наявних членів команди.
        foreach ( (array) ( $_POST['members'] ?? array() ) as $user_id => $flags ) {
            $user_id = absint( $user_id );
            if ( ! $user_id ) {
                continue;
            }
            $flags = (array) $flags;
            if ( ! empty( $flags['remove'] ) ) {
                UCU_Collegium_Roles::set_user_access( $user_id, false, false );
                continue;
            }
            UCU_Collegium_Roles::set_user_access( $user_id, ! empty( $flags['review'] ), ! empty( $flags['interview'] ) );
        }
        // Додати людину за email (після оновлення наявних, щоб нові права не перезаписались).
        $email = sanitize_email( wp_unslash( $_POST['new_email'] ?? '' ) );
        if ( '' !== $email ) {
            $user = get_user_by( 'email', $email );
            if ( ! $user ) {
                UCU_Collegium_Notices::add( 'error', 'Користувача з email ' . $email . ' на сайті не знайдено. Людина має спершу зареєструватися (або адміністратор сайту створює їй обліковий запис у «Користувачі → Додати»).' );
            } else {
                $review    = ! empty( $_POST['new_review'] );
                $interview = ! empty( $_POST['new_interview'] );
                if ( ! $review && ! $interview ) {
                    $interview = true;
                }
                UCU_Collegium_Roles::set_user_access( (int) $user->ID, $review || $user->has_cap( UCU_Collegium_Roles::CAP_REVIEW ), $interview || $user->has_cap( UCU_Collegium_Roles::CAP_INTERVIEW ) );
                UCU_Collegium_Notices::add( 'success', 'Додано до команди: ' . UCU_Collegium_Roles::user_label( $user ) );
            }
        }

        if ( ! empty( $_POST['members'] ) && '' === $email ) {
            UCU_Collegium_Notices::add( 'success', 'Права команди збережено.' );
        }

        wp_safe_redirect( admin_url( 'admin.php?page=ucu-collegium-booking-team' ) );
        exit;
    }
}
