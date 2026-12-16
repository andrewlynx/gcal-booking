<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * @var array                      $slots
 * @var array                      $filters
 * @var array                      $interviewers
 * @var array                      $roles
 * @var UCU_Collegium_Slot_Service $service
 */
global $wpdb;
$by_slot = array();
if ( $slots ) {
    $ids  = implode( ',', array_map( 'intval', wp_list_pluck( $slots, 'id' ) ) );
    $rows = $wpdb->get_results( 'SELECT id, slot_id, last_name, first_name FROM ' . UCU_Collegium_Activator::bookings_table() . " WHERE slot_id IN ($ids) AND status NOT IN ('cancelled','replaced','blocked_by_answer') ORDER BY created_at", ARRAY_A );
    foreach ( $rows as $row ) {
        $by_slot[ (int) $row['slot_id'] ][] = $row;
    }
}
$grouped = array();
foreach ( $slots as $slot ) {
    $grouped[ $slot['slot_date'] ][] = $slot;
}
$current_url  = add_query_arg( array() );
$weekdays     = array( 1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Нд' );
$assign_extra = array( 'keep' => '— не змінювати —', 'clear' => '× зняти' );
?>
<div class="wrap ucu-admin">
    <h1 class="wp-heading-inline">Слоти співбесід</h1>
    <a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=ucu-collegium-booking-slots&action=edit' ) ); ?>">Додати один слот</a>
    <?php if ( ! $interviewers ) : ?>
        <div class="notice notice-info inline"><p>Щоб призначати відповідальних, спершу додайте людей на сторінці <a href="<?php echo esc_url( admin_url( 'admin.php?page=ucu-collegium-booking-team' ) ); ?>">«Команда»</a>.</p></div>
    <?php endif; ?>

    <details class="ucu-admin-panel ucu-generator" <?php echo $slots ? '' : 'open'; ?>>
        <summary><strong>Згенерувати слоти на період</strong> — одразу на тиждень чи кілька днів, з відповідальними</summary>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="ucu_collegium_slots_generate">
            <?php wp_nonce_field( 'ucu_collegium_slots_generate' ); ?>
            <div class="ucu-form-grid">
                <label>З дати <input type="date" name="gen_date_from" required></label>
                <label>По дату <input type="date" name="gen_date_to" required></label>
                <span class="ucu-weekdays">Дні:
                    <?php foreach ( $weekdays as $num => $label ) : ?>
                        <label><input type="checkbox" name="gen_weekdays[]" value="<?php echo (int) $num; ?>" <?php checked( $num <= 5 ); ?>> <?php echo esc_html( $label ); ?></label>
                    <?php endforeach; ?>
                </span>
                <label>Початок дня <input type="time" name="gen_day_start" value="09:00" required></label>
                <label>Кінець дня <input type="time" name="gen_day_end" value="18:00" required></label>
                <label>Тривалість, хв <input type="number" name="gen_duration" value="30" min="5" max="240" required></label>
                <label>Перерва між слотами, хв <input type="number" name="gen_gap" value="0" min="0" max="120"></label>
                <label>Місць у слоті <input type="number" name="gen_capacity" value="<?php echo esc_attr( UCU_Collegium_Settings::get( 'default_slot_capacity' ) ); ?>" min="1" max="50"></label>
                <?php foreach ( $roles as $role => $label ) : ?>
                    <label><?php echo esc_html( $label ); ?> <?php echo UCU_Collegium_Admin_Slots::people_select( 'gen_' . UCU_Collegium_Roles::slot_column( $role ), 0, $interviewers ); // phpcs:ignore ?></label>
                <?php endforeach; ?>
            </div>
            <p class="description">Наявні слоти з тим самим днем і часом початку пропускаються. Відповідальних можна призначити й пізніше — галочками в таблиці нижче.</p>
            <?php submit_button( 'Створити слоти', 'primary', '', false ); ?>
        </form>
    </details>

    <form method="get" class="ucu-filters">
        <input type="hidden" name="page" value="ucu-collegium-booking-slots">
        <label>З <input type="date" name="date_from" value="<?php echo esc_attr( $filters['date_from'] ); ?>"></label>
        <label>По <input type="date" name="date_to" value="<?php echo esc_attr( $filters['date_to'] ); ?>"></label>
        <select name="person">
            <option value="">Усі відповідальні</option>
            <?php foreach ( $interviewers as $user ) : ?>
                <option value="<?php echo (int) $user->ID; ?>" <?php selected( $filters['user_id'], (int) $user->ID ); ?>><?php echo esc_html( UCU_Collegium_Roles::user_name( $user ) ); ?></option>
            <?php endforeach; ?>
        </select>
        <label><input type="checkbox" name="unassigned" value="1" <?php checked( $filters['unassigned'] ); ?>> Лише без відповідальних</label>
        <label><input type="checkbox" name="show_past" value="1" <?php checked( ! empty( $_GET['show_past'] ) ); ?>> Показати минулі</label>
        <?php submit_button( 'Показати', 'secondary', '', false ); ?>
    </form>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="ucu-slots-bulk">
        <input type="hidden" name="action" value="ucu_collegium_slots_bulk">
        <input type="hidden" name="redirect_to" value="<?php echo esc_attr( $current_url ); ?>">
        <?php wp_nonce_field( 'ucu_collegium_slots_bulk' ); ?>

        <div class="ucu-bulk-bar">
            <strong>Вибрано: <span data-ucu-selected-count>0</span></strong>
            <select name="bulk_action" data-ucu-bulk-action>
                <option value="assign">Призначити відповідальних</option>
                <option value="active">Зробити активними</option>
                <option value="inactive">Зробити неактивними (приховати від вступників)</option>
                <option value="delete">Видалити</option>
            </select>
            <span data-ucu-assign-fields>
                <?php foreach ( $roles as $role => $label ) : ?>
                    <label><?php echo esc_html( $label ); ?> <?php echo UCU_Collegium_Admin_Slots::people_select( 'assign_' . $role, 0, $interviewers, $assign_extra ); // phpcs:ignore ?></label>
                <?php endforeach; ?>
            </span>
            <button class="button button-primary" data-ucu-bulk-submit>Застосувати</button>
        </div>
        <p class="description">Позначте слоти галочками (можна цілий день або кілька днів одразу) і призначте людей. Студентам, які вже записані, подія в календарі оновиться автоматично — новий відповідальний отримає запрошення, попередній — скасування.</p>

        <table class="widefat ucu-slots-table">
            <thead>
            <tr>
                <td class="check-column"><input type="checkbox" data-ucu-check-all></td>
                <th>Час</th>
                <th>Місць</th>
                <th>Записані</th>
                <?php foreach ( $roles as $label ) : ?><th><?php echo esc_html( $label ); ?></th><?php endforeach; ?>
                <th>Статус</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php if ( ! $slots ) : ?>
                <tr><td colspan="8">Слотів немає. Згенеруйте їх формою вище.</td></tr>
            <?php endif; ?>
            <?php foreach ( $grouped as $date => $day_slots ) : ?>
                <tr class="ucu-day-row">
                    <th class="check-column"><input type="checkbox" data-ucu-check-day="<?php echo esc_attr( $date ); ?>" title="Вибрати весь день"></th>
                    <th colspan="7"><?php echo esc_html( wp_date( 'l, d.m.Y', strtotime( $date . ' 12:00:00' ) ) ); ?> <span class="ucu-muted">(<?php echo (int) count( $day_slots ); ?>)</span></th>
                </tr>
                <?php foreach ( $day_slots as $slot ) : ?>
                    <?php $students = $by_slot[ (int) $slot['id'] ] ?? array(); ?>
                    <tr class="<?php echo 'inactive' === $slot['status'] ? 'ucu-row-muted' : ''; ?>">
                        <th class="check-column"><input type="checkbox" name="slot_ids[]" value="<?php echo (int) $slot['id']; ?>" data-ucu-day="<?php echo esc_attr( $date ); ?>" data-ucu-booked="<?php echo (int) count( $students ); ?>"></th>
                        <td><strong><?php echo esc_html( substr( $slot['start_time'], 0, 5 ) . '–' . substr( $slot['end_time'], 0, 5 ) ); ?></strong></td>
                        <td><?php echo (int) $slot['booked_count']; ?>/<?php echo (int) $slot['capacity']; ?><?php $holds = $service->get_active_holds_count( (int) $slot['id'] ); echo $holds ? ' <span class="ucu-muted" title="Тимчасово зарезервовано, поки вступник заповнює форму">(+' . (int) $holds . ')</span>' : ''; ?></td>
                        <td class="ucu-small">
                            <?php foreach ( $students as $student ) : ?>
                                <a href="<?php echo esc_url( admin_url( 'admin.php?page=ucu-collegium-booking-bookings&action=view&booking_id=' . (int) $student['id'] ) ); ?>"><?php echo esc_html( trim( $student['last_name'] . ' ' . $student['first_name'] ) ); ?></a><br>
                            <?php endforeach; ?>
                            <?php echo $students ? '' : '<span class="ucu-muted">вільно</span>'; ?>
                        </td>
                        <?php foreach ( $roles as $role => $label ) : ?>
                            <?php $uid = (int) $slot[ UCU_Collegium_Roles::slot_column( $role ) ]; ?>
                            <td><?php echo $uid ? esc_html( UCU_Collegium_Roles::user_name( $uid ) ) : '<span class="ucu-warn">не призначено</span>'; ?></td>
                        <?php endforeach; ?>
                        <td><?php echo esc_html( array( 'active' => 'активний', 'inactive' => 'неактивний', 'full' => 'заповнений' )[ $slot['status'] ] ?? $slot['status'] ); ?></td>
                        <td class="ucu-small">
                            <a href="<?php echo esc_url( admin_url( 'admin.php?page=ucu-collegium-booking-slots&action=edit&slot_id=' . (int) $slot['id'] ) ); ?>">Редагувати</a>
                            <?php
                            $confirm = $students
                                ? sprintf( 'На цей слот записано студентів: %d. Їхні заявки буде СКАСОВАНО, події видалено з календаря, учасники отримають скасування. Видалити слот?', count( $students ) )
                                : 'Видалити слот?';
                            ?>
                            | <a class="ucu-danger" data-ucu-confirm="<?php echo esc_attr( $confirm ); ?>" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ucu_collegium_slot_delete&slot_id=' . (int) $slot['id'] ), 'ucu_collegium_slot_delete' ) ); ?>">Видалити</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    </form>
</div>
