<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * @var int          $user_id
 * @var array        $grouped
 * @var array        $bookings_by_slot
 * @var array        $evaluated
 * @var bool         $show_past
 * @var WP_User|false $viewed_user
 */
$roles     = UCU_Collegium_Roles::interview_roles();
$view_base = admin_url( 'admin.php?page=ucu-collegium-booking-bookings&action=view&booking_id=' );
?>
<div class="wrap ucu-admin">
    <h1>Мої співбесіди<?php echo $viewed_user && (int) $viewed_user->ID !== get_current_user_id() ? ' — ' . esc_html( UCU_Collegium_Roles::user_name( $viewed_user ) ) : ''; ?></h1>
    <p class="description">Тут ваші слоти по днях. Натисніть на студента, щоб прочитати анкету і поставити оцінку за співбесіду. Запрошення в Google Calendar приходить вам автоматично, коли студент записується на ваш слот.</p>

    <form method="get" class="ucu-filters">
        <input type="hidden" name="page" value="ucu-collegium-booking-my-interviews">
        <?php if ( UCU_Collegium_Roles::can_manage() ) : ?>
            <select name="as_user">
                <option value="">Я</option>
                <?php foreach ( UCU_Collegium_Roles::get_interviewers() as $person ) : ?>
                    <option value="<?php echo (int) $person->ID; ?>" <?php selected( $user_id, (int) $person->ID ); ?>><?php echo esc_html( UCU_Collegium_Roles::user_name( $person ) ); ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <label><input type="checkbox" name="show_past" value="1" <?php checked( $show_past ); ?>> Показати минулі</label>
        <?php submit_button( 'Показати', 'secondary', '', false ); ?>
        <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=ucu-collegium-booking-bookings' ) ); ?>">Список анкет моїх студентів</a>
    </form>

    <?php if ( ! $grouped ) : ?>
        <div class="ucu-admin-panel"><p>Вас ще не призначено на жоден <?php echo $show_past ? '' : 'майбутній '; ?>слот.</p></div>
    <?php endif; ?>

    <?php foreach ( $grouped as $date => $day_slots ) : ?>
        <div class="ucu-admin-panel ucu-day">
            <h2><?php echo esc_html( wp_date( 'l, d.m.Y', strtotime( $date . ' 12:00:00' ) ) ); ?></h2>
            <table class="widefat striped">
                <thead><tr><th style="width:110px">Час</th><th style="width:140px">Моя роль</th><th>Колега</th><th>Студенти</th></tr></thead>
                <tbody>
                <?php foreach ( $day_slots as $slot ) : ?>
                    <?php
                    $my_roles = array();
                    $others   = array();
                    foreach ( $roles as $role => $label ) {
                        $uid = (int) $slot[ UCU_Collegium_Roles::slot_column( $role ) ];
                        if ( $uid === $user_id ) {
                            $my_roles[ $role ] = $label;
                        } elseif ( $uid ) {
                            $others[] = $label . ': ' . UCU_Collegium_Roles::user_name( $uid );
                        }
                    }
                    $students = $bookings_by_slot[ (int) $slot['id'] ] ?? array();
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html( substr( $slot['start_time'], 0, 5 ) . '–' . substr( $slot['end_time'], 0, 5 ) ); ?></strong></td>
                        <td><?php echo esc_html( implode( ', ', $my_roles ) ); ?></td>
                        <td class="ucu-small"><?php echo esc_html( implode( '; ', $others ) ?: '—' ); ?></td>
                        <td>
                            <?php if ( ! $students ) : ?>
                                <span class="ucu-muted">вільно</span>
                            <?php endif; ?>
                            <?php foreach ( $students as $student ) : ?>
                                <?php
                                $done = true;
                                foreach ( array_keys( $my_roles ) as $role ) {
                                    $done = $done && ! empty( $evaluated[ (int) $student['id'] ][ $role ] );
                                }
                                ?>
                                <div class="ucu-student-line">
                                    <a href="<?php echo esc_url( $view_base . (int) $student['id'] ); ?>"><strong><?php echo esc_html( trim( $student['last_name'] . ' ' . $student['first_name'] . ' ' . $student['middle_name'] ) ); ?></strong></a>
                                    <?php if ( $student['meet_link'] ) : ?> · <a href="<?php echo esc_url( $student['meet_link'] ); ?>" target="_blank" rel="noopener">Meet</a><?php endif; ?>
                                    · <?php echo $done ? '<span class="ucu-ok">оцінено ✓</span>' : '<a class="ucu-warn" href="' . esc_url( $view_base . (int) $student['id'] ) . '#ucu-evaluate">поставити оцінку</a>'; ?>
                                </div>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endforeach; ?>
</div>
