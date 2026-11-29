<?php
/**
 * سرویس امن مدیریت تصاویر یادداشت‌های تحلیلگران (تصویر شاخص و تصاویر درون متن).
 *
 * چرا این فایل لازم است؟
 * جداکردن اعتبارسنجی امنیتی، رمزگذاری/بازکدگذاری تصاویر، اعمال محدودیت حجم/تعداد/نرخ
 * و پاک‌سازی تگ‌های img غیرمجاز از کلاس گردش کار یادداشت (Revayat_Companion_Member_Notes)
 * تا منطق امنیتی رسانه متمرکز، خوانا و بدون تکرار باقی بماند.
 *
 * چه مسئولیتی دارد؟
 * - اعتبارسنجی دقیق فایل تصویر (MIME واقعی، ابعاد، مگاپیکسل، اندازه، نرخ آپلود ساعتی)
 * - بازکدگذاری تصاویر از طریق ویرایشگر وردپرس برای حذف متادیتای EXIF و فایل‌های چندظرفیتی
 * - ثبت تصویر شاخص و تصاویر درون متن با مالکیت انحصاری نویسنده و یادداشت
 * - پالایش محتوای HTML برای حذف تصاویر خارجی یا غیرمتعلق به همان یادداشت
 * - حذف فایل‌های جایگزین‌شده یا پاک‌شده از کتابخانه رسانه جهت جلوگیری از اتلاف فضا
 *
 * ارتباط با معماری:
 * توسط Revayat_Companion_Member_Notes هنگام ذخیره یادداشت و توسط هوک‌های AJAX در
 * Revayat_Companion_Plugin برای بارگذاری/حذف تصاویر درون متن فراخوانی می‌شود.
 *
 * @package Revayat_Companion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Revayat_Companion_Note_Media' ) ) {

	class Revayat_Companion_Note_Media {
		const MAX_FILE_BYTES       = 1048576; // 1 MB.
		const MAX_INLINE_IMAGES    = 4;
		const MAX_PIXELS           = 4000000; // Strictly capped at ~2000x2000 max bounds.
		const MAX_UPLOAD_DIMENSION = 2000;
		const MIN_DIMENSION        = 300;
		const OUTPUT_MAX_DIMENSION = 2000;
		const RATE_LIMIT_PER_HOUR  = 24;

		/**
		 * دریافت محدودیت‌های پیکربندی‌شده برای استفاده در سرور و کلاینت.
		 *
		 * @return array
		 */
		public static function limits() {
			return array(
				'max_bytes'     => (int) apply_filters( 'revayat_note_image_max_bytes', self::MAX_FILE_BYTES ),
				'max_inline'    => (int) apply_filters( 'revayat_note_inline_image_limit', self::MAX_INLINE_IMAGES ),
				'max_pixels'    => (int) apply_filters( 'revayat_note_image_max_pixels', self::MAX_PIXELS ),
				'max_dimension' => self::MAX_UPLOAD_DIMENSION,
				'min_dimension' => self::MIN_DIMENSION,
				'allowed_mimes' => array( 'image/jpeg', 'image/png', 'image/webp' ),
				'rate_per_hour' => (int) apply_filters( 'revayat_note_image_rate_per_hour', self::RATE_LIMIT_PER_HOUR ),
			);
		}

		/**
		 * اعتبارسنجی اولیه فایل آپلودی پیش از تغییر یا ساخت پیش‌نویس یادداشت.
		 *
		 * @param array $file آرایه فایل از $_FILES.
		 * @return array|\WP_Error|null اطلاعات تصویر در صورت وجود فایل، null اگر فایلی انتخاب نشده باشد.
		 */
		public static function preflight_upload( $file ) {
			if ( empty( $file ) || ! is_array( $file ) || UPLOAD_ERR_NO_FILE === (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
				return null;
			}

			$limits   = self::limits();
			$mb_val   = $limits['max_bytes'] / MB_IN_BYTES;
			$max_mb   = number_format_i18n( $mb_val, floor( $mb_val ) == $mb_val ? 0 : 1 );
			$error    = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
			$tmp_name = (string) ( $file['tmp_name'] ?? '' );
			$size     = (int) ( $file['size'] ?? 0 );

			if ( UPLOAD_ERR_OK !== $error || $size <= 0 || $size > $limits['max_bytes'] || '' === $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
				return new WP_Error(
					'note_image_size',
					sprintf( 'هر تصویر باید معتبر و حداکثر %s مگابایت باشد.', $max_mb ),
					array( 'field' => 'featured_image' )
				);
			}

			$info = wp_getimagesize( $tmp_name );
			if ( ! $info || empty( $info[0] ) || empty( $info[1] ) || empty( $info['mime'] ) ) {
				return new WP_Error( 'note_image_invalid', 'فایل انتخاب‌شده یک تصویر معتبر نیست.' );
			}

			$width  = (int) $info[0];
			$height = (int) $info[1];
			$mime   = (string) $info['mime'];

			if ( function_exists( 'finfo_open' ) ) {
				$finfo = @finfo_open( FILEINFO_MIME_TYPE );
				if ( $finfo ) {
					$detected = @finfo_file( $finfo, $tmp_name );
					@finfo_close( $finfo );
					if ( is_string( $detected ) && '' !== $detected && $detected !== $mime ) {
						return new WP_Error( 'note_image_mime', 'ساختار داخلی فایل با فرمت تصویر معتبر هم‌خوانی ندارد.' );
					}
				}
			}

			if ( ! in_array( $mime, $limits['allowed_mimes'], true ) ) {
				return new WP_Error( 'note_image_type', 'فقط تصاویر با فرمت JPG، PNG یا WebP مجاز هستند.' );
			}

			if ( $width < $limits['min_dimension'] || $height < $limits['min_dimension'] ) {
				return new WP_Error(
					'note_image_small',
					sprintf( 'ابعاد تصویر نباید کوچک‌تر از %s×%s پیکسل باشد.', number_format_i18n( $limits['min_dimension'] ), number_format_i18n( $limits['min_dimension'] ) )
				);
			}

			if ( $width > $limits['max_dimension'] || $height > $limits['max_dimension'] || ( $width * $height ) > $limits['max_pixels'] ) {
				return new WP_Error(
					'note_image_dimensions',
					sprintf(
						'ابعاد تصویر نباید بیشتر از %s×%s پیکسل باشد.',
						number_format_i18n( $limits['max_dimension'] ),
						number_format_i18n( $limits['max_dimension'] )
					)
				);
			}

			return array(
				'tmp_name' => $tmp_name,
				'mime'     => $mime,
				'width'    => $width,
				'height'   => $height,
			);
		}

		/**
		 * کنترل محدودیت نرخ آپلود ساعتی برای جلوگیری از سوءاستفاده فضای دیسک.
		 *
		 * @param int $user_id شناسه کاربر.
		 * @return true|\WP_Error
		 */
		private static function check_rate_limit( $user_id ) {
			$limits = self::limits();
			$key    = '_rv_note_img_rate_' . absint( $user_id );
			$count  = (int) get_transient( $key );
			if ( $count >= $limits['rate_per_hour'] ) {
				return new WP_Error( 'note_image_rate', 'سقف تعداد آپلود تصویر در این ساعت پر شده است؛ کمی بعد دوباره تلاش کنید.' );
			}
			set_transient( $key, $count + 1, HOUR_IN_SECONDS );
			return true;
		}

		/**
		 * بازکدگذاری تصویر برای حذف متادیتای EXIF/چندظرفیتی و ثبت امن در کتابخانه رسانه.
		 *
		 * @param array  $file     آرایه فایل آپلودی.
		 * @param int    $user_id  شناسه نویسنده.
		 * @param int    $post_id  شناسه یادداشت مالک.
		 * @param string $role     نقش تصویر ('featured' یا 'inline').
		 * @return int|\WP_Error شناسه پیوست ایجادشده یا خطا.
		 */
		public static function validate_and_ingest( $file, $user_id, $post_id, $role = 'inline' ) {
			$info = self::preflight_upload( $file );
			if ( null === $info ) {
				return new WP_Error( 'note_image_missing', 'فایل تصویری انتخاب نشده است.' );
			}
			if ( is_wp_error( $info ) ) {
				return $info;
			}

			$rate = self::check_rate_limit( $user_id );
			if ( is_wp_error( $rate ) ) {
				return $rate;
			}

			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';

			$ext_map  = array(
				'image/jpeg' => 'jpg',
				'image/png'  => 'png',
				'image/webp' => 'webp',
			);
			$src_ext  = $ext_map[ $info['mime'] ];
			$tmp_copy = wp_tempnam( 'rv-note-' . $role );
			if ( ! $tmp_copy ) {
				return new WP_Error( 'note_image_io', 'امکان آماده‌سازی فایل موقت وجود ندارد.' );
			}
			$typed_tmp = $tmp_copy . '.' . $src_ext;
			if ( ! @rename( $tmp_copy, $typed_tmp ) ) {
				$typed_tmp = $tmp_copy;
			}

			$reencoded_path = '';
			try {
				if ( ! @copy( $info['tmp_name'], $typed_tmp ) ) {
					return new WP_Error( 'note_image_io', 'خواندن فایل آپلودشده ناموفق بود.' );
				}

				$editor = wp_get_image_editor( $typed_tmp );
				if ( is_wp_error( $editor ) ) {
					return new WP_Error( 'note_image_decode', 'فایل تصویر قابل رمزگشایی نیست و ممکن است مخدوش باشد.' );
				}

				if ( method_exists( $editor, 'maybe_exif_rotate' ) ) {
					$editor->maybe_exif_rotate();
				}

				$size = $editor->get_size();
				if ( ! empty( $size['width'] ) && ! empty( $size['height'] ) && ( $size['width'] > self::OUTPUT_MAX_DIMENSION || $size['height'] > self::OUTPUT_MAX_DIMENSION ) ) {
					$editor->resize( self::OUTPUT_MAX_DIMENSION, self::OUTPUT_MAX_DIMENSION, false );
				}

				$editor->set_quality( 82 );

				$upload_dir = wp_upload_dir();
				if ( ! empty( $upload_dir['error'] ) ) {
					return new WP_Error( 'note_image_dir', 'پوشه بارگذاری وردپرس در دسترس نیست.' );
				}

				$target_mime = 'image/png' === $info['mime'] ? 'image/png' : ( 'image/webp' === $info['mime'] ? 'image/webp' : 'image/jpeg' );
				$target_ext  = $ext_map[ $target_mime ];
				$base_name   = sprintf( 'analyst-note-%d-%s-%s.%s', absint( $post_id ), sanitize_key( $role ), substr( wp_generate_uuid4(), 0, 8 ), $target_ext );
				$dest_name   = wp_unique_filename( $upload_dir['path'], $base_name );
				$dest_path   = trailingslashit( $upload_dir['path'] ) . $dest_name;

				$saved = $editor->save( $dest_path, $target_mime );
				if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! file_exists( $saved['path'] ) ) {
					return new WP_Error( 'note_image_save', 'پردازش و ذخیره‌سازی امن تصویر ناموفق بود.' );
				}
				$reencoded_path = $saved['path'];

				$final_check = wp_getimagesize( $reencoded_path );
				if ( ! $final_check || empty( $final_check['mime'] ) ) {
					return new WP_Error( 'note_image_verify', 'خروجی بازکدگذاری‌شده تصویر معتبر نیست.' );
				}

				$actual_mime = (string) $final_check['mime'];
				$relative    = ltrim( str_replace( wp_normalize_path( $upload_dir['basedir'] ), '', wp_normalize_path( $reencoded_path ) ), '/' );
				$file_url    = trailingslashit( $upload_dir['baseurl'] ) . $relative;

				$attachment = array(
					'guid'           => $file_url,
					'post_mime_type' => $actual_mime,
					'post_title'     => sprintf( 'تصویر یادداشت %d', absint( $post_id ) ),
					'post_content'   => '',
					'post_status'    => 'inherit',
					'post_author'    => absint( $user_id ),
					'post_parent'    => absint( $post_id ),
				);

				$att_id = wp_insert_attachment( $attachment, $reencoded_path, absint( $post_id ), true );
				if ( is_wp_error( $att_id ) || ! $att_id ) {
					@unlink( $reencoded_path );
					$reencoded_path = '';
					return is_wp_error( $att_id ) ? $att_id : new WP_Error( 'note_image_attach', 'ثبت پیوست تصویر ناموفق بود.' );
				}

				$reencoded_path = ''; // Owned now by WordPress attachment record.
				$meta           = wp_generate_attachment_metadata( $att_id, get_attached_file( $att_id ) );
				if ( is_array( $meta ) && ! empty( $meta ) ) {
					wp_update_attachment_metadata( $att_id, $meta );
				}

				update_post_meta( $att_id, '_rv_note_media_owner', absint( $user_id ) );
				update_post_meta( $att_id, '_rv_note_media_post', absint( $post_id ) );
				update_post_meta( $att_id, '_rv_note_media_role', sanitize_key( $role ) );

				return (int) $att_id;
			} finally {
				if ( file_exists( $typed_tmp ) ) {
					@unlink( $typed_tmp );
				}
				if ( $typed_tmp !== $tmp_copy && file_exists( $tmp_copy ) ) {
					@unlink( $tmp_copy );
				}
				if ( '' !== $reencoded_path && file_exists( $reencoded_path ) ) {
					@unlink( $reencoded_path );
				}
			}
		}

		/**
		 * پردازش بارگذاری یا حذف تصویر شاخص هنگام ذخیره یادداشت.
		 *
		 * @param int   $post_id شناسه یادداشت.
		 * @param int   $user_id شناسه نویسنده.
		 * @param array $input   داده‌های ارسالی فرم.
		 * @param array $files   فایل‌های ارسالی ($_FILES).
		 * @return array|\WP_Error وضعیت نهایی تصویر شاخص.
		 */
		public static function process_featured( $post_id, $user_id, $input, $files ) {
			$old_id   = (int) get_post_thumbnail_id( $post_id );
			$file     = $files['featured_image'] ?? array();
			$has_file = is_array( $file ) && UPLOAD_ERR_NO_FILE !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );

			if ( $has_file ) {
				$new_id = self::validate_and_ingest( $file, $user_id, $post_id, 'featured' );
				if ( is_wp_error( $new_id ) ) {
					return $new_id;
				}
				set_post_thumbnail( $post_id, $new_id );
				if ( $old_id && $old_id !== $new_id && self::can_delete_note_attachment( $old_id, $post_id, $user_id ) ) {
					wp_delete_attachment( $old_id, true );
				}
			} elseif ( ! empty( $input['remove_featured_image'] ) && $old_id ) {
				delete_post_thumbnail( $post_id );
				if ( self::can_delete_note_attachment( $old_id, $post_id, $user_id ) ) {
					wp_delete_attachment( $old_id, true );
				}
			}

			return self::featured_state( $post_id );
		}

		/**
		 * خواندن وضعیت تصویر شاخص یادداشت برای رندر فرم یا پاسخ JSON.
		 *
		 * @param int $post_id شناسه یادداشت.
		 * @return array
		 */
		public static function featured_state( $post_id ) {
			$featured_id = $post_id ? (int) get_post_thumbnail_id( $post_id ) : 0;
			$url         = ( $featured_id && wp_attachment_is_image( $featured_id ) )
				? (string) wp_get_attachment_image_url( $featured_id, 'large' )
				: '';

			return array(
				'featured_id'  => $url ? $featured_id : 0,
				'featured_url' => $url,
			);
		}

		/**
		 * بررسی این‌که پیوست منحصراً توسط همین کاربر برای همین یادداشت ساخته شده است.
		 *
		 * @param int $attachment_id شناسه پیوست.
		 * @param int $post_id       شناسه یادداشت.
		 * @param int $user_id       شناسه کاربر.
		 * @return bool
		 */
		public static function can_delete_note_attachment( $attachment_id, $post_id, $user_id ) {
			$att = get_post( $attachment_id );
			if ( ! $att || 'attachment' !== $att->post_type ) {
				return false;
			}
			$owner_meta = (int) get_post_meta( $attachment_id, '_rv_note_media_owner', true );
			$post_meta  = (int) get_post_meta( $attachment_id, '_rv_note_media_post', true );
			return (int) $att->post_author === (int) $user_id
				&& $owner_meta === (int) $user_id
				&& $post_meta === (int) $post_id;
		}

		/**
		 * فهرست تصاویر درون متن متعلق به یک یادداشت.
		 *
		 * @param int $post_id شناسه یادداشت.
		 * @param int $user_id شناسه نویسنده.
		 * @return array
		 */
		public static function list_inline_images( $post_id, $user_id ) {
			if ( ! $post_id ) {
				return array();
			}
			$raw_ids = get_post_meta( $post_id, '_rv_note_inline_images', true );
			if ( ! is_array( $raw_ids ) ) {
				$raw_ids = array();
			}

			$clean_ids = array();
			$items     = array();
			foreach ( $raw_ids as $att_id ) {
				$att_id = absint( $att_id );
				if ( ! $att_id || in_array( $att_id, $clean_ids, true ) ) {
					continue;
				}
				if ( ! self::is_allowed_inline_attachment( $att_id, $post_id, $user_id ) ) {
					continue;
				}
				$full = wp_get_attachment_image_src( $att_id, 'large' ) ?: wp_get_attachment_image_src( $att_id, 'full' );
				if ( empty( $full[0] ) ) {
					continue;
				}
				$thumb       = wp_get_attachment_image_url( $att_id, 'medium' ) ?: $full[0];
				$clean_ids[] = $att_id;
				$items[]     = array(
					'id'        => $att_id,
					'url'       => (string) $full[0],
					'thumb_url' => (string) $thumb,
					'width'     => (int) ( $full[1] ?? 0 ),
					'height'    => (int) ( $full[2] ?? 0 ),
					'alt'       => (string) get_post_meta( $att_id, '_wp_attachment_image_alt', true ),
				);
			}

			if ( $clean_ids !== $raw_ids ) {
				update_post_meta( $post_id, '_rv_note_inline_images', $clean_ids );
			}

			return $items;
		}

		/**
		 * بررسی تعلق تصویر درون متن به یادداشت فعلی.
		 *
		 * @param int $att_id  شناسه پیوست.
		 * @param int $post_id شناسه یادداشت.
		 * @param int $user_id شناسه کاربر.
		 * @return bool
		 */
		private static function is_allowed_inline_attachment( $att_id, $post_id, $user_id ) {
			$att = get_post( $att_id );
			if ( ! $att || 'attachment' !== $att->post_type || ! wp_attachment_is_image( $att_id ) ) {
				return false;
			}
			$role = (string) get_post_meta( $att_id, '_rv_note_media_role', true );
			if ( 'featured' === $role ) {
				return false;
			}
			$meta_post  = (int) get_post_meta( $att_id, '_rv_note_media_post', true );
			$meta_owner = (int) get_post_meta( $att_id, '_rv_note_media_owner', true );
			if ( $meta_post === (int) $post_id && $meta_owner === (int) $user_id ) {
				return true;
			}
			return (int) $att->post_parent === (int) $post_id;
		}

		/**
		 * جمع‌آوری تمام آدرس‌های مجاز (فایل اصلی و سایزهای تولیدشده) برای تصاویر درون متن یادداشت.
		 *
		 * @param int $post_id شناسه یادداشت.
		 * @param int $user_id شناسه کاربر.
		 * @return array<string, int> نگاشت مسیر نرمال‌شده به شناسه پیوست.
		 */
		private static function allowed_inline_paths( $post_id, $user_id ) {
			if ( ! $post_id ) {
				return array();
			}

			$ids = wp_list_pluck( self::list_inline_images( $post_id, $user_id ), 'id' );
			$attached = get_posts( array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'image',
				'post_parent'    => (int) $post_id,
				'posts_per_page' => 20,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			) );
			foreach ( $attached as $att_id ) {
				$att_id = (int) $att_id;
				if ( 'featured' !== (string) get_post_meta( $att_id, '_rv_note_media_role', true ) && ! in_array( $att_id, $ids, true ) ) {
					$ids[] = $att_id;
				}
			}

			$allowed = array();
			foreach ( $ids as $att_id ) {
				$urls = array_filter( array(
					wp_get_attachment_url( $att_id ),
					wp_get_attachment_image_url( $att_id, 'full' ),
					wp_get_attachment_image_url( $att_id, 'large' ),
					wp_get_attachment_image_url( $att_id, 'medium_large' ),
					wp_get_attachment_image_url( $att_id, 'medium' ),
				) );
				$meta = wp_get_attachment_metadata( $att_id );
				$base = wp_get_attachment_url( $att_id );
				if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && $base ) {
					$dir_url = trailingslashit( dirname( $base ) );
					foreach ( $meta['sizes'] as $size_data ) {
						if ( ! empty( $size_data['file'] ) ) {
							$urls[] = $dir_url . $size_data['file'];
						}
					}
				}
				foreach ( $urls as $url ) {
					$path = self::normalize_local_image_src( $url );
					if ( '' !== $path ) {
						$allowed[ $path ] = $att_id;
					}
				}
			}

			return $allowed;
		}

		/**
		 * نرمال‌سازی URL تصویر محلی (بدون پروتکل و کوئری) برای تطبیق ایمن و مقاوم در برابر HTTP/HTTPS.
		 *
		 * @param string $src آدرس تصویر.
		 * @return string مسیر یا رشته خالی در صورت خارجی/نامعتبر بودن.
		 */
		private static function normalize_local_image_src( $src ) {
			$src = trim( (string) $src );
			if ( '' === $src ) {
				return '';
			}
			$upload_dir  = wp_upload_dir();
			$upload_host = (string) wp_parse_url( $upload_dir['baseurl'], PHP_URL_HOST );
			$src_host    = (string) wp_parse_url( $src, PHP_URL_HOST );
			$src_scheme  = strtolower( (string) wp_parse_url( $src, PHP_URL_SCHEME ) );

			if ( '' !== $src_scheme && ! in_array( $src_scheme, array( 'http', 'https' ), true ) ) {
				return '';
			}
			if ( '' !== $src_host && '' !== $upload_host && strtolower( $src_host ) !== strtolower( $upload_host ) ) {
				return '';
			}

			$path = (string) wp_parse_url( $src, PHP_URL_PATH );
			$base = (string) wp_parse_url( $upload_dir['baseurl'], PHP_URL_PATH );
			if ( '' === $path || ( '' !== $base && 0 !== strpos( $path, trailingslashit( untrailingslashit( $base ) ) ) ) ) {
				return '';
			}

			return untrailingslashit( $path );
		}

		/**
		 * پالایش محتوای یادداشت: اجرای wp_kses_post و حذف هر <img> غیرمتعلق یا مازاد بر سقف.
		 *
		 * @param string $html    محتوای HTML خام یا نیمه‌پالایش‌شده.
		 * @param int    $post_id شناسه یادداشت.
		 * @param int    $user_id شناسه نویسنده.
		 * @return string محتوای ایمن.
		 */
		public static function sanitize_note_content( $html, $post_id, $user_id ) {
			$clean = wp_kses_post( (string) $html );
			if ( false === stripos( $clean, '<img' ) ) {
				return $clean;
			}

			$allowed_paths = self::allowed_inline_paths( $post_id, $user_id );
			$limits        = self::limits();
			$kept_images   = 0;

			if ( ! class_exists( 'DOMDocument' ) ) {
				return preg_replace( '/<img\b[^>]*>/i', '', $clean );
			}

			$prev_err = libxml_use_internal_errors( true );
			$doc      = new DOMDocument( '1.0', 'UTF-8' );
			$wrapped  = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="rv-root">' . $clean . '</div></body></html>';
			$loaded   = $doc->loadHTML( $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev_err );

			if ( ! $loaded ) {
				return preg_replace( '/<img\b[^>]*>/i', '', $clean );
			}

			$imgs = array();
			foreach ( $doc->getElementsByTagName( 'img' ) as $img ) {
				$imgs[] = $img;
			}

			foreach ( $imgs as $img ) {
				$src        = $img->getAttribute( 'src' );
				$normalized = self::normalize_local_image_src( $src );
				$att_id     = ( '' !== $normalized && isset( $allowed_paths[ $normalized ] ) ) ? $allowed_paths[ $normalized ] : 0;

				if ( ! $att_id || $kept_images >= $limits['max_inline'] ) {
					$parent = $img->parentNode;
					if ( $parent ) {
						$parent->removeChild( $img );
						if ( 'figure' === strtolower( $parent->nodeName ) && '' === trim( $parent->textContent ) && 0 === $parent->getElementsByTagName( 'img' )->length && $parent->parentNode ) {
							$parent->parentNode->removeChild( $parent );
						}
					}
					continue;
				}

				++$kept_images;
				$img->setAttribute( 'loading', 'lazy' );
				$img->setAttribute( 'decoding', 'async' );
				$existing_class = trim( (string) $img->getAttribute( 'class' ) );
				if ( false === strpos( $existing_class, 'wp-image-' . $att_id ) ) {
					$img->setAttribute( 'class', trim( $existing_class . ' rv-note-inline-img wp-image-' . $att_id ) );
				}
			}

			$root = $doc->getElementById( 'rv-root' );
			if ( ! $root ) {
				return '';
			}
			$output = '';
			foreach ( $root->childNodes as $child ) {
				$output .= $doc->saveHTML( $child );
			}
			return trim( $output );
		}

		/**
		 * آماده‌سازی یا بررسی پیش‌نویس قابل ویرایش برای عملیات AJAX تصویر درون متن.
		 *
		 * @param int   $user_id شناسه کاربر.
		 * @param array $input   پارامترهای درخواست.
		 * @return array|\WP_Error شامل 'post' و 'created' و 'version'.
		 */
		private static function resolve_editable_draft( $user_id, $input ) {
			$post_id = absint( $input['post_id'] ?? 0 );
			if ( $post_id ) {
				$post = Revayat_Companion_Member_Notes::get( $post_id, $user_id );
				if ( ! $post ) {
					return new WP_Error( 'forbidden', 'یادداشت متعلق به این حساب نیست.' );
				}
				$review = (string) get_post_meta( $post_id, '_revayat_review_status', true );
				if ( ! in_array( $post->post_status, array( 'draft', 'pending' ), true ) || ! in_array( $review, array( '', 'draft', 'pending', 'changes_requested', 'rejected' ), true ) ) {
					return new WP_Error( 'locked', 'این یادداشت منتشر شده و امکان تغییر تصویر ندارد.' );
				}
				$version = (int) get_post_meta( $post_id, '_rv_note_version', true );
				$version_bumped = false;
				if ( 'pending' === $post->post_status ) {
					wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
					update_post_meta( $post_id, '_revayat_review_status', 'draft' );
					++$version;
					update_post_meta( $post_id, '_rv_note_version', $version );
					$version_bumped = true;
				}
				return array(
					'post'           => get_post( $post_id ),
					'created'        => false,
					'version_bumped' => $version_bumped,
					'version'        => $version,
				);
			}

			$title = sanitize_text_field( $input['post_title'] ?? '' );
			if ( mb_strlen( $title ) < 3 ) {
				$title = 'پیش‌نویس یادداشت جدید';
			}
			$created_id = wp_insert_post( array(
				'post_type'      => 'analyst_post',
				'post_status'    => 'draft',
				'post_author'    => $user_id,
				'post_title'     => $title,
				'post_content'   => '',
				'comment_status' => 'open',
			), true );
			if ( is_wp_error( $created_id ) ) {
				return $created_id;
			}

			$person = absint( get_user_meta( $user_id, '_revayat_person_id', true ) );
			if ( $person && 'person' === get_post_type( $person ) ) {
				$term = Revayat_Companion_Person_Identity::ensure_term_for_person( $person );
				if ( ! is_wp_error( $term ) ) {
					wp_set_object_terms( $created_id, array( $term ), 'person_author' );
				}
			}

			update_post_meta( $created_id, '_revayat_review_status', 'draft' );
			update_post_meta( $created_id, '_rv_note_version', 1 );

			return array(
				'post'    => get_post( $created_id ),
				'created' => true,
				'version' => 1,
			);
		}

		/**
		 * کنترلر AJAX بارگذاری تصویر درون متن یادداشت.
		 */
		public static function upload_inline_ajax() {
			Revayat_Companion_Member_Profile::authorize( 'rv_member_note_media' );
			$user_id = get_current_user_id();
			if ( ! user_can( $user_id, 'revayat_submit_analyst_post' ) ) {
				Revayat_Companion_Member_Profile::respond( new WP_Error( 'forbidden', 'ارسال یادداشت پس از تأیید تحلیلگری فعال می‌شود.' ), 'note-edit' );
			}

			$input  = wp_unslash( $_POST );
			$file   = $_FILES['note_image'] ?? array();
			$check  = self::preflight_upload( $file );
			if ( null === $check ) {
				Revayat_Companion_Member_Profile::respond( new WP_Error( 'note_image_missing', 'تصویری انتخاب نشده است.' ), 'note-edit' );
			}
			if ( is_wp_error( $check ) ) {
				Revayat_Companion_Member_Profile::respond( $check, 'note-edit' );
			}

			$result = Revayat_Companion_Workflow_Lock::run( 'note-save:' . $user_id, static function () use ( $user_id, $input, $file ) {
				$limits = self::limits();
				$draft  = self::resolve_editable_draft( $user_id, $input );
				if ( is_wp_error( $draft ) ) {
					return $draft;
				}
				$post_id = (int) $draft['post']->ID;
				$items   = self::list_inline_images( $post_id, $user_id );
				if ( count( $items ) >= $limits['max_inline'] ) {
					return new WP_Error(
						'inline_limit',
						sprintf( 'سقف تصاویر درون متن (%d تصویر) برای این یادداشت پر شده است.', $limits['max_inline'] )
					);
				}

				$att_id = self::validate_and_ingest( $file, $user_id, $post_id, 'inline' );
				if ( is_wp_error( $att_id ) ) {
					return $att_id;
				}

				$ids   = wp_list_pluck( $items, 'id' );
				$ids[] = $att_id;
				update_post_meta( $post_id, '_rv_note_inline_images', array_values( array_unique( array_map( 'absint', $ids ) ) ) );

				$updated_items = self::list_inline_images( $post_id, $user_id );
				$added_item    = null;
				foreach ( $updated_items as $item ) {
					if ( (int) $item['id'] === (int) $att_id ) {
						$added_item = $item;
						break;
					}
				}

				$response = array(
					'message'    => 'تصویر با موفقیت پردازش و اضافه شد.',
					'post_id'    => $post_id,
					'item'       => $added_item,
					'items'      => $updated_items,
					'count'      => count( $updated_items ),
					'max_inline' => $limits['max_inline'],
				);
				if ( $draft['created'] || ! empty( $draft['version_bumped'] ) ) {
					$response['version']     = $draft['version'];
					$response['request_key'] = wp_generate_uuid4();
				}
				return $response;
			} );

			Revayat_Companion_Member_Profile::respond( $result, 'note-edit' );
		}

		/**
		 * کنترلر AJAX حذف تصویر درون متن یادداشت.
		 */
		public static function delete_inline_ajax() {
			Revayat_Companion_Member_Profile::authorize( 'rv_member_note_media' );
			$user_id = get_current_user_id();
			if ( ! user_can( $user_id, 'revayat_submit_analyst_post' ) ) {
				Revayat_Companion_Member_Profile::respond( new WP_Error( 'forbidden', 'دسترسی مجاز نیست.' ), 'note-edit' );
			}

			$input  = wp_unslash( $_POST );
			$result = Revayat_Companion_Workflow_Lock::run( 'note-save:' . $user_id, static function () use ( $user_id, $input ) {
				$post_id = absint( $input['post_id'] ?? 0 );
				$att_id  = absint( $input['attachment_id'] ?? 0 );
				if ( ! $post_id || ! $att_id ) {
					return new WP_Error( 'invalid_request', 'شناسه تصویر یا یادداشت معتبر نیست.' );
				}

				$draft = self::resolve_editable_draft( $user_id, array( 'post_id' => $post_id ) );
				if ( is_wp_error( $draft ) ) {
					return $draft;
				}
				if ( ! self::can_delete_note_attachment( $att_id, $post_id, $user_id ) ) {
					return new WP_Error( 'forbidden', 'شما مجاز به حذف این تصویر نیستید.' );
				}

				$current = get_post_meta( $post_id, '_rv_note_inline_images', true );
				$current = is_array( $current ) ? array_values( array_diff( array_map( 'absint', $current ), array( $att_id ) ) ) : array();
				update_post_meta( $post_id, '_rv_note_inline_images', $current );

				wp_delete_attachment( $att_id, true );

				$post_obj = get_post( $post_id );
				if ( $post_obj && false !== stripos( $post_obj->post_content, '<img' ) ) {
					$sanitized_content = self::sanitize_note_content( $post_obj->post_content, $post_id, $user_id );
					if ( $sanitized_content !== $post_obj->post_content ) {
						wp_update_post( array( 'ID' => $post_id, 'post_content' => $sanitized_content ) );
					}
				}

				$items  = self::list_inline_images( $post_id, $user_id );
				$limits = self::limits();
				return array(
					'message'    => 'تصویر حذف شد.',
					'post_id'    => $post_id,
					'deleted_id' => $att_id,
					'items'      => $items,
					'count'      => count( $items ),
					'max_inline' => $limits['max_inline'],
				);
			} );

			Revayat_Companion_Member_Profile::respond( $result, 'note-edit' );
		}

		/**
		 * حذف پیوست‌های انحصاری هنگام پاک‌شدن دائم یادداشت تحلیلگر.
		 *
		 * @param int $post_id شناسه یادداشت.
		 */
		public static function cleanup_post_media( $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post || 'analyst_post' !== $post->post_type ) {
				return;
			}
			$attachments = get_posts( array(
				'post_type'      => 'attachment',
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'meta_key'       => '_rv_note_media_post',
				'meta_value'     => (int) $post_id,
				'no_found_rows'  => true,
			) );
			foreach ( $attachments as $att_id ) {
				wp_delete_attachment( (int) $att_id, true );
			}
		}
	}
}
