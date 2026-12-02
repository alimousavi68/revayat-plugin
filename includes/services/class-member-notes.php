<?php
/** Owner-scoped, versioned note drafts and bounded editorial review. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Revayat_Companion_Member_Notes {
	const MAX_TAGS = 3;
	const TAG_MIN_LEN = 2;
	const TAG_MAX_LEN = 32;

	/**
	 * پالایش و اعتبارسنجی برچسب‌های یادداشت (حداکثر ۳ برچسب کوتاه).
	 *
	 * @param mixed $raw رشته یا آرایه برچسب‌ها.
	 * @return array|\WP_Error
	 */
	public static function parse_tags( $raw ) {
		if ( is_array( $raw ) ) {
			$raw = implode( ',', $raw );
		}
		$text = trim( wp_strip_all_tags( (string) $raw ) );
		if ( '' === $text ) {
			return array();
		}
		$parts = preg_split( '/[,،\r\n]+/u', $text ) ?: array();
		$tags  = array();
		$seen  = array();
		foreach ( $parts as $part ) {
			$tag = preg_replace( '/\s+/u', ' ', ltrim( sanitize_text_field( trim( $part ) ), "# \t" ) );
			if ( '' === $tag ) {
				continue;
			}
			if ( preg_match( '#(?:https?://|www\.|@)#i', $tag ) || preg_match( '/[\x00-\x1F\x7F]/', $tag ) ) {
				return new WP_Error( 'invalid_tag', 'برچسب نباید شامل لینک، ایمیل یا نویسه‌های غیرمجاز باشد.', array( 'field' => 'analyst_tags' ) );
			}
			$len = mb_strlen( $tag );
			if ( $len < self::TAG_MIN_LEN || $len > self::TAG_MAX_LEN ) {
				return new WP_Error( 'invalid_tag', 'هر برچسب باید بین ۲ تا ۳۲ نویسه باشد.', array( 'field' => 'analyst_tags' ) );
			}
			$key = mb_strtolower( $tag );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$tags[]       = $tag;
			if ( count( $tags ) > self::MAX_TAGS ) {
				return new WP_Error( 'too_many_tags', sprintf( 'حداکثر %s برچسب برای هر یادداشت مجاز است.', number_format_i18n( self::MAX_TAGS ) ), array( 'field' => 'analyst_tags' ) );
			}
		}
		return $tags;
	}
	/**
	 * استخراج شناسه‌های ترم person_author متعلق به پروفایل تحلیلگر همین کاربر.
	 *
	 * @param int $user_id شناسه کاربر.
	 * @return int[]
	 */
	private static function owner_person_term_ids( $user_id ) {
		$person_id = absint( get_user_meta( $user_id, '_revayat_person_id', true ) );
		if ( ! $person_id || 'person' !== get_post_type( $person_id ) || ! taxonomy_exists( 'person_author' ) ) {
			return array();
		}
		$terms = get_terms( array(
			'taxonomy'   => 'person_author',
			'hide_empty' => false,
			'fields'     => 'ids',
			'meta_key'   => '_revayat_person_id',
			'meta_value' => $person_id,
		) );
		if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
			return array_map( 'intval', $terms );
		}
		$person = get_post( $person_id );
		if ( $person && $person->post_name ) {
			$legacy = get_term_by( 'slug', $person->post_name, 'person_author' );
			if ( $legacy instanceof WP_Term ) {
				return array( (int) $legacy->term_id );
			}
		}
		return array();
	}

	public static function listing( $user_id, $page = 1, $search = '', $status = '' ) {
		$args = array( 'post_type' => 'analyst_post', 'post_status' => array( 'draft', 'pending', 'publish' ), 'author' => $user_id, 'posts_per_page' => 10, 'paged' => max( 1, absint( $page ) ), 'orderby' => 'modified', 'order' => 'DESC', 's' => sanitize_text_field( $search ) );
		if ( in_array( $status, array( 'draft', 'pending', 'publish' ), true ) ) { $args['post_status'] = $status; }
		$term_ids = self::owner_person_term_ids( $user_id );
		if ( ! empty( $term_ids ) ) {
			$args['tax_query'] = array(
				array(
					'relation' => 'OR',
					array( 'taxonomy' => 'person_author', 'field' => 'term_id', 'terms' => $term_ids ),
					array( 'taxonomy' => 'person_author', 'operator' => 'NOT EXISTS' ),
				),
			);
		}
		return new WP_Query( $args );
	}
	public static function get( $id, $user_id ) {
		$post = get_post( $id );
		if ( ! $post || 'analyst_post' !== $post->post_type || (int) $post->post_author !== (int) $user_id ) {
			return null;
		}
		$term_ids = self::owner_person_term_ids( $user_id );
		if ( ! empty( $term_ids ) && taxonomy_exists( 'person_author' ) ) {
			$post_terms = wp_get_object_terms( $post->ID, 'person_author', array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $post_terms ) && ! empty( $post_terms ) && ! array_intersect( array_map( 'intval', $post_terms ), $term_ids ) ) {
				return null;
			}
		}
		return $post;
	}
	public static function save( $user_id, $input ) {
		if ( ! Revayat_Companion_Member_Policy::active( $user_id ) || ! user_can( $user_id, 'revayat_submit_analyst_post' ) ) { return new WP_Error( 'forbidden', 'ارسال یادداشت پس از تأیید تحلیلگری فعال می‌شود.' ); }
		$token = sanitize_text_field( $input['request_key'] ?? '' );
		if ( ! preg_match( '/^[a-f0-9-]{36}$/', $token ) ) { return new WP_Error( 'invalid_request', 'شناسه فرم معتبر نیست؛ صفحه را تازه کنید.' ); }
		return Revayat_Companion_Workflow_Lock::run( 'note-save:' . $user_id, static function () use ( $user_id, $input, $token ) {
			$mode = sanitize_key( $input['mode'] ?? 'draft' );
			if ( ! in_array( $mode, array( 'draft', 'submit', 'submit_draft', 'withdraw', 'delete' ), true ) ) { return new WP_Error( 'invalid_mode', 'عملیات معتبر نیست.' ); }
			$id = absint( $input['post_id'] ?? 0 );
			if ( ! $id ) { $id = (int) get_user_meta( $user_id, '_rv_note_request_' . $token, true ); }
			$post = $id ? self::get( $id, $user_id ) : null;
			if ( $id && ! $post ) { return new WP_Error( 'forbidden', 'یادداشت متعلق به این حساب نیست.' ); }
			if ( $post && $token === get_post_meta( $id, '_rv_last_request', true ) ) { return array( 'message' => 'این درخواست قبلاً ذخیره شده است.', 'id' => $id, 'version' => (int) get_post_meta( $id, '_rv_note_version', true ), 'request_key' => wp_generate_uuid4() ); }
			$version = $post ? (int) get_post_meta( $id, '_rv_note_version', true ) : 0;
			if ( $post && $version !== (int) ( $input['version'] ?? -1 ) ) { return new WP_Error( 'conflict', 'نسخه یادداشت در پنجره دیگری تغییر کرده است؛ پیش از ادامه متن خود را نگه دارید و صفحه را تازه کنید.' ); }
			$review = $post ? get_post_meta( $id, '_revayat_review_status', true ) : '';
			if ( 'withdraw' === $mode ) {
				if ( ! $post || 'pending' !== $post->post_status ) { return new WP_Error( 'invalid_state', 'فقط یادداشت در انتظار بررسی قابل بازپس‌گیری است.' ); }
				wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ); update_post_meta( $id, '_revayat_review_status', 'draft' ); update_post_meta( $id, '_rv_note_version', $version + 1 );
				return array( 'message' => 'یادداشت به پیش‌نویس برگشت.', 'reload' => true );
			}
			if ( 'delete' === $mode ) {
				if ( ! $post || ! in_array( $post->post_status, array( 'draft', 'pending' ), true ) ) { return new WP_Error( 'invalid_state', 'فقط یادداشت‌های پیش‌نویس یا در انتظار بررسی قابل حذف هستند.' ); }
				$deleted = wp_delete_post( $id, true );
				if ( ! $deleted ) { return new WP_Error( 'delete_failed', 'حذف یادداشت انجام نشد؛ دوباره تلاش کنید.' ); }
				return array( 'message' => 'یادداشت با موفقیت حذف شد.', 'redirect' => home_url( '/dashboard/?view=notes' ), 'reload' => true );
			}
			if ( 'submit_draft' === $mode ) {
				if ( ! $post || 'draft' !== $post->post_status || ! in_array( $review, array( '', 'draft', 'changes_requested', 'rejected' ), true ) ) {
					return new WP_Error( 'invalid_state', 'این پیش‌نویس در وضعیت قابل ارسال نیست.' );
				}
				if ( mb_strlen( trim( (string) $post->post_title ) ) < 5 ) {
					return new WP_Error( 'invalid_post', 'عنوان یادداشت باید حداقل ۵ نویسه باشد؛ ابتدا آن را ویرایش کنید.' );
				}
				$draft_text_len = mb_strlen( trim( wp_strip_all_tags( (string) $post->post_content ) ) );
				if ( $draft_text_len < 50 ) {
					return new WP_Error(
						'invalid_post',
						sprintf(
							'متن پیش‌نویس برای ارسال جهت بررسی باید حداقل ۵۰ نویسه باشد (فعلاً %s نویسه دارد؛ ابتدا گزینه ویرایش را بزنید).',
							number_format_i18n( $draft_text_len )
						)
					);
				}
				wp_update_post( array( 'ID' => $id, 'post_status' => 'pending' ) );
				update_post_meta( $id, '_revayat_review_status', 'pending' );
				update_post_meta( $id, '_rv_note_version', $version + 1 );
				update_post_meta( $id, '_rv_last_request', $token );
				do_action( 'revayat_analyst_post_status_changed', $id, 'pending', 'note:' . $id . ':' . ( $version + 1 ) );
				return array( 'message' => 'یادداشت برای بررسی ارسال شد.', 'reload' => true );
			}
			if ( $post && ( ! in_array( $post->post_status, array( 'draft', 'pending' ), true ) || ! in_array( $review, array( '', 'draft', 'pending', 'changes_requested', 'rejected' ), true ) ) ) { return new WP_Error( 'locked', 'این یادداشت منتشر شده و از پنل قابل ویرایش نیست.' ); }
			$parsed_tags = self::parse_tags( $input['analyst_tags'] ?? '' );
			if ( is_wp_error( $parsed_tags ) ) { return $parsed_tags; }
			$featured_check = class_exists( 'Revayat_Companion_Note_Media' ) ? Revayat_Companion_Note_Media::preflight_upload( $_FILES['featured_image'] ?? array() ) : null;
			if ( is_wp_error( $featured_check ) ) { return $featured_check; }
			$title    = sanitize_text_field( $input['post_title'] ?? '' );
			$content  = class_exists( 'Revayat_Companion_Note_Media' )
				? Revayat_Companion_Note_Media::sanitize_note_content( $input['post_content'] ?? '', $id, $user_id )
				: wp_kses_post( $input['post_content'] ?? '' );
			$text_len = mb_strlen( trim( wp_strip_all_tags( $content ) ) );
			if ( mb_strlen( $title ) < 5 ) {
				return new WP_Error( 'invalid_post', 'عنوان یادداشت باید حداقل ۵ نویسه باشد.', array( 'field' => 'post_title' ) );
			}
			if ( mb_strlen( $content ) > 200000 ) {
				return new WP_Error( 'invalid_post', 'حجم متن یادداشت بیش از سقف مجاز است.' );
			}
			if ( 'submit' === $mode && $text_len < 50 ) {
				return new WP_Error(
					'invalid_post',
					sprintf(
						'متن یادداشت برای ارسال جهت بررسی باید حداقل ۵۰ نویسه باشد (فعلاً %s نویسه وارد شده؛ می‌توانید ابتدا آن را به‌عنوان پیش‌نویس ذخیره کنید).',
						number_format_i18n( $text_len )
					),
					array( 'field' => 'post_content' )
				);
			}
			$result = wp_insert_post( array( 'ID' => $id, 'post_type' => 'analyst_post', 'post_status' => 'draft', 'post_author' => $user_id, 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => sanitize_textarea_field( $input['post_excerpt'] ?? '' ), 'comment_status' => 'open' ), true );
			if ( is_wp_error( $result ) ) { return $result; }
			$featured_state = array( 'featured_id' => 0, 'featured_url' => '' );
			if ( class_exists( 'Revayat_Companion_Note_Media' ) ) {
				$featured_state = Revayat_Companion_Note_Media::process_featured( $result, $user_id, $input, $_FILES );
				if ( is_wp_error( $featured_state ) ) { return $featured_state; }
			}
			$person = absint( get_user_meta( $user_id, '_revayat_person_id', true ) );
			if ( $person && 'person' === get_post_type( $person ) ) {
				$term = Revayat_Companion_Person_Identity::ensure_term_for_person( $person );
				if ( ! is_wp_error( $term ) ) {
					wp_set_object_terms( $result, array( $term ), 'person_author' );
				}
			}
			$field = absint( $input['analyst_field'] ?? 0 );
			if ( taxonomy_exists( 'analyst_field' ) ) {
				wp_set_object_terms( $result, ( $field && term_exists( $field, 'analyst_field' ) ) ? array( $field ) : array(), 'analyst_field' );
			}
			if ( taxonomy_exists( 'analyst_tag' ) ) {
				wp_set_object_terms( $result, $parsed_tags, 'analyst_tag', false );
			}
			update_post_meta( $result, '_revayat_review_status', 'submit' === $mode ? 'pending' : 'draft' );
			update_post_meta( $result, '_rv_note_version', $version + 1 ); update_post_meta( $result, '_rv_last_request', $token );
			if ( ! $id ) { update_user_meta( $user_id, '_rv_note_request_' . $token, $result ); }
			if ( 'submit' === $mode ) { wp_update_post( array( 'ID' => $result, 'post_status' => 'pending' ) ); do_action( 'revayat_analyst_post_status_changed', $result, 'pending', 'note:' . $result . ':' . ( $version + 1 ) ); }
			$inline_items = class_exists( 'Revayat_Companion_Note_Media' ) ? Revayat_Companion_Note_Media::list_inline_images( $result, $user_id ) : array();
			return array(
				'message'       => 'submit' === $mode ? 'یادداشت برای بررسی ارسال شد.' : 'پیش‌نویس ذخیره شد.',
				'id'            => $result,
				'version'       => $version + 1,
				'request_key'   => wp_generate_uuid4(),
				'redirect'      => 'submit' === $mode ? home_url( '/dashboard/?view=notes' ) : '',
				'featured_id'   => $featured_state['featured_id'],
				'featured_url'  => $featured_state['featured_url'],
				'inline_images' => $inline_items,
				'analyst_tags'  => $parsed_tags,
			);
		} );
	}
	public static function handle() {
		Revayat_Companion_Member_Profile::authorize( 'rv_member_note' );
		$result = self::save( get_current_user_id(), wp_unslash( $_POST ) );
		Revayat_Companion_Member_Profile::respond( $result, 'notes' );
	}
	public static function review_queue( $user_id ) {
		if ( ! Revayat_Companion_Admin_Notifications::can_manage( $user_id ) ) {
			return array();
		}
		$args = array( 'post_type' => 'analyst_post', 'post_status' => 'pending', 'posts_per_page' => 30 );
		if ( class_exists( 'Revayat_Companion_Editorial_Access' ) && Revayat_Companion_Editorial_Access::is_service_editor( (int) $user_id ) ) {
			if ( ! Revayat_Companion_Editorial_Access::has_all_analyst_fields( (int) $user_id ) ) {
				$fields = Revayat_Companion_Editorial_Access::user_analyst_field_ids( (int) $user_id );
				if ( empty( $fields ) ) {
					return array();
				}
				$args['tax_query'] = array( array( 'taxonomy' => 'analyst_field', 'field' => 'term_id', 'terms' => $fields ) );
			}
		}
		return get_posts( $args );
	}
	public static function review( $reviewer, $input ) {
		$id = absint( $input['post_id'] ?? 0 );
		return Revayat_Companion_Workflow_Lock::run( 'note-save:' . (int) get_post_field( 'post_author', $id ), static function () use ( $reviewer, $input, $id ) {
			$post = get_post( $id );
			$can  = Revayat_Companion_Admin_Notifications::can_manage( $reviewer )
				&& ( ! class_exists( 'Revayat_Companion_Editorial_Access' ) || ! Revayat_Companion_Editorial_Access::is_service_editor( (int) $reviewer ) || Revayat_Companion_Editorial_Access::service_editor_can_access_analyst_post( (int) $reviewer, $post ) );
			if ( ! Revayat_Companion_Member_Policy::active( $reviewer ) || ! $post || 'analyst_post' !== $post->post_type || 'pending' !== $post->post_status || ! $can || Revayat_Companion_Member_Policy::owns_note( $reviewer, $post ) ) { return new WP_Error( 'forbidden', 'مجوز بررسی این یادداشت را ندارید.' ); }
			$version = (int) get_post_meta( $id, '_rv_note_version', true );
			if ( $version !== (int) ( $input['version'] ?? -1 ) ) { return new WP_Error( 'conflict', 'نسخه یادداشت تغییر کرده است.' ); }
			$decision = sanitize_key( $input['decision'] ?? '' ); $reason = sanitize_textarea_field( $input['reason'] ?? '' );
			if ( ! in_array( $decision, array( 'approved', 'changes_requested', 'rejected', 'recommended' ), true ) || ( in_array( $decision, array( 'changes_requested', 'rejected' ), true ) && mb_strlen( $reason ) < 5 ) ) { return new WP_Error( 'invalid_decision', 'تصمیم و توضیح معتبر وارد کنید.' ); }
			add_post_meta( $id, '_rv_review_history', array( 'actor' => $reviewer, 'decision' => $decision, 'reason' => $reason, 'at' => time() ) );
			update_post_meta( $id, '_revayat_editorial_note', $reason ); update_post_meta( $id, '_rv_note_version', $version + 1 );
			if ( 'recommended' !== $decision ) { update_post_meta( $id, '_revayat_review_status', $decision ); wp_update_post( array( 'ID' => $id, 'post_status' => 'approved' === $decision ? 'publish' : 'draft' ) ); do_action( 'revayat_analyst_post_status_changed', $id, $decision, 'note:' . $id . ':' . ( $version + 1 ) ); }
			return array( 'message' => 'نتیجه بررسی ثبت شد.', 'reload' => true );
		} );
	}
	public static function handle_review() {
		Revayat_Companion_Member_Profile::authorize( 'rv_note_review' );
		Revayat_Companion_Member_Profile::respond( self::review( get_current_user_id(), wp_unslash( $_POST ) ), 'review' );
	}
}
