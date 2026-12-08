<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
$settings    = UCU_Collegium_Settings::get();
$opt         = UCU_Collegium_Settings::OPTION;
$mode        = $settings['auth_mode'];
$oauth       = UCU_Collegium_Google_Auth::oauth_data();
$credentials = UCU_Collegium_Google_Auth::get_service_account_credentials();
$sa_email    = is_wp_error( $credentials ) ? '' : $credentials['client_email'];
$sa_client   = is_wp_error( $credentials ) ? '' : ( $credentials['client_id'] ?? '' );

$name     = static function ( string $key ) use ( $opt ): string {
    return esc_attr( $opt . '[' . $key . ']' );
};
$text     = static function ( string $key, string $type = 'text', string $class = 'regular-text', string $extra = '' ) use ( $settings, $name ): void {
    printf( '<input type="%1$s" class="%2$s" id="%3$s" name="%4$s" value="%5$s" %6$s>', esc_attr( $type ), esc_attr( $class ), esc_attr( $key ), $name( $key ), esc_attr( (string) $settings[ $key ] ), $extra ); // phpcs:ignore
};
$checkbox = static function ( string $key, string $label ) use ( $settings, $name ): void {
    printf( '<input type="hidden" name="%1$s" value="0"><label><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label>', $name( $key ), checked( $settings[ $key ], '1', false ), esc_html( $label ) ); // phpcs:ignore
};

