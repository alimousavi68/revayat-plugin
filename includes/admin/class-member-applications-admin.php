<?php
/** Review private applications without exposing them through the post editor or REST. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Revayat_Companion_Member_Applications_Admin {
	public static function menu() {
		if ( ! Revayat_Companion_Admin_Notifications::permitted() ) {
			return;
		}
		add_menu_page(
			'درخواست‌های اعضا',
			'درخواست‌های اعضا',
			'revayat_manage_approvals',
			'revayat-member-applications',
			array( __CLASS__, 'render' ),
			'dashicons-id-alt',
			26
		);
	}
	public static function settings() {
		register_setting( 'revayat_private_documents', 'revayat_private_storage_path', array( 'sanitize_callback' => array( __CLASS__, 'storage_path' ) ) );
		register_setting( 'revayat_private_documents', 'revayat_document_retention_days', array( 'sanitize_callback' => static function ( $n ) { return min( 365, absint( $n ) ); } ) );
		register_setting( 'revayat_private_documents', 'revayat_document_draft_days', array( 'sanitize_callback' => static function ( $n ) { return min( 90, absint( $n ) ); } ) );
	}
	public static function storage_path( $value ) {
		$value = sanitize_text_field( $value );
		if ( ! current_user_can( 'manage_options' ) ) { return get_option( 'revayat_private_storage_path', '' ); }
		$effective = defined( 'REVAYAT_PRIVATE_STORAGE_PATH' ) ? REVAYAT_PRIVATE_STORAGE_PATH : $value;
		$result = Revayat_Companion_Private_Documents::check_directory( $effective, true );
		if ( is_wp_error( $result ) ) { add_settings_error( 'revayat_private_documents', $result->get_error_code(), $result->get_error_message() ); }
		return $value;
	}
	public static function decide() {
		if ( ! Revayat_Companion_Admin_Notifications::permitted() ) { wp_die( 'دسترسی غیرمجاز', '', array( 'response' => 403 ) ); }
		check_admin_referer( 'rv_application_review' );
		$result = Revayat_Companion_Member_Applications::review( absint( $_POST['request_id'] ?? 0 ), sanitize_key( $_POST['decision'] ?? '' ), wp_unslash( $_POST['reason'] ?? '' ), absint( $_POST['version'] ?? 0 ), get_current_user_id() );
		if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', array( 'back_link' => true, 'response' => 409 ) ); }
		wp_safe_redirect( Revayat_Companion_Admin_Notifications::url( array( 'reviewed' => 1 ) ) ); exit;
	}
	public static function render() {
		if ( ! Revayat_Companion_Admin_Notifications::permitted() ) { return; }
		if ( ! empty( $_GET['settings'] ) ) { ?><div class="wrap rv-admin-center"><h1>تنظیمات مدارک خصوصی</h1><a href="<?php echo esc_url( Revayat_Companion_Admin_Notifications::url() ); ?>">بازگشت به درخواست‌ها</a>
		<?php if ( current_user_can( 'manage_options' ) ) : ?><h2>فعال‌سازی مدارک خصوصی</h2><?php settings_errors( 'revayat_private_documents' ); ?><p>تا تعیین هر دو مدت نگهداری و فضای امن خارج ریشه وب، دریافت مدارک بسته است. صفر یعنی هنوز تصمیم گرفته نشده؛ هیچ پیش‌فرضی به جای تصمیم شما ذخیره نمی‌شود.</p><p>هنگام ذخیره، ساخت پوشه امن با دسترسی محدود امتحان می‌شود. نمونه مسیر روی هاست: <code dir="ltr">/home/account/private-documents</code> در کنار <code dir="ltr">public_html</code>، نه داخل آن. پوشه را به وب‌سرور Alias نکنید.</p><?php if ( defined( 'REVAYAT_PRIVATE_STORAGE_PATH' ) ) : ?><p>مسیر با ثابت <code>REVAYAT_PRIVATE_STORAGE_PATH</code> تعیین شده است؛ تغییر این فیلد مسیر فعال را عوض نمی‌کند.</p><?php endif; ?><form action="options.php" method="post"><?php settings_fields( 'revayat_private_documents' ); ?><p><label>مسیر مطلق پوشه خصوصی خارج ریشه وب <input class="large-text" dir="ltr" name="revayat_private_storage_path" value="<?php echo esc_attr( get_option( 'revayat_private_storage_path', '' ) ); ?>"></label></p><p><label>نگهداری پیش‌نویس رهاشده (روز) <input type="number" min="0" max="90" name="revayat_document_draft_days" value="<?php echo esc_attr( get_option( 'revayat_document_draft_days', 0 ) ); ?>"></label></p><p><label>نگهداری پس از بسته‌شدن درخواست (روز) <input type="number" min="0" max="365" name="revayat_document_retention_days" value="<?php echo esc_attr( get_option( 'revayat_document_retention_days', 0 ) ); ?>"></label></p><?php submit_button(); ?></form><p><?php $issues = Revayat_Companion_Private_Documents::issues(); echo $issues ? 'دریافت مدارک غیرفعال است؛ علت:' : 'دریافت مدارک فعال است.'; ?></p><?php if ( $issues ) : ?><ul><?php foreach ( $issues as $issue ) : ?><li><?php echo esc_html( $issue ); ?></li><?php endforeach; ?></ul><?php endif; ?><p></p><?php endif; ?></div><?php return; }
		if ( ! empty( $_GET['legacy_user'] ) ) { Revayat_Companion_Admin_Notifications::legacy_detail( absint( $_GET['legacy_user'] ), sanitize_key( wp_unslash( $_GET['type'] ?? '' ) ) ); return; }
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$filter = sanitize_key( wp_unslash( $_GET['state'] ?? 'pending' ) );
		$type_filter = sanitize_key( wp_unslash( $_GET['type'] ?? 'all' ) );
		$is_service_editor = class_exists( 'Revayat_Companion_Editorial_Access' ) && Revayat_Companion_Editorial_Access::is_service_editor();
		if ( $is_service_editor ) {
			$type_filter = 'analyst';
		} elseif ( ! in_array( $type_filter, array( 'all', 'analyst', 'situation' ), true ) ) {
			$type_filter = 'all';
		}
		if ( ! isset( Revayat_Companion_Member_Applications::labels()[ $filter ] ) && 'all' !== $filter ) { $filter = 'pending'; }
		$unread = ! empty( $_GET['unread'] );
		$detail = absint( $_GET['request_id'] ?? 0 ); $has_legacy = false;
		$period = in_array( absint( $_GET['days'] ?? 0 ), array( 7, 30 ), true ) ? absint( $_GET['days'] ) : 0;
		$args = array( 'post_type' => 'rv_application', 'post_status' => 'private', 'posts_per_page' => 15, 'paged' => $page, 'orderby' => 'ID', 'order' => 'pending' === $filter ? 'ASC' : 'DESC', 'meta_query' => array(), 'rv_action_queue' => true, 'rv_action_days' => $period );
		if ( 'all' !== $filter ) { $args['meta_query'][] = array( 'key' => '_rv_state', 'value' => $filter ); }
		if ( 'all' !== $type_filter ) { $args['meta_query'][] = array( 'key' => '_rv_type', 'value' => $type_filter ); }
		if ( $is_service_editor ) {
			$svc_ids = Revayat_Companion_Editorial_Access::user_service_ids();
			$args['meta_query'][] = array( 'relation' => 'OR', array( 'key' => '_rv_service_id', 'value' => $svc_ids ?: array( 0 ), 'compare' => 'IN' ), array( 'key' => '_rv_service_id', 'compare' => 'NOT EXISTS' ), array( 'key' => '_rv_service_id', 'value' => '0' ) );
		}
		if ( $unread ) { $args['post__in'] = Revayat_Companion_Admin_Notifications::unread_ids() ?: array( 0 ); }
		if ( $detail ) { $args['post__in'] = array( $detail ); $args['meta_query'] = array(); $args['paged'] = 1; $args['rv_action_days'] = 0; }
		$query = new WP_Query( $args ); ?>
		<div class="wrap rv-admin-center"><h1>مرکز درخواست‌ها</h1><?php if ( current_user_can( 'manage_options' ) ) : ?><a class="rv-settings-link" href="<?php echo esc_url( Revayat_Companion_Admin_Notifications::url( array( 'settings' => 1 ) ) ); ?>">تنظیمات مدارک خصوصی</a><?php endif; ?><?php if ( ! empty( $_GET['reviewed'] ) ) : ?><div class="notice notice-success"><p>تصمیم ثبت شد؛ شمارنده درخواست‌های در انتظار بررسی به‌روز شد.</p></div><?php endif; ?><?php $summary = Revayat_Companion_Admin_Notifications::snapshot(); ?>
        <div class="rv-center-stats"><?php foreach ( array( 'pending' => 'نیازمند بررسی', 'unread' => 'خوانده‌نشده', 'analyst' => 'تحلیلگری', 'situation' => 'اتاق وضعیت' ) as $key => $label ) : $link_args = 'unread' === $key ? array( 'unread' => 1 ) : ( in_array( $key, array( 'analyst', 'situation' ), true ) ? array( 'type' => $key ) : array() ); ?><a href="<?php echo esc_url( Revayat_Companion_Admin_Notifications::url( $link_args ) ); ?>"><strong data-rv-stat="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( number_format_i18n( $summary[$key] ) ); ?></strong><span><?php echo esc_html( $label ); ?></span></a><?php endforeach; ?></div>
        <p class="description">عدد زنگ: خوانده‌نشده‌ها · عدد منوی درخواست‌ها: منتظر بررسی‌ها</p>
		<form class="rv-request-filters" method="get"><input type="hidden" name="page" value="revayat-member-applications">
		<label>نوع درخواست <select name="type"><?php foreach ( array( 'all' => 'همه انواع', 'analyst' => 'تحلیلگری', 'situation' => 'اتاق وضعیت' ) as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $type_filter, $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
		<label>وضعیت <select name="state"><option value="all" <?php selected( $filter, 'all' ); ?>>همه وضعیت‌ها</option><?php foreach ( Revayat_Companion_Member_Applications::labels() as $key => $label ) : if ( 'none' === $key ) { continue; } ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filter, $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
		<label>زمان ارسال <select name="days"><?php foreach ( array( 0 => 'همه زمان‌ها', 7 => '۷ روز اخیر', 30 => '۳۰ روز اخیر' ) as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $period, $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
		<label class="rv-unread-filter"><span><input type="checkbox" name="unread" value="1" <?php checked( $unread ); ?>> فقط خوانده‌نشده</span></label><button class="button button-primary">اعمال فیلتر</button><a class="button" href="<?php echo esc_url( Revayat_Companion_Admin_Notifications::url() ); ?>">پاک‌کردن فیلترها</a></form>
		<?php if ( ! $detail ) : ?><div data-rv-center-list><?php endif; ?>
		<?php if ( ! $detail ) : ?><div class="rv-requests-scroll"><table class="widefat striped rv-requests-table"><thead><tr><th>متقاضی</th><th>نوع درخواست</th><th>وضعیت</th><th>زمان ارسال</th><th>اقدام</th></tr></thead><tbody>
		<?php foreach ( $query->posts as $row ) : $payload = (array) get_post_meta( $row->ID, '_rv_payload', true ); $row_state = Revayat_Companion_Member_Applications::state( $row ); $row_type = get_post_meta( $row->ID, '_rv_type', true ); $at = (int) get_post_meta( $row->ID, '_rv_submitted_at', true ) ?: strtotime( $row->post_date_gmt . ' UTC' ); $new = 'pending' === $row_state && (int) get_user_meta( get_current_user_id(), '_rv_admin_read_' . $row->ID, true ) < max( 1, (int) get_post_meta( $row->ID, '_rv_version', true ) ); ?>
		<tr><td><?php echo esc_html( $payload['full_name'] ?? $row->post_author ); ?><?php if ( $new ) : ?> <strong>· جدید</strong><?php endif; ?></td><td><?php echo 'analyst' === $row_type ? 'تحلیلگری' : 'اتاق وضعیت'; ?></td><td><?php echo esc_html( Revayat_Companion_Member_Applications::labels()[ $row_state ] ); ?></td><td><?php echo esc_html( wp_date( 'Y/m/d H:i', $at ) ); ?></td><td><a class="button" href="<?php echo esc_url( Revayat_Companion_Admin_Notifications::url( array( 'request_id' => $row->ID, 'state' => 'all' ) ) ); ?>">بررسی درخواست</a></td></tr>
		<?php endforeach; ?><?php $has_legacy = Revayat_Companion_Admin_Notifications::legacy_list( $type_filter, $unread, $filter, $period ); ?></tbody></table></div><?php endif; ?>
		<?php if ( ! $query->posts && ! $has_legacy ) : ?><p>درخواستی در این وضعیت وجود ندارد.</p><?php endif; ?>
		<?php if ( ! $detail ) { echo wp_kses_post( paginate_links( array( 'total' => $query->max_num_pages, 'current' => $page ) ) ); echo '</div>'; } ?>
		<?php foreach ( $detail ? $query->posts : array() as $post ) : if ( class_exists( 'Revayat_Companion_Editorial_Access' ) && ! Revayat_Companion_Editorial_Access::can_access_application( get_current_user_id(), $post ) ) { echo '<p class="notice notice-error">این درخواست خارج از سرویس‌های مجاز شماست.</p>'; continue; } $data = (array) get_post_meta( $post->ID, '_rv_payload', true ); $state = Revayat_Companion_Member_Applications::state( $post ); $type = get_post_meta( $post->ID, '_rv_type', true ); ?>
		<hr><section class="rv-request-detail" data-rv-request-detail="<?php echo esc_attr( $post->ID ); ?>" data-rv-version="<?php echo esc_attr( get_post_meta( $post->ID, '_rv_version', true ) ); ?>"><h2><?php echo esc_html( ( 'analyst' === $type ? 'تحلیلگری' : 'اتاق وضعیت' ) . ' — ' . ( $data['full_name'] ?? $post->post_author ) ); ?></h2><p><?php echo esc_html( Revayat_Companion_Member_Applications::labels()[ $state ] ); ?></p><dl><?php foreach ( $data as $key => $value ) : if ( ! $value ) { continue; } if ( 'service_id' === $key ) { $term = get_term( (int) $value, 'category' ); $value = $term && ! is_wp_error( $term ) ? $term->name : ''; if ( ! $value ) { continue; } } ?><dt><strong><?php echo esc_html( array( 'full_name' => 'نام کامل', 'role_title' => 'سمت', 'organization' => 'سازمان', 'expertise' => 'تخصص', 'bio' => 'معرفی', 'sample_url' => 'نمونه تحلیل', 'reason' => 'دلیل درخواست', 'service_id' => 'سرویس مرتبط' )[ $key ] ?? $key ); ?></strong></dt><dd><?php echo esc_html( $value ); ?></dd><?php endforeach; ?></dl>
		<?php if ( 'situation' === $type && function_exists( 'sodium_crypto_secretbox_open' ) ) : $national = Revayat_Companion_Private_Documents::decrypt( get_post_meta( $post->ID, '_rv_national_id', true ) ); ?><p>کد ملی: <bdi><?php echo esc_html( $national ?: 'حذف شده / ثبت نشده' ); ?></bdi></p><?php endif; ?>
		<?php foreach ( (array) get_post_meta( $post->ID, '_rv_documents', true ) as $field => $token ) : if ( ! $token ) { continue; } ?><p><a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'revayat_private_document', 'request_id' => $post->ID, 'field' => $field ), admin_url( 'admin-post.php' ) ), 'rv_document_' . $post->ID . '_' . $field ) ); ?>"><?php echo 'portrait' === $field ? 'دریافت عکس پرسنلی' : 'دریافت کارت ملی'; ?></a></p><?php endforeach; ?>
		<details><summary>تاریخچه بررسی</summary><ul><?php foreach ( get_post_meta( $post->ID, '_rv_history', false ) as $event ) : ?><li><?php echo esc_html( $event['at'] . ' — ' . ( Revayat_Companion_Member_Applications::labels()[ $event['to'] ] ?? $event['to'] ) . ' — ' . $event['reason'] ); ?></li><?php endforeach; ?></ul></details>
		<?php if ( (int) $post->post_author !== get_current_user_id() && in_array( $state, array( 'pending', 'approved' ), true ) ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'rv_application_review' ); ?><input type="hidden" name="action" value="revayat_application_review"><input type="hidden" name="request_id" value="<?php echo esc_attr( $post->ID ); ?>"><input type="hidden" name="version" value="<?php echo esc_attr( get_post_meta( $post->ID, '_rv_version', true ) ); ?>"><p><label>دلیل تصمیم / توضیح قابل مشاهده متقاضی<br><textarea name="reason" rows="3" cols="70" maxlength="1000"></textarea></label></p><select name="decision"><?php foreach ( 'approved' === $state ? array( 'revoked' => 'لغو دسترسی' ) : array( 'approved' => 'تأیید', 'needs_changes' => 'درخواست اصلاح', 'rejected' => 'رد' ) as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select> <button class="button button-primary">ثبت تصمیم</button></form><?php endif; ?></section>
		<?php endforeach; ?>
		</div><?php
	}
}
