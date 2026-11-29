<?php
/**
 * مدیریت ویرایشگر، دسته‌های پیش‌فرض و متاباکس تخصصی اتاق وضعیت
 *
 * چرا این فایل لازم است؟
 * جداسازی کامل فرم ورود اطلاعات تاکتیکال/سناریوی بولتن‌ها و مقداردهی اولیه دسته‌های
 * `situation_category` از فایل ثبت متادیتای عمومی جهت خوانایی و نگهداری بهتر.
 *
 * مسئولیت:
 * ۱. ایجاد خودکار ۵ دسته پایه در تاکسونومی `situation_category` و نگاشت یک‌باره پست‌های قبلی.
 * ۲. رندر و ذخیره ایمن متاباکس درجه فوریت و فیلدهای سناریوخوانی آینده‌نگاری در ویرایشگر بولتن.
 *
 * @package Revayat_Companion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Revayat_Companion_Situation_Room_Admin {

	const SEED_OPTION = 'revayat_sr_category_seed_ver';
	const SEED_VER    = '1.0.0';

	/**
	 * دسته‌های پیش‌فرض صفحه اختصاصی اتاق وضعیت.
	 *
	 * @return array<string, string>
	 */
	public static function default_terms(): array {
		return array(
			'hero'       => 'ویترین و هیرو',
			'monitoring' => 'دیده‌بان',
			'foresight'  => 'آینده‌نگاری',
			'strategic'  => 'مطالعات راهبردی',
			'dossier'    => 'پرونده ویژه',
		);
	}

	/**
	 * مقداردهی یک‌باره دسته‌های پایه و نگاشت بولتن‌های قبلی فاقد دسته.
	 */
	public static function bootstrap(): void {
		if ( ! taxonomy_exists( 'situation_category' ) ) {
			return;
		}
		if ( self::SEED_VER === get_option( self::SEED_OPTION, '' ) ) {
			return;
		}

		$term_ids = array();
		foreach ( self::default_terms() as $slug => $name ) {
			$existing = get_term_by( 'slug', $slug, 'situation_category' );
			if ( $existing instanceof WP_Term ) {
				$term_ids[ $slug ] = (int) $existing->term_id;
				continue;
			}
			$created = wp_insert_term( $name, 'situation_category', array( 'slug' => $slug ) );
			if ( ! is_wp_error( $created ) && isset( $created['term_id'] ) ) {
				$term_ids[ $slug ] = (int) $created['term_id'];
			}
		}

		self::migrate_existing_bulletins( $term_ids );
		update_option( self::SEED_OPTION, self::SEED_VER, false );
		flush_rewrite_rules( false );
	}

	/**
	 * اتصال یک‌باره بولتن‌های موجودِ فاقد دسته به دسته متناظر بر اساس متای قبلی.
	 *
	 * @param array<string, int> $term_ids نگاشت اسلاگ به شناسه ترم.
	 */
	protected static function migrate_existing_bulletins( array $term_ids ): void {
		if ( empty( $term_ids ) ) {
			return;
		}

		$posts = get_posts(
			array(
				'post_type'        => 'situation_room',
				'post_status'      => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page'   => -1,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'suppress_filters' => true,
			)
		);

		$type_map = array(
			'دیده‌بان'        => 'monitoring',
			'دیده‌بان روندها' => 'monitoring',
			'monitoring'      => 'monitoring',
			'آینده‌نگاری'     => 'foresight',
			'مطالعات راهبردی' => 'strategic',
			'پرونده ویژه'     => 'dossier',
		);

		foreach ( $posts as $idx => $post_obj ) {
			if ( ! $post_obj instanceof WP_Post ) {
				continue;
			}
			$current_terms = wp_get_object_terms( $post_obj->ID, 'situation_category', array( 'fields' => 'ids' ) );
			if ( ! empty( $current_terms ) && ! is_wp_error( $current_terms ) ) {
				continue;
			}

			$assigned      = array();
			$bulletin_type = trim( (string) get_post_meta( $post_obj->ID, '_revayat_bulletin_type', true ) );
			if ( isset( $type_map[ $bulletin_type ], $term_ids[ $type_map[ $bulletin_type ] ] ) ) {
				$assigned[] = $term_ids[ $type_map[ $bulletin_type ] ];
			}
			if ( $idx < 6 && isset( $term_ids['hero'] ) ) {
				$assigned[] = $term_ids['hero'];
			}

			if ( ! empty( $assigned ) ) {
				wp_set_object_terms( $post_obj->ID, array_values( array_unique( $assigned ) ), 'situation_category', false );
			}
		}
	}

	/**
	 * ثبت متاباکس تنظیمات تخصصی بولتن اتاق وضعیت.
	 */
	public static function register_metabox(): void {
		add_meta_box(
			'revayat-situation-room-details',
			__( 'اطلاعات تخصصی و سناریوهای بولتن', 'revayat-companion' ),
			array( __CLASS__, 'render_metabox' ),
			'situation_room',
			'normal',
			'default'
		);
	}

	/**
	 * رندر فرم متاباکس بولتن در صفحه ویرایشگر.
	 *
	 * @param WP_Post $post آبجکت پست جاری.
	 */
	public static function render_metabox( WP_Post $post ): void {
		$urgency     = (string) get_post_meta( $post->ID, '_revayat_urgency_level', true );
		$horizon     = (string) get_post_meta( $post->ID, '_revayat_scenario_horizon', true );
		$baseline    = (string) get_post_meta( $post->ID, '_revayat_scenario_baseline', true );
		$alternative = (string) get_post_meta( $post->ID, '_revayat_scenario_alternative', true );

		wp_nonce_field( 'revayat_save_sr_details', 'revayat_sr_details_nonce' );
		?>
		<p class="description" style="margin-bottom: 12px;">
			<?php esc_html_e( 'برای تعیین بخش نمایش بولتن در صفحه اتاق وضعیت، از پنل «دسته‌بندی‌های اتاق وضعیت» در ستون کناری ویرایشگر دسته‌های مورد نظر را تیک بزنید.', 'revayat-companion' ); ?>
		</p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="revayat_sr_urgency_level"><?php esc_html_e( 'درجه فوریت بولتن', 'revayat-companion' ); ?></label>
				</th>
				<td>
					<select id="revayat_sr_urgency_level" name="revayat_sr_urgency_level" class="regular-text">
						<?php foreach ( array( 'عادی', 'فوری', 'آنی', 'بحرانی' ) as $option ) : ?>
							<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $urgency ?: 'عادی', $option ); ?>><?php echo esc_html( $option ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="revayat_sr_scenario_horizon"><?php esc_html_e( 'افق زمانی (آینده‌نگاری)', 'revayat-companion' ); ?></label>
				</th>
				<td>
					<input type="text" id="revayat_sr_scenario_horizon" name="revayat_sr_scenario_horizon" value="<?php echo esc_attr( $horizon ); ?>" class="regular-text" placeholder="مثال: افق ۶ ماهه • روابط چندجانبه">
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="revayat_sr_scenario_baseline"><?php esc_html_e( 'سناریوی مبنا (محتمل)', 'revayat-companion' ); ?></label>
				</th>
				<td>
					<textarea id="revayat_sr_scenario_baseline" name="revayat_sr_scenario_baseline" rows="3" class="large-text"><?php echo esc_textarea( $baseline ); ?></textarea>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="revayat_sr_scenario_alternative"><?php esc_html_e( 'سناریوی جایگزین', 'revayat-companion' ); ?></label>
				</th>
				<td>
					<textarea id="revayat_sr_scenario_alternative" name="revayat_sr_scenario_alternative" rows="3" class="large-text"><?php echo esc_textarea( $alternative ); ?></textarea>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * ذخیره ایمن مقادیر متاباکس بولتن.
	 *
	 * @param int     $post_id شناسه پست.
	 * @param WP_Post $post    آبجکت پست.
	 */
	public static function save( int $post_id, WP_Post $post ): void {
		if ( 'situation_room' !== $post->post_type
			|| wp_is_post_revision( $post_id )
			|| wp_is_post_autosave( $post_id )
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}

		$nonce = $_POST['revayat_sr_details_nonce'] ?? null;
		if ( ! is_string( $nonce )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $nonce ) ), 'revayat_save_sr_details' )
			|| ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$allowed_urgency = array( 'عادی', 'فوری', 'آنی', 'بحرانی' );
		$urgency         = isset( $_POST['revayat_sr_urgency_level'] ) ? sanitize_text_field( wp_unslash( $_POST['revayat_sr_urgency_level'] ) ) : 'عادی';
		if ( ! in_array( $urgency, $allowed_urgency, true ) ) {
			$urgency = 'عادی';
		}

		$horizon     = isset( $_POST['revayat_sr_scenario_horizon'] ) ? sanitize_text_field( wp_unslash( $_POST['revayat_sr_scenario_horizon'] ) ) : '';
		$baseline    = isset( $_POST['revayat_sr_scenario_baseline'] ) ? sanitize_textarea_field( wp_unslash( $_POST['revayat_sr_scenario_baseline'] ) ) : '';
		$alternative = isset( $_POST['revayat_sr_scenario_alternative'] ) ? sanitize_textarea_field( wp_unslash( $_POST['revayat_sr_scenario_alternative'] ) ) : '';

		update_post_meta( $post_id, '_revayat_urgency_level', $urgency );
		update_post_meta( $post_id, '_revayat_scenario_horizon', $horizon );
		update_post_meta( $post_id, '_revayat_scenario_baseline', $baseline );
		update_post_meta( $post_id, '_revayat_scenario_alternative', $alternative );
	}
}
