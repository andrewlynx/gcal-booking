<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * @var WP_User[] $team
 * @var int       $required
 */
$reviewers = array_filter(
    $team,
    static function ( $user ) {
        return $user->has_cap( UCU_Collegium_Roles::CAP_REVIEW );
    }
);
?>
<div class="wrap ucu-admin">
    <h1>Команда Колегіуму</h1>
    <p class="description">
        Доступ видається зареєстрованим користувачам сайту — їхня роль у WordPress не змінюється.<br>
        <strong>Адміністрація</strong> читає всі анкети і ставить оцінку адміністрації (зараз потрібно <?php echo (int) $required; ?> оцінки на анкету — змінюється в налаштуваннях).<br>
        <strong>Інтерв'юер</strong> (куратор / студент-куратор) бачить сторінку «Мої співбесіди», анкети студентів своїх слотів і ставить оцінку за співбесіду. Призначення на слоти — на сторінці «Слоти».
    </p>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="ucu_collegium_team_save">
        <?php wp_nonce_field( 'ucu_collegium_team_save' ); ?>

        <div class="ucu-admin-panel">
            <h2>Додати людину</h2>
            <p>
                <label>Email користувача сайту
                    <input type="email" name="new_email" class="regular-text" list="ucu-user-suggestions" autocomplete="off" placeholder="почніть вводити email або імʼя" data-ucu-user-search>
                </label>
                <datalist id="ucu-user-suggestions"></datalist>
            </p>
            <p>
                <label><input type="checkbox" name="new_review" value="1"> Адміністрація (оцінювання анкет)</label>
                &nbsp;&nbsp;
                <label><input type="checkbox" name="new_interview" value="1" checked> Інтерв'юер (куратор / студент-куратор)</label>
            </p>
            <?php submit_button( 'Додати', 'primary', '', false ); ?>
        </div>

        <h2>Поточна команда <span class="ucu-muted">(адміністрація: <?php echo (int) count( $reviewers ); ?>, потрібно оцінок на анкету: <?php echo (int) $required; ?>)</span></h2>
        <table class="widefat striped">
            <thead><tr><th>Людина</th><th>Роль на сайті</th><th>Адміністрація</th><th>Інтерв'юер</th><th>Слотів призначено</th><th>Прибрати з команди</th></tr></thead>
            <tbody>
            <?php if ( ! $team ) : ?>
                <tr><td colspan="6">Команду ще не додано. Адміністратори сайту мають усі права за замовчуванням.</td></tr>
            <?php endif; ?>
            <?php foreach ( $team as $user ) : ?>
                <?php $slots_count = count( ( new UCU_Collegium_Slot_Service() )->query_slots( array( 'user_id' => (int) $user->ID, 'upcoming' => true ) ) ); ?>
                <tr>
                    <td><strong><?php echo esc_html( UCU_Collegium_Roles::user_name( $user ) ); ?></strong><br><span class="ucu-muted"><?php echo esc_html( $user->user_email ); ?></span></td>
                    <td class="ucu-small"><?php echo esc_html( implode( ', ', array_map( 'translate_user_role', array_map( static function ( $role ) { return wp_roles()->roles[ $role ]['name'] ?? $role; }, $user->roles ) ) ) ); ?></td>
                    <td><input type="hidden" name="members[<?php echo (int) $user->ID; ?>][present]" value="1"><input type="checkbox" name="members[<?php echo (int) $user->ID; ?>][review]" value="1" <?php checked( $user->has_cap( UCU_Collegium_Roles::CAP_REVIEW ) ); ?>></td>
                    <td><input type="checkbox" name="members[<?php echo (int) $user->ID; ?>][interview]" value="1" <?php checked( $user->has_cap( UCU_Collegium_Roles::CAP_INTERVIEW ) ); ?>></td>
                    <td><?php echo (int) $slots_count; ?> <a class="ucu-small" href="<?php echo esc_url( admin_url( 'admin.php?page=ucu-collegium-booking-slots&person=' . (int) $user->ID ) ); ?>">переглянути</a></td>
                    <td><input type="checkbox" name="members[<?php echo (int) $user->ID; ?>][remove]" value="1"></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ( $team ) : ?>
            <?php submit_button( 'Зберегти зміни прав' ); ?>
        <?php endif; ?>
    </form>
</div>
