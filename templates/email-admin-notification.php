<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<?php
$ucu_form_data = $booking['form_data_array'] ?? ( json_decode( (string) $booking['form_data'], true ) ?: array() );
$ucu_cell      = 'padding:6px 10px;border:1px solid #e5e7eb;vertical-align:top;text-align:left;';
?>
<p>Нова заявка до Колегіуму.</p>
<ul>
    <li><strong>ПІБ:</strong> <?php echo esc_html( trim( $booking['last_name'] . ' ' . $booking['first_name'] . ' ' . $booking['middle_name'] ) ); ?></li>
    <li><strong>Email:</strong> <?php echo esc_html( $booking['email'] ); ?></li>
    <li><strong>Телефон:</strong> <?php echo esc_html( $booking['phone'] ); ?></li>
    <li><strong>Слот:</strong> <?php echo $slot ? esc_html( mysql2date( 'd.m.Y', $slot['slot_date'] ) . ' ' . substr( $slot['start_time'], 0, 5 ) . '-' . substr( $slot['end_time'], 0, 5 ) ) : '—'; ?></li>
    <li><strong>Meet:</strong> <?php echo esc_html( $booking['meet_link'] ?: '—' ); ?></li>
    <li><strong>Статус:</strong> <?php echo esc_html( UCU_Collegium_Booking_Service::status_label( (string) $booking['status'] ) ); ?></li>
</ul>

<h3 style="margin:20px 0 8px;">Відповіді анкети</h3>
<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:720px;font-size:14px;">
    <?php foreach ( UCU_Collegium_Form_Fields::display_fields( $ucu_form_data ) as $field ) : ?>
        <?php $value = UCU_Collegium_Form_Fields::format_value( $field, $ucu_form_data[ $field['key'] ] ?? '' ); ?>
        <tr>
            <th style="<?php echo esc_attr( $ucu_cell ); ?>width:40%;background:#f9fafb;font-weight:600;"><?php echo esc_html( wp_strip_all_tags( (string) $field['label'] ) ); ?></th>
            <td style="<?php echo esc_attr( $ucu_cell ); ?>"><?php echo '' !== trim( $value ) ? nl2br( esc_html( $value ) ) : '—'; ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if ( ! empty( $booking['photo_attachment_id'] ) ) : ?>
        <tr>
            <th style="<?php echo esc_attr( $ucu_cell ); ?>width:40%;background:#f9fafb;font-weight:600;">Фото</th>
            <td style="<?php echo esc_attr( $ucu_cell ); ?>"><a href="<?php echo esc_url( wp_get_attachment_url( (int) $booking['photo_attachment_id'] ) ); ?>">Відкрити фото</a></td>
        </tr>
    <?php endif; ?>
</table>

<p style="margin-top:16px;"><a href="<?php echo esc_url( admin_url( 'admin.php?page=ucu-collegium-booking-bookings&action=view&booking_id=' . (int) $booking['id'] ) ); ?>">Переглянути заявку в адмінці</a></p>
