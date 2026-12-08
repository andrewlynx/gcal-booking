<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * @var array  $bookings
 * @var array  $filters
 * @var array  $comments
 * @var bool   $report
 * @var bool   $can_review
 * @var bool   $can_manage
 * @var int    $required
 * @var array  $interviewers
 * @var string $page_slug
 */
global $wpdb;
$my_evaluated = array_map(
    'intval',
    $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT booking_id FROM ' . UCU_Collegium_Activator::evaluations_table() . ' WHERE user_id = %d', get_current_user_id() ) )
);
$filter_args = array_filter(
    array(
        's'                => $_GET['s'] ?? '',
        'status'           => $_GET['status'] ?? '',
        'slot_date'        => $_GET['slot_date'] ?? '',
        'interviewer'      => $_GET['interviewer'] ?? '',
        'not_reviewed'     => $_GET['not_reviewed'] ?? '',
        'include_inactive' => $_GET['include_inactive'] ?? '',
        'orderby'          => $_GET['orderby'] ?? '',
        'order'            => $_GET['order'] ?? '',
    ),
    static function ( $value ) {
        return '' !== $value && null !== $value;
    }
);
$filter_args = array_map( 'sanitize_text_field', array_map( 'wp_unslash', $filter_args ) );
$csv_url     = wp_nonce_url( add_query_arg( array_merge( $filter_args, array( 'action' => 'ucu_collegium_export_csv' ) ), admin_url( 'admin-post.php' ) ), 'ucu_collegium_export_csv' );
$zip_url     = wp_nonce_url( add_query_arg( array_merge( $filter_args, array( 'action' => 'ucu_collegium_export_photos' ) ), admin_url( 'admin-post.php' ) ), 'ucu_collegium_export_photos' );
$view_base   = admin_url( 'admin.php?page=ucu-collegium-booking-bookings&action=view&booking_id=' );
?>
<div class="wrap ucu-admin">
    <h1 class="wp-heading-inline"><?php echo $report ? 'Зведений звіт' : 'Заявки'; ?></h1>
    <span class="ucu-muted">Знайдено: <?php echo (int) count( $bookings ); ?></span>
    <?php if ( ! $can_review ) : ?>
        <p class="description">Показано заявки студентів, записаних на ваші слоти співбесід.</p>
    <?php endif; ?>

    <form method="get" class="ucu-filters">
        <input type="hidden" name="page" value="<?php echo esc_attr( $page_slug ); ?>">
        <input type="search" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="ПІБ, email, телефон або ID">
        <select name="status">
            <option value="">Усі активні статуси</option>
            <?php foreach ( UCU_Collegium_Booking_Service::status_labels() as $value => $label ) : ?>
                <option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filters['status'], $value ); ?>><?php echo esc_html( $label ); ?></option>
            <?php endforeach; ?>
        </select>
        <label>Дата співбесіди <input type="date" name="slot_date" value="<?php echo esc_attr( $filters['slot_date'] ); ?>"></label>
        <?php if ( $can_review && $interviewers ) : ?>
            <select name="interviewer">
                <option value="">Усі відповідальні</option>
                <?php foreach ( $interviewers as $user ) : ?>
                    <option value="<?php echo (int) $user->ID; ?>" <?php selected( (int) ( $filters['interviewer_id'] ?? 0 ), (int) $user->ID ); ?>><?php echo esc_html( UCU_Collegium_Roles::user_name( $user ) ); ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <select name="orderby">
            <?php foreach ( array( 'created_at' => 'Сортувати: дата подання', 'slot' => 'Сортувати: дата співбесіди', 'name' => 'Сортувати: прізвище', 'total' => 'Сортувати: сумарний бал', 'admin' => 'Сортувати: бал адміністрації' ) as $value => $label ) : ?>
                <option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filters['orderby'], $value ); ?>><?php echo esc_html( $label ); ?></option>
            <?php endforeach; ?>
        </select>
        <select name="order">
            <option value="desc" <?php selected( $filters['order'], 'desc' ); ?>>↓ спадання</option>
            <option value="asc" <?php selected( $filters['order'], 'asc' ); ?>>↑ зростання</option>
        </select>
        <?php if ( $can_review ) : ?>
            <label><input type="checkbox" name="not_reviewed" value="1" <?php checked( ! empty( $_GET['not_reviewed'] ) ); ?>> Ще не оцінені мною</label>
        <?php endif; ?>
        <label><input type="checkbox" name="include_inactive" value="1" <?php checked( $filters['include_inactive'] ); ?>> Показати замінені й скасовані</label>
        <?php submit_button( 'Фільтрувати', 'secondary', '', false ); ?>
        <a class="button-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $page_slug ) ); ?>">Скинути</a>
    </form>

    <?php if ( $can_review ) : ?>
        <p class="ucu-actions-row">
            <a class="button" href="<?php echo esc_url( $csv_url ); ?>">Експорт CSV / Excel</a>
            <a class="button" href="<?php echo esc_url( $zip_url ); ?>">Завантажити фото (ZIP)</a>
            <?php if ( $can_manage && UCU_Collegium_Google_Sheets_Service::enabled() ) : ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ucu-inline-form">
                    <input type="hidden" name="action" value="ucu_collegium_sheets_full_sync">
                    <input type="hidden" name="redirect" value="<?php echo esc_attr( $page_slug ); ?>">
                    <?php wp_nonce_field( 'ucu_collegium_sheets_full_sync' ); ?>
                    <button class="button">Оновити Google Sheets повністю</button>
                </form>
                <span class="ucu-muted">Таблиця оновлюється автоматично при кожній зміні. Остання повна синхронізація: <?php echo esc_html( get_option( 'ucu_collegium_sheets_last_full_sync', '—' ) ); ?></span>
            <?php endif; ?>
        </p>
    <?php endif; ?>

    <table class="widefat striped ucu-bookings-table">
        <thead>
        <tr>
            <th>ID</th>
            <th>ПІБ</th>
            <th>Контакти</th>
            <th>Співбесіда</th>
            <th>Відповідальні</th>
            <th>Статус</th>
            <th title="Автоматичний бал за відповідями анкети">Авто</th>
            <th title="Середнє арифметичне оцінок адміністрації">Адмін.</th>
            <th>Куратор</th>
            <th>Студ.-куратор</th>
            <th>Сума</th>
            <?php if ( null !== UCU_Collegium_Settings::passing_score() ) : ?><th>Прохід</th><?php endif; ?>
            <?php if ( $report ) : ?><th>Коментарі</th><?php endif; ?>
            <th>Моя оцінка</th>
        </tr>
        </thead>
        <tbody>
        <?php if ( ! $bookings ) : ?>
            <tr><td colspan="14">Заявок не знайдено.</td></tr>
        <?php endif; ?>
        <?php foreach ( $bookings as $booking ) : ?>
            <?php
            $count      = (int) $booking['admin_reviews_count'];
            $pass       = UCU_Collegium_Evaluation_Service::pass_label( $booking['total_score'] );
            $is_blocked = in_array( $booking['status'], array( 'blocked_by_answer', 'cancelled', 'replaced' ), true );
            ?>
            <tr class="<?php echo $is_blocked ? 'ucu-row-muted' : ''; ?>">
                <td><a href="<?php echo esc_url( $view_base . (int) $booking['id'] ); ?>">#<?php echo (int) $booking['id']; ?></a></td>
                <td><a href="<?php echo esc_url( $view_base . (int) $booking['id'] ); ?>"><strong><?php echo esc_html( trim( $booking['last_name'] . ' ' . $booking['first_name'] . ' ' . $booking['middle_name'] ) ); ?></strong></a><br><span class="ucu-muted"><?php echo esc_html( mysql2date( 'd.m.Y H:i', $booking['created_at'] ) ); ?></span></td>
                <td><?php echo esc_html( $booking['email'] ); ?><br><?php echo esc_html( $booking['phone'] ); ?></td>
                <td><?php echo $booking['slot_date'] ? esc_html( mysql2date( 'd.m.Y', $booking['slot_date'] ) . ' ' . substr( $booking['start_time'], 0, 5 ) . '–' . substr( $booking['end_time'], 0, 5 ) ) : '—'; ?>
                    <?php if ( $booking['meet_link'] ) : ?><br><a href="<?php echo esc_url( $booking['meet_link'] ); ?>" target="_blank" rel="noopener">Meet</a><?php endif; ?></td>
                <td class="ucu-small"><?php echo esc_html( UCU_Collegium_Roles::user_name( (int) $booking['curator_user_id'] ) ?: '—' ); ?><br><?php echo esc_html( UCU_Collegium_Roles::user_name( (int) $booking['student_curator_user_id'] ) ?: '—' ); ?></td>
                <td><span class="ucu-status ucu-status--<?php echo esc_attr( $booking['status'] ); ?>"><?php echo esc_html( UCU_Collegium_Booking_Service::status_label( $booking['status'] ) ); ?></span>
                    <?php if ( $booking['error_message'] && $can_manage ) : ?><br><span class="ucu-error-text ucu-small" title="<?php echo esc_attr( $booking['error_message'] ); ?>">є помилка</span><?php endif; ?></td>
                <td><?php echo esc_html( UCU_Collegium_Evaluation_Service::format_score( $booking['auto_score'] ) ); ?></td>
                <td><?php echo $count ? esc_html( UCU_Collegium_Evaluation_Service::format_score( $booking['manual_score'] ) ) : '—'; ?>
                    <br><span class="<?php echo $count >= $required ? 'ucu-ok' : 'ucu-warn'; ?> ucu-small"><?php echo (int) $count . '/' . (int) $required; ?></span></td>
                <td><?php echo esc_html( UCU_Collegium_Evaluation_Service::format_score( $booking['curator_score'] ) ); ?></td>
                <td><?php echo esc_html( UCU_Collegium_Evaluation_Service::format_score( $booking['student_curator_score'] ) ); ?></td>
                <td><strong><?php echo esc_html( UCU_Collegium_Evaluation_Service::format_score( $booking['total_score'] ) ); ?></strong></td>
                <?php if ( null !== UCU_Collegium_Settings::passing_score() ) : ?>
                    <td><span class="<?php echo 'Прохідний' === $pass ? 'ucu-ok' : 'ucu-warn'; ?>"><?php echo esc_html( $pass ); ?></span></td>
                <?php endif; ?>
                <?php if ( $report ) : ?>
                    <td class="ucu-comments"><?php echo nl2br( esc_html( implode( "\n", $comments[ (int) $booking['id'] ] ?? array() ) ) ); ?></td>
                <?php endif; ?>
                <td><?php echo in_array( (int) $booking['id'], $my_evaluated, true ) ? '<span class="ucu-ok">✓ є</span>' : '<a href="' . esc_url( $view_base . (int) $booking['id'] ) . '#ucu-evaluate">оцінити</a>'; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
