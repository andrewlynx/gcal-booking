<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * @var array|null $booking
 * @var array|null $slot
 * @var bool       $can_manage
 * @var bool       $can_review
 * @var array      $my_roles
 * @var array      $evaluations
 * @var array      $summary
 * @var int        $required
 * @var array      $available_slots
 * @var array      $navigation
 * @var UCU_Collegium_Evaluation_Service $evaluation
 */
$list_url  = admin_url( 'admin.php?page=ucu-collegium-booking-bookings' );
$view_base = admin_url( 'admin.php?page=ucu-collegium-booking-bookings&action=view&booking_id=' );
?>
<div class="wrap ucu-admin">
    <?php if ( ! $booking ) : ?>
        <h1>Заявку не знайдено</h1>
        <p><a href="<?php echo esc_url( $list_url ); ?>">← До списку заявок</a></p>
</div>
        <?php
        return;
    endif;

    $full_name     = trim( $booking['last_name'] . ' ' . $booking['first_name'] . ' ' . $booking['middle_name'] );
    $slot_service  = new UCU_Collegium_Slot_Service();
    $roles         = UCU_Collegium_Roles::interview_roles();
    $types         = UCU_Collegium_Evaluation_Service::types();
    $pass          = UCU_Collegium_Evaluation_Service::pass_label( $booking['total_score'] );
    $next_id       = (int) ( $navigation['next'] ?? 0 );
    $editable_role = $can_manage ? array_keys( $roles ) : $my_roles;
    ?>
    <h1 class="wp-heading-inline">Заявка #<?php echo (int) $booking['id']; ?> — <?php echo esc_html( $full_name ); ?></h1>
    <p class="ucu-nav">
        <a href="<?php echo esc_url( $list_url ); ?>">← Усі заявки</a>
        <?php if ( $navigation ) : ?>
            <span class="ucu-muted"><?php echo (int) $navigation['position']; ?> з <?php echo (int) $navigation['total']; ?></span>
            <?php if ( $navigation['prev'] ) : ?><a class="button" href="<?php echo esc_url( $view_base . (int) $navigation['prev'] ); ?>">‹ Попередня</a><?php endif; ?>
            <?php if ( $navigation['next'] ) : ?><a class="button" href="<?php echo esc_url( $view_base . (int) $navigation['next'] ); ?>">Наступна ›</a><?php endif; ?>
        <?php endif; ?>
    </p>

    <div class="ucu-admin-grid">
        <div class="ucu-admin-panel">
            <h2>Основні дані</h2>
            <p><strong>ПІБ:</strong> <?php echo esc_html( $full_name ); ?></p>
            <p><strong>Email:</strong> <a href="mailto:<?php echo esc_attr( $booking['email'] ); ?>"><?php echo esc_html( $booking['email'] ); ?></a></p>
            <p><strong>Телефон:</strong> <?php echo esc_html( $booking['phone'] ); ?></p>
            <p><strong>Подано:</strong> <?php echo esc_html( mysql2date( 'd.m.Y H:i', $booking['created_at'] ) ); ?></p>
            <p><strong>Статус:</strong> <span class="ucu-status ucu-status--<?php echo esc_attr( $booking['status'] ); ?>"><?php echo esc_html( UCU_Collegium_Booking_Service::status_label( $booking['status'] ) ); ?></span></p>
        </div>

        <div class="ucu-admin-panel">
            <h2>Співбесіда</h2>
            <p><strong>Слот:</strong> <?php echo esc_html( UCU_Collegium_Slot_Service::slot_label( $slot ) ); ?></p>
            <?php foreach ( $roles as $role => $label ) : ?>
                <p><strong><?php echo esc_html( $label ); ?>:</strong> <?php echo esc_html( $slot ? ( UCU_Collegium_Roles::user_label( (int) $slot[ UCU_Collegium_Roles::slot_column( $role ) ] ) ?: 'не призначено' ) : '—' ); ?></p>
            <?php endforeach; ?>
            <p><strong>Meet:</strong> <?php echo $booking['meet_link'] ? '<a href="' . esc_url( $booking['meet_link'] ) . '" target="_blank" rel="noopener">' . esc_html( $booking['meet_link'] ) . '</a>' : '—'; ?></p>
            <?php if ( $can_manage ) : ?>
                <p class="ucu-muted ucu-small">Calendar event: <?php echo esc_html( $booking['calendar_event_id'] ?: '—' ); ?> · Sheets: <?php echo esc_html( $booking['sheet_row_id'] ?: '—' ); ?></p>
                <?php if ( $booking['error_message'] ) : ?><p class="ucu-error-text"><strong>Помилка:</strong> <?php echo esc_html( $booking['error_message'] ); ?></p><?php endif; ?>
                <?php if ( $slot ) : ?><p><a href="<?php echo esc_url( admin_url( 'admin.php?page=ucu-collegium-booking-slots&action=edit&slot_id=' . (int) $slot['id'] ) ); ?>">Змінити відповідальних на цьому слоті</a></p><?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="ucu-admin-panel">
            <h2>Фото</h2>
            <?php if ( $booking['photo_attachment_id'] ) : ?>
                <?php echo wp_get_attachment_image( (int) $booking['photo_attachment_id'], 'medium' ); ?>
                <p><a href="<?php echo esc_url( wp_get_attachment_url( (int) $booking['photo_attachment_id'] ) ); ?>" target="_blank" rel="noopener">Відкрити файл</a></p>
            <?php else : ?>
                <p>Фото немає.</p>
            <?php endif; ?>
        </div>

        <div class="ucu-admin-panel" id="ucu-evaluate">
            <h2>Бали</h2>
            <table class="ucu-score-table">
                <tr><th>Автоматичний (за анкетою)</th><td><?php echo esc_html( UCU_Collegium_Evaluation_Service::format_score( $booking['auto_score'] ) ); ?></td></tr>
                <tr><th>Адміністрація (середнє)</th><td><?php echo $summary['admin_count'] ? esc_html( UCU_Collegium_Evaluation_Service::format_score( $booking['manual_score'] ) ) : '—'; ?>
                    <span class="<?php echo $summary['admin_count'] >= $required ? 'ucu-ok' : 'ucu-warn'; ?>">(<?php echo (int) $summary['admin_count']; ?>/<?php echo (int) $required; ?>)</span></td></tr>
                <?php foreach ( $roles as $role => $label ) : ?>
                    <tr><th><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( UCU_Collegium_Evaluation_Service::format_score( $booking[ $role . '_score' ] ?? null ) ); ?></td></tr>
                <?php endforeach; ?>
                <tr class="ucu-total"><th>Сумарний бал</th><td><?php echo esc_html( UCU_Collegium_Evaluation_Service::format_score( $booking['total_score'] ) ); ?><?php echo $pass ? ' — <span class="' . ( 'Прохідний' === $pass ? 'ucu-ok' : 'ucu-warn' ) . '">' . esc_html( $pass ) . '</span>' : ''; ?></td></tr>
            </table>
        </div>

        <?php
        // Форми оцінювання.
        $forms = array();
        if ( $can_review ) {
            $forms[] = UCU_Collegium_Evaluation_Service::TYPE_ADMIN;
        }
        foreach ( $editable_role as $role ) {
            $forms[] = $role;
        }
        ?>
        <?php if ( $forms ) : ?>
            <div class="ucu-admin-panel ucu-admin-panel--wide">
                <h2>Моя оцінка</h2>
                <div class="ucu-eval-forms">
                    <?php foreach ( $forms as $type ) : ?>
                        <?php
                        $mine = $evaluation->get_user_evaluation( (int) $booking['id'], get_current_user_id(), $type );
                        $is_on_behalf = UCU_Collegium_Evaluation_Service::TYPE_ADMIN !== $type && ! in_array( $type, $my_roles, true );
                        ?>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ucu-eval-form">
                            <input type="hidden" name="action" value="ucu_collegium_evaluation_save">
                            <input type="hidden" name="booking_id" value="<?php echo (int) $booking['id']; ?>">
                            <input type="hidden" name="eval_type" value="<?php echo esc_attr( $type ); ?>">
                            <?php wp_nonce_field( 'ucu_collegium_evaluation_save' ); ?>
                            <h3><?php echo esc_html( UCU_Collegium_Evaluation_Service::TYPE_ADMIN === $type ? 'Оцінка адміністрації' : 'Оцінка за співбесіду — ' . $types[ $type ] ); ?></h3>
                            <?php if ( $is_on_behalf ) : ?>
                                <p class="ucu-muted ucu-small">Ви вносите оцінку замість відповідального (<?php echo esc_html( $slot ? ( UCU_Collegium_Roles::user_name( (int) $slot[ UCU_Collegium_Roles::slot_column( $type ) ] ) ?: 'не призначено' ) : '—' ); ?>).<?php echo $mine ? ' Зараз внесено: ' . esc_html( UCU_Collegium_Roles::user_name( (int) $mine['user_id'] ) ) . '.' : ''; ?></p>
                            <?php endif; ?>
                            <p><label>Бал <input type="number" step="0.01" name="score" value="<?php echo esc_attr( $mine ? UCU_Collegium_Evaluation_Service::format_score( $mine['score'] ) : '' ); ?>" required></label></p>
                            <p><label>Коментар<br><textarea name="comment" rows="4" class="large-text"><?php echo esc_textarea( $mine['comment'] ?? '' ); ?></textarea></label></p>
                            <p>
                                <button class="button button-primary">Зберегти</button>
                                <?php if ( $next_id ) : ?><button class="button" name="go_next" value="<?php echo (int) $next_id; ?>">Зберегти і до наступної ›</button><?php endif; ?>
                                <?php if ( $mine ) : ?><button class="button-link ucu-danger" name="delete_evaluation" value="1" data-ucu-confirm="Видалити оцінку?" formnovalidate>Видалити</button><?php endif; ?>
                            </p>
                        </form>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="ucu-admin-panel ucu-admin-panel--wide">
            <h2>Усі оцінки та коментарі</h2>
            <?php
            $visible = array_filter(
                $evaluations,
                static function ( $row ) use ( $can_review ) {
                    return $can_review || UCU_Collegium_Evaluation_Service::TYPE_ADMIN !== $row['eval_type'] || (int) $row['user_id'] === get_current_user_id();
                }
            );
            ?>
            <?php if ( ! $visible ) : ?>
                <p>Оцінок ще немає.</p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead><tr><th>Тип</th><th>Хто</th><th>Бал</th><th>Коментар</th><th>Коли</th></tr></thead>
                    <tbody>
                    <?php foreach ( $visible as $row ) : ?>
                        <tr>
                            <td><?php echo esc_html( $types[ $row['eval_type'] ] ?? $row['eval_type'] ); ?></td>
                            <td><?php echo esc_html( UCU_Collegium_Roles::user_name( (int) $row['user_id'] ) ); ?></td>
                            <td><strong><?php echo esc_html( UCU_Collegium_Evaluation_Service::format_score( $row['score'] ) ); ?></strong></td>
                            <td><?php echo nl2br( esc_html( (string) $row['comment'] ) ); ?></td>
                            <td class="ucu-small"><?php echo esc_html( mysql2date( 'd.m.Y H:i', $row['updated_at'] ?: $row['created_at'] ) ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="ucu-admin-panel ucu-admin-panel--wide">
            <h2>Анкета</h2>
            <table class="widefat striped ucu-answers">
                <tbody>
                <?php foreach ( UCU_Collegium_Form_Fields::display_fields( $booking['form_data_array'] ) as $field ) : ?>
                    <tr><th><?php echo esc_html( $field['label'] ); ?></th><td><?php echo nl2br( esc_html( UCU_Collegium_Form_Fields::format_value( $field, $booking['form_data_array'][ $field['key'] ] ?? '' ) ) ); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ( $can_manage ) : ?>
            <div class="ucu-admin-panel ucu-admin-panel--wide">
                <h2>Дії</h2>
                <?php
                $actions = array(
                    'retry_calendar' => array( 'Синхронізувати з календарем', 'secondary', '' ),
                    'retry_sheets'   => array( 'Оновити рядок у Google Sheets', 'secondary', '' ),
                    'resend_user'    => array( 'Надіслати лист вступнику ще раз', 'secondary', '' ),
                    'resend_admin'   => array( 'Надіслати лист адміністратору', 'secondary', '' ),
                    'cancel'         => array( 'Скасувати заявку', 'delete', 'Скасувати заявку? Місце в слоті звільниться, подію в календарі буде видалено.' ),
                );
                foreach ( $actions as $do => $action ) :
                    ?>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ucu-inline-form">
                        <input type="hidden" name="action" value="ucu_collegium_booking_action">
                        <input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
                        <input type="hidden" name="booking_id" value="<?php echo (int) $booking['id']; ?>">
                        <?php wp_nonce_field( 'ucu_collegium_booking_action' ); ?>
                        <button class="button <?php echo 'delete' === $action[1] ? 'ucu-danger' : ''; ?>" <?php echo $action[2] ? 'data-ucu-confirm="' . esc_attr( $action[2] ) . '"' : ''; ?>><?php echo esc_html( $action[0] ); ?></button>
                    </form>
                <?php endforeach; ?>
                <hr>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="ucu_collegium_booking_action">
                    <input type="hidden" name="do" value="move">
                    <input type="hidden" name="booking_id" value="<?php echo (int) $booking['id']; ?>">
                    <?php wp_nonce_field( 'ucu_collegium_booking_action' ); ?>
                    <label>Перенести на інший слот
                        <select name="new_slot_id" required>
                            <option value="">— оберіть —</option>
                            <?php foreach ( $available_slots as $available_slot ) : ?>
                                <?php if ( (int) $available_slot['id'] === (int) $booking['slot_id'] ) { continue; } ?>
                                <option value="<?php echo (int) $available_slot['id']; ?>"><?php echo esc_html( UCU_Collegium_Slot_Service::slot_label( $available_slot ) . ( $slot_service->interviewers_label( $available_slot ) ? ' — ' . $slot_service->interviewers_label( $available_slot ) : '' ) ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button class="button">Перенести</button>
                    <span class="ucu-muted ucu-small">Подію в календарі буде перенесено, учасники отримають оновлення.</span>
                </form>
            </div>
        <?php endif; ?>
    </div>
</div>
