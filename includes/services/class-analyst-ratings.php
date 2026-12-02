<?php
/** رأی یادداشت، تجمیع امتیاز شخص و leaderboard. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Revayat_Companion_Analyst_Ratings {
	const SEED_META          = '_revayat_analyst_seed_score';
	const SCORE_META         = '_revayat_analyst_score';
	const COUNT_META         = '_revayat_analyst_votes';
	const SUM_META           = '_revayat_analyst_vote_sum';
	const READY_META         = '_revayat_analyst_rating_ready';
	const FEATURED_HOME_META = '_revayat_analyst_featured_home';

	/**
	 * ثبت هوک‌های ستون امتیاز، مرتب‌سازی و انتخاب دستی صفحه اصلی در پیشخوان.
	 */
	public static function hooks() {
		add_filter( 'manage_analyst_post_posts_columns', array( __CLASS__, 'admin_columns' ) );
		add_action( 'manage_analyst_post_posts_custom_column', array( __CLASS__, 'render_admin_column' ), 10, 2 );
		add_filter( 'manage_edit-analyst_post_sortable_columns', array( __CLASS__, 'sortable_columns' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_and_sort_admin_query' ) );
		add_filter( 'posts_clauses', array( __CLASS__, 'score_order_clauses' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'admin_filters' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_featured_notice' ) );
		add_action( 'admin_post_revayat_toggle_analyst_featured', array( __CLASS__, 'handle_toggle_featured' ) );
	}

	/** ثبت رأی با قفل کوتاه دیتابیسی و بازسازی تجمیع پس از نوشتن منبع. */
	public static function record_vote( $post_id, $user_id, $rating ) {
		$post_id = absint( $post_id );
		$user_id = absint( $user_id );
		$rating  = absint( $rating );
        if ( $rating < 1 || $rating > 5 || ! Revayat_Companion_Member_Policy::can_rate( $user_id, $post_id ) ) {
            return new WP_Error( 'forbidden', 'امکان ثبت این رأی وجود ندارد.' );
        }
        return Revayat_Companion_Workflow_Lock::run( 'vote:' . $post_id, static function () use ( $post_id, $user_id, $rating ) {
            update_user_meta( $user_id, '_revayat_vote_analyst_' . $post_id, $rating );
            return self::rebuild_post( $post_id );
        } );
	}

	/** Explicit, repeatable seeding; actual votes always take precedence. */
	public static function seed_posts( $post_ids ) {
		$created = 0;
		foreach ( array_unique( array_map( 'absint', $post_ids ) ) as $post_id ) {
			if ( 'analyst_post' !== get_post_type( $post_id ) || 'publish' !== get_post_status( $post_id ) ) { continue; }
			if ( ! metadata_exists( 'post', $post_id, self::SEED_META ) ) {
				add_post_meta( $post_id, self::SEED_META, wp_rand( 10, 50 ) / 10, true );
				++$created;
			}
			self::rebuild_post( $post_id );
		}
		return $created;
	}

	public static function get_summary( $post_id, $rebuild_if_missing = true ) {
		$post_id = absint( $post_id );
		if ( ! $post_id || 'analyst_post' !== get_post_type( $post_id ) ) {
			return array( 'count' => 0, 'average' => 0.0, 'sum' => 0 );
		}
		if ( $rebuild_if_missing && ! metadata_exists( 'post', $post_id, self::READY_META ) ) {
			return self::rebuild_post( $post_id );
		}
		return array(
			'count'   => absint( get_post_meta( $post_id, self::COUNT_META, true ) ),
			'average' => (float) get_post_meta( $post_id, self::SCORE_META, true ),
			'sum'     => absint( get_post_meta( $post_id, self::SUM_META, true ) ),
		);
	}

	public static function rebuild_post( $post_id ) {
		$post_id = absint( $post_id );
		$key     = '_revayat_vote_analyst_' . $post_id;
		$ids     = get_users( array( 'meta_key' => $key, 'fields' => 'ID' ) );
		$sum     = 0;
		$count   = 0;
		foreach ( $ids as $user_id ) {
			$value = (int) get_user_meta( $user_id, $key, true );
			if ( $value >= 1 && $value <= 5 ) {
				$sum += $value;
				++$count;
			}
		}
		$seed = (float) get_post_meta( $post_id, self::SEED_META, true );
		$average = $count ? round( $sum / $count, 1 ) : ( $seed >= 1 && $seed <= 5 ? $seed : 0.0 );
		update_post_meta( $post_id, self::COUNT_META, $count );
		update_post_meta( $post_id, self::SUM_META, $sum );
		update_post_meta( $post_id, self::SCORE_META, $average );
		update_post_meta( $post_id, self::READY_META, 1 );
		self::rebuild_people_for_post( $post_id );
		return array( 'count' => $count, 'average' => $average, 'sum' => $sum );
	}

	public static function rebuild_people_for_post( $post_id ) {
		$terms = wp_get_object_terms( absint( $post_id ), 'person_author' );
		if ( is_wp_error( $terms ) ) {
			return;
		}
		foreach ( $terms as $term ) {
			$person_id = Revayat_Companion_Person_Identity::get_person_id_for_term( $term );
			if ( $person_id ) {
				self::rebuild_person( $person_id, $term->term_id );
			}
		}
	}

	public static function rebuild_person( $person_id, $term_id = 0 ) {
		$person_id = absint( $person_id );
		if ( ! $term_id ) {
			$term_id = Revayat_Companion_Person_Identity::ensure_term_for_person( $person_id );
		}
		if ( is_wp_error( $term_id ) || ! $term_id ) {
			return array( 'score' => 0.0, 'votes' => 0, 'analyses_count' => 0 );
		}
		$ids = get_posts(
			array(
				'post_type'      => 'analyst_post',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'tax_query'      => array( array( 'taxonomy' => 'person_author', 'field' => 'term_id', 'terms' => array( (int) $term_id ) ) ),
			)
		);
		$score_sum = 0.0;
		$scored    = 0;
		$votes     = 0;
		foreach ( $ids as $post_id ) {
			$summary = self::get_summary( $post_id, false );
			$votes  += $summary['count'];
			if ( $summary['average'] > 0 ) {
				$score_sum += $summary['average'];
				++$scored;
			}
		}
		$score = $scored ? round( $score_sum / $scored, 1 ) : 0.0;
		update_post_meta( $person_id, '_revayat_person_total_score', $score );
		update_post_meta( $person_id, '_revayat_person_votes', $votes );
		update_post_meta( $person_id, '_revayat_person_analyses_count', count( $ids ) );
		return array( 'score' => $score, 'votes' => $votes, 'analyses_count' => count( $ids ) );
	}

	public static function handle_status_change( $new_status, $old_status, $post ) {
		if ( $post instanceof WP_Post && 'analyst_post' === $post->post_type && $new_status !== $old_status ) {
			self::rebuild_people_for_post( $post->ID );
		}
	}

	public static function handle_terms_change( $object_id, $terms, $tt_ids, $taxonomy, $append = false, $old_tt_ids = array() ) {
		if ( 'person_author' === $taxonomy && 'analyst_post' === get_post_type( $object_id ) ) {
			self::rebuild_people_for_post( $object_id );
			foreach ( (array) $old_tt_ids as $tt_id ) {
				$term = get_term_by( 'term_taxonomy_id', absint( $tt_id ), 'person_author' );
				$person_id = $term instanceof WP_Term ? Revayat_Companion_Person_Identity::get_person_id_for_term( $term ) : 0;
				if ( $person_id ) {
					self::rebuild_person( $person_id, $term->term_id );
				}
			}
		}
	}

	public static function get_leaderboard( $limit = 5 ) {
		$people = get_posts(
			array(
				'post_type'      => 'person',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => -1,
				'meta_key'       => '_revayat_person_total_score',
				'meta_value'     => 0,
				'meta_compare'   => '>',
				'meta_type'      => 'NUMERIC',
			)
		);
		usort(
			$people,
			static function ( $a, $b ) {
				$keys = array( '_revayat_person_total_score', '_revayat_person_votes', '_revayat_person_analyses_count' );
				foreach ( $keys as $key ) {
					$av = (float) get_post_meta( $a->ID, $key, true );
					$bv = (float) get_post_meta( $b->ID, $key, true );
					if ( $av !== $bv ) {
						return $av < $bv ? 1 : -1;
					}
				}
				return $a->ID <=> $b->ID;
			}
		);
		return array_slice( $people, 0, max( 1, min( 50, absint( $limit ) ) ) );
	}

	/**
	 * آیا حداقل یک یادداشت منتشرشده به‌صورت دستی برای صفحه اصلی انتخاب شده است؟
	 */
	public static function has_featured_home_posts(): bool {
		$ids = get_posts(
			array(
				'post_type'      => 'analyst_post',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::FEATURED_HOME_META,
				'meta_value'     => '1',
				'no_found_rows'  => true,
			)
		);
		return ! empty( $ids );
	}

	/**
	 * ستون‌های وضعیت بررسی، امتیاز/آرا و انتخاب صفحه اصلی در لیست یادداشت‌های تحلیلی.
	 */
	public static function admin_columns( array $columns ): array {
		$updated = array();
		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$updated['rv_review_status'] = 'وضعیت بررسی';
				$updated['rv_rating']        = 'امتیاز و آرا';
				$updated['rv_featured_home'] = 'صفحه اصلی';
			}
			$updated[ $key ] = $label;
		}
		return $updated;
	}

	public static function sortable_columns( array $columns ): array {
		$columns['rv_rating'] = 'rv_analyst_score';
		return $columns;
	}

	public static function render_admin_column( string $column, int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		if ( 'rv_review_status' === $column ) {
			$labels = class_exists( 'Revayat_Companion_User_Portal' ) ? Revayat_Companion_User_Portal::get_review_status_labels() : array();
			$status = (string) get_post_meta( $post_id, '_revayat_review_status', true );
			if ( '' === $status ) {
				$status = 'publish' === $post->post_status ? 'approved' : ( 'pending' === $post->post_status ? 'pending' : 'draft' );
			}
			echo esc_html( $labels[ $status ] ?? $status );
			return;
		}
		if ( 'rv_rating' === $column ) {
			$summary = self::get_summary( $post_id, false );
			if ( $summary['average'] > 0 ) {
				printf(
					'<strong>★ %s</strong> <span class="description">(%s رأی)</span>',
					esc_html( number_format( (float) $summary['average'], 1 ) ),
					esc_html( number_format_i18n( (int) $summary['count'] ) )
				);
			} else {
				echo '<span class="description">بدون امتیاز</span>';
			}
			return;
		}
		if ( 'rv_featured_home' === $column ) {
			if ( 'publish' !== $post->post_status ) {
				echo '<span class="description">پس از انتشار</span>';
				return;
			}
			$is_featured = '1' === (string) get_post_meta( $post_id, self::FEATURED_HOME_META, true );
			$can_toggle  = current_user_can( 'revayat_feature_analyst_homepage' ) && current_user_can( 'edit_post', $post_id );
			if ( ! $can_toggle ) {
				echo $is_featured ? '<strong>منتخب صفحه اصلی</strong>' : '<span class="description">—</span>';
				return;
			}
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action'  => 'revayat_toggle_analyst_featured',
						'post_id' => $post_id,
					),
					admin_url( 'admin-post.php' )
				),
				'rv_toggle_analyst_featured_' . $post_id
			);
			if ( $is_featured ) {
				printf(
					'<span style="color:#0a7d32;font-weight:600;">در صفحه اصلی ✓</span><br><a href="%s" class="button-link">حذف از صفحه اصلی</a>',
					esc_url( $url )
				);
			} else {
				printf(
					'<a href="%s" class="button button-small">انتخاب برای صفحه اصلی</a>',
					esc_url( $url )
				);
			}
		}
	}

	public static function admin_filters( string $post_type ): void {
		if ( 'analyst_post' !== $post_type ) {
			return;
		}
		$home_filter = sanitize_key( wp_unslash( $_GET['rv_home_filter'] ?? '' ) );
		$top_rated   = ! empty( $_GET['rv_top_rated'] );
		?>
		<select name="rv_home_filter">
			<option value=""><?php esc_html_e( 'همه یادداشت‌ها (صفحه اصلی)', 'revayat-companion' ); ?></option>
			<option value="featured" <?php selected( $home_filter, 'featured' ); ?>><?php esc_html_e( 'فقط منتخب‌های صفحه اصلی', 'revayat-companion' ); ?></option>
		</select>
		<label style="margin-inline: 6px; display: inline-flex; align-items: center; gap: 4px;">
			<input type="checkbox" name="rv_top_rated" value="1" <?php checked( $top_rated ); ?>>
			<span><?php esc_html_e( 'بیشترین امتیاز اول', 'revayat-companion' ); ?></span>
		</label>
		<?php
	}

	public static function filter_and_sort_admin_query( $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || 'analyst_post' !== $query->get( 'post_type' ) ) {
			return;
		}
		if ( 'featured' === sanitize_key( wp_unslash( $_GET['rv_home_filter'] ?? '' ) ) ) {
			$meta_query   = (array) $query->get( 'meta_query' );
			$meta_query[] = array( 'key' => self::FEATURED_HOME_META, 'value' => '1' );
			$query->set( 'meta_query', $meta_query );
		}
		$orderby = (string) $query->get( 'orderby' );
		if ( 'rv_analyst_score' === $orderby || ! empty( $_GET['rv_top_rated'] ) ) {
			$order = 'ASC' === strtoupper( (string) $query->get( 'order' ) ) && 'rv_analyst_score' === $orderby ? 'ASC' : 'DESC';
			$query->set( 'rv_sort_by_score', $order );
		}
	}

	public static function score_order_clauses( array $clauses, $query ): array {
		$direction = $query->get( 'rv_sort_by_score' );
		if ( ! in_array( $direction, array( 'ASC', 'DESC' ), true ) ) {
			return $clauses;
		}
		global $wpdb;
		$clauses['join']   .= $wpdb->prepare(
			" LEFT JOIN {$wpdb->postmeta} rv_score_meta ON (rv_score_meta.post_id = {$wpdb->posts}.ID AND rv_score_meta.meta_key = %s)",
			self::SCORE_META
		);
		$clauses['orderby'] = "CAST(COALESCE(NULLIF(rv_score_meta.meta_value, ''), '0') AS DECIMAL(4,2)) {$direction}, {$wpdb->posts}.post_date DESC";
		return $clauses;
	}

	public static function admin_featured_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-analyst_post' !== $screen->id || ! current_user_can( 'revayat_feature_analyst_homepage' ) ) {
			return;
		}
		if ( ! empty( $_GET['rv_featured_updated'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>وضعیت نمایش یادداشت در صفحه اصلی به‌روزرسانی شد.</p></div>';
		}
		if ( ! self::has_featured_home_posts() ) {
			echo '<div class="notice notice-info"><p><strong>انتخاب دستی صفحه اصلی:</strong> هنوز یادداشتی برای نمایش در بخش «شبکه تحلیلگران» صفحه اصلی انتخاب نشده است. می‌توانید فهرست را بر اساس <strong>امتیاز</strong> مرتب کنید و موارد دلخواه را با دکمه «انتخاب برای صفحه اصلی» برگزینید.</p></div>';
		}
	}

	public static function handle_toggle_featured(): void {
		$post_id = absint( $_GET['post_id'] ?? 0 );
		$user_id = get_current_user_id();
		if ( ! $post_id || 'analyst_post' !== get_post_type( $post_id ) ) {
			wp_die( 'یادداشت معتبر نیست.', '', array( 'response' => 404 ) );
		}
		if ( ! Revayat_Companion_Member_Policy::active( $user_id ) || ! current_user_can( 'revayat_feature_analyst_homepage' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( 'اجازه تغییر وضعیت نمایش در صفحه اصلی را ندارید.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'rv_toggle_analyst_featured_' . $post_id );

		if ( '1' === (string) get_post_meta( $post_id, self::FEATURED_HOME_META, true ) ) {
			delete_post_meta( $post_id, self::FEATURED_HOME_META );
		} elseif ( 'publish' === get_post_status( $post_id ) ) {
			update_post_meta( $post_id, self::FEATURED_HOME_META, '1' );
		}

		$target = wp_get_referer() ?: admin_url( 'edit.php?post_type=analyst_post' );
		wp_safe_redirect( add_query_arg( 'rv_featured_updated', '1', $target ) );
		exit;
	}
}
