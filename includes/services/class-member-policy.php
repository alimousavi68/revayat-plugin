<?php
/** One authorization policy for member-facing UI and write handlers. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Revayat_Companion_Member_Policy {
	public static function active( $user_id ) {
		return $user_id && get_user_by( 'id', $user_id ) && Revayat_Companion_User_Portal::is_account_active( $user_id );
	}
	public static function owns_note( $user_id, $post ) {
		$post = get_post( $post );
		if ( ! $post ) { return false; }
		$terms = wp_get_object_terms( $post->ID, 'person_author' );
		if ( ! is_wp_error( $terms ) && $terms ) {
			foreach ( $terms as $term ) {
				$person = Revayat_Companion_Person_Identity::get_person_id_for_term( $term );
				if ( $person && ( absint( get_user_meta( $user_id, '_revayat_person_id', true ) ) === $person || absint( get_post_meta( $person, '_revayat_user_id', true ) ) === (int) $user_id ) ) { return true; }
			}
			return false;
		}
		return (int) $post->post_author === (int) $user_id;
	}
	public static function can_rate( $user_id, $post_id ) {
		$post = get_post( $post_id );
		return self::active( $user_id ) && $post && 'analyst_post' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password && ! self::owns_note( $user_id, $post );
	}
	public static function can_read_room( $user_id ) {
		if ( ! self::active( $user_id ) ) { return false; }
		if ( class_exists( 'Revayat_Companion_Editorial_Access' ) && ( Revayat_Companion_Editorial_Access::is_admin_manager( (int) $user_id ) || Revayat_Companion_Editorial_Access::is_chief_editor( (int) $user_id ) ) ) {
			return true;
		}
		if ( user_can( $user_id, 'manage_options' ) ) { return true; }
		$status = get_user_meta( $user_id, '_revayat_special_access_status', true );
		if ( in_array( $status, array( 'revoked', 'rejected', 'pending', 'needs_changes', 'withdrawn' ), true ) ) { return false; }
		return user_can( $user_id, 'revayat_read_situation_room' );
	}
	public static function require_comment_registration() {
		return '1';
	}
	public static function comment_guard( $data ) {
		$user_id = get_current_user_id();
		if ( ! $user_id || ! self::active( $user_id ) ) {
			wp_die( 'برای ثبت دیدگاه باید با حساب کاربری فعال وارد سایت شوید.', '', array( 'response' => 403, 'back_link' => true ) );
		}
		return $data;
	}
	public static function moderate_guest_comment( $approved, $data ) {
		if ( empty( $data['user_id'] ) ) {
			return new WP_Error( 'comment_login_required', 'برای ثبت دیدگاه باید وارد حساب کاربری خود شوید.', 403 );
		}
		return $approved;
	}

}
