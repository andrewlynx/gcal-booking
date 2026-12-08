<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<p>Нова заявка до Колегіуму.</p>
<ul>
    <li><strong>ПІБ:</strong> <?php echo esc_html( trim( $booking['last_name'] . ' ' . $booking['first_name'] . ' ' . $booking['middle_name'] ) ); ?></li>
    <li><strong>Email:</strong> <?php echo esc_html( $booking['email'] ); ?></li>
    <li><strong>Телефон:</strong> <?php echo esc_html( $booking['phone'] ); ?></li>
    <li><strong>Слот:</strong> <?php echo $slot ? esc_html( mysql2date( 'd.m.Y', $slot['slot_date'] ) . ' ' . substr( $slot['start_time'], 0, 5 ) . '-' . substr( $slot['end_time'], 0, 5 ) ) : '—'; ?></li>
    <?php $interviewers = ( new UCU_Collegium_Slot_Service() )->interviewers_label( $slot ); ?>
    <li><strong>Відповідальні:</strong> <?php echo esc_html( $interviewers ?: 'не призначено' ); ?></li>
    <li><strong>Meet:</strong> <?php echo esc_html( $booking['meet_link'] ?: '—' ); ?></li>
    <li><strong>Статус:</strong> <?php echo esc_html( UCU_Collegium_Booking_Service::status_label( (string) $booking['status'] ) ); ?></li>
    <li><strong>Автоматичний бал:</strong> <?php echo esc_html( UCU_Collegium_Evaluation_Service::format_score( $booking['auto_score'] ) ); ?></li>
</ul>
<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=ucu-collegium-booking-bookings&action=view&booking_id=' . (int) $booking['id'] ) ); ?>">Переглянути заявку</a></p>
