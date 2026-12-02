<?php
/**
 * مدیریت جامع نظام ۷ سطحی دسترسی و ایزوله‌سازی سرویس‌ها/حوزه‌ها
 *
 * مسئولیت:
 * ۱. تعریف و همگام‌سازی یکپارچه نقش‌ها: مدیرکل (administrator)، سردبیر (chief_editor)،
 *    دبیر سرویس (service_editor)، خبرنگار (reporter)، تحلیلگر (analyst)، عضو پایه (subscriber)
 *    و دسترسی افزایشی خواننده اتاق وضعیت (revayat_read_situation_room).
 * ۲. پاک‌سازی و مهاجرت امن نقش‌های قدیمی/زائد (voter، vip_subscriber) و مخفی‌سازی نقش‌های پیش‌فرض غیرمرتبط.
 * ۳. تخصیص چندسرویسه (category) و حوزه‌های شبکه تحلیلگران (analyst_field / همه حوزه‌ها) در پروفایل کاربر.
 * ۴. اعمال ایزوله‌سازی در پیشخوان وردپرس، REST API، دیدگاه‌ها، رسانه‌ها و کارتابل درخواست‌ها بدون حلقه بازگشتی.
 *
 * @package RevayatCompanion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Revayat_Companion_Editorial_Access {
	const ROLES_VERSION             = '2.0.0';
	const META_SERVICES             = '_rv_assigned_services';
	const META_ANALYST_FIELDS       = '_rv_assigned_analyst_fields';
	const META_ALL_ANALYST_FIELDS   = '_rv_all_analyst_fields';

	private static $filtering_terms        = false;
	private static $service_ids_cache      = array();
	private static $analyst_fields_cache   = array();

	/**
	 * ثبت هوک‌های کنترل دسترسی تحریریه، سرویس‌ها و نقش‌ها.
	 */
	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'maybe_sync_roles' ), 2 );
		add_filter( 'user_has_cap', array( __CLASS__, 'ensure_admin_caps' ), 10, 4 );
		add_action( 'set_user_role', array( __CLASS__, 'sync_analyst_profile_on_role' ), 20, 2 );
		add_action( 'add_user_role', array( __CLASS__, 'sync_analyst_profile_on_role' ), 20, 2 );

		// پروفایل کاربر برای تخصیص سرویس‌ها، حوزه‌ها و دسترسی اتاق وضعیت (فقط مدیر کل)
		add_action( 'show_user_profile', array( __CLASS__, 'render_user_services_field' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_user_services_field' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_user_services_field' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user_services_field' ) );
		add_filter( 'editable_roles', array( __CLASS__, 'filter_editable_roles' ) );

		// ایزوله‌سازی محتوا، دسته‌بندی‌ها، دیدگاه‌ها، رسانه و قابلیت‌ها
		add_action( 'pre_get_posts', array( __CLASS__, 'scope_admin_posts_query' ), 20 );
		add_filter( 'comments_clauses', array( __CLASS__, 'scope_admin_comments_clauses' ), 20, 2 );
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'scope_media_library_query' ), 20 );
		add_filter( 'map_meta_cap', array( __CLASS__, 'enforce_service_meta_caps' ), 20, 4 );
		add_filter( 'get_terms_args', array( __CLASS__, 'scope_category_terms_args' ), 20, 2 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'enforce_post_data_on_save' ), 20, 2 );
		add_action( 'set_object_terms', array( __CLASS__, 'enforce_assigned_services_on_terms' ), 20, 6 );

		// کنترل در REST API (گوتنبرگ)
		add_filter( 'rest_post_query', array( __CLASS__, 'scope_rest_post_query' ), 20, 2 );
		add_filter( 'rest_analyst_post_query', array( __CLASS__, 'scope_rest_analyst_post_query' ), 20, 2 );
		add_filter( 'rest_category_query', array( __CLASS__, 'scope_rest_category_query' ), 20, 2 );
		add_filter( 'rest_analyst_field_query', array( __CLASS__, 'scope_rest_analyst_field_query' ), 20, 2 );

		// پاک‌سازی منوهای اضافی پیشخوان و اعلان نبود سرویس
		add_action( 'admin_menu', array( __CLASS__, 'prune_admin_menus' ), 999 );
		add_action( 'admin_notices', array( __CLASS__, 'render_missing_service_notice' ) );
	}

	/**
	 * اجرای ایمن عملیات تاکسونومی بدون تحریک بازگشتی get_terms_args.
	 *
	 * @param callable $callback عملیات مورد نظر.
	 * @return mixed
	 */
	private static function run_unfiltered_terms( callable $callback ) {
		$prev                  = self::$filtering_terms;
		self::$filtering_terms = true;
		try {
			return $callback();
		} finally {
			self::$filtering_terms = $prev;
		}
	}

	/**
	 * فهرست قابلیت‌های اختصاصی یادداشت‌های تحلیلی (analyst_post).
	 *
	 * @return array<int, string>
	 */
	public static function analyst_post_caps(): array {
		return array(
			'edit_analyst_posts',
			'edit_others_analyst_posts',
			'edit_published_analyst_posts',
			'edit_private_analyst_posts',
			'publish_analyst_posts',
			'read_private_analyst_posts',
			'delete_analyst_posts',
			'delete_others_analyst_posts',
			'delete_published_analyst_posts',
			'delete_private_analyst_posts',
		);
	}

	/**
	 * همگام‌سازی خودکار نقش‌ها و مهاجرت نقش‌های قدیمی در صورت تغییر نسخه.
	 */
	public static function maybe_sync_roles() {
		if ( self::ROLES_VERSION !== get_option( 'revayat_editorial_roles_ver', '' ) ) {
			self::sync_roles();
			self::migrate_legacy_roles();
			update_option( 'revayat_editorial_roles_ver', self::ROLES_VERSION, false );
		}
	}

	/**
	 * ثبت و به‌روزرسانی دقیق قابلیت‌های نظام ۷ سطحی.
	 */
	public static function sync_roles() {
		$admin_custom_caps = array_merge(
			array(
				'revayat_manage_approvals',
				'revayat_submit_analyst_post',
				'revayat_rate_analyst_post',
				'revayat_manage_pins',
				'revayat_read_situation_room',
				'revayat_manage_editorial_sections',
				'revayat_feature_analyst_homepage',
			),
			self::analyst_post_caps()
		);

		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( $admin_custom_caps as $cap ) {
				$admin->add_cap( $cap );
			}
		}

		$chief_caps = array(
			'read'                              => true,
			'upload_files'                      => true,
			'edit_posts'                        => true,
			'edit_others_posts'                 => true,
			'edit_published_posts'              => true,
			'edit_private_posts'                => true,
			'publish_posts'                     => true,
			'delete_posts'                      => true,
			'delete_others_posts'               => true,
			'delete_published_posts'            => true,
			'delete_private_posts'              => true,
			'read_private_posts'                => true,
			'edit_pages'                        => true,
			'edit_others_pages'                 => true,
			'edit_published_pages'              => true,
			'edit_private_pages'                => true,
			'publish_pages'                     => true,
			'delete_pages'                      => true,
			'delete_others_pages'               => true,
			'delete_published_pages'            => true,
			'delete_private_pages'              => true,
			'read_private_pages'                => true,
			'manage_categories'                 => true,
			'moderate_comments'                 => true,
			'edit_theme_options'                => true,
			'revayat_manage_editorial_sections' => true,
			'revayat_manage_approvals'          => true,
			'revayat_submit_analyst_post'       => true,
			'revayat_rate_analyst_post'         => true,
			'revayat_manage_pins'               => true,
			'revayat_feature_analyst_homepage'  => true,
			'revayat_read_situation_room'       => true,
		);
		foreach ( self::analyst_post_caps() as $cap ) {
			$chief_caps[ $cap ] = true;
		}

		$service_editor_caps = array(
			'read'                             => true,
			'upload_files'                     => true,
			'edit_posts'                       => true,
			'edit_others_posts'                => true,
			'edit_published_posts'             => true,
			'publish_posts'                    => true,
			'delete_posts'                     => true,
			'delete_published_posts'           => true,
			'manage_categories'                => true,
			'moderate_comments'                => true,
			'revayat_manage_approvals'         => true,
			'revayat_feature_analyst_homepage' => true,
			'revayat_rate_analyst_post'        => true,
			'edit_analyst_posts'               => true,
			'edit_others_analyst_posts'        => true,
			'edit_published_analyst_posts'     => true,
			'publish_analyst_posts'            => true,
			'delete_analyst_posts'             => true,
			'delete_published_analyst_posts'   => true,
		);

		$reporter_caps = array(
			'read'                      => true,
			'upload_files'              => true,
			'edit_posts'                => true,
			'delete_posts'              => true,
			'revayat_rate_analyst_post' => true,
		);

		$analyst_caps = array(
			'read'                        => true,
			'revayat_submit_analyst_post' => true,
			'revayat_rate_analyst_post'   => true,
		);

		self::upsert_role( 'chief_editor', 'سردبیر', $chief_caps );
		self::upsert_role( 'service_editor', 'دبیر سرویس', $service_editor_caps );
		self::upsert_role( 'reporter', 'خبرنگار', $reporter_caps );
		self::upsert_role( 'analyst', 'تحلیلگر', $analyst_caps );

		$subscriber = get_role( 'subscriber' );
		if ( $subscriber ) {
			$subscriber->add_cap( 'read' );
			$subscriber->add_cap( 'revayat_rate_analyst_post' );
		}
	}

	/**
	 * مهاجرت ایمن کاربران دارای نقش‌های منسوخ (voter، vip_subscriber) و حذف آن نقش‌ها.
	 */
	private static function migrate_legacy_roles() {
		$vips = get_users( array( 'role' => 'vip_subscriber', 'fields' => 'all' ) );
		foreach ( $vips as $user ) {
			if ( ! $user instanceof WP_User ) {
				continue;
			}
			$user->add_cap( 'revayat_read_situation_room', true );
			$user->add_cap( 'revayat_rate_analyst_post', true );
			$current_status = get_user_meta( $user->ID, '_revayat_special_access_status', true );
			if ( ! in_array( $current_status, array( 'rejected', 'revoked' ), true ) ) {
				update_user_meta( $user->ID, '_revayat_special_access_status', 'approved' );
			}
			$user->remove_role( 'vip_subscriber' );
			if ( empty( $user->roles ) ) {
				$user->add_role( 'subscriber' );
			}
		}

		$voters = get_users( array( 'role' => 'voter', 'fields' => 'all' ) );
		foreach ( $voters as $user ) {
			if ( ! $user instanceof WP_User ) {
				continue;
			}
			$user->remove_role( 'voter' );
			if ( empty( $user->roles ) ) {
				$user->add_role( 'subscriber' );
			}
		}

		remove_role( 'vip_subscriber' );
		remove_role( 'voter' );
	}

	/**
	 * ایجاد یا بازنشانی قابلیت‌های یک نقش.
	 */
	private static function upsert_role( string $slug, string $label, array $caps ) {
		remove_role( $slug );
		add_role( $slug, $label, $caps );
	}

	/**
	 * تضمین دسترسی مدیرکل به تمام قابلیت‌های سفارشی در تمام درخواست‌ها.
	 */
	public static function ensure_admin_caps( $allcaps, $caps, $args, $user ) {
		if ( ! empty( $allcaps['manage_options'] ) || ( $user instanceof WP_User && in_array( 'administrator', (array) $user->roles, true ) ) ) {
			$needed = array_merge(
				array(
					'revayat_manage_approvals',
					'revayat_submit_analyst_post',
					'revayat_rate_analyst_post',
					'revayat_manage_pins',
					'revayat_read_situation_room',
					'revayat_manage_editorial_sections',
					'revayat_feature_analyst_homepage',
				),
				self::analyst_post_caps()
			);
			foreach ( $needed as $cap ) {
				$allcaps[ $cap ] = true;
			}
		}
		return $allcaps;
	}

	/**
	 * هنگام انتساب مستقیم نقش «تحلیلگر» در پیشخوان، پروفایل شخص متناظر را نیز آماده کند.
	 */
	public static function sync_analyst_profile_on_role( $user_id, $role ) {
		if ( 'analyst' === $role && class_exists( 'Revayat_Companion_User_Portal' ) ) {
			Revayat_Companion_User_Portal::ensure_person_profile( absint( $user_id ) );
		}
	}

	/**
	 * بررسی مدیر کل (مدیر مسئول) بدون فراخوانی بازگشتی map_meta_cap.
	 */
	public static function is_admin_manager( int $user_id = 0 ): bool {
		$user_id = $user_id ?: get_current_user_id();
		$user    = $user_id > 0 ? get_userdata( $user_id ) : null;
		if ( ! $user ) {
			return false;
		}
		$roles = (array) $user->roles;
		return in_array( 'administrator', $roles, true ) || ! empty( $user->allcaps['manage_options'] );
	}

	/**
	 * بررسی نقش سردبیر.
	 */
	public static function is_chief_editor( int $user_id = 0 ): bool {
		$user_id = $user_id ?: get_current_user_id();
		$user    = $user_id > 0 ? get_userdata( $user_id ) : null;
		if ( ! $user || self::is_admin_manager( $user->ID ) ) {
			return false;
		}
		return in_array( 'chief_editor', (array) $user->roles, true );
	}

	/**
	 * بررسی نقش دبیر سرویس (در صورت نداشتن نقش بالاتر).
	 */
	public static function is_service_editor( int $user_id = 0 ): bool {
		$user_id = $user_id ?: get_current_user_id();
		$user    = $user_id > 0 ? get_userdata( $user_id ) : null;
		if ( ! $user || self::is_admin_manager( $user->ID ) ) {
			return false;
		}
		$roles = (array) $user->roles;
		return ! in_array( 'chief_editor', $roles, true ) && in_array( 'service_editor', $roles, true );
	}

	/**
	 * بررسی نقش خبرنگار (در صورت نداشتن نقش بالاتر).
	 */
	public static function is_reporter( int $user_id = 0 ): bool {
		$user_id = $user_id ?: get_current_user_id();
		$user    = $user_id > 0 ? get_userdata( $user_id ) : null;
		if ( ! $user || self::is_admin_manager( $user->ID ) ) {
			return false;
		}
		$roles = (array) $user->roles;
		return ! in_array( 'chief_editor', $roles, true )
			&& ! in_array( 'service_editor', $roles, true )
			&& in_array( 'reporter', $roles, true );
	}

	/**
	 * آیا کاربر محدود به سرویس(های) تعیین‌شده است؟
	 */
	public static function is_service_scoped( int $user_id = 0 ): bool {
		return self::is_service_editor( $user_id ) || self::is_reporter( $user_id );
	}

	/**
	 * برچسب فارسی سطح دسترسی اصلی کاربر برای نمایش در داشبورد و رابط کاربری.
	 */
	public static function get_user_role_label( int $user_id = 0 ): string {
		$user_id = $user_id ?: get_current_user_id();
		if ( self::is_admin_manager( $user_id ) ) {
			return 'مدیرکل';
		}
		if ( self::is_chief_editor( $user_id ) ) {
			return 'سردبیر';
		}
		if ( self::is_service_editor( $user_id ) ) {
			return 'دبیر سرویس';
		}
		if ( self::is_reporter( $user_id ) ) {
			return 'خبرنگار';
		}
		$parts = array();
		if ( user_can( $user_id, 'revayat_submit_analyst_post' ) ) {
			$parts[] = 'تحلیلگر';
		}
		if ( class_exists( 'Revayat_Companion_Member_Policy' ) && Revayat_Companion_Member_Policy::can_read_room( $user_id ) ) {
			$parts[] = 'عضو اتاق وضعیت';
		}
		return $parts ? implode( ' · ', $parts ) : 'عضو پایه';
	}

	/**
	 * دریافت لیست شناسه‌های سرویس‌های خبری مجاز (category term IDs) برای کاربر.
	 *
	 * @return array<int, int>
	 */
	public static function user_service_ids( int $user_id = 0 ): array {
		$user_id = $user_id ?: get_current_user_id();
		if ( $user_id <= 0 ) {
			return array();
		}
		if ( isset( self::$service_ids_cache[ $user_id ] ) ) {
			return self::$service_ids_cache[ $user_id ];
		}

		$raw = get_user_meta( $user_id, self::META_SERVICES, true );
		if ( ! is_array( $raw ) ) {
			self::$service_ids_cache[ $user_id ] = array();
			return array();
		}

		$ids      = array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) );
		$verified = self::run_unfiltered_terms(
			static function () use ( $ids ) {
				return array_values(
					array_filter(
						$ids,
						static function ( $term_id ) {
							return (bool) term_exists( $term_id, 'category' );
						}
					)
				);
			}
		);
		self::$service_ids_cache[ $user_id ] = $verified;
		return $verified;
	}

	/**
	 * آیا دبیر سرویس به تمام حوزه‌های شبکه تحلیلگران دسترسی دارد؟
	 */
	public static function has_all_analyst_fields( int $user_id = 0 ): bool {
		$user_id = $user_id ?: get_current_user_id();
		if ( self::is_admin_manager( $user_id ) || self::is_chief_editor( $user_id ) ) {
			return true;
		}
		return self::is_service_editor( $user_id ) && '1' === (string) get_user_meta( $user_id, self::META_ALL_ANALYST_FIELDS, true );
	}

	/**
	 * دریافت لیست حوزه‌های تخصصی شبکه تحلیلگران مجاز برای دبیر سرویس.
	 *
	 * @return array<int, int>
	 */
	public static function user_analyst_field_ids( int $user_id = 0 ): array {
		$user_id = $user_id ?: get_current_user_id();
		if ( $user_id <= 0 || ! taxonomy_exists( 'analyst_field' ) ) {
			return array();
		}
		if ( isset( self::$analyst_fields_cache[ $user_id ] ) ) {
			return self::$analyst_fields_cache[ $user_id ];
		}

		$raw = get_user_meta( $user_id, self::META_ANALYST_FIELDS, true );
		if ( ! is_array( $raw ) ) {
			self::$analyst_fields_cache[ $user_id ] = array();
			return array();
		}

		$ids      = array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) );
		$verified = self::run_unfiltered_terms(
			static function () use ( $ids ) {
				return array_values(
					array_filter(
						$ids,
						static function ( $term_id ) {
							return (bool) term_exists( $term_id, 'analyst_field' );
						}
					)
				);
			}
		);
		self::$analyst_fields_cache[ $user_id ] = $verified;
		return $verified;
	}

	/**
	 * آیا دبیر سرویس حداقل به یک حوزه تحلیلگری دسترسی دارد؟
	 */
	public static function has_any_analyst_scope( int $user_id = 0 ): bool {
		$user_id = $user_id ?: get_current_user_id();
		return self::has_all_analyst_fields( $user_id ) || ! empty( self::user_analyst_field_ids( $user_id ) );
	}

	/**
	 * بررسی مجوز دسترسی به صف تأیید درخواست‌های عضویت.
	 */
	public static function can_review_approvals( int $user_id = 0 ): bool {
		$user_id = $user_id ?: get_current_user_id();
		$user    = $user_id > 0 ? get_userdata( $user_id ) : null;
		if ( ! $user || ! Revayat_Companion_Member_Policy::active( $user->ID ) ) {
			return false;
		}
		if ( self::is_admin_manager( $user->ID ) || self::is_chief_editor( $user->ID ) ) {
			return user_can( $user, 'revayat_manage_approvals' );
		}
		if ( self::is_service_editor( $user->ID ) && user_can( $user, 'revayat_manage_approvals' ) ) {
			return ! empty( self::user_service_ids( $user->ID ) ) || self::has_any_analyst_scope( $user->ID );
		}
		return false;
	}

	/**
	 * بررسی مجوز دسترسی به درخواست عضویت مشخص (اتاق وضعیت فقط مدیرکل/سردبیر؛ تحلیلگری با فیلتر سرویس دبیر).
	 */
	public static function can_access_application( int $user_id, $application_post ): bool {
		if ( ! self::can_review_approvals( $user_id ) ) {
			return false;
		}
		if ( self::is_admin_manager( $user_id ) || self::is_chief_editor( $user_id ) ) {
			return true;
		}
		$post = get_post( $application_post );
		if ( ! $post || 'rv_application' !== $post->post_type ) {
			return false;
		}
		$type = (string) get_post_meta( $post->ID, '_rv_type', true );
		// درخواست‌های اتاق وضعیت حاوی مدارک محرمانه (کد ملی/کارت ملی) فقط برای مدیرکل و سردبیر مجاز است.
		if ( 'situation' === $type ) {
			return false;
		}
		$services       = self::user_service_ids( $user_id );
		$app_service_id = (int) get_post_meta( $post->ID, '_rv_service_id', true );
		if ( $app_service_id > 0 ) {
			return in_array( $app_service_id, $services, true );
		}
		return ! empty( $services ) || self::has_any_analyst_scope( $user_id );
	}

	/**
	 * دریافت تمام سرویس‌های دسته‌بندی (به‌جز دسته پیش‌فرض uncategorized).
	 *
	 * @return array<int, WP_Term>
	 */
	public static function available_services(): array {
		$terms = self::run_unfiltered_terms(
			static function () {
				return get_terms(
					array(
						'taxonomy'   => 'category',
						'hide_empty' => false,
						'orderby'    => 'name',
						'order'      => 'ASC',
					)
				);
			}
		);
		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return array();
		}
		return array_values(
			array_filter(
				$terms,
				static function ( $term ) {
					return 'uncategorized' !== $term->slug;
				}
			)
		);
	}

	/**
	 * دریافت تمام حوزه‌های تخصصی شبکه تحلیلگران.
	 *
	 * @return array<int, WP_Term>
	 */
	public static function available_analyst_fields(): array {
		if ( ! taxonomy_exists( 'analyst_field' ) ) {
			return array();
		}
		$terms = self::run_unfiltered_terms(
			static function () {
				return get_terms(
					array(
						'taxonomy'   => 'analyst_field',
						'hide_empty' => false,
						'orderby'    => 'name',
						'order'      => 'ASC',
					)
				);
			}
		);
		return ( ! is_wp_error( $terms ) && is_array( $terms ) ) ? $terms : array();
	}

	/**
	 * نمایش تنظیمات سرویس‌های خبری، حوزه‌های تحلیلگران و دسترسی اتاق وضعیت در پروفایل کاربر (فقط مدیر کل).
	 */
	public static function render_user_services_field( $user ) {
		if ( ! current_user_can( 'manage_options' ) || ! ( $user instanceof WP_User ) ) {
			return;
		}
		$assigned_services = self::user_service_ids( $user->ID );
		$services          = self::available_services();
		$assigned_fields   = self::user_analyst_field_ids( $user->ID );
		$all_fields        = '1' === (string) get_user_meta( $user->ID, self::META_ALL_ANALYST_FIELDS, true );
		$analyst_fields    = self::available_analyst_fields();
		$room_status       = (string) get_user_meta( $user->ID, '_revayat_special_access_status', true );
		$has_room_cap      = user_can( $user->ID, 'revayat_read_situation_room' ) && ! in_array( $room_status, array( 'revoked', 'rejected', 'pending', 'needs_changes', 'withdrawn' ), true );
		?>
		<h2>تنظیمات دسترسی تحریریه و اتاق وضعیت</h2>
		<?php wp_nonce_field( 'rv_save_user_services', 'rv_user_services_nonce' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th><label>سرویس‌های خبری مجاز<br><small>(دبیر سرویس و خبرنگار)</small></label></th>
				<td>
					<p class="description" style="margin-bottom: 10px;">
						برای نقش‌های <strong>«دبیر سرویس»</strong> و <strong>«خبرنگار»</strong> یک یا چند سرویس را انتخاب کنید. کاربر فقط به نوشته‌های سرویس‌های انتخاب‌شده دسترسی دارد.
					</p>
					<div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 8px 16px; max-width: 720px; padding: 12px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
						<?php foreach ( $services as $term ) : ?>
							<label style="display: flex; align-items: center; gap: 6px; margin: 0;">
								<input type="checkbox" name="rv_assigned_services[]" value="<?php echo esc_attr( $term->term_id ); ?>" <?php checked( in_array( (int) $term->term_id, $assigned_services, true ) ); ?>>
								<span><?php echo esc_html( $term->name ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
				</td>
			</tr>
			<tr>
				<th><label>حوزه‌های شبکه تحلیلگران<br><small>(مخصوص دبیر سرویس)</small></label></th>
				<td>
					<p style="margin-bottom: 10px;">
						<label style="font-weight: 600;">
							<input type="checkbox" name="rv_all_analyst_fields" value="1" <?php checked( $all_fields ); ?>>
							<span>دسترسی دبیر به همه حوزه‌های شبکه تحلیلگران (برای دبیرانی که بر کل یادداشت‌های تحلیلگران نظارت دارند)</span>
						</label>
					</p>
					<?php if ( ! empty( $analyst_fields ) ) : ?>
						<div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 8px 16px; max-width: 720px; padding: 12px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
							<?php foreach ( $analyst_fields as $field_term ) : ?>
								<label style="display: flex; align-items: center; gap: 6px; margin: 0;">
									<input type="checkbox" name="rv_assigned_analyst_fields[]" value="<?php echo esc_attr( $field_term->term_id ); ?>" <?php checked( in_array( (int) $field_term->term_id, $assigned_fields, true ) ); ?>>
									<span><?php echo esc_html( $field_term->name ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th><label for="rv-direct-situation-room">دسترسی خواندن اتاق وضعیت</label></th>
				<td>
					<label>
						<input type="checkbox" id="rv-direct-situation-room" name="rv_direct_situation_room" value="1" <?php checked( $has_room_cap ); ?>>
						<span>مجوز مستقیم مطالعه بولتن‌های «اتاق وضعیت» (فقط خواننده؛ بدون تغییر نقش اصلی کاربر)</span>
					</label>
					<p class="description">مدیرکل و سردبیر به‌صورت خودکار دسترسی دارند. سایر نقش‌ها و اعضای عادی فقط در صورت تایید درخواست یا تیک‌زدن این گزینه به اتاق وضعیت دسترسی می‌یابند.</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * ذخیره سرویس‌های مجاز، حوزه‌های تحلیلگران و مجوز اتاق وضعیت توسط مدیر کل.
	 */
	public static function save_user_services_field( $user_id ) {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		if ( empty( $_POST['rv_user_services_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['rv_user_services_nonce'] ) ), 'rv_save_user_services' ) ) {
			return;
		}

		$raw_services = isset( $_POST['rv_assigned_services'] ) ? (array) wp_unslash( $_POST['rv_assigned_services'] ) : array();
		$clean_svc    = array_values( array_unique( array_filter( array_map( 'absint', $raw_services ) ) ) );
		$verified_svc = self::run_unfiltered_terms(
			static function () use ( $clean_svc ) {
				return array_values( array_filter( $clean_svc, static fn( $id ) => (bool) term_exists( $id, 'category' ) ) );
			}
		);
		update_user_meta( $user_id, self::META_SERVICES, $verified_svc );
		unset( self::$service_ids_cache[ (int) $user_id ] );

		$all_fields = ! empty( $_POST['rv_all_analyst_fields'] ) ? '1' : '0';
		update_user_meta( $user_id, self::META_ALL_ANALYST_FIELDS, $all_fields );

		$raw_fields   = isset( $_POST['rv_assigned_analyst_fields'] ) ? (array) wp_unslash( $_POST['rv_assigned_analyst_fields'] ) : array();
		$clean_fields = array_values( array_unique( array_filter( array_map( 'absint', $raw_fields ) ) ) );
		$verified_fld = self::run_unfiltered_terms(
			static function () use ( $clean_fields ) {
				return taxonomy_exists( 'analyst_field' )
					? array_values( array_filter( $clean_fields, static fn( $id ) => (bool) term_exists( $id, 'analyst_field' ) ) )
					: array();
			}
		);
		update_user_meta( $user_id, self::META_ANALYST_FIELDS, $verified_fld );
		unset( self::$analyst_fields_cache[ (int) $user_id ] );

		$target_user = get_user_by( 'id', absint( $user_id ) );
		if ( $target_user instanceof WP_User && ! self::is_admin_manager( $target_user->ID ) && ! self::is_chief_editor( $target_user->ID ) ) {
			$grant_room = ! empty( $_POST['rv_direct_situation_room'] );
			$target_user->add_cap( 'revayat_read_situation_room', $grant_room );
			if ( $grant_room ) {
				update_user_meta( $target_user->ID, '_revayat_special_access_status', 'approved' );
			} elseif ( 'approved' === get_user_meta( $target_user->ID, '_revayat_special_access_status', true ) ) {
				update_user_meta( $target_user->ID, '_revayat_special_access_status', 'revoked' );
			}
		}
	}

	/**
	 * نمایش فقط نقش‌های شفاف ۷گانه در پیشخوان و جلوگیری از ارتقای نقش توسط غیرادمین.
	 */
	public static function filter_editable_roles( $roles ) {
		if ( isset( $roles['subscriber'] ) ) {
			$roles['subscriber']['name'] = 'عضو پایه';
		}
		foreach ( array( 'editor', 'author', 'contributor', 'voter', 'vip_subscriber' ) as $legacy_role ) {
			unset( $roles[ $legacy_role ] );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			unset( $roles['administrator'], $roles['chief_editor'] );
		}
		return $roles;
	}

	/**
	 * محدودسازی لیست نوشته‌ها و یادداشت‌های تحلیلی در پیشخوان برای دبیر سرویس و خبرنگار.
	 */
	public static function scope_admin_posts_query( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( ! self::is_service_scoped( $user_id ) ) {
			return;
		}

		$post_type = $query->get( 'post_type' ) ?: 'post';

		if ( 'attachment' === $post_type ) {
			if ( self::is_reporter( $user_id ) ) {
				$query->set( 'author', $user_id );
			}
			return;
		}

		if ( 'analyst_post' === $post_type ) {
			if ( ! self::is_service_editor( $user_id ) ) {
				$query->set( 'post__in', array( 0 ) );
				return;
			}
			if ( self::has_all_analyst_fields( $user_id ) ) {
				return;
			}
			$fields = self::user_analyst_field_ids( $user_id );
			if ( empty( $fields ) ) {
				$query->set( 'post__in', array( 0 ) );
				return;
			}
			$tax_query   = (array) $query->get( 'tax_query' );
			$tax_query[] = array(
				'taxonomy' => 'analyst_field',
				'field'    => 'term_id',
				'terms'    => $fields,
			);
			$query->set( 'tax_query', $tax_query );
			return;
		}

		if ( 'post' !== $post_type ) {
			return;
		}

		$services = self::user_service_ids( $user_id );
		if ( self::is_reporter( $user_id ) ) {
			$query->set( 'author', $user_id );
		}
		if ( empty( $services ) ) {
			$query->set( 'post__in', array( 0 ) );
			return;
		}

		$tax_query   = (array) $query->get( 'tax_query' );
		$tax_query[] = array(
			'taxonomy' => 'category',
			'field'    => 'term_id',
			'terms'    => $services,
		);
		$query->set( 'tax_query', $tax_query );
	}

	/**
	 * محدودسازی فهرست دیدگاه‌ها در پیشخوان برای دبیر سرویس به مطالب سرویس‌ها/حوزه‌های خودش.
	 */
	public static function scope_admin_comments_clauses( $clauses, $query ) {
		if ( ! is_admin() || ! self::is_service_editor() ) {
			return $clauses;
		}
		global $wpdb;
		$user_id  = get_current_user_id();
		$services = self::user_service_ids( $user_id );
		$all_fld  = self::has_all_analyst_fields( $user_id );
		$fields   = self::user_analyst_field_ids( $user_id );

		$branches = array();
		if ( ! empty( $services ) ) {
			$svc_in     = implode( ',', array_map( 'intval', $services ) );
			$branches[] = "(rv_p.post_type = 'post' AND EXISTS (SELECT 1 FROM {$wpdb->term_relationships} rv_tr INNER JOIN {$wpdb->term_taxonomy} rv_tt ON rv_tt.term_taxonomy_id = rv_tr.term_taxonomy_id WHERE rv_tr.object_id = rv_p.ID AND rv_tt.taxonomy = 'category' AND rv_tt.term_id IN ($svc_in)))";
		}
		if ( $all_fld ) {
			$branches[] = "(rv_p.post_type = 'analyst_post')";
		} elseif ( ! empty( $fields ) ) {
			$fld_in     = implode( ',', array_map( 'intval', $fields ) );
			$branches[] = "(rv_p.post_type = 'analyst_post' AND EXISTS (SELECT 1 FROM {$wpdb->term_relationships} rv_tr2 INNER JOIN {$wpdb->term_taxonomy} rv_tt2 ON rv_tt2.term_taxonomy_id = rv_tr2.term_taxonomy_id WHERE rv_tr2.object_id = rv_p.ID AND rv_tt2.taxonomy = 'analyst_field' AND rv_tt2.term_id IN ($fld_in)))";
		}

		if ( empty( $branches ) ) {
			$clauses['where'] .= ' AND 1=0';
			return $clauses;
		}

		$clauses['join']  .= " INNER JOIN {$wpdb->posts} rv_p ON rv_p.ID = {$wpdb->comments}.comment_post_ID";
		$clauses['where'] .= ' AND (' . implode( ' OR ', $branches ) . ')';
		return $clauses;
	}

	/**
	 * محدودسازی کتابخانه رسانه برای خبرنگار به فایل‌های آپلودشده توسط خودش.
	 */
	public static function scope_media_library_query( $query ) {
		$user_id = get_current_user_id();
		if ( self::is_reporter( $user_id ) ) {
			$query['author'] = $user_id;
		}
		return $query;
	}

	/**
	 * بررسی دسترسی سطح یک یادداشت تحلیلی برای دبیر سرویس بر اساس حوزه‌های مجاز.
	 */
	public static function service_editor_can_access_analyst_post( int $user_id, $post ): bool {
		$post = get_post( $post );
		if ( ! $post || 'analyst_post' !== $post->post_type ) {
			return false;
		}
		if ( self::is_admin_manager( $user_id ) || self::is_chief_editor( $user_id ) ) {
			return true;
		}
		if ( ! self::is_service_editor( $user_id ) ) {
			return false;
		}
		if ( self::has_all_analyst_fields( $user_id ) ) {
			return true;
		}
		$allowed_fields = self::user_analyst_field_ids( $user_id );
		if ( empty( $allowed_fields ) ) {
			return false;
		}
		if ( 'auto-draft' === $post->post_status ) {
			return true;
		}
		$post_fields = self::run_unfiltered_terms(
			static fn() => wp_get_object_terms( $post->ID, 'analyst_field', array( 'fields' => 'ids' ) )
		);
		if ( is_wp_error( $post_fields ) || empty( $post_fields ) ) {
			return false;
		}
		return ! empty( array_intersect( array_map( 'intval', $post_fields ), $allowed_fields ) );
	}

	/**
	 * کنترل دسترسی‌های سطح نوشته، یادداشت تحلیلی و دسته‌بندی با map_meta_cap.
	 */
	public static function enforce_service_meta_caps( $caps, $cap, $user_id, $args ) {
		$user_id = (int) $user_id;
		if ( ! self::is_service_scoped( $user_id ) ) {
			return $caps;
		}

		$services = self::user_service_ids( $user_id );

		if ( in_array( $cap, array( 'edit_post', 'delete_post', 'publish_post', 'read_post', 'edit_analyst_post', 'delete_analyst_post', 'publish_analyst_post', 'read_analyst_post' ), true ) ) {
			$post_id = isset( $args[0] ) ? (int) $args[0] : 0;
			$post    = $post_id ? get_post( $post_id ) : null;
			if ( ! $post ) {
				return $caps;
			}

			if ( 'attachment' === $post->post_type ) {
				if ( self::is_reporter( $user_id ) && (int) $post->post_author !== $user_id ) {
					return array( 'do_not_allow' );
				}
				return $caps;
			}

			if ( 'analyst_post' === $post->post_type ) {
				return self::service_editor_can_access_analyst_post( $user_id, $post ) ? $caps : array( 'do_not_allow' );
			}

			if ( 'post' !== $post->post_type ) {
				return array( 'do_not_allow' );
			}

			if ( empty( $services ) ) {
				return array( 'do_not_allow' );
			}

			if ( self::is_reporter( $user_id ) ) {
				if ( in_array( $cap, array( 'publish_post', 'publish_analyst_post' ), true ) ) {
					return array( 'do_not_allow' );
				}
				if ( (int) $post->post_author !== $user_id || 'publish' === $post->post_status ) {
					return array( 'do_not_allow' );
				}
			}

			if ( 'auto-draft' !== $post->post_status ) {
				$post_cats = wp_get_post_categories( $post->ID );
				if ( ! empty( $post_cats ) && empty( array_intersect( $post_cats, $services ) ) ) {
					return array( 'do_not_allow' );
				}
			}
		}

		// کنترل سطح تاکسونومی: جلوگیری از ویرایش/حذف سایر سرویس‌ها و تاکسونومی‌های کلان
		if ( in_array( $cap, array( 'edit_term', 'delete_term', 'assign_term' ), true ) ) {
			$term_id = isset( $args[0] ) ? (int) $args[0] : 0;
			$term    = $term_id ? self::run_unfiltered_terms( static fn() => get_term( $term_id ) ) : null;
			if ( $term instanceof WP_Term ) {
				if ( 'category' === $term->taxonomy ) {
					if ( 'delete_term' === $cap || ( self::is_reporter( $user_id ) && 'edit_term' === $cap ) ) {
						return array( 'do_not_allow' );
					}
					if ( empty( $services ) || ! in_array( $term_id, $services, true ) ) {
						return array( 'do_not_allow' );
					}
				} elseif ( 'analyst_field' === $term->taxonomy ) {
					if ( 'assign_term' !== $cap || ! self::is_service_editor( $user_id ) ) {
						return array( 'do_not_allow' );
					}
					if ( ! self::has_all_analyst_fields( $user_id ) && ! in_array( $term_id, self::user_analyst_field_ids( $user_id ), true ) ) {
						return array( 'do_not_allow' );
					}
				} elseif ( in_array( $term->taxonomy, array( 'editorial_placement', 'dossier_topic', 'situation_category', 'security_level', 'observatory_badge', 'media_format', 'person_author' ), true ) ) {
					return array( 'do_not_allow' );
				}
			}
		}

		return $caps;
	}

	/**
	 * فیلتر کردن لیست دسته‌بندی‌ها و حوزه‌ها در پیشخوان و ویرایشگر تا حلقه بازگشتی رخ ندهد.
	 */
	public static function scope_category_terms_args( $args, $taxonomies ) {
		if ( self::$filtering_terms ) {
			return $args;
		}
		if ( ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $args;
		}
		$user_id = get_current_user_id();
		if ( ! self::is_service_scoped( $user_id ) ) {
			return $args;
		}

		$tax_list = (array) $taxonomies;
		if ( in_array( 'category', $tax_list, true ) ) {
			$services        = self::user_service_ids( $user_id );
			$args['include'] = ! empty( $services ) ? $services : array( 0 );
		} elseif ( in_array( 'analyst_field', $tax_list, true ) && self::is_service_editor( $user_id ) && ! self::has_all_analyst_fields( $user_id ) ) {
			$fields          = self::user_analyst_field_ids( $user_id );
			$args['include'] = ! empty( $fields ) ? $fields : array( 0 );
		}
		return $args;
	}

	/**
	 * جلوگیری از انتشار مستقیم توسط خبرنگار و الزام وجود سرویس/حوزه هنگام ذخیره.
	 */
	public static function enforce_post_data_on_save( $data, $postarr ) {
		$post_type = $data['post_type'] ?? '';
		$status    = $data['post_status'] ?? '';
		if ( 'auto-draft' === $status ) {
			return $data;
		}
		$user_id = get_current_user_id();
		if ( ! self::is_service_scoped( $user_id ) ) {
			return $data;
		}

		if ( 'post' === $post_type ) {
			if ( empty( self::user_service_ids( $user_id ) ) ) {
				$data['post_status'] = 'draft';
				return $data;
			}
			if ( self::is_reporter( $user_id ) && in_array( $status, array( 'publish', 'future' ), true ) ) {
				$data['post_status'] = 'pending';
			}
		} elseif ( 'analyst_post' === $post_type ) {
			if ( ! self::is_service_editor( $user_id ) || ! self::has_any_analyst_scope( $user_id ) ) {
				$data['post_status'] = 'draft';
			}
		}

		return $data;
	}

	/**
	 * پاک‌سازی خودکار دسته‌بندی‌ها یا حوزه‌های غیرمجاز در هنگام ذخیره یا REST.
	 */
	public static function enforce_assigned_services_on_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		$user_id = get_current_user_id();
		if ( ! self::is_service_scoped( $user_id ) ) {
			return;
		}
		$post_type = get_post_type( $object_id );

		if ( 'category' === $taxonomy && 'post' === $post_type ) {
			$services = self::user_service_ids( $user_id );
			if ( empty( $services ) ) {
				return;
			}
			$current_cats = wp_get_post_categories( $object_id );
			$allowed_cats = array_values( array_intersect( array_map( 'intval', $current_cats ), $services ) );
			if ( count( $allowed_cats ) !== count( $current_cats ) || empty( $allowed_cats ) ) {
				if ( empty( $allowed_cats ) ) {
					$allowed_cats = array( (int) $services[0] );
				}
				remove_action( 'set_object_terms', array( __CLASS__, 'enforce_assigned_services_on_terms' ), 20 );
				wp_set_post_categories( $object_id, $allowed_cats, false );
				add_action( 'set_object_terms', array( __CLASS__, 'enforce_assigned_services_on_terms' ), 20, 6 );
			}
			return;
		}

		if ( 'analyst_field' === $taxonomy && 'analyst_post' === $post_type && self::is_service_editor( $user_id ) && ! self::has_all_analyst_fields( $user_id ) ) {
			$fields = self::user_analyst_field_ids( $user_id );
			if ( empty( $fields ) ) {
				return;
			}
			$current_fields = self::run_unfiltered_terms(
				static fn() => wp_get_object_terms( $object_id, 'analyst_field', array( 'fields' => 'ids' ) )
			);
			$current_fields = is_wp_error( $current_fields ) ? array() : array_map( 'intval', $current_fields );
			$allowed_fields = array_values( array_intersect( $current_fields, $fields ) );
			if ( count( $allowed_fields ) !== count( $current_fields ) || empty( $allowed_fields ) ) {
				if ( empty( $allowed_fields ) ) {
					$allowed_fields = array( (int) $fields[0] );
				}
				remove_action( 'set_object_terms', array( __CLASS__, 'enforce_assigned_services_on_terms' ), 20 );
				wp_set_object_terms( $object_id, $allowed_fields, 'analyst_field', false );
				add_action( 'set_object_terms', array( __CLASS__, 'enforce_assigned_services_on_terms' ), 20, 6 );
			}
		}
	}

	/**
	 * محدودسازی کوئری نوشته‌ها در گوتنبرگ (REST API).
	 */
	public static function scope_rest_post_query( $args, $request ) {
		$user_id = get_current_user_id();
		if ( ! self::is_service_scoped( $user_id ) ) {
			return $args;
		}
		$services = self::user_service_ids( $user_id );
		if ( self::is_reporter( $user_id ) ) {
			$args['author'] = $user_id;
		}
		if ( empty( $services ) ) {
			$args['post__in'] = array( 0 );
			return $args;
		}
		$args['category__in'] = $services;
		return $args;
	}

	/**
	 * محدودسازی کوئری یادداشت‌های تحلیلی در REST API.
	 */
	public static function scope_rest_analyst_post_query( $args, $request ) {
		$user_id = get_current_user_id();
		if ( ! self::is_service_scoped( $user_id ) ) {
			return $args;
		}
		if ( ! self::is_service_editor( $user_id ) ) {
			$args['post__in'] = array( 0 );
			return $args;
		}
		if ( self::has_all_analyst_fields( $user_id ) ) {
			return $args;
		}
		$fields = self::user_analyst_field_ids( $user_id );
		if ( empty( $fields ) ) {
			$args['post__in'] = array( 0 );
			return $args;
		}
		$tax_query        = (array) ( $args['tax_query'] ?? array() );
		$tax_query[]      = array( 'taxonomy' => 'analyst_field', 'field' => 'term_id', 'terms' => $fields );
		$args['tax_query'] = $tax_query;
		return $args;
	}

	/**
	 * محدودسازی لیست دسته‌بندی‌ها در REST API برای گوتنبرگ.
	 */
	public static function scope_rest_category_query( $args, $request ) {
		$user_id = get_current_user_id();
		if ( ! self::is_service_scoped( $user_id ) ) {
			return $args;
		}
		$services        = self::user_service_ids( $user_id );
		$args['include'] = ! empty( $services ) ? $services : array( 0 );
		return $args;
	}

	/**
	 * محدودسازی لیست حوزه‌های تحلیلگران در REST API برای گوتنبرگ.
	 */
	public static function scope_rest_analyst_field_query( $args, $request ) {
		$user_id = get_current_user_id();
		if ( ! self::is_service_editor( $user_id ) || self::has_all_analyst_fields( $user_id ) ) {
			return $args;
		}
		$fields          = self::user_analyst_field_ids( $user_id );
		$args['include'] = ! empty( $fields ) ? $fields : array( 0 );
		return $args;
	}

	/**
	 * پنهان‌سازی منوهای غیرمرتبط در پیشخوان برای سردبیر، دبیر سرویس و خبرنگار.
	 */
	public static function prune_admin_menus() {
		$user_id = get_current_user_id();
		if ( self::is_admin_manager( $user_id ) ) {
			return;
		}

		if ( self::is_chief_editor( $user_id ) ) {
			remove_submenu_page( 'themes.php', 'themes.php' );
			remove_submenu_page( 'themes.php', 'widgets.php' );
			remove_submenu_page( 'themes.php', 'theme-editor.php' );
			remove_menu_page( 'tools.php' );
			return;
		}

		if ( self::is_service_scoped( $user_id ) ) {
			remove_menu_page( 'tools.php' );
			remove_submenu_page( 'edit.php', 'edit-tags.php?taxonomy=editorial_placement' );
			if ( self::is_service_editor( $user_id ) && ! self::has_any_analyst_scope( $user_id ) ) {
				remove_menu_page( 'edit.php?post_type=analyst_post' );
			}
			if ( self::is_reporter( $user_id ) ) {
				remove_menu_page( 'edit-comments.php' );
				remove_submenu_page( 'edit.php', 'edit-tags.php?taxonomy=category' );
			}
		}
	}

	/**
	 * نمایش هشدار در پیشخوان اگر هنوز سرویسی یا حوزه‌ای برای دبیر سرویس/خبرنگار تعیین نشده باشد.
	 */
	public static function render_missing_service_notice() {
		$user_id = get_current_user_id();
		if ( self::is_reporter( $user_id ) && empty( self::user_service_ids( $user_id ) ) ) {
			?>
			<div class="notice notice-warning">
				<p><strong>تنظیم نشده:</strong> هنوز هیچ سرویسی از طرف مدیرکل برای حساب خبرنگاری شما تعیین نشده است؛ تا زمان اختصاص سرویس، امکان مشاهده یا ثبت مطلب نخواهید داشت.</p>
			</div>
			<?php
			return;
		}
		if ( self::is_service_editor( $user_id ) && empty( self::user_service_ids( $user_id ) ) && ! self::has_any_analyst_scope( $user_id ) ) {
			?>
			<div class="notice notice-warning">
				<p><strong>تنظیم نشده:</strong> هنوز هیچ سرویس خبری یا حوزه تحلیلگری از طرف مدیرکل برای حساب دبیر سرویس شما تعیین نشده است.</p>
			</div>
			<?php
		}
	}
}