$limited = 'service_account' === $mode && ( '1' === $settings['invite_student'] || '1' === $settings['invite_interviewers'] || 'auto' === $settings['meet_mode'] );
?>
<div class="wrap ucu-admin ucu-settings">
    <h1>Колегіум — Налаштування</h1>
    <?php settings_errors(); ?>

    <div class="ucu-admin-panel ucu-status-panel">
        <h2>Стан підключення Google</h2>
        <p><strong>Режим:</strong> <?php echo esc_html( UCU_Collegium_Google_Auth::mode_label() ); ?>
            <?php $acting = UCU_Collegium_Google_Auth::acting_email(); ?>
            <?php if ( $acting ) : ?> · <strong>події створюються від імені:</strong> <?php echo esc_html( $acting ); ?><?php endif; ?></p>
        <?php if ( $limited ) : ?>
            <div class="notice notice-warning inline"><p>У режимі «Сервісний акаунт» без Domain-Wide Delegation Google не дозволяє запрошувати учасників і створювати Meet. Події буде створено в календарі Колегіуму, але вступник і відповідальні запрошень не отримають. Оберіть режим <strong>Domain-Wide Delegation</strong> або <strong>OAuth</strong> нижче.</p></div>
        <?php endif; ?>
        <div class="ucu-actions-row">
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ucu-inline-form">
                <input type="hidden" name="action" value="ucu_collegium_google_test">
                <input type="hidden" name="test" value="connection">
                <?php wp_nonce_field( 'ucu_collegium_google_test' ); ?>
                <button class="button">Перевірити підключення до календаря</button>
            </form>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ucu-inline-form">
                <input type="hidden" name="action" value="ucu_collegium_google_test">
                <input type="hidden" name="test" value="event">
                <?php wp_nonce_field( 'ucu_collegium_google_test' ); ?>
                <button class="button">Створити й видалити тестову подію</button>
            </form>
            <?php if ( UCU_Collegium_Google_Sheets_Service::enabled() ) : ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ucu-inline-form">
                    <input type="hidden" name="action" value="ucu_collegium_sheets_full_sync">
                    <?php wp_nonce_field( 'ucu_collegium_sheets_full_sync' ); ?>
                    <button class="button">Повністю оновити Google Sheets</button>
                </form>
            <?php endif; ?>
        </div>
        <p class="description">Спершу збережіть налаштування, потім перевіряйте.</p>
    </div>

    <form method="post" action="options.php">
        <?php settings_fields( 'ucu_collegium_booking_settings' ); ?>

        <h2 class="title">1. Google доступ</h2>
        <table class="form-table" role="presentation">
            <tr>
                <th>Спосіб доступу</th>
                <td>
                    <fieldset class="ucu-radio-list">
                        <label><input type="radio" name="<?php echo $name( 'auth_mode' ); // phpcs:ignore ?>" value="service_account_dwd" <?php checked( $mode, 'service_account_dwd' ); ?>> <strong>Сервісний акаунт + Domain-Wide Delegation</strong> (рекомендовано для Google Workspace УКУ)<br><span class="description">Плагін діє від імені скриньки Колегіуму. Працюють запрошення вступнику й відповідальним та автоматичний Meet. Потрібен один раз дозвіл адміністратора Google Workspace.</span></label>
                        <label><input type="radio" name="<?php echo $name( 'auth_mode' ); // phpcs:ignore ?>" value="oauth" <?php checked( $mode, 'oauth' ); ?>> <strong>OAuth — підключити обліковий запис Колегіуму</strong><br><span class="description">Входите один раз під скринькою Колегіуму кнопкою «Підключити Google». Запрошення і Meet працюють. Адмін Workspace не потрібен, але потрібен OAuth Client у Google Cloud.</span></label>
                        <label><input type="radio" name="<?php echo $name( 'auth_mode' ); // phpcs:ignore ?>" value="service_account" <?php checked( $mode, 'service_account' ); ?>> Сервісний акаунт без делегування (як у версії 1.0)<br><span class="description">Лише створює події в календарі, до якого додано сервісний акаунт. Без запрошень і без Meet — обмеження Google.</span></label>
                    </fieldset>
                </td>
            </tr>
            <tr class="ucu-mode ucu-mode--service_account ucu-mode--service_account_dwd">
                <th><label for="credentials_json">JSON-ключ сервісного акаунта</label></th>
                <td>
                    <textarea class="large-text code" id="credentials_json" name="<?php echo $name( 'credentials_json' ); // phpcs:ignore ?>" rows="5" placeholder="<?php echo esc_attr( $sa_email ? 'Ключ збережено (' . $sa_email . '). Вставте новий JSON, щоб замінити.' : 'Вставте вміст JSON-файлу ключа' ); ?>"></textarea>
                    <?php if ( '' !== $settings['credentials_json'] ) : ?>
                        <label><input type="checkbox" name="<?php echo $name( 'clear_credentials_json' ); // phpcs:ignore ?>" value="1"> Видалити збережений ключ</label>
                    <?php endif; ?>
                    <p class="description">Збережений ключ не показується з міркувань безпеки. Або вкажіть шлях до файла поза webroot:</p>
                    <?php $text( 'credentials_path', 'text', 'large-text code' ); ?>
                    <?php if ( $sa_email ) : ?>
                        <p class="description">Сервісний акаунт: <code><?php echo esc_html( $sa_email ); ?></code><?php echo $sa_client ? ' · Client ID для Domain-Wide Delegation: <code>' . esc_html( $sa_client ) . '</code>' : ''; ?></p>
                    <?php endif; ?>
                </td>
            </tr>
            <tr class="ucu-mode ucu-mode--service_account_dwd">
                <th><label for="impersonate_email">Від імені скриньки</label></th>
                <td>
                    <?php $text( 'impersonate_email', 'email' ); ?>
                    <p class="description">Скринька Колегіуму в домені УКУ (напр. collegium@ucu.edu.ua). Вона буде організатором подій.<br>
                        Google Admin → Безпека → Доступ до даних і керування ними → Керування API → Делегування в масштабі домену → Додати: Client ID сервісного акаунта і scopes<br>
                        <code><?php echo esc_html( UCU_Collegium_Google_Auth::SCOPE_CALENDAR . ',' . UCU_Collegium_Google_Auth::SCOPE_SHEETS ); ?></code></p>
                </td>
            </tr>
            <tr class="ucu-mode ucu-mode--oauth">
                <th>OAuth Client</th>
                <td>
                    <p><label>Client ID<br><?php $text( 'oauth_client_id', 'text', 'large-text code' ); ?></label></p>
                    <p><label>Client Secret<br><input type="password" class="regular-text code" name="<?php echo $name( 'oauth_client_secret' ); // phpcs:ignore ?>" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $settings['oauth_client_secret'] ? 'збережено — введіть новий, щоб замінити' : '' ); ?>"></label></p>
                    <p class="description">Google Cloud Console → APIs &amp; Services → Credentials → OAuth client ID (Web application). Authorized redirect URI:<br><code><?php echo esc_html( UCU_Collegium_Google_Auth::oauth_redirect_uri() ); ?></code><br>Увімкніть Google Calendar API та Google Sheets API у цьому проєкті.</p>
                    <?php if ( UCU_Collegium_Google_Auth::oauth_connected() ) : ?>
                        <p class="ucu-ok">✓ Підключено: <?php echo esc_html( $oauth['email'] ?? '' ); ?> (<?php echo esc_html( $oauth['connected_at'] ?? '' ); ?>)</p>
                    <?php else : ?>
                        <p class="ucu-warn">Обліковий запис Google не підключено.</p>
                    <?php endif; ?>
                </td>
            </tr>
        </table>

        <h2 class="title">2. Google Calendar</h2>
        <table class="form-table" role="presentation">
            <tr><th><label for="calendar_id">Calendar ID</label></th><td><?php $text( 'calendar_id', 'text', 'large-text code' ); ?><p class="description">Налаштування календаря в Google → «Інтеграція календаря» → Ідентифікатор календаря. Для основного календаря скриньки — її email.</p></td></tr>
            <tr><th><label for="timezone">Часовий пояс слотів</label></th><td><select id="timezone" name="<?php echo $name( 'timezone' ); // phpcs:ignore ?>"><?php echo wp_timezone_choice( $settings['timezone'], get_user_locale() ); // phpcs:ignore ?></select></td></tr>
            <tr>
                <th>Google Meet</th>
                <td>
                    <fieldset class="ucu-radio-list">
                        <label><input type="radio" name="<?php echo $name( 'meet_mode' ); // phpcs:ignore ?>" value="auto" <?php checked( $settings['meet_mode'], 'auto' ); ?>> Створювати окремий Meet для кожної співбесіди автоматично (потрібен режим DWD або OAuth)</label>
                        <label><input type="radio" name="<?php echo $name( 'meet_mode' ); // phpcs:ignore ?>" value="fixed" <?php checked( $settings['meet_mode'], 'fixed' ); ?>> Одне фіксоване посилання для всіх: <?php $text( 'meet_link', 'url', 'regular-text code' ); ?></label>
                        <label><input type="radio" name="<?php echo $name( 'meet_mode' ); // phpcs:ignore ?>" value="none" <?php checked( $settings['meet_mode'], 'none' ); ?>> Без посилання на зустріч</label>
                    </fieldset>
                </td>
            </tr>
            <tr>
                <th>Запрошення в календар</th>
                <td>
                    <p><?php $checkbox( 'invite_student', 'Запрошувати вступника (він отримає запрошення від Google Calendar)' ); ?></p>
                    <p><?php $checkbox( 'invite_interviewers', 'Запрошувати відповідальних за слот (куратора і студента-куратора)' ); ?></p>
                    <p><label>Додатково запрошувати на кожну співбесіду (email через кому):<br><?php $text( 'extra_attendees', 'text', 'large-text' ); ?></label></p>
                    <p><label>Сповіщення Google про зміни:
                        <select name="<?php echo $name( 'send_updates' ); // phpcs:ignore ?>">
                            <option value="all" <?php selected( $settings['send_updates'], 'all' ); ?>>надсилати всім учасникам</option>
                            <option value="externalOnly" <?php selected( $settings['send_updates'], 'externalOnly' ); ?>>лише зовнішнім (не з домену календаря)</option>
                            <option value="none" <?php selected( $settings['send_updates'], 'none' ); ?>>не надсилати</option>
                        </select></label></p>
                </td>
            </tr>
            <tr>
                <th>Автоматичні оновлення подій</th>
                <td>
                    <p><?php $checkbox( 'update_event_on_reassign', 'Коли змінюються відповідальні на слоті — оновлювати події записаних студентів' ); ?></p>
                    <p><?php $checkbox( 'delete_event_on_cancel', 'Видаляти подію з календаря, коли заявку скасовано або замінено новою анкетою' ); ?></p>
                </td>
            </tr>
            <tr><th><label for="event_title_template">Назва події</label></th><td><?php $text( 'event_title_template', 'text', 'large-text' ); ?></td></tr>
            <tr><th><label for="event_description_template">Опис події</label></th><td><textarea class="large-text" id="event_description_template" name="<?php echo $name( 'event_description_template' ); // phpcs:ignore ?>" rows="6"><?php echo esc_textarea( $settings['event_description_template'] ); ?></textarea>
                <p class="description">Змінні: <code>{full_name}</code> <code>{last_name}</code> <code>{first_name}</code> <code>{middle_name}</code> <code>{email}</code> <code>{phone}</code> <code>{date}</code> <code>{time}</code> <code>{meet_link}</code> <code>{interviewers}</code> <code>{booking_id}</code> <code>{booking_url}</code> (посилання на анкету в адмінці). Опис бачить і вступник.</p></td></tr>
        </table>

        <h2 class="title">3. Google Sheets (дзеркало заявок)</h2>
        <table class="form-table" role="presentation">
            <tr><th>Синхронізація</th><td><?php $checkbox( 'enable_sheets', 'Вести таблицю заявок у Google Sheets' ); ?><p class="description">Кожна заявка — один рядок. Рядок оновлюється автоматично: нова заявка, перенос, скасування, нові оцінки й коментарі.</p></td></tr>
            <tr><th><label for="spreadsheet_id">Spreadsheet ID</label></th><td><?php $text( 'spreadsheet_id', 'text', 'large-text code' ); ?><p class="description">Частина посилання між <code>/d/</code> і <code>/edit</code>. Поділіться таблицею з <?php echo esc_html( UCU_Collegium_Google_Auth::acting_email() ?: 'сервісним акаунтом / скринькою' ); ?> з правом редагування.</p></td></tr>
            <tr><th><label for="sheet_name">Назва аркуша</label></th><td><?php $text( 'sheet_name' ); ?><p class="description">Якщо аркуша немає — його буде створено. Рекомендуємо окремий аркуш: повна синхронізація перезаписує його цілком.</p></td></tr>
            <tr><th>Підстраховка</th><td><?php $checkbox( 'sheets_hourly_sync', 'Щогодини повністю перезаписувати аркуш (на випадок ручних правок у таблиці)' ); ?></td></tr>
        </table>

        <h2 class="title">4. Оцінювання</h2>
        <table class="form-table" role="presentation">
            <tr><th><label for="admin_reviewers_required">Скільки людей з адміністрації оцінює анкету</label></th><td><?php $text( 'admin_reviewers_required', 'number', 'small-text', 'min="1" max="6"' ); ?><p class="description">Від 1 до 6. Рахується середнє арифметичне наявних оцінок — навіть якщо оцінили не всі (у списку видно «2/3»).</p></td></tr>
            <tr><th><label for="passing_score">Прохідний бал</label></th><td><?php $text( 'passing_score', 'text', 'small-text' ); ?><p class="description">Сумарний бал = автоматичний + середній адміністрації + куратор + студент-куратор. Залиште порожнім, щоб не показувати «прохідний / непрохідний».</p></td></tr>
            <tr><th><label for="default_slot_capacity">Місць у новому слоті</label></th><td><?php $text( 'default_slot_capacity', 'number', 'small-text', 'min="1" max="50"' ); ?><p class="description">Скільки вступників може записатися на один слот (за замовчуванням для нових слотів).</p></td></tr>
        </table>

        <h2 class="title">5. Листи й повідомлення</h2>
        <table class="form-table" role="presentation">
            <?php
            $fields = array(
                'admin_email'              => array( 'Email адміністратора (сповіщення про нові заявки)', 'email' ),
                'from_email'               => array( 'Від кого (email)', 'email' ),
                'from_name'                => array( 'Від кого (імʼя)', 'text' ),
                'user_subject'             => array( 'Тема листа вступнику', 'text' ),
                'admin_subject'            => array( 'Тема листа адміністратору', 'text' ),
                'success_message'          => array( 'Повідомлення після успішної заявки', 'text' ),
                'slot_unavailable_message' => array( 'Слот уже недоступний', 'text' ),
                'blocked_message'          => array( 'Анкету заблоковано відповідями', 'text' ),
                'generic_error_message'    => array( 'Загальна помилка', 'text' ),
            );
            foreach ( $fields as $key => $field ) :
                ?>
                <tr><th><label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $field[0] ); ?></label></th><td><?php $text( $key, $field[1], 'large-text' ); ?></td></tr>
            <?php endforeach; ?>
        </table>

        <?php submit_button( 'Зберегти налаштування' ); ?>
    </form>

    <?php if ( 'oauth' === $mode ) : ?>
        <div class="ucu-admin-panel">
            <h2>Підключення Google (OAuth)</h2>
            <?php if ( UCU_Collegium_Google_Auth::oauth_connected() ) : ?>
                <p>Підключено: <strong><?php echo esc_html( $oauth['email'] ?? '' ); ?></strong></p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ucu-inline-form">
                    <input type="hidden" name="action" value="ucu_collegium_oauth_disconnect">
                    <?php wp_nonce_field( 'ucu_collegium_oauth_disconnect' ); ?>
                    <button class="button" data-ucu-confirm="Відключити Google? Нові події не створюватимуться, доки не підключите знову.">Відключити</button>
                </form>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ucu-inline-form">
                <input type="hidden" name="action" value="ucu_collegium_oauth_start">
                <?php wp_nonce_field( 'ucu_collegium_oauth_start' ); ?>
                <button class="button button-primary"><?php echo UCU_Collegium_Google_Auth::oauth_connected() ? 'Підключити інший обліковий запис' : 'Підключити Google'; ?></button>
            </form>
            <p class="description">Увійдіть під скринькою Колегіуму, якій належить календар. Вона буде організатором подій.</p>
        </div>
    <?php endif; ?>

    <p>Шорткод форми: <code>[ucu_collegium_booking_form]</code></p>
</div>
