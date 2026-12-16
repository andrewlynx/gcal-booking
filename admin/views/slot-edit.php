<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * @var array|null                 $slot
 * @var array                      $interviewers
 * @var array                      $roles
 * @var UCU_Collegium_Slot_Service $service
 */
$slot     = $slot ?: array(
    'id'                      => 0,
    'slot_date'               => '',
    'start_time'              => '',
    'end_time'                => '',
    'status'                  => 'active',
    'booked_count'            => 0,
    'capacity'                => (int) UCU_Collegium_Settings::get( 'default_slot_capacity', 1 ),
    'curator_user_id'         => 0,
    'student_curator_user_id' => 0,
);
$locked   = ! empty( $slot['id'] ) && ( (int) $slot['booked_count'] > 0 || $service->has_bookings( (int) $slot['id'] ) );
$students = ! empty( $slot['id'] ) ? $service->get_slot_bookings( (int) $slot['id'] ) : array();
?>
<div class="wrap ucu-admin">
    <h1><?php echo $slot['id'] ? 'Редагувати слот' : 'Додати слот'; ?></h1>
    <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=ucu-collegium-booking-slots' ) ); ?>">← До слотів</a></p>
    <?php if ( $locked ) : ?><div class="notice notice-warning inline"><p>Дата і час заблоковані, бо на слот вже є заявки. Відповідальних можна змінювати — записані студенти й нові відповідальні отримають оновлення в календарі.</p></div><?php endif; ?>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="ucu_collegium_slot_save">
        <input type="hidden" name="slot_id" value="<?php echo (int) $slot['id']; ?>">
        <?php wp_nonce_field( 'ucu_collegium_slot_save' ); ?>
        <table class="form-table">
            <tr><th>Дата</th><td><input type="date" name="slot_date" value="<?php echo esc_attr( $slot['slot_date'] ); ?>" <?php disabled( $locked ); ?> required></td></tr>
            <tr><th>Час початку</th><td><input type="time" name="start_time" value="<?php echo esc_attr( substr( $slot['start_time'], 0, 5 ) ); ?>" <?php disabled( $locked ); ?> required></td></tr>
            <tr><th>Час завершення</th><td><input type="time" name="end_time" value="<?php echo esc_attr( substr( $slot['end_time'], 0, 5 ) ); ?>" <?php disabled( $locked ); ?> required></td></tr>
            <tr><th>Місць у слоті</th><td><input type="number" name="capacity" min="<?php echo max( 1, (int) $slot['booked_count'] ); ?>" max="50" value="<?php echo (int) $slot['capacity']; ?>"></td></tr>
            <?php foreach ( $roles as $role => $label ) : ?>
                <?php $column = UCU_Collegium_Roles::slot_column( $role ); ?>
                <tr><th><?php echo esc_html( $label ); ?></th><td><?php echo UCU_Collegium_Admin_Slots::people_select( $column, (int) $slot[ $column ], $interviewers ); // phpcs:ignore ?></td></tr>
            <?php endforeach; ?>
            <tr><th>Статус</th><td><select name="status"><?php foreach ( array( 'active' => 'активний', 'inactive' => 'неактивний (прихований від вступників)', 'full' => 'заповнений' ) as $status => $label ) : ?><option value="<?php echo esc_attr( $status ); ?>" <?php selected( $slot['status'], $status ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></td></tr>
            <?php if ( $students ) : ?>
                <tr><th>Записані студенти</th><td>
                    <?php foreach ( $students as $student ) : ?>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=ucu-collegium-booking-bookings&action=view&booking_id=' . (int) $student['id'] ) ); ?>"><?php echo esc_html( trim( $student['last_name'] . ' ' . $student['first_name'] . ' ' . $student['middle_name'] ) ); ?></a> — <?php echo esc_html( $student['email'] ); ?><br>
                    <?php endforeach; ?>
                </td></tr>
            <?php endif; ?>
        </table>
        <?php submit_button( 'Зберегти' ); ?>
    </form>
    <?php if ( ! empty( $slot['id'] ) ) : ?>
        <p>
            <a class="button ucu-danger" data-ucu-confirm="<?php echo esc_attr( $students ? sprintf( 'На цей слот записано студентів: %d. Їхні заявки буде СКАСОВАНО, події видалено з календаря. Видалити слот?', count( $students ) ) : 'Видалити слот?' ); ?>" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ucu_collegium_slot_delete&slot_id=' . (int) $slot['id'] ), 'ucu_collegium_slot_delete' ) ); ?>">Видалити слот</a>
        </p>
    <?php endif; ?>
</div>
